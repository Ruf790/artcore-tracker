<?php
declare(strict_types=1);

if (!defined('IN_ARTCORE')) {
    die('Direct initialization of this file is not allowed.');
}

/**
 * Post handling class — rewritten for PHP 8.5
 */
class PostDataHandler extends DataHandler
{
    public $language_file   = 'datahandler_post';
    public $language_prefix = 'postdata';
    public $action          = '';

    public array $post_insert_data   = [];
    public array $post_update_data   = [];
    public array $thread_insert_data = [];
    public array $thread_update_data = [];
    public array $return_values      = [];

    public int  $pid        = 0;
    public int  $tid        = 0;
    public bool $first_post = false;

    /** Изменения общей статистики форума: update_stats() пишет в кэш, поэтому вызывается после записи. */
    private array $stats_changes = [];

    /** Повторный клик: этот пост уже сохранил предыдущий запрос. */
    private bool $repeated = false;

    // ── Запись одной транзакцией ──────────────────────────────────────────────

    /**
     * Пост, счётчики темы, форума и пользователя, бонус и вложения: всё вместе или ничего.
     *
     * Внутри только запросы к базе; письма, ЛС, уведомления и кэш — после записи.
     * Первыми блокируются форум, тема и автор, всегда в этом порядке (как в class_moderation.php):
     * повторный клик ждёт первый и видит его пост, а счётчики читаются свежими.
     *
     * $work получает строку темы (или null для новой темы). Вернула false — темы уже нет.
     */
    private function save(int $fid, int $tid, int $uid, callable $work): array|false
    {
        global $db;

        // При повторе после deadlock начинаем с тех же данных
        $start = [
            $this->data, $this->errors, $this->pid, $this->tid, $this->post_insert_data,
            $this->post_update_data, $this->thread_insert_data, $this->thread_update_data,
        ];

        $result = $db->transaction(function () use ($db, $fid, $tid, $uid, $work, $start): array|false {
            [
                $this->data, $this->errors, $this->pid, $this->tid, $this->post_insert_data,
                $this->post_update_data, $this->thread_insert_data, $this->thread_update_data,
            ] = $start;
            $this->stats_changes = [];
            $this->repeated      = false;

            $db->sql_query_prepared("SELECT fid FROM forums WHERE fid = ? FOR UPDATE", [$fid]);

            $thread = null;
            if ($tid > 0) {
                $query  = $db->sql_query_prepared("SELECT * FROM threads WHERE tid = ? FOR UPDATE", [$tid]);
                $thread = $query ? $db->fetch_array($query) : null;
                if (!$thread) {
                    return false;
                }
            }
            if ($uid > 0) {
                $db->sql_query_prepared("SELECT id FROM users WHERE id = ? FOR UPDATE", [$uid]);
            }

            return $work($thread);
        });

        if ($result !== false && $this->stats_changes) {
            update_stats(array_map(static fn(int $n): string => "+{$n}", $this->stats_changes));
        }
        return $result;
    }

    /** Прибавить к счётчикам форума; общая статистика — в save(), после записи. */
    private function add_forum_counters(int $fid, array $add): void
    {
        global $db;

        $set = implode(', ', array_map(static fn(string $c): string => "`{$c}` = `{$c}` + ?", array_keys($add)));
        $db->sql_query_prepared("UPDATE forums SET {$set} WHERE fid = ?", [...array_values($add), $fid]);

        foreach ($add as $column => $n) {
            $this->stats_changes["num{$column}"] = ($this->stats_changes["num{$column}"] ?? 0) + $n;
        }
    }

    // ── verify_author ─────────────────────────────────────────────────────────

    public function verify_author(): bool
    {
        global $lang;

        $post = &$this->data;

        if (!isset($post['uid'])) {
            $this->set_error('invalid_user_id');
            return false;
        }

        if ((int)$post['uid'] > 0 && empty($post['username'])) {
            $user = get_user((int)$post['uid']);
            $post['username'] = $user['username'] ?? '';
            return true;
        }

        if ((int)$post['uid'] === 0 && ($post['username'] ?? '') !== '') {
            require_once INC_PATH . '/datahandlers/user.php';
            $userhandler = new UserDataHandler();
            $userhandler->set_data(['username' => $post['username']]);

            if (!$userhandler->verify_username()) {
                $this->errors = array_merge($this->errors, $userhandler->get_errors());
                return false;
            }
            if ($userhandler->verify_username_exists()) {
                $this->errors = array_merge($this->errors, $userhandler->get_errors());
                return false;
            }
        }

        return true;
    }

    // ── verify_subject ────────────────────────────────────────────────────────

    public function verify_subject(): bool
    {
        $post    = &$this->data;
        $subject = &$post['subject'];
        $subject = trim_blank_chrs($subject);

        if ($this->method === 'update' && !empty($post['pid'])) {
            if (my_strlen($subject) === 0 && $this->first_post) {
                $this->set_error('firstpost_no_subject');
                return false;
            }
            if (my_strlen($subject) === 0) {
                $thread  = get_thread((int)$post['tid']);
                $subject = 'RE: ' . ($thread['subject'] ?? '');
            }
        } elseif ($this->action === 'post') {
            if (my_strlen($subject) === 0) {
                $thread  = get_thread((int)$post['tid']);
                $subject = 'RE: ' . ($thread['subject'] ?? '');
            }
        } else {
            if (my_strlen($subject) === 0) {
                $this->set_error('missing_subject');
                return false;
            }
        }

        $subject_length = my_strlen($subject);
        if ($this->action === 'post' && str_starts_with($subject, 'RE: ')) {
            $subject_length -= 4;
        }

        if ($subject_length > 85) {
            $this->set_error('subject_too_long', my_strlen($subject));
            return false;
        }

        return true;
    }

    // ── verify_message ────────────────────────────────────────────────────────

    public function verify_message(): bool
    {
      
		global $db, $parser, $artcore, $maxmessagelength, $minmessagelength, $mycodemessagelength;

        $post = &$this->data;
        $post['message'] = trim_blank_chrs($post['message'] ?? '');

        if (my_strlen($post['message']) === 0) {
            $this->set_error('missing_message');
            return false;
        }


        $limit   = $maxmessagelength;
        $dblimit = 0;

        if (stripos($db->type, 'my') !== false) {
            $fields = $db->show_fields_from('posts');
            $idx    = array_search('message', array_column($fields, 'Field'), true);
            $type   = $idx !== false ? strtolower($fields[$idx]['Type']) : 'text';

            $dblimit = match ($type) {
                'longtext'   => 4294967295,
                'mediumtext' => 16777215,
                default      => 65535,
            };
        }

        if ($limit > 0 || $dblimit > 0) {
            $is_mod = is_mod($artcore->usergroup);
            if ($limit > 0 && $dblimit > 0) {
                $limit = $is_mod ? $dblimit : min($limit, $dblimit);
            } else {
                $limit = max($limit, $dblimit);
            }

            if (strlen($post['message']) > $limit && (!$is_mod || $limit === $dblimit)) {
                $this->set_error('message_too_long', [$limit, strlen($post['message'])]);
                return false;
            }
        }

        $post['fid'] ??= 0;

        if (!$mycodemessagelength) {
            $message = $parser->text_parse_message($post['message']);
            if (my_strlen($message) < $minmessagelength && $minmessagelength > 0) {
                $this->set_error('message_too_short', [$minmessagelength]);
                return false;
            }
        } elseif (my_strlen($post['message']) < $minmessagelength && $minmessagelength > 0) {
            $this->set_error('message_too_short', [$minmessagelength]);
            return false;
        }

        return true;
    }

    // ── verify_post_flooding ──────────────────────────────────────────────────

    public function verify_post_flooding(): bool
    {
        global $artcore;

        $post          = &$this->data;
        $postfloodcheck = true;
        $postfloodsecs  = 60;

        if ($postfloodcheck && (int)($post['uid'] ?? 0) !== 0 && !$this->admin_override) {
            if ($this->verify_post_merge(true) !== true) {
                return true;
            }

            $user   = get_user((int)$post['uid']);
            $is_mod = is_mod($artcore->usergroup);

            if ((TIMENOW - (int)($user['lastpost'] ?? 0)) <= $postfloodsecs && !$is_mod) {
                $time_to_wait = ($postfloodsecs - (TIMENOW - (int)$user['lastpost'])) + 1;
                if ($time_to_wait === 1) {
                    $this->set_error('post_flooding_one_second');
                } else {
                    $this->set_error('post_flooding', [$time_to_wait]);
                }
                return false;
            }
        }

        return true;
    }

    // ── verify_post_merge ─────────────────────────────────────────────────────

    public function verify_post_merge(bool $simple_mode = false): array|bool
    {
       
		global $db, $session, $postmergemins, $postmergesep, $postmergefignore, $postmergeuignore;

        $post = &$this->data;

        if (empty($post['tid'])) {
            return true;
        }

        if (empty($postmergemins)) {
            return true;
        }

        if (trim($postmergesep) === '') {
            $postmergesep = '[hr]';
        }

        // Раньше здесь был is_member($postmergeuignore, (int)$post['uid']) -
        // инлайним ту же логику напрямую, без вызова отдельной функции.
        // Группы, чьи посты не склеиваются; автор - только по основной группе
$merge_ignore_groups = array_filter(array_map('intval', explode(',', (string)$postmergeuignore)));
$post_author         = get_user((int)$post['uid']);
$author_group        = (int)($post_author['usergroup'] ?? 1);

if (in_array($author_group, $merge_ignore_groups, true)) {
    return true;
}

        $query  = $db->sql_query_prepared(
            "SELECT lastpost, fid FROM threads WHERE lastposteruid = ? AND tid = ? LIMIT 1",
            [(int)$post['uid'], (int)$post['tid']]
        );
        $thread = $query ? $db->fetch_array($query) : null;

        if (!$thread || ((int)$postmergemins !== 0 && (TIMENOW - (int)$thread['lastpost']) > ($postmergemins * 60))) {
            return true;
        }

        if ((string)$postmergefignore === '-1') {
    return true;
}

        if ($postmergefignore !== '') {
            $fids = array_map('intval', explode(',', (string)$postmergefignore));
            if (in_array((int)$thread['fid'], $fids, true)) {
                return true;
            }
        }

        if ($simple_mode) {
            return false;
        }

        if (!empty($post['uid'])) {
            $user_check_sql    = 'uid = ?';
            $user_check_params = [(int)$post['uid']];
        } else {
            $user_check_sql    = 'ipaddress = ?';
            $user_check_params = [$session->packedip];
        }

        $query = $db->sql_query_prepared(
            "SELECT pid, message, visible FROM posts WHERE {$user_check_sql} AND tid = ? AND dateline = ? ORDER BY pid DESC LIMIT 1",
            [...$user_check_params, (int)$post['tid'], (int)$thread['lastpost']]
        );
        // fetch_array() без строки возвращает null, а метод обязан вернуть array|bool
        return ($query ? $db->fetch_array($query) : null) ?: false;
    }

    // ── verify_reply_to ───────────────────────────────────────────────────────

    public function verify_reply_to(): bool
    {
        global $db;

        $post = &$this->data;

        if (!empty($post['replyto'])) {
            $query      = $db->sql_query_prepared("SELECT pid FROM posts WHERE pid = ?", [(int)$post['replyto']]);
            $valid_post = $query ? $db->fetch_array($query) : null;
            if (!empty($valid_post['pid'])) {
                return true;
            }
            $post['replyto'] = 0;
        }

        $query = $db->sql_query_prepared(
            "SELECT pid FROM posts WHERE tid = ? ORDER BY dateline, pid LIMIT 1",
            [(int)$post['tid']]
        );
        $reply_to        = $query ? $db->fetch_array($query) : null;
        $post['replyto'] = (int)($reply_to['pid'] ?? 0);

        return true;
    }

    // ── verify_dateline ───────────────────────────────────────────────────────

    public function verify_dateline(): void
    {
        $dateline = &$this->data['dateline'];
        if ($dateline < 0 || !is_numeric($dateline)) {
            $dateline = TIMENOW;
        }
    }

    // ── validate_post ─────────────────────────────────────────────────────────

    public function validate_post(): bool
    {
        global $db;

        $post = &$this->data;
        $this->action = 'post';

        if ($this->method !== 'update' && empty($post['savedraft'])) {
            $this->verify_post_flooding();
        }

        if ($this->method === 'update') {
            if (empty($post['tid'])) {
                $query       = $db->sql_query_prepared("SELECT tid FROM posts WHERE pid = ?", [(int)$post['pid']]);
                $post['tid'] = $query ? (int)$db->fetch_field($query, 'tid') : 0;
            }

            $query       = $db->sql_query_prepared(
                "SELECT pid FROM posts WHERE tid = ? ORDER BY dateline, pid LIMIT 1",
                [(int)$post['tid']]
            );
            $first_check = $query ? $db->fetch_array($query) : null;
            if ((int)($first_check['pid'] ?? 0) === (int)($post['pid'] ?? 0)) {
                $this->first_post = true;
            }
        }

        if ($this->method === 'insert' || array_key_exists('uid',      $post)) { $this->verify_author();   }
        if ($this->method === 'insert' || array_key_exists('subject',  $post)) { $this->verify_subject();  }
        if ($this->method === 'insert' || array_key_exists('message',  $post)) { $this->verify_message();  }
        if ($this->method === 'insert' || array_key_exists('dateline', $post)) { $this->verify_dateline(); }
        if ($this->method === 'insert' || array_key_exists('replyto',  $post)) { $this->verify_reply_to(); }

        $this->set_validated(true);
        return count($this->get_errors()) === 0;
    }

    // ── insert_post ───────────────────────────────────────────────────────────

    public function insert_post(): array
    {
        global $lang;

        if (!$this->get_validated()) {
            die('The post needs to be validated before inserting it into the DB.');
        }
        if (count($this->get_errors()) > 0) {
            die('The post is not valid.');
        }

        // Время прошлого поста нужно подписчикам: берём до записи
        $old_thread = null;
        $text       = (string)$this->data['message']; // при склейке постов в data окажется и старый текст
        $values = $this->save(
            (int)($this->data['fid'] ?? 0), (int)$this->data['tid'], (int)($this->data['uid'] ?? 0),
            function (array $thread) use (&$old_thread): array {
                $old_thread = $thread;
                return $this->insert_post_work($thread);
            }
        );

        if ($values === false) {
            stderr($lang->global['error_invalidthread'] ?? 'The specified thread does not exist.');
        }

        if (!$this->repeated && (int)$values['visible'] === 1 && (int)$old_thread['visible'] === 1) {
            $told = $this->notify_people($old_thread, $text);
            // Склеенный пост подписчикам не рассылаем
            if (empty($values['merge'])) {
                $this->notify_thread_subscribers($old_thread, $told);
            }
        }

        return $this->return_values;
    }

    /** Только запросы к базе: вызывается внутри save(). */
    private function insert_post_work(array $thread): array
    {
        global $db, $artcore, $kpscomment, $postmergesep;

        $post   = &$this->data;
        $closed = $thread['closed'];

        // Повторный клик: проверка в newreply.php идёт до записи, и одновременные запросы её проходят
        if (empty($post['savedraft']) && empty($post['pid']) && (int)($post['uid'] ?? 0) > 0) {
            $sep   = isset($postmergesep) && trim((string)$postmergesep) !== '' ? (string)$postmergesep : '[hr]';
            $query = $db->sql_query_prepared(
                "SELECT pid, visible, message FROM posts
                 WHERE tid = ? AND uid = ? AND visible > -1 AND (dateline > ? OR edittime > ?)
                 ORDER BY pid DESC LIMIT 5",
                [(int)$post['tid'], (int)$post['uid'], TIMENOW - 600, TIMENOW - 600]
            );
            while ($query && ($row = $db->fetch_array($query))) {
                if ($row['message'] === $post['message'] || str_ends_with((string)$row['message'], "\n{$sep}\n" . $post['message'])) {
                    $this->pid      = (int)$row['pid'];
                    $this->repeated = true;
                    return $this->return_values = ['pid' => $this->pid, 'visible' => (int)$row['visible'], 'closed' => $closed];
                }
            }
        }

        $is_mod = is_mod($artcore->usergroup);

        // Draft
        if (!empty($post['savedraft'])) {
            $visible = -2;
        } else {
            // Subscription
            if ((int)($post['uid'] ?? 0) > 0) {
                require_once INC_PATH . '/functions_user.php';
                if (!empty($post['options']['subscriptionmethod'])) {
                    $notification = match ($post['options']['subscriptionmethod']) {
                        'pm'    => 2,
                        'email' => 1,
                        default => 0,
                    };
                    add_subscribed_thread((int)$post['tid'], $notification, (int)$post['uid']);
                }
            }

            // Mod options
            if ($is_mod && isset($post['modoptions'])) {
                $modoptions        = $post['modoptions'];
                $modlogdata        = ['fid' => $thread['fid'], 'tid' => $thread['tid']];
                $modoptions_update = [];

                if (!empty($modoptions['closethread']) && $thread['closed'] != 1) {
                    $modoptions_update['closed'] = $closed = 1;
                    log_moderator_action($modlogdata, 'Thread Closed');
                }
                if (empty($modoptions['closethread']) && $thread['closed'] == 1) {
                    $modoptions_update['closed'] = $closed = 0;
                    log_moderator_action($modlogdata, 'Thread Opened');
                }
                if (!empty($modoptions['stickthread']) && $thread['sticky'] != 1) {
                    $modoptions_update['sticky'] = 1;
                    log_moderator_action($modlogdata, 'Thread Stuck');
                }
                if (empty($modoptions['stickthread']) && $thread['sticky'] == 1) {
                    $modoptions_update['sticky'] = 0;
                    log_moderator_action($modlogdata, 'Thread Unstuck');
                }
                if (!empty($modoptions_update)) {
                    $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($modoptions_update)));
                    $params = array_values($modoptions_update);
                    $params[] = $thread['tid'];
                    $db->sql_query_prepared("UPDATE threads SET {$set} WHERE tid = ?", $params);
                }
            }

            $forumpermissions = forum_permissions((int)$post['fid'], (int)($post['uid'] ?? 0));
            $visible = ($forumpermissions['modposts'] == 1 && !$is_mod) ? 0 : 1;

            if ((int)($artcore->user['id'] ?? 0) === (int)($post['uid'] ?? 0) && ($artcore->user['moderateposts'] ?? 0) == 1) {
                $visible = 0;
            }
        }

        $post['pid'] = (int)($post['pid'] ?? 0);
        $post['uid'] = (int)($post['uid'] ?? 0);

        $draft_check = false;
        if ($post['pid'] > 0) {
            $query       = $db->sql_query_prepared(
                "SELECT tid FROM posts WHERE pid = ? AND uid = ? AND visible = '-2'",
                [$post['pid'], $post['uid']]
            );
            $draft_check = $query ? $db->fetch_field($query, 'tid') : false;
        }

        // Post merge
        if ($this->method !== 'update' && $visible == 1) {
            $double_post = $this->verify_post_merge();

            if ($double_post !== true && ($double_post['visible'] ?? null) == $visible) {
                $_message        = $post['message'];
                $sep             = isset($postmergesep) && trim((string)$postmergesep) !== '' ? (string)$postmergesep : '[hr]';
                $post['message'] = $double_post['message'] .= "\n{$sep}\n" . $post['message'];

                if ($this->validate_post()) {
                    $this->pid = (int)$double_post['pid'];

                    $db->sql_query_prepared(
                        "UPDATE posts SET message = ?, edituid = ?, edittime = ? WHERE pid = ?",
                        [$double_post['message'], $post['uid'], TIMENOW, $double_post['pid']]
                    );

                    if ($draft_check) {
                        $db->sql_query_prepared("DELETE FROM posts WHERE pid = ?", [$post['pid']]);
                    }

                    // Картинки из редактора: без этого они числились ничьими, и чистка удаляла их из поста
                    $this->attachFileIds($this->pid);

                    if (!empty($post['posthash'])) {
                        $query              = $db->sql_query_prepared(
                            "SELECT COUNT(aid) AS attachmentcount FROM attachments WHERE pid = '0' AND visible = '1' AND posthash = ?",
                            [$post['posthash']]
                        );
                        $attachmentcount    = $query ? (int)$db->fetch_field($query, 'attachmentcount') : 0;
                        if ($attachmentcount > 0) {
                            update_thread_counters((int)$post['tid'], ['attachmentcount' => "+{$attachmentcount}"]);
                        }
                        $db->sql_query_prepared(
                            "UPDATE attachments SET pid = ?, posthash = '' WHERE posthash = ? AND pid = '0'",
                            [$double_post['pid'], $post['posthash']]
                        );
                    }

                    $this->return_values = ['pid' => $double_post['pid'], 'visible' => $visible, 'merge' => true];
                    return $this->return_values;
                }

                $post['message'] = $_message;
            }
        }

        // Update user lastpost
        if ($visible == 1) {
            $now       = TIMENOW;
            $forum     = get_forum((int)$thread['fid']);
            $set_parts = ['lastpost = ?'];
            $params    = [$now];
            // Как при удалении: в форуме без счёта постов postnum не меняется
            if ($thread['visible'] == 1 && ($forum['usepostcounts'] ?? 1) != 0) {
                $set_parts[] = 'postnum = postnum+1';
            }
            $params[] = $post['uid'];
            $db->sql_query_prepared("UPDATE users SET " . implode(', ', $set_parts) . " WHERE id = ? LIMIT 1", $params);
        }

        // Draft update or new insert
        if ($draft_check) {
            $this->post_update_data = [
                'subject'   => $post['subject'] ?? '',
                'uid'       => $post['uid'],
                'username'  => $post['username'] ?? '',
                'dateline'  => (int)($post['dateline'] ?? TIMENOW),
                'message'   => $post['message'],
                'ipaddress' => $post['ipaddress'] ?? '',
                'visible'   => $visible,
            ];

            $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($this->post_update_data)));
            $params = array_values($this->post_update_data);
            $params[] = $post['pid'];
            $db->sql_query_prepared("UPDATE posts SET {$set} WHERE pid = ?", $params);
            $this->pid = $post['pid'];
            $this->attachFileIds($this->pid);
        } else {
            $this->post_insert_data = [
                'tid'       => (int)$post['tid'],
                'replyto'   => (int)($post['replyto'] ?? 0),
                'fid'       => (int)$post['fid'],
                'subject'   => $post['subject'] ?? '',
                'uid'       => $post['uid'],
                'username'  => $post['username'] ?? '',
                'dateline'  => (int)($post['dateline'] ?? TIMENOW),
                'message'   => $post['message'],
                'ipaddress' => $post['ipaddress'] ?? '',
                'visible'   => $visible,
            ];

            $columns      = array_keys($this->post_insert_data);
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $db->sql_query_prepared(
                "INSERT INTO posts (`" . implode('`,`', $columns) . "`) VALUES ({$placeholders})",
                array_values($this->post_insert_data)
            );
            $this->pid = (int)$db->insert_id();

            // Attach uploaded files
            $this->attachFileIds($this->pid);
        }

        // Posthash attachments
        if (!empty($post['posthash'])) {
            $db->sql_query_prepared(
                "UPDATE attachments SET pid = ?, posthash = '' WHERE posthash = ? AND pid = '0'",
                [$this->pid, $post['posthash']]
            );
        }

        $thread_update = [];

        if ($visible == 1 && $thread['visible'] == 1) {
            $thread_update = ['replies' => '+1'];
            update_last_post((int)$post['tid']);
            $this->add_forum_counters((int)$post['fid'], ['posts' => 1]);
            update_forum_lastpost((int)$thread['fid']);
			
			kps('+', $kpscomment, (int)$post['uid'],
				'Forum reply: ' . mb_strimwidth((string)($thread['subject'] ?? ''), 0, 100, '…')
				. ' (thread #' . (int)$post['tid'] . ', post #' . (int)$this->pid . ')',
				(int)$post['tid']);

        } elseif ($visible == 0) {
            $thread_update = ['unapprovedposts' => '+1'];
            $this->add_forum_counters((int)$post['fid'], ['unapprovedposts' => 1]);
        } elseif ($thread['visible'] == 0) {
            $thread_update = ['replies' => '+1'];
            $this->add_forum_counters((int)$post['fid'], ['unapprovedposts' => 1]);
        } 
		
		

        if ($visible == 1 && $thread['visible'] != 1) {
            update_last_post((int)$post['tid']);
        }

        $query           = $db->sql_query_prepared("SELECT COUNT(aid) AS attachmentcount FROM attachments WHERE pid = ? AND visible = '1'", [$this->pid]);
        $attachmentcount = $query ? (int)$db->fetch_field($query, 'attachmentcount') : 0;
        if ($attachmentcount > 0) {
            $thread_update['attachmentcount'] = "+{$attachmentcount}";
        }
        update_thread_counters((int)$post['tid'], $thread_update);

        $this->return_values = ['pid' => $this->pid, 'visible' => $visible, 'closed' => $closed];
        return $this->return_values;
    }

    /** Колокольчик тем, кого в посте процитировали или упомянули через @. Возвращает их id. */
    private function notify_people(array $thread, string $text): array
    {
        // Пост уже записан: ошибка уведомления не должна ничего сломать
        try {
            require_once INC_PATH . '/functions_notify.php';
            return notify_post_event(
                (int)($this->data['uid'] ?? 0), (int)$thread['fid'], (int)$thread['tid'], (int)$thread['uid'],
                (string)$thread['subject'], $text,
                str_replace('&amp;', '&', get_post_link($this->pid, (int)$thread['tid'])) . '#pid' . $this->pid
            );
        } catch (\Throwable $e) {
            error_log('notify (post): ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Письма, ЛС и колокольчик подписчикам темы. $thread — строка темы до нового поста.
     * $told — кому колокольчик об этом посте уже пришёл (цитата, @упоминание).
     */
    private function notify_thread_subscribers(array $thread, array $told = []): void
    {
        global $db, $cache, $lang, $BASEURL, $SITENAME;

        $post = $this->data;

        require_once INC_PATH . '/class_parser.php';
        $parser      = new Postparser();
        $done_users  = [];
        $subject     = $thread['subject'];
        $parser_opts = ['me_username' => $post['username']];
        $excerpt     = $parser->text_parse_message($post['message'], $parser_opts);

        $query = $db->sql_query_prepared(
            "SELECT u.username, u.email, u.language, u.id, u.loginkey, u.added, s.notification
             FROM threadsubscriptions s
             LEFT JOIN users u ON (u.id = s.uid)
             WHERE (s.notification = '1' OR s.notification = '2')
               AND s.tid = ?
               AND s.uid != ?
               AND u.lastactive > ?",
            [(int)$post['tid'], (int)$post['uid'], (int)$thread['lastpost']]
        );

        while ($member = $db->fetch_array($query)) {
            if (isset($done_users[$member['id']])) continue;
            $done_users[$member['id']] = 1;

            $fp = forum_permissions((int)$thread['fid'], (int)$member['id']);
            if ($fp['canview'] == 0 || $fp['canviewthreads'] == 0) continue;

            if ($member['notification'] == 1) {
                $lang->load('member');
                $emailsubject = sprintf($lang->member['emailsubject_subscription'] ?? 'New Reply to {1}', $subject);
                $emailmessage = sprintf(
                    $lang->member['email_subscription'] ?? '',
                    $member['username'], $post['username'] ?: 'guest',
                    $SITENAME, $subject, $excerpt,
                    $BASEURL, str_replace('&amp;', '&', get_thread_link((int)$thread['tid'], 0, 'newpost')),
                    $thread['tid']
                );
                $db->sql_query_prepared(
                    "INSERT INTO mailqueue (`mailto`,`mailfrom`,`subject`,`message`,`headers`) VALUES (?,?,?,?,?)",
                    [$member['email'], '', $emailsubject, $emailmessage, '']
                );
                $queued_email = true;
            } 
				
				elseif ($member['notification'] == 2) {
                
					require_once INC_PATH . '/functions_pm.php';
                
					send_pm([
                   'subject' => ['pmsubject_subscription', $subject],
                   'message' => [
                   'pm_subscription',
                   $member['username'], $post['username'] ?: 'guest',
                   $subject, $excerpt,
                   $BASEURL, str_replace('&amp;', '&', get_thread_link((int)$thread['tid'], 0, 'newpost')),
                   $thread['tid'],
                   ],
                   'touid'         => (int)$member['id'],
                   'language'      => $member['language'],
                   'language_file' => 'datahandler_post',
                   'sender'        => ['uid' => -1],
                ], -1, true);

                try {
                    require_once INC_PATH . '/functions_notify.php';
                    if (!in_array((int)$member['id'], $told, true)) notify(
                        (int)$member['id'],
                        'thread_subscription',
                        (int)($post['uid'] ?? 0),
                        (int)$thread['tid'],
                        [$subject],
                        str_replace('&amp;', '&', get_thread_link((int)$thread['tid'], 0, 'newpost'))
                    );
                } catch (\Throwable $e) {
                    error_log('notify (subscription): ' . $e->getMessage());
                }

            }
				
				
        }

        if (!empty($queued_email)) {
            $cache->update_mailqueue();
        }
    }

    // ── validate_thread ───────────────────────────────────────────────────────

    public function validate_thread(): bool
    {
        $thread = &$this->data;

        if (empty($thread['savedraft'])) {
            $this->verify_post_flooding();
        }

        if ($this->method === 'insert' || array_key_exists('uid',      $thread)) { $this->verify_author();   }
        if ($this->method === 'insert' || array_key_exists('subject',  $thread)) { $this->verify_subject();  }
        if ($this->method === 'insert' || array_key_exists('message',  $thread)) { $this->verify_message();  }
        if ($this->method === 'insert' || array_key_exists('dateline', $thread)) { $this->verify_dateline(); }

        $this->set_validated(true);
        return count($this->get_errors()) === 0;
    }

    // ── insert_thread ─────────────────────────────────────────────────────────

    public function insert_thread(): array
    {
        if (!$this->get_validated()) {
            die('The thread needs to be validated before inserting it into the DB.');
        }
        if (count($this->get_errors()) > 0) {
            die('The thread is not valid.');
        }

        $forum  = null;
        $values = $this->save(
            (int)$this->data['fid'], 0, (int)($this->data['uid'] ?? 0),
            function () use (&$forum): array {
                return $this->insert_thread_work($forum);
            }
        );

        if (!$this->repeated) {
            if ((int)$values['visible'] === 1 && empty($this->data['savedraft'])) {
                $this->notify_people(
                    ['tid' => $this->tid, 'fid' => (int)$this->data['fid'], 'uid' => (int)($this->data['uid'] ?? 0), 'subject' => (string)($this->data['subject'] ?? '')],
                    (string)($this->data['message'] ?? '')
                );
                $this->notify_forum_subscribers((array)$forum);
            }
        }

        return $this->return_values;
    }

    /** Только запросы к базе: вызывается внутри save(). $forum — строка форума до новой темы. */
    private function insert_thread_work(?array &$forum): array
    {
        global $db, $artcore, $kpscomment;

        $thread = &$this->data;

        // Повторный клик: проверка в newthread.php идёт до записи, и одновременные запросы её проходят
        if (empty($thread['savedraft']) && empty($thread['pid']) && (int)($thread['uid'] ?? 0) > 0) {
            $query = $db->sql_query_prepared(
                "SELECT p.pid, p.message, t.tid, t.subject, t.visible
                 FROM posts p
                 INNER JOIN threads t ON (t.tid = p.tid AND t.firstpost = p.pid)
                 WHERE p.uid = ? AND p.fid = ? AND p.visible > -1 AND p.dateline > ?
                 ORDER BY p.pid DESC LIMIT 5",
                [(int)$thread['uid'], (int)$thread['fid'], TIMENOW - 600]
            );
            while ($query && ($row = $db->fetch_array($query))) {
                if ($row['message'] === ($thread['message'] ?? '') && $row['subject'] === ($thread['subject'] ?? '')) {
                    $this->pid      = (int)$row['pid'];
                    $this->tid      = (int)$row['tid'];
                    $this->repeated = true;
                    return $this->return_values = ['pid' => $this->pid, 'tid' => $this->tid, 'visible' => (int)$row['visible']];
                }
            }
        }

        $query  = $db->sql_query_prepared("SELECT * FROM forums WHERE fid = ?", [$thread['fid']]);
        $forum  = $query ? $db->fetch_array($query) : null;
        $is_mod = is_mod($artcore->usergroup);

        if (!empty($thread['savedraft'])) {
            $visible = -2;
        } else {
            $forumpermissions = forum_permissions((int)$thread['fid'], (int)($thread['uid'] ?? 0));
            $visible = ($forumpermissions['modthreads'] == 1 && !$is_mod) ? 0 : 1;

            if ((int)($artcore->user['id'] ?? 0) === (int)($thread['uid'] ?? 0) && ($artcore->user['moderateposts'] ?? 0) == 1) {
                $visible = 0;
            }
        }

        if (!empty($thread['pid']) && empty($thread['tid'])) {
            $query          = $db->sql_query_prepared("SELECT tid FROM posts WHERE pid = ?", [$thread['pid']]);
            $thread['tid']  = $query ? (int)$db->fetch_field($query, 'tid') : 0;
        }

        $draft_check = false;
        if (!empty($thread['pid']) && (int)$thread['pid'] > 0) {
            $query       = $db->sql_query_prepared(
                "SELECT pid FROM posts WHERE pid = ? AND uid = ? AND visible = '-2'",
                [$thread['pid'], $thread['uid']]
            );
            $draft_check = $query ? $db->fetch_field($query, 'pid') : false;
        }

        if ($draft_check) {
            $this->thread_insert_data = [
                'subject'    => $thread['subject'] ?? '',
                'username'   => $thread['username'] ?? '',
                'dateline'   => (int)($thread['dateline'] ?? TIMENOW),
                'lastpost'   => (int)($thread['dateline'] ?? TIMENOW),
                'lastposter' => $thread['username'] ?? '',
                'visible'    => $visible,
            ];

            $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($this->thread_insert_data)));
            $params = array_values($this->thread_insert_data);
            $params[] = $thread['tid'];
            $db->sql_query_prepared("UPDATE threads SET {$set} WHERE tid = ?", $params);

            $this->post_insert_data = [
                'subject'   => $thread['subject'] ?? '',
                'username'  => $thread['username'] ?? '',
                'dateline'  => (int)($thread['dateline'] ?? TIMENOW),
                'message'   => $thread['message'] ?? '',
                'ipaddress' => my_inet_pton(get_ip()),
                'visible'   => $visible,
            ];

            $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($this->post_insert_data)));
            $params = array_values($this->post_insert_data);
            $params[] = $thread['pid'];
            $db->sql_query_prepared("UPDATE posts SET {$set} WHERE pid = ?", $params);
            $this->tid = (int)$thread['tid'];
            $this->pid = (int)$thread['pid'];
            $this->attachFileIds($this->pid);
        } else {
            $this->thread_insert_data = [
                'fid'          => (int)$thread['fid'],
                'subject'      => $thread['subject'] ?? '',
                'uid'          => (int)($thread['uid'] ?? 0),
                'username'     => $thread['username'] ?? '',
                'dateline'     => (int)($thread['dateline'] ?? TIMENOW),
                'lastpost'     => (int)($thread['dateline'] ?? TIMENOW),
                'lastposter'   => $thread['username'] ?? '',
                'lastposteruid'=> (int)($thread['uid'] ?? 0),
                'views'        => 0,
                'replies'      => 0,
                'visible'      => $visible,
            ];

            $columns      = array_keys($this->thread_insert_data);
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $db->sql_query_prepared(
                "INSERT INTO threads (`" . implode('`,`', $columns) . "`) VALUES ({$placeholders})",
                array_values($this->thread_insert_data)
            );
            $this->tid = (int)$db->insert_id();

            $this->post_insert_data = [
                'tid'       => $this->tid,
                'fid'       => (int)$thread['fid'],
                'subject'   => $thread['subject'] ?? '',
                'uid'       => (int)($thread['uid'] ?? 0),
                'username'  => $thread['username'] ?? '',
                'dateline'  => (int)($thread['dateline'] ?? TIMENOW),
                'message'   => $thread['message'] ?? '',
                'ipaddress' => my_inet_pton(get_ip()),
                'visible'   => $visible,
            ];

            $columns      = array_keys($this->post_insert_data);
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $db->sql_query_prepared(
                "INSERT INTO posts (`" . implode('`,`', $columns) . "`) VALUES ({$placeholders})",
                array_values($this->post_insert_data)
            );
            $this->pid = (int)$db->insert_id();

            $this->attachFileIds($this->pid);

            $db->sql_query_prepared("UPDATE threads SET firstpost = ? WHERE tid = ?", [$this->pid, $this->tid]);
			
            if ($visible === 1) {
               kps('+', $kpscomment, (int)($thread['uid'] ?? 0),
                   'New forum thread: ' . mb_strimwidth((string)($thread['subject'] ?? ''), 0, 100, '…')
                   . ' (#' . $this->tid . ')',
                   $this->tid);
            }
			
			
			
        }

        if (empty($thread['savedraft'])) {
            // Subscription
            if (!empty($thread['options']['subscriptionmethod']) && (int)($thread['uid'] ?? 0) > 0) {
                $notification = match ($thread['options']['subscriptionmethod']) {
                    'pm'    => 2,
                    'email' => 1,
                    default => 0,
                };
                require_once INC_PATH . '/functions_user.php';
                add_subscribed_thread($this->tid, $notification, (int)$thread['uid']);
            }

            // Mod options
            if ($is_mod && isset($thread['modoptions'])) {
                $modoptions        = $thread['modoptions'];
                $modlogdata        = ['fid' => $thread['fid'], 'tid' => $thread['tid'] ?? $this->tid];
                $modoptions_update = [];

                if (!empty($modoptions['closethread'])) {
                    $modoptions_update['closed'] = 1;
                    log_moderator_action($modlogdata, 'Thread Closed');
                }
                if (!empty($modoptions['stickthread'])) {
                    $modoptions_update['sticky'] = 1;
                    log_moderator_action($modlogdata, 'Thread Stuck');
                }
                if (!empty($modoptions_update)) {
                    $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($modoptions_update)));
                    $params = array_values($modoptions_update);
                    $params[] = $this->tid;
                    $db->sql_query_prepared("UPDATE threads SET {$set} WHERE tid = ?", $params);
                }
            }

            if ($visible == 1) {
                if ((int)($thread['uid'] ?? 0) > 0) {
                    $user      = get_user((int)$thread['uid']);
                    $set_parts = [];
                    $params    = [];

                    if ((int)($thread['dateline'] ?? 0) > (int)($user['lastpost'] ?? 0)) {
                        $set_parts[] = 'lastpost = ?';
                        $params[]    = (int)$thread['dateline'];
                    }
                    if ($forum['usepostcounts'] != 0)   { $set_parts[] = 'postnum = postnum+1'; }
                    if ($forum['usethreadcounts'] != 0) { $set_parts[] = 'threadnum = threadnum+1'; }

                    if (!empty($set_parts)) {
                        $params[] = $thread['uid'];
                        $db->sql_query_prepared("UPDATE users SET " . implode(', ', $set_parts) . " WHERE id = ? LIMIT 1", $params);
                    }
                }
            }
        }

        // Posthash
        if (!empty($thread['posthash'])) {
            $db->sql_query_prepared(
                "UPDATE attachments SET pid = ?, posthash = '' WHERE posthash = ? AND pid = '0'",
                [$this->pid, $thread['posthash']]
            );
        }

        if ($visible == 1) {
            update_last_post($this->tid);
            $this->add_forum_counters((int)$thread['fid'], ['threads' => 1, 'posts' => 1]);
            update_forum_lastpost((int)$thread['fid']);
        } elseif ($visible == 0) {
            $this->add_forum_counters((int)$thread['fid'], ['unapprovedthreads' => 1, 'unapprovedposts' => 1]);
        }

        $query           = $db->sql_query_prepared("SELECT COUNT(aid) AS attachmentcount FROM attachments WHERE pid = ? AND visible = '1'", [$this->pid]);
        $attachmentcount = $query ? (int)$db->fetch_field($query, 'attachmentcount') : 0;
        if ($attachmentcount > 0) {
            update_thread_counters($this->tid, ['attachmentcount' => "+{$attachmentcount}"]);
        }

        $this->return_values = ['pid' => $this->pid, 'tid' => $this->tid, 'visible' => $visible];
        return $this->return_values;
    }

    /** Письма подписчикам форума о новой теме. $forum — строка форума до новой темы. */
    private function notify_forum_subscribers(array $forum): void
    {
        global $db, $cache, $lang, $BASEURL, $SITENAME;

        $thread = $this->data;

        // Forum subscriptions
        $subscribeexcerpt = 100;
        $excerpt          = my_substr($thread['message'] ?? '', 0, $subscribeexcerpt);

        $query = $db->sql_query_prepared(
            "SELECT u.username, u.email, u.id, u.added
             FROM forumsubscriptions fs
             LEFT JOIN users u ON (u.id = fs.uid)
             LEFT JOIN usergroups g ON (g.gid = u.usergroup)
             WHERE fs.fid = ?
               AND fs.uid != ?
               AND u.lastactive > ?
               AND g.isbannedgroup != 1",
            [(int)$thread['fid'], (int)($thread['uid'] ?? 0), (int)($forum['lastpost'] ?? 0)]
        );

        $done_users = [];
        while ($member = $db->fetch_array($query)) {
            if (!empty($done_users[$member['id']])) continue;
            $done_users[$member['id']] = 1;

            $fp = forum_permissions((int)$thread['fid'], (int)$member['id']);
            if ($fp['canview'] == 0 || $fp['canviewthreads'] == 0) continue;

            // Строки лежат в messages.lang.php: раньше они не находились, и в очередь шли пустые письма
            $lang->load('messages');
            $emailsubject = sprintf($lang->messages['emailsubject_forumsubscription'] ?? '%1$s', $forum['name'] ?? '');
            $emailmessage = sprintf(
                $lang->messages['email_forumsubscription'] ?? '',
                $member['username'], $thread['username'] ?: 'guest',
                $forum['name'] ?? '', $SITENAME, $thread['subject'] ?? '',
                $excerpt, $BASEURL, get_thread_link($this->tid), $thread['fid']
            );

            $db->sql_query_prepared(
                "INSERT INTO mailqueue (`mailto`,`mailfrom`,`subject`,`message`,`headers`) VALUES (?,?,?,?,?)",
                [$member['email'], '', $emailsubject, $emailmessage, '']
            );
            $queued_email = true;
        }

        if (!empty($queued_email)) {
            $cache->update_mailqueue();
        }
    }

    // ── update_post ───────────────────────────────────────────────────────────

    public function update_post(): array
    {
        global $db, $lang, $artcore;

        if (!$this->get_validated()) {
            die('The post needs to be validated before inserting it into the DB.');
        }
        if (count($this->get_errors()) > 0) {
            die('The post is not valid.');
        }

        $post = &$this->data;
        $post['pid'] = (int)$post['pid'];

        $existing_post = get_post($post['pid']);
        $post['tid']   = (int)$existing_post['tid'];
        $post['fid']   = (int)$existing_post['fid'];

        $is_mod = is_mod($artcore->usergroup);

        $visible = match (true) {
            (int)$existing_post['visible'] === 0  => 0,
            (int)$existing_post['visible'] === -1 => -1,
            ($artcore->user['moderateposts'] ?? 0) == 1 && !$is_mod => (function() use ($db, $post) {
                require_once INC_PATH . '/class_moderation.php';
                (new Moderation())->unapprove_posts([$post['pid']]);
                return 0;
            })(),
            default => 1,
        };

        // Тема, её редиректы, пост и подписка: всё вместе или ничего
        $saved = $this->save((int)$post['fid'], (int)$post['tid'], 0, function () use ($visible): array {
            return $this->update_post_work($visible);
        });
        if ($saved === false) {
            stderr($lang->global['error_invalidthread'] ?? 'The specified thread does not exist.');
        }

        return $this->return_values;
    }

    /** Только запросы к базе: вызывается внутри save(). */
    private function update_post_work(int $visible): array
    {
        global $db;

        $post = &$this->data;
        $uid  = (int)($post['uid'] ?? 0);

        if ($this->first_post) {
            $this->tid = $post['tid'];

            if (isset($post['subject'])) {
                $this->thread_update_data['subject'] = $post['subject'];
            }

            if (!empty($this->thread_update_data)) {
                $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($this->thread_update_data)));
                $params = array_values($this->thread_update_data);
                $params[] = $post['tid'];
                $db->sql_query_prepared("UPDATE threads SET {$set} WHERE tid = ?", $params);
            }

            if (isset($post['subject'])) {
                $query = $db->sql_query_prepared("SELECT tid, closed FROM threads WHERE closed = ?", ["moved|{$this->tid}"]);
                if ($query && $db->num_rows($query) > 0) {
                    while ($result = $db->fetch_array($query)) {
                        $db->sql_query_prepared("UPDATE threads SET subject = ? WHERE tid = ?", [$post['subject'], (int)$result['tid']]);
                    }
                }
            }
        }

        $this->pid = $post['pid'];

        if (isset($post['subject'])) { $this->post_update_data['subject'] = $post['subject']; }
        if (isset($post['message'])) { $this->post_update_data['message'] = $post['message']; }

        if (isset($post['editreason']) && trim($post['editreason']) !== '') {
            $this->post_update_data['editreason'] = trim($post['editreason']);
        } else {
            $this->post_update_data['editreason'] = '';
        }

        $showeditedby = true;
        if ($showeditedby) {
            $this->post_update_data['edituid']  = (int)($post['edit_uid'] ?? 0);
            $this->post_update_data['edittime'] = TIMENOW;
        }

        $this->keep_old_version((int)$post['pid']);

        $set    = implode(', ', array_map(fn($c) => "`{$c}` = ?", array_keys($this->post_update_data)));
        $params = array_values($this->post_update_data);
        $params[] = $post['pid'];
        $db->sql_query_prepared("UPDATE posts SET {$set} WHERE pid = ?", $params);

        $this->attachFileIds($post['pid']);

        // Subscription
        if (!empty($post['options']['subscriptionmethod']) && $uid > 0) {
            $notification = match ($post['options']['subscriptionmethod']) {
                'pm'    => 2,
                'email' => 1,
                default => 0,
            };
            require_once INC_PATH . '/functions_user.php';
            add_subscribed_thread((int)$post['tid'], $notification, $uid);
        } else {
            $db->sql_query_prepared("DELETE FROM threadsubscriptions WHERE uid = ? AND tid = ?", [$uid, $post['tid']]);
        }

        update_forum_lastpost((int)$post['fid']);
        update_last_post((int)$post['tid']);

        $this->return_values = ['visible' => $visible, 'first_post' => $this->first_post];
        return $this->return_values;
    }

    /** История правок (posthistory.php): текст поста до этой правки. Без таблицы post_edits просто ничего не пишет. */
    private function keep_old_version(int $pid): void
    {
        global $db;

        $query = $db->sql_query_prepared("SELECT subject, message FROM posts WHERE pid = ?", [$pid]);
        $old   = $query ? $db->fetch_array($query) : null;
        if (!$old) {
            return;
        }
        $same = static fn(string $a, string $b): bool => str_replace("\r\n", "\n", $a) === str_replace("\r\n", "\n", $b);
        $new  = $this->post_update_data;
        if ($same((string)$old['message'], (string)($new['message'] ?? $old['message']))
            && $same((string)$old['subject'], (string)($new['subject'] ?? $old['subject']))) {
            return;
        }
        $db->sql_query_prepared(
            "INSERT INTO post_edits (pid, uid, dateline, reason, subject, message) VALUES (?, ?, ?, ?, ?, ?)",
            [$pid, (int)($new['edituid'] ?? 0), TIMENOW, my_substr((string)($new['editreason'] ?? ''), 0, 150), (string)$old['subject'], (string)$old['message']],
            1
        );
    }

    /**
     * Свои загруженные картинки, которые есть в тексте, но без file_ids: после обновления страницы
     * черновик возвращает текст, а номера файлов теряются. Чужие и уже привязанные файлы не трогает.
     */
    private function attachImagesFromText(int $pid): void
    {
        global $db, $artcore;

        $uid = (int)($artcore->user['id'] ?? 0);
        if ($uid <= 0 || !preg_match_all('~/uploads/([a-f0-9]{32}\.[a-z]{3,4})\s*\[/img\]~i', (string)($this->data['message'] ?? ''), $m)) {
            return;
        }
        $names = array_slice(array_values(array_unique(array_map('strtolower', $m[1]))), 0, 50);
        $ph    = implode(',', array_fill(0, count($names), '?'));
        $db->sql_query_prepared(
            "UPDATE comment_files SET post_id = ?
             WHERE user_id = ? AND LOWER(SUBSTRING_INDEX(file_url, '/', -1)) IN ({$ph})
               AND COALESCE(post_id, 0) = 0 AND COALESCE(comment_id, 0) = 0 AND COALESCE(news_id, 0) = 0
               AND COALESCE(torrent_id, 0) = 0 AND COALESCE(messages_id, 0) = 0 AND COALESCE(chat_id, 0) = 0",
            [$pid, $uid, ...$names]
        );
    }

    // ── Helper: attach uploaded file IDs ─────────────────────────────────────

    private function attachFileIds(int $pid): void
    {
        global $db, $artcore;

        $this->attachImagesFromText($pid);

        $file_ids = array_values(array_filter(array_map('intval', (array)($_POST['file_ids'] ?? []))));
        if (empty($file_ids)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($file_ids), '?'));
        // Только свои файлы: иначе подставленный чужой id перепривязывал картинку другого пользователя к этому посту
        $db->sql_query_prepared(
            "UPDATE comment_files SET post_id = ? WHERE id IN ({$placeholders}) AND user_id = ?",
            [$pid, ...$file_ids, (int)($artcore->user['id'] ?? 0)]
        );
    }
}