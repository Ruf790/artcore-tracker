<?php

declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

/* Удаление комментария: общее для comment.php и жалоб (admin/reports.php) */

require_once INC_PATH . '/functions_comment_attachments.php';

/**
 * Reactions of comments that are deleted (include/functions_reactions.php). With $intoId > 0 (merge)
 * they move to that comment first; a reaction the user already has there is dropped.
 * Never breaks the deletion: skipped while reactions.sql is not installed.
 */
function comment_reactions_gone(array $commentIds, int $intoId = 0): void
{
    global $db;
    $ids = array_values(array_filter(array_map('intval', $commentIds), static fn(int $i): bool => $i > 0));
    if (!$ids) return;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        if ($intoId > 0) {
            $db->sql_query_prepared("UPDATE IGNORE reactions SET item_id = ? WHERE type = 'comment' AND item_id IN ({$ph})", [$intoId, ...$ids]);
        }
        $db->sql_query_prepared("DELETE FROM reactions WHERE type = 'comment' AND item_id IN ({$ph})", $ids);
    } catch (\Throwable $e) {
        error_log('comment reactions: ' . $e->getMessage());
    }
}

/**
 * Удаляет комментарий: строка, реакции, счётчики и бонус автора - одной операцией.
 * false = такого комментария на этой раздаче уже нет (второй клик, другой модератор): бонус не снимается.
 * Файлы удаляются после записи в базу: при откате они ещё нужны.
 */
function delete_comment_full(int $commentid, int $torrentid, string $reason): bool
{
    global $db, $kpscomment;

    $deleted = $db->transaction(function () use ($db, $commentid, $torrentid, $reason, $kpscomment): bool {
        $res = $db->sql_query_prepared('SELECT user FROM comments WHERE id = ? AND torrent = ? FOR UPDATE', [$commentid, $torrentid]);
        $row = $res ? $db->fetch_array($res) : null;
        if (!$row) {
            return false;
        }
        $userid = (int)$row['user'];

        comment_reactions_gone([$commentid]);
        $db->sql_query_prepared('DELETE FROM comments WHERE id = ?', [$commentid]);
        $db->sql_query_prepared('UPDATE torrents SET comments = IF(comments>0, comments - 1, 0) WHERE id = ?', [$torrentid]);
        $db->sql_query_prepared('UPDATE users SET comms = IF(comms>0, comms - 1, 0) WHERE id = ?', [$userid]);
        // Удалён закреплённый комментарий: на раздаче больше ничего не закреплено
        $db->sql_query_prepared('UPDATE torrents SET pinned_comment = 0 WHERE id = ? AND pinned_comment = ?', [$torrentid, $commentid]);
        kps('-', $kpscomment, $userid, $reason, $torrentid);
        return true;
    });
    if (!$deleted) {
        return false;
    }

    // Вложения (attachments), затем старые файлы (comment_files)
    delete_comment_attachments($commentid);
    $files = $db->sql_query_prepared('SELECT file_path FROM comment_files WHERE comment_id = ?', [$commentid]);
    while ($files && ($file = $db->fetch_array($files))) {
        // Из админки текущая папка другая: относительный путь считаем от корня сайта
        $path = (string)$file['file_path'];
        if ($path !== '' && !is_file($path)) {
            $path = TSDIR . '/' . ltrim($path, '/');
        }
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
    }
    $db->sql_query_prepared('DELETE FROM comment_files WHERE comment_id = ?', [$commentid]);
    return true;
}
