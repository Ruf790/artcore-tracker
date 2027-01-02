<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

require_once INC_PATH . '/datahandler.php';
require_once INC_PATH . '/functions_comment_edits.php';
require_once INC_PATH . '/functions_comment_delete.php';   // comment_reactions_gone()
require_once INC_PATH . '/functions_comment_attachments.php';

/**
 * Комментарии к раздачам: проверки, добавление, правка, удаление, склейка.
 * Один и тот же код для comment.php, xmlhttp.php (быстрый комментарий), admin/latest_comments.php,
 * admin/reports.php и удаления пользователя.
 * Кто вправе править и удалять чужой комментарий, решает страница, как у постов форума.
 *
 * Добавление: new CommentDataHandler('insert'), set_data(tid, uid, message, posthash, file_ids).
 * Правка:     new CommentDataHandler('update'), set_data(cid, message, reason, posthash, file_ids).
 * Затем validate_comment(), insert_comment() или update_comment(); ошибки - get_friendly_errors().
 * Удаление:   new CommentDataHandler('delete'), delete_comments($ids).
 * Склейка:    new CommentDataHandler('update'), merge_comments($ids).
 */
class CommentDataHandler extends DataHandler
{
    /** Сколько символов можно в одном комментарии. У стаффа лимита нет, только размер поля в базе. */
    public const MAX_LENGTH = 5000;

    /** comments.text и comment_edits.message - TEXT: столько байт (русская буква - 2, эмодзи - 4) */
    public const MAX_BYTES = 65535;

    /** Второй комментарий подряд за это время (секунды) дописывается к первому */
    public const MERGE_SECONDS = 15 * 60;

    public $language_file   = 'comment';
    public $language_prefix = 'commentdata';

    /** Раздача (insert) или комментарий вместе с раздачей (update) */
    private array $torrent = [];
    private array $comment = [];

    /** Лимит для поля ввода у текущего пользователя; 0 - без лимита */
    public static function max_length(): int
    {
        global $artcore;
        return is_mod($artcore->usergroup) ? 0 : self::MAX_LENGTH;
    }

    // ── Проверки ──────────────────────────────────────────────────────────────

    public function validate_comment(): bool
    {
        // Форма присылает \r\n, быстрый комментарий \n: в базе всегда \n, и символы считаются одинаково
        $this->data['message'] = trim(str_replace(["\r\n", "\r"], "\n", (string)($this->data['message'] ?? '')));

        $found = $this->method === 'update' ? $this->verify_comment() : $this->verify_torrent() && $this->verify_author();
        if ($found && $this->verify_open() && $this->verify_message() && $this->method !== 'update') {
            $this->verify_flooding();
        }

        $this->set_validated(true);
        return count($this->get_errors()) === 0;
    }

    private function verify_torrent(): bool
    {
        global $db;

        $res = $db->sql_query_prepared('SELECT id, name, owner, allowcomments FROM torrents WHERE id = ?', [(int)($this->data['tid'] ?? 0)]);
        $this->torrent = ($res ? $db->fetch_array($res) : null) ?: [];
        if (!$this->torrent) {
            $this->set_error('invalid_torrent');
            return false;
        }
        return true;
    }

    private function verify_comment(): bool
    {
        global $db;

        $res = $db->sql_query_prepared(
            'SELECT c.id, c.text, t.allowcomments FROM comments c LEFT JOIN torrents t ON t.id = c.torrent WHERE c.id = ?',
            [(int)($this->data['cid'] ?? 0)]
        );
        $this->comment = ($res ? $db->fetch_array($res) : null) ?: [];
        if (!$this->comment) {
            $this->set_error('invalid_comment');
            return false;
        }
        return true;
    }

    private function verify_author(): bool
    {
        global $db;

        $res  = $db->sql_query_prepared('SELECT cancomment FROM users WHERE id = ?', [(int)($this->data['uid'] ?? 0)]);
        $user = $res ? $db->fetch_array($res) : null;
        if (!$user || (int)$user['cancomment'] === 0) {
            $this->set_error('no_permission');
            return false;
        }
        return true;
    }

    /** Комментарии закрыты: писать и править может только стафф */
    private function verify_open(): bool
    {
        global $artcore;

        $allow = $this->method === 'update' ? $this->comment['allowcomments'] : $this->torrent['allowcomments'];
        if ($allow !== 'yes' && !is_mod($artcore->usergroup)) {
            $this->set_error('closed');
            return false;
        }
        return true;
    }

    private function verify_message(): bool
    {
        $message = $this->data['message'];
        if ($message === '') {
            $this->set_error('missing_message');
            return false;
        }

        // Комментарий уже длиннее лимита (дописан за 15 минут или старый): править можно, удлинять нет
        $max = self::max_length();
        if ($max > 0 && $this->method === 'update') {
            $max = max($max, mb_strlen(str_replace("\r\n", "\n", (string)$this->comment['text'])));
        }
        $length = mb_strlen($message);
        if ($max > 0 && $length > $max) {
            $this->set_error('message_too_long', [$max, $length]);
            return false;
        }
        if (strlen($message) > self::MAX_BYTES) {
            $this->set_error('message_too_big', [self::MAX_BYTES, strlen($message)]);
            return false;
        }
        return true;
    }

    private function verify_flooding(): bool
    {
        global $db, $artcore;

        $limit = (int)($artcore->usergroup['floodlimit'] ?? 0);
        if ($limit <= 0) {
            return true;
        }
        $res  = $db->sql_query_prepared('SELECT dateline FROM comments WHERE user = ? ORDER BY dateline DESC LIMIT 1', [(int)$this->data['uid']]);
        $last = $res ? $db->fetch_array($res) : null;
        $wait = $last ? $limit - (TIMENOW - (int)$last['dateline']) : 0;
        if ($wait > 0) {
            $this->set_error('flooding', [$limit, $wait]);
            return false;
        }
        return true;
    }

    // ── Добавление ────────────────────────────────────────────────────────────

    /**
     * Комментарий, файлы, счётчики и бонус - одной операцией. Строка пользователя держится до конца,
     * поэтому второй быстрый клик ждёт, видит первый комментарий и получает обычный отказ «слишком часто».
     *
     * @return array{cid:int, new:bool}|false false = отказ, причина в get_friendly_errors()
     */
    public function insert_comment(): array|false
    {
        global $db;

        $this->check_validated();

        $errors = $this->errors;
        $saved  = $db->transaction(function () use ($errors): array|false {
            $this->errors = $errors;   // транзакция может повториться
            return $this->insert_comment_work();
        });
        if ($saved === false) {
            return false;
        }

        if (!$saved['repeat']) {
            $this->notify_people($saved['cid'], $saved['new']);
        }
        return ['cid' => $saved['cid'], 'new' => $saved['new']];
    }

    /** Только запросы к базе: вызывается внутри transaction(). */
    private function insert_comment_work(): array|false
    {
        global $db, $kpscomment;

        $uid  = (int)$this->data['uid'];
        $tid  = (int)$this->torrent['id'];
        $text = $this->data['message'];

        $db->sql_query_prepared('SELECT id FROM users WHERE id = ? FOR UPDATE', [$uid]);
        if (!$this->verify_flooding()) {
            return false;
        }

        // Дописать к своему последнему комментарию
        $prev = $this->find_own_last($tid, $uid);
        if ($prev) {
            $cid = (int)$prev['id'];
            $old = (string)$prev['text'];

            // Этот же текст там уже последний: повторный клик, второй раз не дописываем
            if (str_ends_with("\n[hr]\n" . $old, "\n[hr]\n" . $text)) {
                return ['cid' => $cid, 'new' => false, 'repeat' => true];
            }
            $joined = $old . "\n[hr]\n" . $text;
            if (strlen($joined) <= self::MAX_BYTES) {   // не помещается - будет отдельный комментарий
                comment_keep_appended($cid, $old);
                $db->sql_query_prepared(
                    "UPDATE comments SET text = ?, editreason = '', editedat = ?, editedby = ? WHERE id = ?",
                    [$joined, TIMENOW, $uid, $cid]
                );
                $this->attach_files($cid);
                return ['cid' => $cid, 'new' => false, 'repeat' => false];
            }
        }

        $db->sql_query_prepared('INSERT INTO comments (`user`, `torrent`, `dateline`, `text`) VALUES (?, ?, ?, ?)', [$uid, $tid, TIMENOW, $text]);
        $cid = (int)$db->insert_id();
        $this->attach_files($cid);

        $db->sql_query_prepared('UPDATE torrents SET comments = comments + 1 WHERE id = ?', [$tid]);
        $db->sql_query_prepared('UPDATE users SET comms = comms + 1 WHERE id = ?', [$uid]);
        kps('+', $kpscomment, $uid,
            'Comment on ' . mb_strimwidth((string)$this->torrent['name'], 0, 100, '…')
            . ' (#' . $tid . ', comment #' . $cid . ')',
            $tid);

        return ['cid' => $cid, 'new' => true, 'repeat' => false];
    }

    /** Последний комментарий раздачи, если он этого же автора и свежий. У стаффа комментарии не склеиваются. */
    private function find_own_last(int $tid, int $uid): ?array
    {
        global $db, $artcore;

        if (is_mod($artcore->usergroup)) {
            return null;
        }
        $res  = $db->sql_query_prepared('SELECT id, user, dateline FROM comments WHERE torrent = ? ORDER BY dateline DESC, id DESC LIMIT 1', [$tid]);
        $last = $res ? $db->fetch_array($res) : null;
        if (!$last || (int)$last['user'] !== $uid || TIMENOW - (int)$last['dateline'] > self::MERGE_SECONDS) {
            return null;
        }
        // Текст читаем под блокировкой: его как раз мог править модератор
        $res = $db->sql_query_prepared('SELECT id, text FROM comments WHERE id = ? FOR UPDATE', [(int)$last['id']]);
        return ($res ? $db->fetch_array($res) : null) ?: null;
    }

    // ── Правка ────────────────────────────────────────────────────────────────

    /** Прежний текст уходит в историю правок (comment_save_edit()) */
    public function update_comment(): bool
    {
        global $db;

        $this->check_validated();
        $db->transaction(function (): bool {
            $cid = (int)$this->comment['id'];
            comment_save_edit($cid, $this->data['message'], (string)($this->data['reason'] ?? ''));
            $this->attach_files($cid);
            return true;
        });
        return true;
    }

    // ── Удаление ──────────────────────────────────────────────────────────────

    /**
     * Удаляет комментарии одной операцией и снимает бонус за каждый. Файлы - после записи в базу: откат их не вернёт.
     * Уже удалённые (второй клик, другой модератор) пропускает.
     *
     * @param string $reason строка для журнала бонусов; пусто - «Comment deleted by moderator …»
     * @return array<int, array{user:int, torrent:int}> что действительно удалено, по номеру комментария
     */
    public function delete_comments(array $cids, string $reason = ''): array
    {
        global $db, $artcore, $kpscomment;

        $cids = self::clean_ids($cids);
        if (!$cids) {
            return [];
        }

        $files   = [];
        $deleted = $db->transaction(function () use ($artcore, $kpscomment, $cids, $reason, &$files): array {
            self::lock_authors($cids);
            [$rows, $files] = self::delete_rows($cids);

            foreach ($rows as $cid => $row) {
                $who = $row['user'] === (int)($artcore->user['id'] ?? 0) ? '' : ' by moderator ' . ($artcore->user['username'] ?? 'System');
                kps('-', $kpscomment, $row['user'],
                    $reason !== '' ? $reason : 'Comment deleted' . $who . ' on torrent #' . $row['torrent'] . ' (comment #' . $cid . ')',
                    $row['torrent']);
            }
            return $rows;
        });

        self::delete_files($files);
        return $deleted;
    }

    /**
     * Комментарии и всё, что к ним относится: реакции, история правок, вложения, закреп, счётчики раздач и авторов.
     * Только запросы к базе: вызывать внутри transaction(), затем delete_files(). Бонус здесь не снимается.
     *
     * @return array{0: array<int, array{user:int, torrent:int}>, 1: string[]} [удалённые, файлы на диске]
     */
    public static function delete_rows(array $cids): array
    {
        global $db;

        $gone  = [];
        $files = [];
        foreach (array_chunk(self::clean_ids($cids), 500) as $part) {
            $ph   = implode(',', array_fill(0, count($part), '?'));
            $rows = [];
            $res  = $db->sql_query_prepared("SELECT id, user, torrent FROM comments WHERE id IN ({$ph}) ORDER BY id FOR UPDATE", $part);
            while ($res && ($row = $db->fetch_array($res))) {
                $rows[(int)$row['id']] = ['user' => (int)$row['user'], 'torrent' => (int)$row['torrent']];
            }
            if (!$rows) {
                continue;
            }

            $ids   = array_keys($rows);
            $ph    = implode(',', array_fill(0, count($ids), '?'));
            $files = array_merge($files, self::files_on_disk($ids));

            comment_reactions_gone($ids);
            comment_edits_gone($ids);
            $db->sql_query_prepared("DELETE FROM attachments WHERE comment_id IN ({$ph})", $ids);
            $db->sql_query_prepared("DELETE FROM comment_files WHERE comment_id IN ({$ph})", $ids);
            $db->sql_query_prepared("DELETE FROM comments WHERE id IN ({$ph})", $ids);

            // Удалён закреплённый: на раздаче больше ничего не закреплено
            $tids = self::clean_ids(array_column($rows, 'torrent'));
            if ($tids) {
                $tph = implode(',', array_fill(0, count($tids), '?'));
                $db->sql_query_prepared("UPDATE torrents SET pinned_comment = 0 WHERE id IN ({$tph}) AND pinned_comment IN ({$ph})", [...$tids, ...$ids]);
            }
            $gone += $rows;
        }

        self::recount(array_column($gone, 'torrent'), array_column($gone, 'user'));
        return [$gone, $files];
    }

    /** Файлы удалённых комментариев: вызывать после записи в базу */
    public static function delete_files(array $paths): void
    {
        if (!$paths) {
            return;
        }
        require_once INC_PATH . '/functions_upload.php';
        foreach (array_unique($paths) as $path) {
            if (is_file($path)) {
                delete_uploaded_file($path);
            }
        }
    }

    /** Полные пути вложений (attachments) и картинок (comment_files) */
    private static function files_on_disk(array $cids): array
    {
        global $db;

        $ph    = implode(',', array_fill(0, count($cids), '?'));
        $files = [];
        $res   = $db->sql_query_prepared("SELECT attachname, thumbnail FROM attachments WHERE comment_id IN ({$ph})", $cids);
        while ($res && ($row = $db->fetch_array($res))) {
            foreach ([$row['attachname'], $row['thumbnail']] as $name) {
                if (!empty($name) && $name !== 'SMALL') {
                    $files[] = TSDIR . '/uploads/attachments/' . $name;
                }
            }
        }
        $res = $db->sql_query_prepared("SELECT file_path FROM comment_files WHERE comment_id IN ({$ph})", $cids);
        while ($res && ($row = $db->fetch_array($res))) {
            // Из админки текущая папка другая: относительный путь считаем от корня сайта
            $path = (string)$row['file_path'];
            if ($path !== '') {
                $files[] = is_file($path) ? $path : TSDIR . '/' . ltrim($path, '/');
            }
        }
        return $files;
    }

    // ── Склейка ───────────────────────────────────────────────────────────────

    /**
     * Остаётся самый старый комментарий: со своей ссылкой, автором и историей правок.
     * Остальные дописываются в него через [hr] и удаляются, их вложения и реакции переходят к нему.
     *
     * @param int $tid раздача, на которой останется комментарий; 0 - все выбранные должны быть с одной раздачи
     * @return array{cid:int, tid:int, removed:int[]}|false false = отказ, причина в get_friendly_errors()
     */
    public function merge_comments(array $cids, int $tid = 0): array|false
    {
        global $db;

        $cids = self::clean_ids($cids);
        if (count($cids) < 2) {
            $this->set_error('merge_min');
            return false;
        }
        return $db->transaction(function () use ($cids, $tid): array|false {
            $this->errors = [];   // транзакция может повториться
            return $this->merge_comments_work($cids, $tid);
        });
    }

    /** Только запросы к базе: вызывается внутри transaction(). */
    private function merge_comments_work(array $cids, int $tid): array|false
    {
        global $db, $artcore;

        self::lock_authors($cids);

        // От старого к новому. FOR UPDATE: второй клик подождёт и увидит, что их уже нет
        $ph   = implode(',', array_fill(0, count($cids), '?'));
        $rows = [];
        $res  = $db->sql_query_prepared("SELECT id, torrent, user, text FROM comments WHERE id IN ({$ph}) ORDER BY dateline, id FOR UPDATE", $cids);
        while ($res && ($row = $db->fetch_array($res))) {
            $rows[] = $row;
        }
        if (count($rows) !== count($cids)) {
            $this->set_error('invalid_comment');
            return false;
        }

        $tids = array_values(array_unique(array_map('intval', array_column($rows, 'torrent'))));
        if ($tid <= 0) {
            if (count($tids) > 1) {
                $this->set_error('merge_torrents');
                return false;
            }
            $tid = $tids[0];
        } else {
            $res = $db->sql_query_prepared('SELECT id FROM torrents WHERE id = ?', [$tid]);
            if (!$res || !$db->fetch_array($res)) {
                $this->set_error('invalid_torrent');
                return false;
            }
        }

        $text = implode("\n[hr]\n", array_column($rows, 'text'));
        if (strlen($text) > self::MAX_BYTES) {
            $this->set_error('message_too_big', [self::MAX_BYTES, strlen($text)]);
            return false;
        }

        $cid     = (int)$rows[0]['id'];
        $removed = array_map('intval', array_column(array_slice($rows, 1), 'id'));
        $rph     = implode(',', array_fill(0, count($removed), '?'));

        // Повтор той же реакции того же человека отбрасывается
        comment_reactions_gone($removed, $cid);
        comment_edits_gone($removed);
        $db->sql_query_prepared("UPDATE attachments SET comment_id = ? WHERE comment_id IN ({$rph})", [$cid, ...$removed]);
        $db->sql_query_prepared(
            "UPDATE comment_files SET comment_id = ?, torrent_id = IF(torrent_id IS NULL, NULL, ?) WHERE comment_id IN ({$ph})",
            [$cid, $tid, ...$cids]
        );
        $db->sql_query_prepared("DELETE FROM comments WHERE id IN ({$rph})", $removed);

        comment_keep_version($cid, (string)$rows[0]['text'], 'merged:' . count($rows));   // posthistory.php покажет «Объединено комментариев: N»
        $db->sql_query_prepared(
            "UPDATE comments SET torrent = ?, text = ?, editreason = '', editedat = ?, editedby = ? WHERE id = ?",
            [$tid, $text, TIMENOW, (int)($artcore->user['id'] ?? 0), $cid]
        );

        // Закреплён был один из выбранных: на своей раздаче закреп переходит к оставшемуся, на другой снимается
        $all = self::clean_ids([...$tids, $tid]);
        $tph = implode(',', array_fill(0, count($all), '?'));
        $db->sql_query_prepared(
            "UPDATE torrents SET pinned_comment = IF(id = ?, ?, 0) WHERE id IN ({$tph}) AND pinned_comment IN ({$ph})",
            [$tid, $cid, ...$all, ...$cids]
        );

        self::recount($all, array_column($rows, 'user'));
        return ['cid' => $cid, 'tid' => $tid, 'removed' => $removed];
    }

    // ── Общее ─────────────────────────────────────────────────────────────────

    private function check_validated(): void
    {
        if (!$this->get_validated()) {
            die('The comment needs to be validated before saving it into the DB.');
        }
        if (count($this->get_errors()) > 0) {
            die('The comment is not valid.');
        }
    }

    /** Картинки редактора (comment_files) и вложения (attachments). Только свои: чужой номер из формы не сработает. */
    private function attach_files(int $cid): void
    {
        global $db, $artcore;

        $uid = (int)($artcore->user['id'] ?? 0);
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($this->data['file_ids'] ?? [])), static fn(int $i): bool => $i > 0)));
        if ($ids && $uid > 0) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $db->sql_query_prepared("UPDATE comment_files SET comment_id = ? WHERE id IN ({$ph}) AND user_id = ?", [$cid, ...$ids, $uid]);
        }

        $posthash = trim((string)($this->data['posthash'] ?? ''));
        if ($posthash !== '') {
            attach_to_comment($posthash, $cid, $uid);
        }
    }

    /**
     * ЛС владельцу раздачи (только о новом комментарии) и колокольчик: владелец, процитированные, @упоминания.
     * Комментарий уже сохранён: сбой уведомления не должен показать ошибку, иначе его отправят ещё раз.
     */
    private function notify_people(int $cid, bool $isNew): void
    {
        $uid   = (int)$this->data['uid'];
        $owner = (int)$this->torrent['owner'];
        $link  = get_comment_link($cid, (int)$this->torrent['id']) . "#pid{$cid}";

        try {
            if ($isNew && $owner > 0 && $owner !== $uid) {
                $this->pm_owner($owner, $link);
            }
        } catch (\Throwable $e) {
            error_log('pm (comment): ' . $e->getMessage());
        }
        try {
            require_once INC_PATH . '/functions_notify.php';
            notify_comment_event($uid, (int)$this->torrent['id'], $owner, (string)$this->torrent['name'], $this->data['message'], $link);
        } catch (\Throwable $e) {
            error_log('notify (comment): ' . $e->getMessage());
        }
    }

    private function pm_owner(int $owner, string $link): void
    {
        global $db, $BASEURL;

        $res  = $db->sql_query_prepared('SELECT commentpm, language FROM users WHERE id = ?', [$owner]);
        $user = $res ? $db->fetch_array($res) : null;
        if ((int)($user['commentpm'] ?? 0) !== 1) {
            return;
        }

        // Скобки в названии ломают [url=...]...[/url]
        $name = str_replace(['[', ']'], ['(', ')'], (string)$this->torrent['name']);
        require_once INC_PATH . '/functions_pm.php';
        send_pm([
            'subject'       => ['newcommentsub'],
            'message'       => ['newcommenttxt', '[url=' . $BASEURL . '/' . $link . ']' . $name . '[/url]'],
            'touid'         => $owner,
            'language'      => (string)($user['language'] ?? ''),
            'language_file' => 'comment',
            'sender'        => ['uid' => -1],
        ], -1, true);
    }

    /** Положительные номера без повторов, по возрастанию */
    private static function clean_ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        sort($ids);
        return $ids;
    }

    /**
     * Сначала авторы, по возрастанию id, и только потом комментарии - как при добавлении:
     * тогда добавление и удаление не ждут друг друга накрест.
     */
    private static function lock_authors(array $cids): void
    {
        global $db;

        $uids = [];
        foreach (array_chunk($cids, 500) as $part) {
            $ph  = implode(',', array_fill(0, count($part), '?'));
            $res = $db->sql_query_prepared("SELECT DISTINCT user FROM comments WHERE id IN ({$ph})", $part);
            while ($res && ($row = $db->fetch_array($res))) {
                $uids[] = (int)$row['user'];
            }
        }
        foreach (array_chunk(self::clean_ids($uids), 500) as $part) {
            $ph = implode(',', array_fill(0, count($part), '?'));
            $db->sql_query_prepared("SELECT id FROM users WHERE id IN ({$ph}) ORDER BY id FOR UPDATE", $part);
        }
    }

    /** Счётчики комментариев раздач и авторов - по действительному числу строк */
    private static function recount(array $tids, array $uids): void
    {
        global $db;

        foreach (array_chunk(self::clean_ids($tids), 500) as $part) {
            $ph = implode(',', array_fill(0, count($part), '?'));
            $db->sql_query_prepared("UPDATE torrents t SET t.comments = (SELECT COUNT(*) FROM comments c WHERE c.torrent = t.id) WHERE t.id IN ({$ph})", $part);
        }
        foreach (array_chunk(self::clean_ids($uids), 500) as $part) {
            $ph = implode(',', array_fill(0, count($part), '?'));
            $db->sql_query_prepared("UPDATE users u SET u.comms = (SELECT COUNT(*) FROM comments c WHERE c.user = u.id) WHERE u.id IN ({$ph})", $part);
        }
    }
}
