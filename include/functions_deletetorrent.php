<?php


declare(strict_types=1);


/*
 * Порядок удаления раздачи:
 *   1. transaction(): список файлов с диска, бонусы, все строки в базе;
 *   2. после записи - сами файлы.
 * Откат возвращает строки, но не файлы. Поэтому файлы удаляются последними:
 * при ошибке базы раздача остаётся целой.
 */


function update_users_comment_count_before_delete(int $torrent_id, string $torrent_name = ''): void
{
    global $db, $kpscomment;

    $result = $db->sql_query_prepared(
        "SELECT `user`, COUNT(*) AS cnt FROM comments WHERE torrent = ? GROUP BY `user` ORDER BY `user`",
        [$torrent_id]
    );

    while ($result && ($row = $db->fetch_array($result))) {
        $uid = (int)$row['user'];
        $cnt = (int)$row['cnt'];

        if ($uid <= 0 || $cnt <= 0) {
            continue;
        }

        $db->sql_query_prepared(
            "UPDATE users SET comms = GREATEST(comms, ?) - ? WHERE id = ?",   // comms без знака: в минус нельзя даже внутри запроса
            [$cnt, $cnt, $uid]
        );
		
		// Bonus back for the comments, one bonus log row per author
		kps('-', $kpscomment * $cnt, $uid,
			'Comments removed with deleted torrent '
			. ($torrent_name !== '' ? mb_strimwidth($torrent_name, 0, 100, '…') . ' ' : '')
			. '(#' . $torrent_id . ', ' . $cnt . ' comment' . ($cnt > 1 ? 's' : '') . ')',
			$torrent_id);
		
    }
}


/**
 * Delete torrent and all associated files
 */
function deletetorrent(int $id, bool $permission = false): void
{
    global $db, $kpsupload, $artcore;

    if ((!$permission && !is_mod($artcore->usergroup)) || !is_valid_id($id)) {
        print_no_permission(true);
        return;
    }

    // Подключаем заранее: внутри транзакции только запросы
    require_once INC_PATH . '/functions_upload.php';
    require_once INC_PATH . '/functions_bonuslog.php';
    if (!function_exists('subs_dir')) {
        require_once INC_PATH . '/functions_subtitles.php';
    }

    $files = [];
    $db->transaction(function () use ($db, $id, $kpsupload, $artcore, &$files): bool {
        // FOR UPDATE: второй такой же клик подождёт и бонусы второй раз не снимет
        $torrent = $db->fetch_array($db->sql_query_prepared("SELECT name, owner, t_link FROM torrents WHERE id = ? FOR UPDATE", [$id]));
        $name    = (string)($torrent['name'] ?? '');
        $owner   = (int)($torrent['owner'] ?? 0);

        // Пути читаются до удаления строк (присваивание, а не добавление: транзакция может повториться)
        $files = torrent_files_on_disk($id, (string)($torrent['t_link'] ?? ''));

        lock_torrent_users($id, $owner);
        update_users_comment_count_before_delete($id, $name);

        // Open subtitle requests get their bounty back, then the subs rows go
        delete_torrent_subs($id, $name);

        // Upload bonus back from the uploader (reverse of kps() in upload.php)
        if ($torrent && $owner > 0 && !empty($kpsupload)) {
            $by = (int)($artcore->user['id'] ?? 0) === $owner ? '' : ' by moderator ' . ($artcore->user['username'] ?? 'System');
            kps('-', $kpsupload, $owner,
                'Torrent deleted' . $by . ': ' . mb_strimwidth($name, 0, 120, '…') . ' (#' . $id . ')',
                $id);
        }

        delete_torrent_database_records($id);
        return true;
    });

    // База записана - теперь файлы
    foreach (array_unique($files) as $path) {
        if (is_file($path)) {
            delete_uploaded_file($path);
        }
    }
}

/**
 * Заблокировать сразу всех, у кого изменится баланс, по возрастанию id:
 * тогда два удаления или удаление и подарок очков не ждут друг друга накрест.
 */
function lock_torrent_users(int $id, int $owner): void
{
    global $db;

    $uids = [$owner];
    $res  = $db->sql_query_prepared(
        "SELECT `user` AS uid FROM comments WHERE torrent = ?
         UNION SELECT userid FROM subs_requests WHERE torrentid = ? AND status = 'open' AND bounty > 0",
        [$id, $id]
    );
    while ($res && ($row = $db->fetch_array($res))) {
        $uids[] = (int)$row['uid'];
    }

    $uids = array_values(array_unique(array_filter($uids, static fn(int $u): bool => $u > 0)));
    sort($uids);
    foreach (array_chunk($uids, 500) as $part) {
        $ph = implode(',', array_fill(0, count($part), '?'));
        $db->sql_query_prepared("SELECT id FROM users WHERE id IN ({$ph}) ORDER BY id FOR UPDATE", $part);
    }
}

/**
 * Delete the torrent's subtitle rows and its subtitle requests (the files: torrent_files_on_disk()).
 * Open requests hold the requester's bounty in escrow (subs_bonus_take() in subtitles.php):
 * it is returned the same way as on "delrequest" before the rows go.
 */
function delete_torrent_subs(int $id, string $torrent_name = ''): void
{
    global $db;

    // Bounty of open requests back to whoever asked (mirror of subtitles.php?action=delrequest)
    $res = $db->sql_query_prepared(
        "SELECT id, userid, bounty FROM subs_requests WHERE torrentid = ? AND status = 'open' AND bounty > 0",
        [$id]
    );
    while ($res && ($row = $db->fetch_array($res))) {
        $rid    = (int)$row['id'];
        $uid    = (int)$row['userid'];
        $bounty = (float)$row['bounty'];
        if ($uid <= 0 || $bounty <= 0) {
            continue;
        }
        // Close it first: only the call that flips 'open' pays out (no double refund on a race)
        $db->sql_query_prepared("UPDATE subs_requests SET status = 'closed' WHERE id = ? AND status = 'open'", [$rid]);
        if ($db->affected_rows() <= 0) {
            continue;
        }
        subs_bonus_add($db, $uid, $bounty);
        bonus_log($uid, $bounty, 'request',
            'Bounty refund: request #' . $rid . ', torrent deleted'
            . ($torrent_name !== '' ? ' (' . mb_strimwidth($torrent_name, 0, 100, '…') . ')' : ''),
            $rid);
    }

    // The subtitles and every request of this torrent (open, filled, closed)
    $db->sql_query_prepared("DELETE FROM subs WHERE torrentid = ?", [$id]);
    $db->sql_query_prepared("DELETE FROM subs_requests WHERE torrentid = ?", [$id]);
}

/**
 * Все файлы раздачи на диске. Только читает: ничего не удаляет ни на диске, ни в базе.
 *
 * @return string[] полные пути
 */
function torrent_files_on_disk(int $id, string $t_link): array
{
    global $torrent_dir, $db;

    $dir   = TSDIR . '/' . $torrent_dir;
    $types = ['gif', 'jpg', 'png', 'webp'];
    $files = [$dir . '/' . $id . '.torrent'];

    // Covers and the IMDb poster / photos
    $imdb = preg_match('#https://www\.imdb\.com/title/([a-z0-9]+)/#i', $t_link, $m) ? $m[1] : '';
    foreach ($types as $ext) {
        $files[] = "{$dir}/images/{$id}.{$ext}";
        $files[] = "{$dir}/images/{$id}_2.{$ext}";
        if ($imdb !== '') {
            $files[] = "{$dir}/imdb/{$imdb}.{$ext}";
            for ($i = 0; $i <= 10; $i++) {
                $files[] = "{$dir}/imdb/{$imdb}_photo{$i}.{$ext}";
            }
        }
    }

    // Screenshots
    $q = $db->sql_query_prepared("SELECT filename FROM screenshots WHERE torrent_id = ?", [$id]);
    while ($q && ($row = $db->fetch_array($q))) {
        if (!empty($row['filename'])) {
            $files[] = $_SERVER['DOCUMENT_ROOT'] . '/torrents/screens/' . $row['filename'];
        }
    }

    // Files of the torrent itself and of its comments (old system: comment_files)
    $q = $db->sql_query_prepared(
        "SELECT file_path, file_name FROM comment_files WHERE torrent_id = ?
         UNION ALL
         SELECT f.file_path, f.file_name FROM comment_files f JOIN comments c ON c.id = f.comment_id WHERE c.torrent = ?",
        [$id, $id]
    );
    while ($q && ($row = $db->fetch_array($q))) {
        $path = (string)($row['file_path'] ?? '');
        if ($path !== '' && is_file($path)) {
            $files[] = $path;
        } elseif (!empty($row['file_name'])) {
            $files[] = TSDIR . '/uploads/comments/' . $row['file_name'];
        }
    }

    // Attachments of its comments (new system: attachments)
    $q = $db->sql_query_prepared(
        "SELECT a.attachname, a.thumbnail FROM attachments a JOIN comments c ON c.id = a.comment_id WHERE c.torrent = ?",
        [$id]
    );
    while ($q && ($row = $db->fetch_array($q))) {
        foreach ([$row['attachname'], $row['thumbnail']] as $name) {
            if (!empty($name) && $name !== 'SMALL') {
                $files[] = TSDIR . '/uploads/attachments/' . $name;
            }
        }
    }

    // Subtitles (same check as subtitles.php?action=delete)
    $base = realpath(subs_dir());
    if ($base !== false) {
        $q = $db->sql_query_prepared("SELECT filename FROM subs WHERE torrentid = ?", [$id]);
        while ($q && ($row = $db->fetch_array($q))) {
            $name = basename((string)($row['filename'] ?? ''));
            $real = $name !== '' && $name !== '.htaccess' ? realpath($base . DIRECTORY_SEPARATOR . $name) : false;
            if ($real !== false && str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
                $files[] = $real;
            }
        }
    }

    return $files;
}

/**
 * Delete all database records associated with torrent
 */
function delete_torrent_database_records(int $id): void
{
    global $db;

    // Everything that hangs on the torrent's comments goes before the comments themselves.
    // Reactions: hide_errors, the table may not be installed yet (reactions.sql).
    $db->sql_query_prepared(
        "DELETE r FROM reactions r JOIN comments c ON c.id = r.item_id WHERE r.type = 'comment' AND c.torrent = ?",
        [$id],
        1
    );
    // История правок комментариев: таблицы тоже может ещё не быть
    $db->sql_query_prepared("DELETE e FROM comment_edits e JOIN comments c ON c.id = e.cid WHERE c.torrent = ?", [$id], 1);
    $db->sql_query_prepared("DELETE f FROM comment_files f JOIN comments c ON c.id = f.comment_id WHERE c.torrent = ?", [$id]);
    $db->sql_query_prepared("DELETE a FROM attachments a JOIN comments c ON c.id = a.comment_id WHERE c.torrent = ?", [$id]);

    // reported_id - номер раздачи, комментария или пользователя, смотря по type:
    // без type удалялись и чужие жалобы с тем же номером
    $db->sql_query_prepared("DELETE FROM reports WHERE type = 'torrent' AND reported_id = ?", [$id]);

    $tables = [
        "peers"              => "torrent",
        "comments"           => "torrent",
        "comment_files"      => "torrent_id",
        "screenshots"        => "torrent_id",
        "bookmarks"          => "torrentid",
        "snatched"           => "torrentid",
        "torrents"           => "id",
        "torrents_nfo"       => "torrent_id",   // NFO хранится по torrent_id (по id удалялась чужая запись)
        "torrents_mediainfo" => "torrent_id",   // MediaInfo из upload.php
        "cheat_attempts"     => "torrentid",
        "hit_and_run"        => "torrentid",
        "torrent_ratings"    => "torrent_id",
        "claims"             => "torrent_id",   // claims of this torrent
    ];

    foreach ($tables as $table => $column) {
        $db->sql_query_prepared("DELETE FROM {$table} WHERE {$column} = ?", [$id]);
    }
}


// Security check
if (!defined('APP_INITIALIZED')) {
    exit('<div class="alert alert-danger text-center">Error! Direct initialization of this file is not allowed.</div>');
}
