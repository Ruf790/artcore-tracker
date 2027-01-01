<?php

declare(strict_types=1);

class Moderation
{
    /** posts.visible / threads.visible: черновик. Он виден только автору и ни в какие счётчики не входит. */
    private const DRAFT = -2;

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Normalize input to a clean array of positive integers.
     */
    private function normalizeIds(array|int $ids): array
    {
        $ids = is_array($ids) ? $ids : [$ids];
        return array_values(array_filter(array_map('intval', $ids)));
    }

    /**
     * Build "moved|N, moved|N2, ..." list from tid array (values only, for binding).
     */
    private function buildMovedList(array $tids): array
    {
        return array_map(fn(int $t) => "moved|{$t}", $tids);
    }

    /**
     * Builds "?,?,?" placeholders and the matching params array for an IN (...) clause.
     */
    private function inClause(array $values): array
    {
        return [implode(',', array_fill(0, count($values), '?')), array_values($values)];
    }

    // ── Транзакция ────────────────────────────────────────────────────────────

    /** Идёт ли уже atomic(): вложенные вызовы (удаление редиректов и т.п.) — часть той же транзакции. */
    private bool $in_atomic = false;

    /** Файлы постов (comment_files): полные пути. Стираются с диска после записи в базу. */
    private array $files_to_delete = [];

    /** Строки attachments удалённых вложений: их файлы тоже стираются после записи. */
    private array $attachments_to_delete = [];

    /** Изменения общей статистики: update_stats() пишет в кэш, поэтому вызывается после записи. */
    private array $stats_changes = [];

    /**
     * Всё действие целиком или ничего. Внутри только запросы к базе; файлы и статистика —
     * после записи: откат их не вернёт, а при повторе после deadlock они сработали бы дважды.
     *
     * Первым запросом блокируются форумы, всегда в одном порядке: два действия модерации
     * идут по очереди, и второе (повторный клик) видит уже то, что сделало первое.
     */
    private function atomic(callable $work): mixed
    {
        global $db;

        if ($this->in_atomic) {
            return $work();
        }

        $this->load_forum_functions();

        $this->in_atomic = true;
        try {
            $result = $db->transaction(function () use ($db, $work): mixed {
                $this->files_to_delete = $this->attachments_to_delete = $this->stats_changes = [];
                $db->sql_query_prepared("SELECT fid FROM forums ORDER BY fid FOR UPDATE");
                return $work();
            });
        } finally {
            $this->in_atomic = false;
        }

        if ($result !== false) {
            $this->after_commit();
        }
        return $result;
    }

    /** То, что нельзя откатить: файлы с диска и кэш статистики. */
    private function after_commit(): void
    {
        global $db, $uploadspath;

        foreach (array_unique($this->files_to_delete) as $path) {
            // У скопированной темы те же файлы: стираем, только если они больше никому не нужны
            $query = $db->sql_query_prepared("SELECT COUNT(*) AS num FROM comment_files WHERE file_path = ?", [$path]);
            if ($query && (int)$db->fetch_field($query, 'num') === 0 && is_file($path)) {
                @unlink($path);
            }
        }

        if ($this->attachments_to_delete) {
            $this->load_upload_functions();
            $uploadspath_abs = mk_path_abs($uploadspath);
            foreach ($this->attachments_to_delete as $attachment) {
                _delete_attachment_files($attachment, $uploadspath_abs, $db);
            }
        }

        $stats = array_filter($this->stats_changes);
        if ($stats) {
            update_stats(array_map($this->signed(...), $stats));
        }

        $this->files_to_delete = $this->attachments_to_delete = $this->stats_changes = [];
    }

    /**
     * hourly_cleanups.php работает без functions_forum.php, а get_forum() нужна всем методам.
     * В админке свои get_forum() и get_forum_link(): там этот файл подключать нельзя.
     */
    private function load_forum_functions(): void
    {
        if (!function_exists('get_forum')) {
            defined('FORUM_ACTIVE') || define('FORUM_ACTIVE', true);
            defined('FORUM_SECURE') || define('FORUM_SECURE', true);
            require_once INC_PATH . '/functions_forum.php';
        }
    }

    private function load_upload_functions(): void
    {
        if (!function_exists('remove_attachments')) {
            require_once INC_PATH . '/functions_upload.php';
        }
    }

    /** Вложения и файлы постов: строки удаляются сейчас, сами файлы — в after_commit(). */
    private function delete_post_files(array $pids): void
    {
        global $db;

        [$ph, $params] = $this->inClause($pids);

        $query = $db->sql_query_prepared("SELECT * FROM attachments WHERE pid IN ({$ph})", $params);
        while ($query && ($attachment = $db->fetch_array($query))) {
            $this->attachments_to_delete[] = $attachment;
        }
        $db->sql_query_prepared("DELETE FROM attachments WHERE pid IN ({$ph})", $params);

        $query = $db->sql_query_prepared("SELECT file_path FROM comment_files WHERE post_id IN ({$ph})", $params);
        while ($query && ($file = $db->fetch_array($query))) {
            $this->files_to_delete[] = (string)$file['file_path'];
        }
        $db->sql_query_prepared("DELETE FROM comment_files WHERE post_id IN ({$ph})", $params);
    }

    // ── Счётчики ──────────────────────────────────────────────────────────────
    // Как update_*_counters() из functions_forum.php ("+N", "-N", "+-N"), но значение читается
    // с блокировкой строки: иначе внутри транзакции можно прочитать старое число и записать его обратно.

    /** @return array<string,int> на сколько счётчики изменились на самом деле (ниже нуля не опускаются) */
    private function change_counters(string $table, string $key, int $id, array $changes): array
    {
        global $db;

        $columns = array_keys($changes);   // имена таблиц и колонок только из этого класса
        $query   = $db->sql_query_prepared(
            "SELECT `" . implode('`,`', $columns) . "` FROM {$table} WHERE {$key} = ? FOR UPDATE",
            [$id]
        );
        $row = $query ? $db->fetch_array($query) : null;
        if (!$row) {
            return [];
        }

        $new = $diff = [];
        foreach ($changes as $column => $value) {
            $value         = (string)$value;
            $delta         = (int)(str_starts_with($value, '+-') ? substr($value, 1) : $value);
            $new[$column]  = max(0, (int)$row[$column] + $delta);
            $diff[$column] = $new[$column] - (int)$row[$column];
        }

        if (array_filter($diff)) {
            $set = implode(', ', array_map(static fn(string $c): string => "`{$c}` = ?", $columns));
            $db->sql_query_prepared("UPDATE {$table} SET {$set} WHERE {$key} = ?", [...array_values($new), $id]);
        }
        return $diff;
    }

    private function change_user(int|string $uid, array $changes): void
    {
        $this->change_counters('users', 'id', (int)$uid, $changes);
    }

    private function change_thread(int|string $tid, array $changes): void
    {
        $this->change_counters('threads', 'tid', (int)$tid, $changes);
    }

    private function change_forum(int|string $fid, array $changes): void
    {
        foreach ($this->change_counters('forums', 'fid', (int)$fid, $changes) as $column => $diff) {
            $this->stats_changes["num{$column}"] = ($this->stats_changes["num{$column}"] ?? 0) + $diff;
        }
    }

    /** Редирект — запись «тема перенесена»: своих постов у него нет. */
    private function is_redirect(array $thread): bool
    {
        return str_starts_with((string)$thread['closed'], 'moved|');
    }

    /** Тема заново из базы. Вместо редиректа — тема, на которую он ведёт; чужой черновик — false. */
    private function real_thread(int $tid): array|false
    {
        $thread = get_thread($tid, true);
        if ($thread && $this->is_redirect($thread)) {
            $thread = get_thread((int)substr((string)$thread['closed'], 6), true);
        }
        return $thread && !$this->is_redirect($thread) && (int)$thread['visible'] !== self::DRAFT ? $thread : false;
    }

    /** ID темы из ссылки: thread-5.html, post-7.html, showthread.php?tid=5 или ?pid=7. 0 — не ссылка на тему. */
    public static function thread_id_from_url(string $url): int
    {
        $url = trim(explode('#', $url)[0]);
        parse_str((string)(parse_url($url, PHP_URL_QUERY) ?: ''), $param);

        $tid = $param['tid'] ?? (preg_match('~thread-(\d+)~i', $url, $m) ? $m[1] : 0);
        $pid = $param['pid'] ?? (preg_match('~post-(\d+)~i', $url, $m) ? $m[1] : 0);

        if (is_scalar($tid) && (int)$tid > 0) {
            return (int)$tid;
        }
        $post = is_scalar($pid) && (int)$pid > 0 ? get_post((int)$pid) : false;
        return $post ? (int)$post['tid'] : 0;
    }

    private function signed(int $number): string
    {
        return sprintf('%+d', $number);
    }

    // ── Первый и последний пост ───────────────────────────────────────────────
    // Те же запросы, что в functions_forum.php: в админке этих функций нет.

    private function refresh_first_post(int|string $tid): void
    {
        global $db;

        $first = $this->edge_post((int)$tid, 'ASC', false);
        if ($first) {
            $db->sql_query_prepared(
                "UPDATE threads SET firstpost = ?, username = ?, uid = ?, dateline = ? WHERE tid = ?",
                [(int)$first['pid'], $first['name'], (int)$first['id'], (int)$first['dateline'], (int)$tid]
            );
        }
    }

    private function refresh_last_post(int|string $tid): void
    {
        global $db;

        $last = $this->edge_post((int)$tid, 'DESC', true);
        if ($last) {
            $db->sql_query_prepared(
                "UPDATE threads SET lastpost = ?, lastposter = ?, lastposteruid = ? WHERE tid = ?",
                [(int)$last['dateline'], $last['name'], (int)$last['id'], (int)$tid]
            );
        }
    }

    /** Самый ранний (ASC) или самый поздний (DESC) пост темы и имя его автора. */
    private function edge_post(int $tid, string $order, bool $visible_only): ?array
    {
        global $db;

        $order = $order === 'DESC' ? 'DESC' : 'ASC';
        $query = $db->sql_query_prepared("
            SELECT p.pid, p.dateline, u.id, COALESCE(NULLIF(u.username, ''), p.username) AS name
            FROM posts p
            LEFT JOIN users u ON u.id = p.uid
            WHERE p.tid = ? AND p.visible " . ($visible_only ? "= 1" : "!= " . self::DRAFT) . "
            ORDER BY p.dateline {$order}, p.pid {$order}
            LIMIT 1
        ", [$tid]);

        return ($query ? $db->fetch_array($query) : null) ?: null;
    }

    private function refresh_forum_last_post(int|string $fid): void
    {
        global $db;

        $query = $db->sql_query_prepared("
            SELECT tid, lastpost, lastposter, lastposteruid, subject
            FROM threads
            WHERE fid = ? AND visible = 1 AND closed NOT LIKE 'moved|%'
            ORDER BY lastpost DESC
            LIMIT 1
        ", [(int)$fid]);
        $last = ($query ? $db->fetch_array($query) : null) ?: [];

        $db->sql_query_prepared(
            "UPDATE forums SET lastpost = ?, lastposter = ?, lastposteruid = ?, lastposttid = ?, lastpostsubject = ? WHERE fid = ?",
            [
                (int)($last['lastpost'] ?? 0), (string)($last['lastposter'] ?? ''), (int)($last['lastposteruid'] ?? 0),
                (int)($last['tid'] ?? 0), (string)($last['subject'] ?? ''), (int)$fid,
            ]
        );
    }

    // ── unapprove_threads ─────────────────────────────────────────────────────

    public function unapprove_threads(array|int $tids): bool
    {
        return $this->atomic(fn(): bool => $this->unapprove_threads_work($tids));
    }

    private function unapprove_threads_work(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        $tid_moved_list = $this->buildMovedList($tids);

        $forum_counters = [];
        $user_counters  = [];
        $posts_to_unapprove = [];

        [$ph, $params] = $this->inClause($tids);
        $query = $db->sql_query_prepared("SELECT * FROM threads WHERE tid IN ({$ph})", $params);
        while ($query && ($thread = $db->fetch_array($query))) {
            $forum = get_forum($thread['fid']);
            $fid   = $forum['fid'];

            if ((int)$thread['visible'] === 1) {
                $posts_to_unapprove[] = (int)$thread['firstpost'];
                $forum_counters[$fid] ??= [
                    'num_threads'           => 0,
                    'num_posts'             => 0,
                    'num_unapprovedthreads' => 0,
                    'num_unapprovedposts'   => 0,
                ];
                $user_counters[$thread['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];

                ++$forum_counters[$fid]['num_unapprovedthreads'];
                $forum_counters[$fid]['num_unapprovedposts'] += $thread['replies'] + 1;
                ++$forum_counters[$fid]['num_threads'];
                $forum_counters[$fid]['num_posts']           += $thread['replies'] + 1;

                if ($forum['usepostcounts'] != 0) {
                    $q2 = $db->sql_query_prepared(
                        "SELECT COUNT(pid) AS posts, uid FROM posts WHERE tid = ? AND (visible = '1' OR pid = ?) AND uid > 0 GROUP BY uid",
                        [$thread['tid'], $thread['firstpost']]
                    );
                    while ($q2 && ($counter = $db->fetch_array($q2))) {
                        $user_counters[$counter['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                        $user_counters[$counter['uid']]['num_posts'] += $counter['posts'];
                    }
                }

                if ($forum['usethreadcounts'] != 0 && !$this->is_redirect($thread)) {
                    ++$user_counters[$thread['uid']]['num_threads'];
                }
            }

        }

        [$ph, $params] = $this->inClause($tids);
        $db->sql_query_prepared("UPDATE threads SET visible = 0 WHERE tid IN ({$ph}) AND visible = 1", $params);

        // Unapprove redirects too
        $redirect_tids = [];
        [$ph, $params] = $this->inClause($tid_moved_list);
        $query = $db->sql_query_prepared("SELECT tid FROM threads WHERE closed IN ({$ph})", $params);
        while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
            $redirect_tids[] = (int)$redirect_tid;
        }
        if (!empty($redirect_tids)) {
            $this->unapprove_threads($redirect_tids);
        }

        if (!empty($posts_to_unapprove)) {
            [$ph, $params] = $this->inClause($posts_to_unapprove);
            $db->sql_query_prepared("UPDATE posts SET visible = 0 WHERE pid IN ({$ph})", $params);
        }

        foreach ($forum_counters as $fid => $c) {
            $this->change_forum($fid, [
                'threads'           => "-{$c['num_threads']}",
                'unapprovedthreads' => "+{$c['num_unapprovedthreads']}",
                'posts'             => "-{$c['num_posts']}",
                'unapprovedposts'   => "+{$c['num_unapprovedposts']}",
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        foreach ($user_counters as $uid => $c) {
            $this->change_user($uid, [
                'postnum'   => "-{$c['num_posts']}",
                'threadnum' => "-{$c['num_threads']}",
            ]);
        }

        return true;
    }

    // ── approve_posts ─────────────────────────────────────────────────────────

    public function approve_posts(array $pids): bool
    {
        return $this->atomic(fn(): bool => $this->approve_posts_work($pids));
    }

    private function approve_posts_work(array $pids): bool
    {
        global $db;

        $pids = $this->normalizeIds($pids);
        if (empty($pids)) {
            return false;
        }

        // Find first posts of unapproved threads → approve whole thread
        $threads_to_update = [];
        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("
            SELECT p.tid
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            WHERE p.pid IN ({$ph}) AND p.visible = '0' AND t.firstpost = p.pid AND t.visible = 0
        ", $params);
        while ($query && ($post = $db->fetch_array($query))) {
            $threads_to_update[] = (int)$post['tid'];
        }
        if (!empty($threads_to_update)) {
            $this->approve_threads($threads_to_update);
        }

        $thread_counters = [];
        $forum_counters  = [];
        $user_counters   = [];
        $approved_pids   = [];

        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("
            SELECT p.pid, p.tid, p.fid, p.uid, t.visible AS threadvisible
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            WHERE p.pid IN ({$ph}) AND p.visible = '0' AND t.firstpost != p.pid
        ", $params);
        while ($query && ($post = $db->fetch_array($query))) {
            $approved_pids[] = (int)$post['pid'];

            $thread_counters[$post['tid']] ??= ['replies' => 0];
            ++$thread_counters[$post['tid']]['replies'];

            if ((int)$post['threadvisible'] === 1) {
                $forum_counters[$post['fid']] ??= ['num_posts' => 0];
                ++$forum_counters[$post['fid']]['num_posts'];

                $forum = get_forum($post['fid']);
                if ($forum['usepostcounts'] != 0) {
                    $user_counters[$post['uid']] ??= 0;
                    ++$user_counters[$post['uid']];
                }
            }
        }

        if (empty($approved_pids) && empty($threads_to_update)) {
            return false;
        }

        if (!empty($approved_pids)) {
            [$ph, $params] = $this->inClause($approved_pids);
            $db->sql_query_prepared("UPDATE posts SET visible = 1 WHERE pid IN ({$ph})", $params);
        }

        foreach ($thread_counters as $tid => $c) {
            $this->change_thread($tid, [
                'unapprovedposts' => "-{$c['replies']}",
                'replies'         => "+{$c['replies']}",
            ]);
            $this->refresh_last_post($tid);
        }

        foreach ($forum_counters as $fid => $c) {
            $this->change_forum($fid, [
                'posts'           => "+{$c['num_posts']}",
                'unapprovedposts' => "-{$c['num_posts']}",
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        foreach ($user_counters as $uid => $count) {
            $this->change_user($uid, ['postnum' => "+{$count}"]);
        }

        return true;
    }

    // ── unapprove_posts ───────────────────────────────────────────────────────

    public function unapprove_posts(array $pids): bool
    {
        return $this->atomic(fn(): bool => $this->unapprove_posts_work($pids));
    }

    private function unapprove_posts_work(array $pids): bool
    {
        global $db;

        $pids = $this->normalizeIds($pids);
        if (empty($pids)) {
            return false;
        }

        $threads_to_update = [];
        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("
            SELECT p.tid
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            WHERE p.pid IN ({$ph}) AND p.visible = 1 AND t.firstpost = p.pid AND t.visible = 1
        ", $params);
        while ($query && ($post = $db->fetch_array($query))) {
            $threads_to_update[] = (int)$post['tid'];
        }
        if (!empty($threads_to_update)) {
            $this->unapprove_threads($threads_to_update);
        }

        $thread_counters  = [];
        $forum_counters   = [];
        $user_counters    = [];
        $unapproved_pids  = [];

        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("
            SELECT p.pid, p.tid, p.visible, p.fid, p.uid, t.visible AS threadvisible
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            WHERE p.pid IN ({$ph}) AND p.visible = 1 AND t.firstpost != p.pid
        ", $params);
        while ($query && ($post = $db->fetch_array($query))) {
            $unapproved_pids[] = (int)$post['pid'];

            $thread_counters[$post['tid']] ??= ['replies' => 0, 'unapprovedposts' => 0];
            ++$thread_counters[$post['tid']]['unapprovedposts'];
            ++$thread_counters[$post['tid']]['replies'];

            if ((int)$post['threadvisible'] === 1) {
                $forum_counters[$post['fid']] ??= ['num_posts' => 0, 'num_unapproved_posts' => 0];
                ++$forum_counters[$post['fid']]['num_unapproved_posts'];
                ++$forum_counters[$post['fid']]['num_posts'];
            }

            $forum = get_forum($post['fid']);
            if ($forum['usepostcounts'] != 0 && (int)$post['threadvisible'] === 1) {
                $user_counters[$post['uid']] ??= 0;
                --$user_counters[$post['uid']];
            }
        }

        if (empty($unapproved_pids) && empty($threads_to_update)) {
            return false;
        }

        if (!empty($unapproved_pids)) {
            [$ph, $params] = $this->inClause($unapproved_pids);
            $db->sql_query_prepared("UPDATE posts SET visible = 0 WHERE pid IN ({$ph})", $params);
        }

        foreach ($thread_counters as $tid => $c) {
            $this->change_thread($tid, [
                'unapprovedposts' => "+{$c['unapprovedposts']}",
                'replies'         => "-{$c['replies']}",
            ]);
            $this->refresh_last_post($tid);
        }

        foreach ($forum_counters as $fid => $c) {
            $this->change_forum($fid, [
                'posts'           => "-{$c['num_posts']}",
                'unapprovedposts' => "+{$c['num_unapproved_posts']}",
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        foreach ($user_counters as $uid => $count) {
            $this->change_user($uid, ['postnum' => (string)$count]);
        }

        return true;
    }

    // ── approve_threads ───────────────────────────────────────────────────────

    public function approve_threads(array|int $tids): bool
    {
        return $this->atomic(fn(): bool => $this->approve_threads_work($tids));
    }

    private function approve_threads_work(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        $tid_list       = [];
        $forum_counters = [];
        $user_counters  = [];
        $posts_to_approve = [];

        [$ph, $params] = $this->inClause($tids);
        $query = $db->sql_query_prepared("SELECT * FROM threads WHERE tid IN ({$ph})", $params);
        while ($query && ($thread = $db->fetch_array($query))) {
            if ((int)$thread['visible'] !== 0) {
                continue;
            }

            $tid_list[] = (int)$thread['tid'];
            $forum      = get_forum($thread['fid']);
            $fid        = $forum['fid'];

            $forum_counters[$fid] ??= ['num_posts' => 0, 'num_threads' => 0, 'num_unapproved_posts' => 0];
            $user_counters[$thread['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];

            ++$forum_counters[$fid]['num_threads'];
            $forum_counters[$fid]['num_posts']            += $thread['replies'] + 1;
            $forum_counters[$fid]['num_unapproved_posts'] += $thread['replies'] + 1;

            if ($forum['usepostcounts'] != 0) {
                $q2 = $db->sql_query_prepared(
                    "SELECT COUNT(pid) AS posts, uid FROM posts WHERE tid = ? AND (visible = '1' OR pid = ?) AND uid > 0 GROUP BY uid",
                    [$thread['tid'], $thread['firstpost']]
                );
                while ($q2 && ($counter = $db->fetch_array($q2))) {
                    $user_counters[$counter['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                    $user_counters[$counter['uid']]['num_posts'] += $counter['posts'];
                }
            }

            if ($forum['usethreadcounts'] != 0 && !$this->is_redirect($thread)) {
                ++$user_counters[$thread['uid']]['num_threads'];
            }

            $posts_to_approve[] = (int)$thread['firstpost'];
        }

        if (empty($tid_list)) {
            return true;
        }

        $tid_moved_list = $this->buildMovedList($tid_list);

        [$ph, $params] = $this->inClause($tid_list);
        $db->sql_query_prepared("UPDATE threads SET visible = 1 WHERE tid IN ({$ph})", $params);

        $redirect_tids = [];
        [$ph, $params] = $this->inClause($tid_moved_list);
        $query = $db->sql_query_prepared("SELECT tid FROM threads WHERE closed IN ({$ph})", $params);
        while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
            $redirect_tids[] = (int)$redirect_tid;
        }
        if (!empty($redirect_tids)) {
            $this->approve_threads($redirect_tids);
        }

        if (!empty($posts_to_approve)) {
            [$ph, $params] = $this->inClause($posts_to_approve);
            $db->sql_query_prepared("UPDATE posts SET visible = 1 WHERE pid IN ({$ph})", $params);
        }

        foreach ($forum_counters as $fid => $c) {
            $this->change_forum($fid, [
                'threads'           => "+{$c['num_threads']}",
                'unapprovedthreads' => "-{$c['num_threads']}",
                'posts'             => "+{$c['num_posts']}",
                'unapprovedposts'   => "-{$c['num_unapproved_posts']}",
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        foreach ($user_counters as $uid => $c) {
            $this->change_user($uid, [
                'postnum'   => "+{$c['num_posts']}",
                'threadnum' => "+{$c['num_threads']}",
            ]);
        }

        return true;
    }

    // ── delete_poll ───────────────────────────────────────────────────────────

    public function delete_poll(int $pid): bool
    {
        return $this->atomic(fn(): bool => $this->delete_poll_work($pid));
    }

    private function delete_poll_work(int $pid): bool
    {
        global $db;

        if ($pid <= 0) {
            return false;
        }

        $db->sql_query_prepared("DELETE FROM polls WHERE pid = ?", [$pid]);
        $db->sql_query_prepared("DELETE FROM pollvotes WHERE pid = ?", [$pid]);
        $db->sql_query_prepared("UPDATE threads SET poll = 0 WHERE poll = ?", [$pid]);

        return true;
    }

    // ── remove_thread_subscriptions ─────────────────────────────────────────────

    public function remove_thread_subscriptions(array|int $tids, bool $all = true, int $fid = 0): bool
    {
        return $this->atomic(fn(): bool => $this->remove_thread_subscriptions_work($tids, $all, $fid));
    }

    private function remove_thread_subscriptions_work(array|int $tids, bool $all, int $fid): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        if (!$all) {
            // Delete only subscriptions from users who no longer have permission to read the thread.
            if (!function_exists('get_parent_list')) {
                require_once INC_PATH . '/functions_parent_list.php';
            }
            $forum_parentlist = get_parent_list($fid);
            $query = $db->sql_query_prepared(
                "SELECT gid FROM forumpermissions WHERE fid IN ({$forum_parentlist}) AND (canview=0 OR canviewthreads=0)"
            );

            $groups = [];
            while ($query && ($group = $db->fetch_array($query))) {
                $groups[] = (int)$group['gid'];
            }

            if ($groups) {
                [$tid_ph, $tid_params] = $this->inClause($tids);
                [$grp_ph, $grp_params] = $this->inClause($groups);
                $db->sql_query_prepared("
                    DELETE s FROM threadsubscriptions s
                    INNER JOIN users u ON u.id = s.uid
                    WHERE s.tid IN ({$tid_ph}) AND u.usergroup IN ({$grp_ph})
                ", [...$tid_params, ...$grp_params]);
            }
        } else {
            // Delete all subscriptions of these threads
            [$ph, $params] = $this->inClause($tids);
            $db->sql_query_prepared("DELETE FROM threadsubscriptions WHERE tid IN ({$ph})", $params);
        }

        return true;
    }

    // ── close_threads ─────────────────────────────────────────────────────────

    public function close_threads(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        [$ph, $params] = $this->inClause($tids);
        $db->sql_query_prepared("UPDATE threads SET closed = 1 WHERE tid IN ({$ph}) AND closed NOT LIKE 'moved|%'", $params);

        return true;
    }

    // ── open_threads ──────────────────────────────────────────────────────────

    public function open_threads(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        [$ph, $params] = $this->inClause($tids);
        $db->sql_query_prepared("UPDATE threads SET closed = 0 WHERE tid IN ({$ph}) AND closed NOT LIKE 'moved|%'", $params);

        return true;
    }

    // ── stick_threads ─────────────────────────────────────────────────────────

    public function stick_threads(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        [$ph, $params] = $this->inClause($tids);
        $db->sql_query_prepared("UPDATE threads SET sticky = 1 WHERE tid IN ({$ph})", $params);

        return true;
    }

    // ── unstick_threads ───────────────────────────────────────────────────────

    public function unstick_threads(array|int $tids): bool
    {
        global $db;

        $tids = $this->normalizeIds($tids);
        if (empty($tids)) {
            return false;
        }

        [$ph, $params] = $this->inClause($tids);
        $db->sql_query_prepared("UPDATE threads SET sticky = 0 WHERE tid IN ({$ph})", $params);

        return true;
    }

    // ── remove_redirects ──────────────────────────────────────────────────────

    public function remove_redirects(int $tid): bool
    {
        return $this->atomic(fn(): bool => $this->remove_redirects_work($tid));
    }

    private function remove_redirects_work(int $tid): bool
    {
        global $db;

        if ($tid <= 0) {
            return false;
        }

        $query = $db->sql_query_prepared("SELECT tid FROM threads WHERE closed = ?", ["moved|{$tid}"]);
        while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
            $this->delete_thread((int)$redirect_tid);
        }

        return true;
    }

    // ── expire_thread ─────────────────────────────────────────────────────────

    public function expire_thread(int $tid, int $deletetime): bool
    {
        global $db;

        if ($tid <= 0) {
            return false;
        }

        $db->sql_query_prepared("UPDATE threads SET deletetime = ? WHERE tid = ?", [$deletetime, $tid]);

        return true;
    }

    // ── delete_thread ─────────────────────────────────────────────────────────

    /**
     * Reactions of posts that are deleted (include/functions_reactions.php). With $intoPid > 0 (merge)
     * they move to that post first; a reaction the user already has there is dropped.
     * Never breaks the deletion: skipped while reactions.sql is not installed.
     */
    private function delete_post_reactions(array $pids, int $intoPid = 0): void
    {
        global $db;
        $pids = array_values(array_filter(array_map('intval', $pids), static fn(int $p): bool => $p > 0));
        if (!$pids) return;
        // Закладки на эти посты: вместе с реакциями, по тем же правилам
        require_once INC_PATH . '/functions_post_bookmarks.php';
        pbm_posts_deleted($pids, $intoPid);

        $ph = implode(',', array_fill(0, count($pids), '?'));
        try {
            if ($intoPid > 0) {
                $db->sql_query_prepared("UPDATE IGNORE reactions SET item_id = ? WHERE type = 'post' AND item_id IN ({$ph})", [$intoPid, ...$pids]);
            }
            $db->sql_query_prepared("DELETE FROM reactions WHERE type = 'post' AND item_id IN ({$ph})", $pids);
        } catch (\Throwable $e) {
            error_log('moderation reactions: ' . $e->getMessage());
        }
    }

    /** История правок удаляемых постов. Без таблицы post_edits ничего не делает. */
    private function delete_post_edits(array $pids): void
    {
        global $db;
        $pids = array_values(array_filter(array_map('intval', $pids), static fn(int $p): bool => $p > 0));
        if (!$pids) return;
        $ph = implode(',', array_fill(0, count($pids), '?'));
        $db->sql_query_prepared("DELETE FROM post_edits WHERE pid IN ({$ph})", $pids, 1);
    }

    public function delete_thread(int $tid): bool
    {
        return $this->atomic(fn(): bool => $this->delete_thread_work($tid));
    }

    private function delete_thread_work(int $tid): bool
    {
        global $db, $kpscomment;

        // Заново из базы: тему мог уже удалить повторный клик
        $thread = get_thread($tid, true);
        if (!$thread) {
            return false;
        }

        $forum     = get_forum($thread['fid']);
        $userposts = [];
        $pids      = [];
        $is_draft  = (int)$thread['visible'] === self::DRAFT;
        $num_unapproved_posts = $num_approved_posts = 0;

        $query = $db->sql_query_prepared("SELECT pid, uid, visible FROM posts WHERE tid = ?", [$tid]);
        while ($query && ($post = $db->fetch_array($query))) {
            $pids[] = (int)$post['pid'];

            if ($is_draft || (int)$post['visible'] === self::DRAFT) {
                continue;
            }
            if ((int)$post['visible'] === 0 || (int)$thread['visible'] === 0) {
                ++$num_unapproved_posts;
            } else {
                ++$num_approved_posts;
                $userposts[$post['uid']]['kps_posts'] = ($userposts[$post['uid']]['kps_posts'] ?? 0) + 1;
                if ($forum['usepostcounts'] != 0) {
                    $userposts[$post['uid']]['num_posts'] = ($userposts[$post['uid']]['num_posts'] ?? 0) + 1;
                }
            }
        }

        // Тема-редирект (moved|), неодобренная тема и форум без счёта тем в threadnum не входили
        if ((int)$thread['visible'] === 1 && $forum['usethreadcounts'] != 0 && !$this->is_redirect($thread)) {
            $userposts[$thread['uid']]['num_threads'] = ($userposts[$thread['uid']]['num_threads'] ?? 0) + 1;
        }

        foreach ($userposts as $uid => $subtract) {
            // Бонусы снимаются за каждый одобренный пост, независимо от счёта постов форума
            if (!empty($subtract['kps_posts'])) {
                kps('-', $kpscomment * $subtract['kps_posts'], (int)$uid);
            }

            $update = [];
            if (isset($subtract['num_posts'])) {
                $update['postnum'] = "-{$subtract['num_posts']}";
            }
            if (isset($subtract['num_threads'])) {
                $update['threadnum'] = "-{$subtract['num_threads']}";
            }
            if (!empty($update)) {
                $this->change_user($uid, $update);
            }
        }

        if (!empty($pids)) {
            $this->delete_post_reactions($pids);
            $this->delete_post_edits($pids);
            [$ph, $params] = $this->inClause($pids);
            $db->sql_query_prepared("DELETE FROM posts WHERE pid IN ({$ph})", $params);
            $this->delete_post_files($pids);
        }

        // Delete thread ratings
        $db->sql_query_prepared("DELETE FROM threadratings WHERE tid = ?", [$tid]);

        $db->sql_query_prepared("DELETE FROM threads WHERE tid = ?", [$tid]);
        $db->sql_query_prepared("DELETE FROM threadsubscriptions WHERE tid = ?", [$tid]);
        $db->sql_query_prepared("DELETE FROM polls WHERE tid = ?", [$tid]);
        $db->sql_query_prepared("DELETE FROM pollvotes WHERE pid = ?", [$thread['poll']]);
        $db->sql_query_prepared("DELETE FROM threadsread WHERE tid = ?", [$tid]);
        $db->sql_query_prepared("DELETE FROM reports WHERE type = 'forumpost' AND thread_id = ?", [$tid]);

        // Delete redirect threads
        $query = $db->sql_query_prepared("SELECT tid FROM threads WHERE closed = ?", ["moved|{$tid}"]);
        while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
            $this->delete_thread((int)$redirect_tid);
        }

        if ($is_draft) {
            return true;
        }

        $updated_counters = [
            'posts'           => "-{$num_approved_posts}",
            'unapprovedposts' => "-{$num_unapproved_posts}",
        ];

        match ((int)$thread['visible']) {
            1       => $updated_counters['threads']           = -1,
            default => $updated_counters['unapprovedthreads'] = -1,
        };

        // Редирект числится в форуме как один пост
        if ($this->is_redirect($thread)) {
            if ((int)$thread['visible'] === 1) {
                $updated_counters['posts'] = -1;
            } else {
                $updated_counters['unapprovedposts'] = -1;
            }
        }

        $this->change_forum($thread['fid'], $updated_counters);
        $this->refresh_forum_last_post((int)$thread['fid']);

        return true;
    }

    // ── delete_post ───────────────────────────────────────────────────────────

    public function delete_post(int $pid): bool
    {
        return $this->atomic(fn(): bool => $this->delete_post_work($pid));
    }

    private function delete_post_work(int $pid): bool
    {
        global $db, $kpscomment;

        $query = $db->sql_query_prepared("
            SELECT p.pid, p.uid, p.fid, p.tid, p.visible, t.visible AS threadvisible
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            WHERE p.pid = ?
        ", [$pid]);
        $post = $query ? $db->fetch_array($query) : null;
        if (!$post) {
            return false;
        }

        $is_draft = (int)$post['visible'] === self::DRAFT;

        // Неодобренный пост (или пост в неодобренной теме) в postnum не входил
        $post_counted = (int)$post['visible'] === 1 && (int)$post['threadvisible'] === 1;
        $forum        = get_forum($post['fid']);
        if ($post_counted && $forum['usepostcounts'] != 0) {
            $this->change_user($post['uid'], ['postnum' => '-1']);
        }

        // Бонус даётся только за одобренный пост — только за такой и снимается (как в delete_thread)
        if ($post_counted) {
            kps('-', $kpscomment, (int)$post['uid']);
        }

        $this->delete_post_reactions([$pid]);
        $this->delete_post_edits([$pid]);
        // Был лучшим ответом: тема снова без решения
        $db->sql_query_prepared("UPDATE threads SET solved_pid = 0 WHERE tid = ? AND solved_pid = ?", [(int)$post['tid'], $pid], 1);
        $db->sql_query_prepared("DELETE FROM posts WHERE pid = ?", [$pid]);
        $db->sql_query_prepared("DELETE FROM reports WHERE type = 'forumpost' AND reported_id = ?", [$pid]);

        $visible_attachments = $db->sql_query_prepared("SELECT COUNT(aid) AS num FROM attachments WHERE pid = ? AND visible = 1", [$pid]);
        $num_attachments     = $visible_attachments ? (int)$db->fetch_field($visible_attachments, 'num') : 0;
        $this->delete_post_files([$pid]);
        if ($num_attachments > 0 && !$is_draft) {
            $this->change_thread((int)$post['tid'], ['attachmentcount' => "-{$num_attachments}"]);
        }

        if ($is_draft) {
            return true;
        }

        // Неодобренный пост считался в unapprovedposts, а не в replies/posts
        $this->change_thread((int)$post['tid'], (int)$post['visible'] === 1
            ? ['replies' => '-1']
            : ['unapprovedposts' => '-1']);
        $this->refresh_last_post((int)$post['tid']);

        $this->change_forum($post['fid'], $post_counted
            ? ['posts' => '-1']
            : ['unapprovedposts' => '-1']);
        $this->refresh_forum_last_post((int)$post['fid']);

        return true;
    }

    // ── merge_posts ───────────────────────────────────────────────────────────

    public function merge_posts(array $pids = [], int $tid = 0, string $sep = 'new_line'): int|false
    {
        return $this->atomic(fn(): int|false => $this->merge_posts_work($pids, $tid, $sep));
    }

    private function merge_posts_work(array $pids, int $tid, string $sep): int|false
    {
        global $db;

        $pids = $this->normalizeIds($pids);
        if (empty($pids) || count($pids) < 2) {
            return false;
        }

        $first   = true;
        $message = '';
        $masterpid = $mastertid = $fid = $visible = 0;

        $thread_counters = [];
        $forum_counters  = [];
        $user_counters   = [];

        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("
            SELECT p.pid, p.uid, p.fid, p.tid, p.visible, p.message,
                   t.visible AS threadvisible, t.replies AS threadreplies,
                   t.firstpost AS threadfirstpost, COUNT(a.aid) AS attachmentcount
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            LEFT JOIN attachments a ON a.pid = p.pid AND a.visible = 1
            WHERE p.pid IN ({$ph}) AND p.visible != ?
            GROUP BY p.pid
            ORDER BY p.dateline ASC, p.pid ASC
        ", [...$params, self::DRAFT]);

        $pids = [];
        while ($query && ($post = $db->fetch_array($query))) {
            $pids[] = (int)$post['pid'];
            $thread_counters[$post['tid']] ??= ['replies' => 0, 'unapprovedposts' => 0, 'attachmentcount' => 0];

            if ($first) {
                $masterpid = $post['pid'];
                $message   = $post['message'];
                $fid       = $post['fid'];
                $mastertid = $post['tid'];
                $visible   = $post['visible'];
                $first     = false;
            } else {
                $message .= $sep === 'new_line' ? "\n\n{$post['message']}" : "[hr]{$post['message']}";

                $forum_counters[$post['fid']] ??= ['num_posts' => 0, 'unapprovedposts' => 0];

                if ((int)$post['visible'] === 1) {
                    --$thread_counters[$post['tid']]['replies'];
                    $user_counters[$post['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                    $post_forum = get_forum($post['fid']);

                    if ($post_forum['usepostcounts'] != 0 && (int)$post['threadvisible'] === 1) {
                        --$user_counters[$post['uid']]['num_posts'];
                    }
                    if ((int)$post['threadfirstpost'] === (int)$post['pid'] && $post_forum['usethreadcounts'] != 0 && (int)$post['threadvisible'] === 1) {
                        --$user_counters[$post['uid']]['num_threads'];
                    }
                    $thread_counters[$post['tid']]['attachmentcount'] -= $post['attachmentcount'];
                } else {
                    --$thread_counters[$post['tid']]['unapprovedposts'];
                }

                if ((int)$post['threadvisible'] === 1 && (int)$post['visible'] === 1) {
                    --$forum_counters[$post['fid']]['num_posts'];
                } else {
                    --$forum_counters[$post['fid']]['unapprovedposts'];
                }

                if ((int)$visible === 1) {
                    $thread_counters[$mastertid]['attachmentcount'] += $post['attachmentcount'];
                }
            }
        }

        // Меньше двух настоящих постов (остальные уже удалены или черновики) — объединять нечего
        if (count($pids) < 2) {
            return false;
        }

        $db->sql_query_prepared("UPDATE posts SET message = ? WHERE pid = ?", [$message, $masterpid]);

        // Reactions of the merged posts move to the master post (a duplicate of the same person is dropped)
        $this->delete_post_reactions(array_diff(array_map('intval', $pids), [(int)$masterpid]), (int)$masterpid);
        $merged = array_values(array_diff(array_map('intval', $pids), [(int)$masterpid]));
        $this->delete_post_edits($merged);

        // Лучший ответ вошёл в объединённый пост: отметка переходит на него (кроме первого поста темы и чужой темы)
        [$tid_ph, $tid_params] = $this->inClause(array_map('intval', array_keys($thread_counters)));
        [$pid_ph, $pid_params] = $this->inClause($merged);
        $db->sql_query_prepared(
            "UPDATE threads SET solved_pid = IF(tid = ? AND firstpost <> ?, ?, 0) WHERE tid IN ({$tid_ph}) AND solved_pid IN ({$pid_ph})",
            [(int)$mastertid, (int)$masterpid, (int)$masterpid, ...$tid_params, ...$pid_params],
            1
        );

        [$ph, $params] = $this->inClause($pids);
        $db->sql_query_prepared("DELETE FROM posts WHERE pid IN ({$ph}) AND pid != ?", [...$params, $masterpid]);

        [$ph, $params] = $this->inClause($pids);
        $db->sql_query_prepared("UPDATE attachments SET pid = ? WHERE pid IN ({$ph})", [$masterpid, ...$params]);
        $db->sql_query_prepared("UPDATE comment_files SET post_id = ? WHERE post_id IN ({$ph})", [$masterpid, ...$params]);

        // Жалобы переходят на объединённый пост, иначе они указывали бы на удалённый
        $db->sql_query_prepared(
            "UPDATE reports SET reported_id = ?, thread_id = ?, forum_id = ? WHERE type = 'forumpost' AND reported_id IN ({$ph})",
            [$masterpid, $mastertid, $fid, ...$params]
        );

        // Fix firstpost if needed
        $emptied = [];
        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("SELECT tid, uid, fid, visible FROM threads WHERE firstpost IN ({$ph}) AND firstpost != ?", [...$params, $masterpid]);
        while ($query && ($thread = $db->fetch_array($query))) {
            $q2 = $db->sql_query_prepared(
                "SELECT pid, uid, visible FROM posts WHERE tid = ? AND visible != ? ORDER BY dateline, pid LIMIT 1",
                [$thread['tid'], self::DRAFT]
            );
            $new_firstpost = $q2 ? $db->fetch_array($q2) : null;
            $thread_forum  = get_forum($thread['fid']);
            $counts_thread = $thread_forum['usethreadcounts'] != 0 && (int)$thread['visible'] === 1;

            if (!$new_firstpost) {
                // Все посты этой темы ушли в другую. Тему в threadnum выше уже вычли, а delete_thread() вычтет сам
                if ($counts_thread) {
                    $user_counters[$thread['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                    ++$user_counters[$thread['uid']]['num_threads'];
                }
                $emptied[] = (int)$thread['tid'];
                continue;
            }

            if ((int)$thread['visible'] !== (int)$new_firstpost['visible']) {
                $db->sql_query_prepared("UPDATE posts SET visible = ? WHERE pid = ?", [$thread['visible'], $new_firstpost['pid']]);
                $thread_counters[$thread['tid']] ??= ['replies' => 0, 'unapprovedposts' => 0, 'attachmentcount' => 0];
                // Пост переходит из своего счётчика в счётчик видимости темы
                if ((int)$new_firstpost['visible'] === 1) {
                    --$thread_counters[$thread['tid']]['replies'];
                } else {
                    --$thread_counters[$thread['tid']]['unapprovedposts'];
                }
                if ((int)$thread['visible'] === 1) {
                    ++$thread_counters[$thread['tid']]['replies'];
                    // Пост стал одобренным в одобренной теме: теперь он считается и в форуме, и у автора
                    $forum_counters[$thread['fid']] ??= ['num_posts' => 0, 'unapprovedposts' => 0];
                    ++$forum_counters[$thread['fid']]['num_posts'];
                    --$forum_counters[$thread['fid']]['unapprovedposts'];
                    if ($thread_forum['usepostcounts'] != 0) {
                        $user_counters[$new_firstpost['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                        ++$user_counters[$new_firstpost['uid']]['num_posts'];
                    }
                } else {
                    ++$thread_counters[$thread['tid']]['unapprovedposts'];
                }
            }

            // Выше тему вычли у прежнего автора; тот же человек или другой — возвращаем автору нового первого поста
            if ($counts_thread) {
                $user_counters[$new_firstpost['uid']] ??= ['num_posts' => 0, 'num_threads' => 0];
                ++$user_counters[$new_firstpost['uid']]['num_threads'];
            }

            $this->refresh_first_post($thread['tid']);
        }

        foreach ($thread_counters as $tid => $c) {
            $this->change_thread($tid, [
                'replies'         => $this->signed($c['replies']),
                'unapprovedposts' => $this->signed($c['unapprovedposts'] ?? 0),
                'attachmentcount' => $this->signed($c['attachmentcount']),
            ]);
            $this->refresh_last_post($tid);
        }

        foreach ($forum_counters as $fid => $c) {
            $this->change_forum($fid, [
                'posts'           => $this->signed($c['num_posts']),
                'unapprovedposts' => $this->signed($c['unapprovedposts']),
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        foreach ($user_counters as $uid => $c) {
            $this->change_user($uid, [
                'postnum'   => "+{$c['num_posts']}",
                'threadnum' => "+{$c['num_threads']}",
            ]);
        }

        foreach ($emptied as $empty_tid) {
            $this->move_drafts($empty_tid, (int)$mastertid);
            $this->delete_thread($empty_tid);
        }

        return (int)$masterpid;
    }

    /** Черновики ответов из опустевшей темы: переходят вместе с её постами, чтобы не пропасть. */
    private function move_drafts(int $from_tid, int $to_tid): void
    {
        global $db;

        $to = get_thread($to_tid, true);
        if ($to) {
            $db->sql_query_prepared(
                "UPDATE posts SET tid = ?, fid = ?, replyto = 0 WHERE tid = ? AND visible = ?",
                [$to_tid, (int)$to['fid'], $from_tid, self::DRAFT]
            );
        }
    }

    // ── merge_threads ─────────────────────────────────────────────────────────
    // Порт стоковой без мягкого удаления: опрос, тема, рейтинг,
    // счётчики темы/форумов/пользователей, синхронизация первого поста.

    public function merge_threads(int $mergetid, int $tid, string $subject): bool
    {
        return $this->atomic(fn(): bool => $this->merge_threads_work($mergetid, $tid, $subject));
    }

    private function merge_threads_work(int $mergetid, int $tid, string $subject): bool
    {
        global $db, $cache;

        // Заново из базы: темы могли измениться, пока ждали блокировку
        $mergethread = $this->real_thread($mergetid);
        $thread      = $this->real_thread($tid);
        // Тема сама с собой: ниже delete_thread() удалил бы её вместе с постами
        if (!$mergethread || !$thread || (int)$mergethread['tid'] === (int)$thread['tid']) {
            return false;
        }
        $mergetid = (int)$mergethread['tid'];
        $tid      = (int)$thread['tid'];

        $forum_cache = $cache->read('forums');
        $t_postcount   = (int)($forum_cache[$thread['fid']]['usepostcounts'] ?? 1) === 1;
        $m_postcount   = (int)($forum_cache[$mergethread['fid']]['usepostcounts'] ?? 1) === 1;
        $t_threadcount = (int)($forum_cache[$thread['fid']]['usethreadcounts'] ?? 1) === 1;
        $t_visible     = (int)$thread['visible'] === 1;
        $m_visible     = (int)$mergethread['visible'] === 1;

        // ── Опрос: переносим, если у целевой темы его нет; иначе лишний удаляем ──
        if (!$thread['poll'] && $mergethread['poll']) {
            $db->sql_query_prepared("UPDATE polls SET tid = ? WHERE tid = ?", [$tid, $mergetid]);
            $db->sql_query_prepared("UPDATE threads SET poll = ? WHERE tid = ?", [(int)$mergethread['poll'], $tid]);
            // Отвязываем опрос от старой темы, иначе delete_thread() ниже удалит его голоса
            $db->sql_query_prepared("UPDATE threads SET poll = 0 WHERE tid = ?", [$mergetid]);
        } elseif ($mergethread['poll']) {
            $db->sql_query_prepared("DELETE FROM polls WHERE pid = ?", [(int)$mergethread['poll']]);
            $db->sql_query_prepared("DELETE FROM pollvotes WHERE pid = ?", [(int)$mergethread['poll']]);
            $db->sql_query_prepared("UPDATE threads SET poll = 0 WHERE tid = ?", [$mergetid]);
        }

        // ── postnum: одобренные посты присоединяемой темы ──
        // Пост учитывался, если его тема была одобрена и форум считает посты;
        // после слияния — по тем же условиям для целевой темы.
        $user_posts   = [];
        $was_counted  = $m_visible && $m_postcount;
        $will_counted = $t_visible && $t_postcount;
        if ($was_counted !== $will_counted) {
            $delta = $will_counted ? 1 : -1;
            $query = $db->sql_query_prepared(
                "SELECT uid, COUNT(pid) AS postnum FROM posts WHERE tid = ? AND visible = 1 AND uid > 0 GROUP BY uid",
                [$mergetid]
            );
            while ($query && ($post = $db->fetch_array($query))) {
                $user_posts[$post['uid']]['postnum'] = ($user_posts[$post['uid']]['postnum'] ?? 0) + $delta * (int)$post['postnum'];
            }
        }

        // ── Переносим посты, редиректы и жалобы ──
        $db->sql_query_prepared(
            "UPDATE posts SET tid = ?, fid = ?, replyto = 0 WHERE tid = ?",
            [$tid, $thread['fid'], $mergetid]
        );
        $db->sql_query_prepared("UPDATE threads SET closed = ? WHERE closed = ?", ["moved|{$tid}", "moved|{$mergetid}"]);
        // delete_thread() удаляет жалобы по thread_id — переносим их вместе с постами
        $db->sql_query_prepared(
            "UPDATE reports SET thread_id = ?, forum_id = ? WHERE type = 'forumpost' AND thread_id = ?",
            [$tid, $thread['fid'], $mergetid]
        );

        // ── Рейтинг: переносим оценки тех, кто ещё не оценивал целевую тему, и пересчитываем ──
        $db->sql_query_prepared(
            "UPDATE threadratings SET tid = ?
             WHERE tid = ? AND user_id NOT IN (
                 SELECT user_id FROM (SELECT user_id FROM threadratings WHERE tid = ?) AS existing
             )",
            [$tid, $mergetid, $tid]
        );
        $query   = $db->sql_query_prepared(
            "SELECT COUNT(*) AS num, COALESCE(SUM(rating), 0) AS total FROM threadratings WHERE tid = ?",
            [$tid]
        );
        $ratings = $query ? $db->fetch_array($query) : ['num' => 0, 'total' => 0];

        $db->sql_query_prepared(
            "UPDATE threads SET subject = ?, numratings = ?, totalratings = ? WHERE tid = ?",
            [$subject, (int)$ratings['num'], (int)$ratings['total'], $tid]
        );

        // ── Подписки ──
        $subscriptions = [];
        $query = $db->sql_query_prepared(
            "SELECT tid, uid FROM threadsubscriptions WHERE tid = ? OR tid = ?",
            [$mergetid, $tid]
        );
        while ($query && ($sub = $db->fetch_array($query))) {
            $subscriptions[(int)$sub['tid']][] = (int)$sub['uid'];
        }
        if (!empty($subscriptions[$mergetid])) {
            $update_users = array_values(array_filter(
                $subscriptions[$mergetid],
                fn(int $user) => !isset($subscriptions[$tid]) || !in_array($user, $subscriptions[$tid], true)
            ));
            if (!empty($update_users)) {
                [$ph, $params] = $this->inClause($update_users);
                $db->sql_query_prepared(
                    "UPDATE threadsubscriptions SET tid = ? WHERE tid = ? AND uid IN ({$ph})",
                    [$tid, $mergetid, ...$params]
                );
            }
        }
        $db->sql_query_prepared("DELETE FROM threadsubscriptions WHERE tid = ?", [$mergetid]);

        // Сбрасываем кеш get_thread(): опрос уже отвязан, delete_thread() должен это видеть
        get_thread($mergetid, true);
        $this->delete_thread($mergetid);

        // ── Счётчики присоединённых постов (с бывшим первым постом) ──
        // В одобренной теме первый пост — в replies, в неодобренной — в unapprovedposts
        $pre_replies    = (int)$mergethread['replies']         + ($m_visible ? 1 : 0);
        $pre_unapproved = (int)$mergethread['unapprovedposts'] + ($m_visible ? 0 : 1);
        $post_replies    = $pre_replies;
        $post_unapproved = $pre_unapproved;

        // ── Первый пост целевой темы мог смениться (присоединённая тема старше) ──
        $query = $db->sql_query_prepared(
            "SELECT pid, uid, visible FROM posts WHERE tid = ? AND visible != ? ORDER BY dateline, pid LIMIT 1",
            [$tid, self::DRAFT]
        );
        $new_firstpost = $query ? $db->fetch_array($query) : null;

        if ($new_firstpost) {
            if ((int)$thread['visible'] !== (int)$new_firstpost['visible']) {
                // Видимость первого поста приводим к видимости темы
                $db->sql_query_prepared("UPDATE posts SET visible = ? WHERE pid = ?", [(int)$thread['visible'], (int)$new_firstpost['pid']]);

                if ((int)$new_firstpost['visible'] === 1) {
                    --$post_replies;
                    ++$post_unapproved;
                } else {
                    --$post_unapproved;
                    ++$post_replies;
                    // Пост стал одобренным в одобренной теме — теперь он учитывается в postnum
                    if ($will_counted && (int)$new_firstpost['uid'] > 0) {
                        $user_posts[$new_firstpost['uid']]['postnum'] = ($user_posts[$new_firstpost['uid']]['postnum'] ?? 0) + 1;
                    }
                }
            }

            if ((int)$new_firstpost['pid'] !== (int)$thread['firstpost']) {
                $this->refresh_first_post($tid);

                // Автор темы сменился — переносим ему тему в threadnum
                if ((int)$thread['uid'] !== (int)$new_firstpost['uid'] && $t_visible && $t_threadcount) {
                    $user_posts[$thread['uid']]['threadnum']        = ($user_posts[$thread['uid']]['threadnum'] ?? 0) - 1;
                    $user_posts[$new_firstpost['uid']]['threadnum'] = ($user_posts[$new_firstpost['uid']]['threadnum'] ?? 0) + 1;
                }
            }

            // Присоединённые посты считаем ответами на первый пост
            $db->sql_query_prepared(
                "UPDATE posts SET replyto = ? WHERE tid = ? AND replyto = 0 AND pid != ?",
                [(int)$new_firstpost['pid'], $tid, (int)$new_firstpost['pid']]
            );
        }

        // ── Счётчики форумов ──
        // Из старого форума уходят посты в старом состоянии, в целевой приходят в новом.
        // В неодобренной теме все её посты числятся в unapprovedposts форума.
        $forum_delta = [];
        $mfid = (int)$mergethread['fid'];
        $tfid = (int)$thread['fid'];
        foreach ([$mfid, $tfid] as $f) {
            $forum_delta[$f] ??= ['posts' => 0, 'unapprovedposts' => 0];
        }
        if ($m_visible) {
            $forum_delta[$mfid]['posts']           -= $pre_replies;
            $forum_delta[$mfid]['unapprovedposts'] -= $pre_unapproved;
        } else {
            $forum_delta[$mfid]['unapprovedposts'] -= $pre_replies + $pre_unapproved;
        }
        if ($t_visible) {
            $forum_delta[$tfid]['posts']           += $post_replies;
            $forum_delta[$tfid]['unapprovedposts'] += $post_unapproved;
        } else {
            $forum_delta[$tfid]['unapprovedposts'] += $post_replies + $post_unapproved;
        }
        foreach ($forum_delta as $f => $d) {
            if ($d['posts'] !== 0 || $d['unapprovedposts'] !== 0) {
                $this->change_forum($f, [
                    'posts'           => $this->signed($d['posts']),
                    'unapprovedposts' => $this->signed($d['unapprovedposts']),
                ]);
            }
        }
        if ($mfid !== $tfid) {
            $this->refresh_forum_last_post($mfid);
        }

        // ── Счётчики пользователей ──
        foreach ($user_posts as $uid => $counters) {
            $update = [];
            foreach ($counters as $key => $val) {
                if ($val !== 0) {
                    $update[$key] = $this->signed($val);
                }
            }
            if (!empty($update)) {
                $this->change_user($uid, $update);
            }
        }

        // ── Счётчики целевой темы ──
        $this->change_thread($tid, [
            'replies'         => $this->signed($post_replies),
            'unapprovedposts' => $this->signed($post_unapproved),
            'attachmentcount' => $this->signed((int)$mergethread['attachmentcount']),
        ]);
        $this->refresh_last_post($tid);
        $this->refresh_forum_last_post($tfid);

        return true;
    }

    // ── move_thread ───────────────────────────────────────────────────────────

    public function move_thread(int $tid, int $new_fid, string $method = 'redirect', int $redirect_expire = 0): int|false
    {
        return $this->atomic(fn(): int|false => $this->move_thread_work($tid, $new_fid, $method, $redirect_expire));
    }

    private function move_thread_work(int $tid, int $new_fid, string $method, int $redirect_expire): int|false
    {
        global $db;

        $thread   = get_thread($tid, true);
        $newforum = get_forum($new_fid);

        if (!$thread || !$newforum || (int)$thread['visible'] === self::DRAFT) {
            return false;
        }
        // Редирект переносится как есть: оставлять редирект на редирект или копировать его незачем
        if ($this->is_redirect($thread)) {
            if ($method === 'copy') {
                return $tid;
            }
            $method = 'move';
        }

        $fid   = $thread['fid'];
        $forum = get_forum($fid);

        // Повторный клик: тема уже в этом форуме
        if ($method !== 'copy' && (int)$fid === $new_fid) {
            return $tid;
        }

        $num_threads = $num_unapproved_threads = $num_posts = $num_unapproved_posts = 0;

        // В одобренной теме неодобренные посты считаются отдельно; в неодобренной — все посты неодобренные
        match ((int)$thread['visible']) {
            1       => [$num_threads, $num_posts, $num_unapproved_posts] = [1, $thread['replies'] + 1, (int)$thread['unapprovedposts']],
            default => [$num_unapproved_threads, $num_unapproved_posts] = [1, $thread['replies'] + $thread['unapprovedposts'] + 1],
        };

        $newtid = null;

        switch ($method) {
            case 'redirect':
                // Delete existing redirects to the same destination
                $query = $db->sql_query_prepared(
                    "SELECT tid FROM threads WHERE closed = ? AND fid = ?",
                    ["moved|{$tid}", $new_fid]
                );
                while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
                    $this->delete_thread((int)$redirect_tid);
                }

                $db->sql_query_prepared("UPDATE threads SET fid = ? WHERE tid = ?", [$new_fid, $tid]);
                $db->sql_query_prepared("UPDATE posts SET fid = ? WHERE tid = ?", [$new_fid, $tid]);

                $redirect_columns = ['fid', 'subject', 'uid', 'username', 'dateline', 'lastpost', 'lastposteruid', 'lastposter', 'views', 'replies', 'closed', 'sticky', 'visible'];
                $redirect_values  = [
                    $thread['fid'], $thread['subject'], $thread['uid'], $thread['username'],
                    $thread['dateline'], $thread['lastpost'], $thread['lastposteruid'], $thread['lastposter'],
                    0, 0, "moved|{$tid}", $thread['sticky'], (int)$thread['visible'],
                ];

                if (isset($thread['prefix'])) {   // метка темы; колонки нет, пока не запущен sql/thread_labels.sql
                    $redirect_columns[] = 'prefix';
                    $redirect_values[]  = (int)$thread['prefix'];
                }

                $placeholders = implode(',', array_fill(0, count($redirect_columns), '?'));
                $db->sql_query_prepared(
                    "INSERT INTO threads (`" . implode('`,`', $redirect_columns) . "`) VALUES ({$placeholders})",
                    $redirect_values
                );
                $redirect_tid = (int)$db->insert_id();

                if ($redirect_expire) {
                    $this->expire_thread((int)$redirect_tid, $redirect_expire);
                }
                break;

            case 'copy':
                $copy_columns = ['fid', 'subject', 'uid', 'username', 'dateline', 'firstpost', 'lastpost', 'lastposteruid', 'lastposter', 'views', 'replies', 'unapprovedposts', 'closed', 'sticky', 'visible', 'attachmentcount'];
                $copy_values  = [
                    $new_fid, $thread['subject'], $thread['uid'], $thread['username'], $thread['dateline'],
                    0, $thread['lastpost'], $thread['lastposteruid'], $thread['lastposter'],
                    $thread['views'], $thread['replies'], (int)$thread['unapprovedposts'], $thread['closed'], $thread['sticky'],
                    (int)$thread['visible'], $thread['attachmentcount'],
                ];
                if (isset($thread['prefix'])) {
                    $copy_columns[] = 'prefix';
                    $copy_values[]  = (int)$thread['prefix'];
                }
                $placeholders = implode(',', array_fill(0, count($copy_columns), '?'));
                $db->sql_query_prepared(
                    "INSERT INTO threads (`" . implode('`,`', $copy_columns) . "`) VALUES ({$placeholders})",
                    $copy_values
                );
                $newtid = (int)$db->insert_id();

                $q    = $thread['poll'] != 0 ? $db->sql_query_prepared("SELECT * FROM polls WHERE tid = ?", [$thread['tid']]) : null;
                $poll = $q ? $db->fetch_array($q) : null;
                if ($poll) {
                    $db->sql_query_prepared(
                        "INSERT INTO polls (`tid`,`question`,`dateline`,`options`,`votes`,`numoptions`,`numvotes`,`timeout`,`closed`,`multiple`,`public`) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                        [$newtid, $poll['question'], $poll['dateline'], $poll['options'], $poll['votes'], $poll['numoptions'], $poll['numvotes'], $poll['timeout'], $poll['closed'], $poll['multiple'], $poll['public']]
                    );
                    $new_pid = (int)$db->insert_id();

                    $q2 = $db->sql_query_prepared("SELECT * FROM pollvotes WHERE pid = ?", [$poll['pid']]);
                    while ($q2 && ($pv = $db->fetch_array($q2))) {
                        $db->sql_query_prepared(
                            "INSERT INTO pollvotes (`pid`,`uid`,`voteoption`,`dateline`) VALUES (?,?,?,?)",
                            [$new_pid, $pv['uid'], $pv['voteoption'], $pv['dateline']]
                        );
                    }
                    $db->sql_query_prepared("UPDATE threads SET poll = ? WHERE tid = ?", [$new_pid, $newtid]);
                }

                $q = $db->sql_query_prepared("SELECT * FROM posts WHERE tid = ? AND visible != ? ORDER BY dateline, pid", [$thread['tid'], self::DRAFT]);   // чужие черновики не копируем
                while ($q && ($post = $db->fetch_array($q))) {
                    $db->sql_query_prepared(
                        "INSERT INTO posts (`tid`,`fid`,`subject`,`uid`,`username`,`dateline`,`ipaddress`,`edituid`,`edittime`,`visible`,`message`) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                        [$newtid, $new_fid, $post['subject'], $post['uid'], $post['username'], $post['dateline'], $post['ipaddress'], $post['edituid'], $post['edittime'], $post['visible'], $post['message']]
                    );
                    $new_pid = (int)$db->insert_id();

                    if ((int)$thread['firstpost'] === (int)$post['pid']) {
                        $db->sql_query_prepared("UPDATE threads SET firstpost = ? WHERE tid = ?", [$new_pid, $newtid]);
                    }

                    $q2 = $db->sql_query_prepared("SELECT * FROM attachments WHERE pid = ?", [$post['pid']]);
                    while ($q2 && ($att = $db->fetch_array($q2))) {
                        $db->sql_query_prepared(
                            "INSERT INTO attachments (`pid`,`uid`,`filename`,`filetype`,`filesize`,`attachname`,`downloads`,`dateuploaded`,`visible`,`thumbnail`) VALUES (?,?,?,?,?,?,?,?,?,?)",
                            [$new_pid, $att['uid'], $att['filename'], $att['filetype'], $att['filesize'], $att['attachname'], $att['downloads'], $att['dateuploaded'], $att['visible'], $att['thumbnail']]
                        );
                        $new_aid = (int)$db->insert_id();
                        $post['message'] = str_replace("[attachment={$att['aid']}]", "[attachment={$new_aid}]", $post['message']);
                    }

                    // Картинки из текста: копия ссылается на те же файлы, см. after_commit()
                    $db->sql_query_prepared(
                        "INSERT INTO comment_files (`post_id`,`user_id`,`file_name`,`file_path`,`file_url`,`file_type`,`file_size`,`uploaded_at`)
                         SELECT ?, `user_id`,`file_name`,`file_path`,`file_url`,`file_type`,`file_size`,`uploaded_at` FROM comment_files WHERE post_id = ?",
                        [$new_pid, $post['pid']]
                    );

                    if (str_contains($post['message'], '[attachment=')) {
                        $db->sql_query_prepared("UPDATE posts SET message = ? WHERE pid = ?", [$post['message'], $new_pid]);
                    }
                }

                update_thread_data($newtid);
                break;

            default: // plain move
                $db->sql_query_prepared("UPDATE threads SET fid = ? WHERE tid = ?", [$new_fid, $tid]);
                $db->sql_query_prepared("UPDATE posts SET fid = ? WHERE tid = ?", [$new_fid, $tid]);

                // Тема вернулась в форум, где лежит её редирект, — редирект больше не нужен
                $query = $db->sql_query_prepared(
                    "SELECT tid FROM threads WHERE closed = ? AND fid = ?",
                    ["moved|{$tid}", $new_fid]
                );
                while ($query && ($redirect_tid = $db->fetch_field($query, 'tid'))) {
                    $this->delete_thread((int)$redirect_tid);
                }
                break;
        }

        // Update user post/thread counts if forum counting settings differ
        $query = $db->sql_query_prepared("
            SELECT COUNT(p.pid) AS posts, u.id
            FROM posts p
            LEFT JOIN users u ON u.id = p.uid
            WHERE p.tid = ? AND p.visible = 1
            GROUP BY u.id
            ORDER BY posts DESC
        ", [$tid]);
        while ($query && ($posters = $db->fetch_array($query))) {
            $pcount = 0;
            if ($forum['usepostcounts'] == 1 && $method !== 'copy' && $newforum['usepostcounts'] == 0 && (int)$thread['visible'] === 1) {
                $pcount -= $posters['posts'];
            }
            if (($forum['usepostcounts'] == 0 || $method === 'copy') && $newforum['usepostcounts'] == 1 && (int)$thread['visible'] === 1) {
                $pcount += $posters['posts'];
            }
            if ($pcount > 0) {
                $this->change_user($posters['id'], ['postnum' => "+{$pcount}"]);
            } elseif ($pcount < 0) {
                $this->change_user($posters['id'], ['postnum' => (string)$pcount]);
            }
        }

        if ($this->is_redirect($thread)) {
            // Редирект в threadnum не входит
        } elseif ($forum['usethreadcounts'] == 1 && $method !== 'copy' && $newforum['usethreadcounts'] == 0 && (int)$thread['visible'] === 1) {
            $this->change_user($thread['uid'], ['threadnum' => '-1']);
        } elseif (($forum['usethreadcounts'] == 0 || $method === 'copy') && $newforum['usethreadcounts'] == 1 && (int)$thread['visible'] === 1) {
            $this->change_user($thread['uid'], ['threadnum' => '+1']);
        }

        $this->change_forum($new_fid, [
            'threads'           => "+{$num_threads}",
            'unapprovedthreads' => "+{$num_unapproved_threads}",
            'posts'             => "+{$num_posts}",
            'unapprovedposts'   => "+{$num_unapproved_posts}",
        ]);
        $this->refresh_forum_last_post((int)$new_fid);

        if ($method !== 'copy') {
            if ($method === 'redirect') {
                match ((int)$thread['visible']) {
                    0       => [$num_unapproved_threads--, $num_unapproved_posts--],
                    default => [$num_threads--, $num_posts--],
                };
            }
            $this->change_forum($fid, [
                'threads'           => "-{$num_threads}",
                'unapprovedthreads' => "-{$num_unapproved_threads}",
                'posts'             => "-{$num_posts}",
                'unapprovedposts'   => "-{$num_unapproved_posts}",
            ]);
            $this->refresh_forum_last_post((int)$fid);
        }

        if ($newtid !== null) {
            return $newtid;
        }

        $db->sql_query_prepared("UPDATE reports SET forum_id = ? WHERE type = 'forumpost' AND thread_id = ?", [$new_fid, $tid]);

        // Remove thread subscriptions for the users who no longer have permission to view the thread
        $this->remove_thread_subscriptions($tid, false, $new_fid);

        return $tid;
    }

    // ── split_posts ───────────────────────────────────────────────────────────
    // Порт стоковой без мягкого удаления: счётчики тем, форумов и
    // пользователей, вложения, смена первого поста в старой и целевой теме.

    public function split_posts(array $pids, int $tid, int $moveto, string $newsubject, int $destination_tid = 0): int|false
    {
        $pids = $this->normalizeIds($pids);
        if (empty($pids)) {
            return false;
        }

        // Где посты лежат сейчас: если к началу работы их уже перенёс повторный клик, второй раз не делим
        $before = $this->post_threads($pids);

        return $this->atomic(function () use ($pids, $tid, $moveto, $newsubject, $destination_tid, $before): int|false {
            $now = $this->post_threads($pids);
            if ($now !== $before) {
                return $now ? (int)reset($now) : false;
            }
            return $this->split_posts_work($pids, $tid, $moveto, $newsubject, $destination_tid);
        });
    }

    /** [pid => tid] существующих постов, по возрастанию pid. */
    private function post_threads(array $pids): array
    {
        global $db;

        [$ph, $params] = $this->inClause($pids);
        $query = $db->sql_query_prepared("SELECT pid, tid FROM posts WHERE pid IN ({$ph}) ORDER BY pid", $params);
        $map   = [];
        while ($query && ($row = $db->fetch_array($query))) {
            $map[(int)$row['pid']] = (int)$row['tid'];
        }
        return $map;
    }

    private function split_posts_work(array $pids, int $tid, int $moveto, string $newsubject, int $destination_tid): int|false
    {
        global $db, $cache;

        $forum_cache = $cache->read('forums');
        $counts_posts   = static fn(int $f): bool => (int)($forum_cache[$f]['usepostcounts'] ?? 1) === 1;
        $counts_threads = static fn(int $f): bool => (int)($forum_cache[$f]['usethreadcounts'] ?? 1) === 1;

        // Самый ранний из отделяемых постов — станет первым в новой теме
        [$ph, $params] = $this->inClause($pids);
        $q = $db->sql_query_prepared(
            "SELECT pid, uid, visible, username, dateline FROM posts WHERE pid IN ({$ph}) AND visible != ? ORDER BY dateline, pid LIMIT 1",
            [...$params, self::DRAFT]
        );
        $post_info = $q ? $db->fetch_array($q) : null;
        if (!$post_info) {
            return false;
        }

        $thread_counters = [];
        $forum_counters  = [];
        $user_counters   = [];
        $newtid          = $destination_tid;

        $init_forum = static function (array &$fc, int $f): void {
            $fc[$f] ??= ['threads' => 0, 'unapprovedthreads' => 0, 'posts' => 0, 'unapprovedposts' => 0];
        };
        $init_user = static function (array &$uc, int $u): void {
            $uc[$u] ??= ['postnum' => 0, 'threadnum' => 0];
        };

        if ($destination_tid === 0) {
            // ── Новая тема ──
            if (empty($forum_cache[$moveto])) {
                return false;
            }
            $visible = (int)$post_info['visible'];

            $split_columns = ['fid', 'subject', 'uid', 'username', 'dateline', 'firstpost', 'lastpost', 'lastposteruid', 'lastposter', 'views', 'replies', 'visible'];
            $split_values  = [
                $moveto, $newsubject, (int)$post_info['uid'], $post_info['username'], (int)$post_info['dateline'],
                (int)$post_info['pid'], (int)$post_info['dateline'], (int)$post_info['uid'], $post_info['username'],
                0, 0, $visible,
            ];
            $placeholders = implode(',', array_fill(0, count($split_columns), '?'));
            $db->sql_query_prepared(
                "INSERT INTO threads (`" . implode('`,`', $split_columns) . "`) VALUES ({$placeholders})",
                $split_values
            );
            $newtid = (int)$db->insert_id();

            $init_forum($forum_counters, $moveto);
            if ($visible === 1) {
                ++$forum_counters[$moveto]['threads'];
                if ($counts_threads($moveto) && (int)$post_info['uid'] > 0) {
                    $init_user($user_counters, (int)$post_info['uid']);
                    ++$user_counters[(int)$post_info['uid']]['threadnum'];
                }
            } else {
                ++$forum_counters[$moveto]['unapprovedthreads'];
            }

            $newthread = [
                'tid'      => $newtid,
                'fid'      => $moveto,
                'uid'      => (int)$post_info['uid'],
                'dateline' => (int)$post_info['dateline'],
                'visible'  => $visible,
            ];
        } else {
            // ── Существующая тема ──
            $newthread = $this->real_thread($destination_tid);
            if (!$newthread) {
                return false;
            }
            $newtid = (int)$newthread['tid'];
            $moveto = (int)$newthread['fid'];
        }

        $init_forum($forum_counters, $moveto);
        $new_visible   = (int)$newthread['visible'];
        $new_postcount = $counts_posts($moveto);

        // Посты до переноса — нужны их старые tid/fid
        [$ph, $params] = $this->inClause($pids);
        $q = $db->sql_query_prepared("
            SELECT p.pid, p.tid, p.fid, p.visible, p.uid, p.dateline,
                   t.visible AS threadvisible, t.firstpost, COUNT(a.aid) AS postattachmentcount
            FROM posts p
            LEFT JOIN threads t ON t.tid = p.tid
            LEFT JOIN attachments a ON a.pid = p.pid AND a.visible = 1
            WHERE p.pid IN ({$ph}) AND p.visible != ? AND p.tid != ?
            GROUP BY p.pid
            ORDER BY p.dateline, p.pid
        ", [...$params, self::DRAFT, $newtid]);
        $rows = [];
        while ($q && ($row = $db->fetch_array($q))) {
            $rows[] = $row;
        }
        if (!$rows) {
            return false;   // все эти посты уже в целевой теме
        }
        if ($destination_tid > 0) {
            $post_info = $rows[0];   // самый ранний из тех, что действительно переезжают
        }
        $pids = array_map('intval', array_column($rows, 'pid'));

        [$ph, $params] = $this->inClause($pids);
        $db->sql_query_prepared(
            "UPDATE posts SET tid = ?, fid = ?, replyto = 0 WHERE pid IN ({$ph})",
            [$newtid, $moveto, ...$params]
        );
        // Жалобы идут за постами: delete_thread() старой темы удалил бы их
        $db->sql_query_prepared(
            "UPDATE reports SET thread_id = ?, forum_id = ? WHERE type = 'forumpost' AND reported_id IN ({$ph})",
            [$newtid, $moveto, ...$params]
        );
        $emptied = [];

        $thread_counters[$newtid] = ['replies' => 0, 'unapprovedposts' => 0, 'attachmentcount' => 0];

        foreach ($rows as $post) {
            $ptid = (int)$post['tid'];
            $pfid = (int)$post['fid'];
            $uid  = (int)$post['uid'];
            $pvis = (int)$post['visible'];
            $tvis = (int)$post['threadvisible'];
            $old_postcount = $counts_posts($pfid);
            $was_counted   = $pvis === 1 && $tvis === 1 && $old_postcount;

            $thread_counters[$ptid] ??= ['replies' => 0, 'unapprovedposts' => 0, 'attachmentcount' => 0];
            $init_forum($forum_counters, $pfid);
            $init_user($user_counters, $uid);

            // ── Убираем из старой темы ──
            if ($pvis === 1) {
                --$thread_counters[$ptid]['replies'];
            } else {
                --$thread_counters[$ptid]['unapprovedposts'];
            }
            if ($tvis === 1 && $pvis === 1) {
                --$forum_counters[$pfid]['posts'];
            } else {
                --$forum_counters[$pfid]['unapprovedposts'];
            }

            // Вложения переходят вместе с постом
            $thread_counters[$ptid]['attachmentcount']   -= (int)$post['postattachmentcount'];
            $thread_counters[$newtid]['attachmentcount'] += (int)$post['postattachmentcount'];

            // ── Отделён первый пост старой темы — назначаем новый ──
            if ((int)$post['firstpost'] === (int)$post['pid']) {
                $fq  = $db->sql_query_prepared(
                    "SELECT pid, visible, uid FROM posts WHERE tid = ? AND visible != ? ORDER BY dateline, pid LIMIT 1",
                    [$ptid, self::DRAFT]
                );
                $nfp = $fq ? $db->fetch_array($fq) : null;

                if ($nfp) {
                    $nfp_uid = (int)$nfp['uid'];
                    $init_user($user_counters, $nfp_uid);

                    // Видимость первого поста приводим к видимости темы
                    if ($tvis !== (int)$nfp['visible']) {
                        $db->sql_query_prepared("UPDATE posts SET visible = ? WHERE pid = ?", [$tvis, (int)$nfp['pid']]);

                        if ((int)$nfp['visible'] === 1) {
                            --$thread_counters[$ptid]['replies'];
                        } else {
                            --$thread_counters[$ptid]['unapprovedposts'];
                        }
                        // До смены пост числился в unapprovedposts форума:
                        // либо тема неодобрена, либо сам пост
                        --$forum_counters[$pfid]['unapprovedposts'];

                        if ($tvis === 1) {
                            ++$thread_counters[$ptid]['replies'];
                            ++$forum_counters[$pfid]['posts'];
                            if ($old_postcount && $nfp_uid > 0) {
                                ++$user_counters[$nfp_uid]['postnum'];
                            }
                        } else {
                            ++$thread_counters[$ptid]['unapprovedposts'];
                            ++$forum_counters[$pfid]['unapprovedposts'];
                        }
                    }

                    // Сменился автор старой темы
                    if ($tvis === 1 && $counts_threads($pfid) && $uid !== $nfp_uid) {
                        --$user_counters[$uid]['threadnum'];
                        ++$user_counters[$nfp_uid]['threadnum'];
                    }

                    $this->refresh_first_post($ptid);
                } else {
                    $emptied[] = $ptid;
                }
            }

            // ── Пост стал первым в существующей теме (он старше её первого поста) ──
            if ($destination_tid > 0 && (int)$post['pid'] === (int)$post_info['pid']
                && [(int)$post['dateline'], (int)$post['pid']] < [(int)$newthread['dateline'], (int)$newthread['firstpost']]) {
                if ($pvis !== $new_visible) {
                    $db->sql_query_prepared("UPDATE posts SET visible = ? WHERE pid = ?", [$new_visible, (int)$post['pid']]);
                    $pvis = $new_visible;
                }
                if ($new_visible === 1 && $counts_threads($moveto) && $uid !== (int)$newthread['uid']) {
                    ++$user_counters[$uid]['threadnum'];
                    $init_user($user_counters, (int)$newthread['uid']);
                    --$user_counters[(int)$newthread['uid']]['threadnum'];
                }
                $this->refresh_first_post($newtid);
            }

            // ── Добавляем в новую тему ──
            if ($pvis === 1) {
                ++$thread_counters[$newtid]['replies'];
            } else {
                ++$thread_counters[$newtid]['unapprovedposts'];
            }
            // postnum: сравниваем, считался ли пост раньше и считается ли теперь
            $user_counters[$uid]['postnum'] += (int)($pvis === 1 && $new_visible === 1 && $new_postcount) - (int)$was_counted;

            if ($new_visible === 1 && $pvis === 1) {
                ++$forum_counters[$moveto]['posts'];
            } else {
                ++$forum_counters[$moveto]['unapprovedposts'];
            }
        }

        // Первый пост новой темы не входит в replies/unapprovedposts
        if ($destination_tid === 0) {
            if ($new_visible === 1) {
                --$thread_counters[$newtid]['replies'];
            } else {
                --$thread_counters[$newtid]['unapprovedposts'];
            }
        }

        // Перенесённые посты считаем ответами на первый пост целевой темы
        $fq = $db->sql_query_prepared("SELECT pid FROM posts WHERE tid = ? AND visible != ? ORDER BY dateline, pid LIMIT 1", [$newtid, self::DRAFT]);
        $new_first = $fq ? $db->fetch_array($fq) : null;
        if ($new_first) {
            $db->sql_query_prepared(
                "UPDATE posts SET replyto = ? WHERE tid = ? AND replyto = 0 AND pid != ?",
                [(int)$new_first['pid'], $newtid, (int)$new_first['pid']]
            );
        }

        // ── Пользователи ──
        foreach ($user_counters as $uid => $counters) {
            if ($uid <= 0) {
                continue;
            }
            $update = [];
            foreach ($counters as $key => $val) {
                if ($val !== 0) {
                    $update[$key] = $this->signed($val);
                }
            }
            if (!empty($update)) {
                $this->change_user($uid, $update);
            }
        }

        // ── Темы ──
        foreach ($thread_counters as $t => $counters) {
            if ($t === $newtid) {
                // Тема первого поста новой темы = её название
                if ($destination_tid === 0 && $new_first) {
                    $db->sql_query_prepared(
                        "UPDATE posts SET subject = ?, replyto = 0 WHERE pid = ?",
                        [$newsubject, (int)$new_first['pid']]
                    );
                }
            } else {
                $q = $db->sql_query_prepared("
                    SELECT p.pid, t.subject
                    FROM posts p
                    LEFT JOIN threads t ON p.tid = t.tid
                    WHERE p.tid = ? AND p.visible != ?
                    ORDER BY p.dateline ASC, p.pid ASC
                    LIMIT 1
                ", [$t, self::DRAFT]);
                $oldthread = $q ? $db->fetch_array($q) : null;
                // Тема могла опустеть целиком — тогда она удаляется ниже
                if ($oldthread) {
                    $db->sql_query_prepared(
                        "UPDATE posts SET subject = ?, replyto = 0 WHERE pid = ?",
                        [$oldthread['subject'], (int)$oldthread['pid']]
                    );
                }
            }

            $this->change_thread($t, array_map($this->signed(...), $counters));
            $this->refresh_last_post($t);
        }

        // ── Форумы ──
        foreach ($forum_counters as $f => $counters) {
            $this->change_forum($f, array_map($this->signed(...), $counters));
            $this->refresh_forum_last_post((int)$f);
        }

        foreach ($emptied as $empty_tid) {
            $this->move_drafts($empty_tid, $newtid);
            $this->delete_thread($empty_tid);
        }

        return $newtid;
    }

}