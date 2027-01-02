<?php

declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

/* История правок комментариев (таблица comment_edits, страница posthistory.php?cid=N).
   Строка таблицы - текст комментария до правки. Пока таблицы нет, правка и удаление работают как обычно. */

/** Один и тот же текст? Переводы строк \r\n (форма) и \n (быстрая правка) не различаются. */
function comment_text_same(string $a, string $b): bool
{
    return str_replace("\r\n", "\n", $a) === str_replace("\r\n", "\n", $b);
}

/** Сохранить текст комментария до правки */
function comment_keep_version(int $cid, string $oldText, string $reason = ''): void
{
    global $db, $artcore;

    $db->sql_query_prepared(
        'INSERT INTO comment_edits (cid, uid, dateline, reason, message) VALUES (?, ?, ?, ?, ?)',
        [$cid, (int)($artcore->user['id'] ?? 0), TIMENOW, $reason, $oldText],
        1
    );
}

/**
 * Правка комментария: старый текст уходит в историю, новый записывается вместе с автором и причиной.
 * Текст не изменился и причины нет - ничего не пишется, пометка «изменено» не появляется.
 */
function comment_save_edit(int $cid, string $text, string $reason = ''): void
{
    global $db, $artcore;

    $reason = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $reason)), 0, 150);

    $db->transaction(function () use ($db, $artcore, $cid, $text, $reason): bool {
        // FOR UPDATE: две правки сразу - каждая сохранит тот текст, который действительно заменила
        $res = $db->sql_query_prepared('SELECT text FROM comments WHERE id = ? FOR UPDATE', [$cid]);
        $old = $res ? $db->fetch_array($res) : null;
        if (!$old) {
            return true;
        }
        if (!comment_text_same((string)$old['text'], $text)) {
            comment_keep_version($cid, (string)$old['text'], $reason);
        } elseif ($reason === '') {
            return true;
        }
        $db->sql_query_prepared(
            'UPDATE comments SET text = ?, editreason = ?, editedat = ?, editedby = ? WHERE id = ?',
            [$text, $reason, TIMENOW, (int)($artcore->user['id'] ?? 0), $cid]
        );
        return true;
    });
}

/**
 * Автор дописал свой последний комментарий (вызывать до UPDATE). Сама дописка - не правка и в историю
 * не идёт. Но если история уже есть, без этой записи дописанное выглядело бы текстом прошлого редактора.
 */
function comment_keep_appended(int $cid, string $oldText): void
{
    global $db;

    $res = $db->sql_query_prepared('SELECT id FROM comment_edits WHERE cid = ? LIMIT 1', [$cid], 1);
    if ($res && $db->fetch_array($res)) {
        comment_keep_version($cid, $oldText);
    }
}

/** Комментарии удаляются - их история тоже */
function comment_edits_gone(array $commentIds): void
{
    global $db;

    $ids = array_values(array_filter(array_map('intval', $commentIds), static fn(int $i): bool => $i > 0));
    if (!$ids) {
        return;
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $db->sql_query_prepared("DELETE FROM comment_edits WHERE cid IN ({$ph})", $ids, 1);
}

/** Число правок у комментариев страницы одним запросом: [id => N]. Только для стаффа, остальным пусто. */
function comment_edit_counts(array $commentIds): array
{
    global $db, $artcore;

    $ids = array_values(array_map('intval', $commentIds));
    if (!$ids || !is_mod($artcore->usergroup)) {
        return [];
    }
    $ph     = implode(',', array_fill(0, count($ids), '?'));
    $res    = $db->sql_query_prepared("SELECT cid, COUNT(*) AS n FROM comment_edits WHERE cid IN ({$ph}) GROUP BY cid", $ids, 1);
    $counts = [];
    while ($res && ($row = $db->fetch_array($res))) {
        $counts[(int)$row['cid']] = (int)$row['n'];
    }
    return $counts;
}

/** Ссылка «История правок (N)» под комментарием */
function comment_history_link(int $cid, int $count): string
{
    global $lang;

    return $count > 0
        ? '<div class="pb-edited mt-1"><i class="fa-solid fa-clock-rotate-left"></i><a href="posthistory.php?cid=' . $cid . '">'
          . htmlspecialchars($lang->details['ct_history'] ?? 'Edit history') . ' (' . $count . ')</a></div>'
        : '';
}
