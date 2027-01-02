<?php

declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

/* Удаление комментариев. Сам код - в CommentDataHandler (include/datahandlers/comment.php) */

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
 * Удаляет один комментарий (CommentDataHandler::delete_comments()): для жалоб, admin/reports.php.
 * false = такого комментария на этой раздаче уже нет: бонус не снимается.
 */
function delete_comment_full(int $commentid, int $torrentid, string $reason): bool
{
    global $db;

    $res = $db->sql_query_prepared('SELECT id FROM comments WHERE id = ? AND torrent = ?', [$commentid, $torrentid]);
    if (!$res || !$db->fetch_array($res)) {
        return false;
    }
    require_once INC_PATH . '/datahandlers/comment.php';
    return (new CommentDataHandler('delete'))->delete_comments([$commentid], $reason) !== [];
}
