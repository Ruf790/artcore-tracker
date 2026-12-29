<?php
declare(strict_types=1);

/**
 * Threads with a similar subject: the block under a thread (showthread.php) and the hint in "New thread"
 * (xmlhttp.php?action=similar_threads). Needs the FULLTEXT index threads.subject — without it both stay silent.
 */

/** Words of a subject without endings: "настройка" and "настройки" become one. Longest first, 8 at most. */
function similar_stems(string $subject): array
{
    static $common = [
        'как', 'что', 'это', 'для', 'или', 'при', 'про', 'где', 'кто', 'чем', 'без', 'под', 'над', 'его', 'она', 'они', 'мне', 'вас', 'нас', 'вам',
        'есть', 'надо', 'если', 'тема', 'темы', 'вопрос', 'помогите', 'подскажите', 'какой', 'какая', 'какие', 'почему', 'можно', 'нужно', 'нужен',
        'the', 'and', 'for', 'with', 'you', 'your', 'how', 'what', 'why', 'who', 'are', 'can', 'not', 'this', 'that', 'from', 'about', 'help', 'please', 'need', 'thread', 'question',
    ];

    preg_match_all('~[\p{L}\p{N}]{3,}~u', mb_strtolower($subject, 'UTF-8'), $m);
    $stems = [];
    foreach (array_diff($m[0], $common) as $word) {
        $len  = mb_strlen($word, 'UTF-8');
        $stem = preg_match('~\d~', $word) ? $word : mb_substr($word, 0, $len - ($len >= 9 ? 3 : ($len >= 7 ? 2 : ($len >= 5 ? 1 : 0))), 'UTF-8');
        $stems[$stem] = $len;
    }
    arsort($stems);
    return array_map('strval', array_slice(array_keys($stems), 0, 8));
}

/** How many of $stems are found in $other (the beginning of a word is enough) */
function similar_common(array $stems, array $other): int
{
    $n = 0;
    foreach ($stems as $a) {
        foreach ($other as $b) {
            if (str_starts_with($a, $b) || str_starts_with($b, $a)) {
                $n++;
                break;
            }
        }
    }
    return $n;
}

/**
 * @param float $share part of the words of $subject that must be in the other subject (0…1)
 * @return array rows of threads (tid, fid, subject, replies, lastpost), the closest first.
 *               Only threads the current user may read.
 */
function similar_threads(string $subject, int $exclude_tid = 0, int $limit = 5, float $share = 0.3): array
{
    global $db, $artcore;

    $stems = similar_stems($subject);
    if (!$stems) {
        return [];
    }

    // Letters and digits only, so nothing here can act as a search operator
    $match  = implode(' ', array_map(static fn(string $s): string => $s . '*', $stems));
    $where  = '';
    $params = [$match, $match, $exclude_tid];

    $closed = get_unviewable_forums(true);
    if ($closed !== '') {
        $where .= " AND fid NOT IN ({$closed})";
    }
    $own = [];
    foreach ((array)forum_permissions() as $fid => $fp) {
        if (!empty($fp['canonlyviewownthreads'])) {
            $own[] = (int)$fid;
        }
    }
    if ($own) {
        $where   .= ' AND (fid NOT IN (' . implode(',', $own) . ') OR uid = ?)';
        $params[] = (int)($artcore->user['id'] ?? 0);
    }

    // The last argument hides the error when the index is not there yet
    $query = $db->sql_query_prepared(
        "SELECT tid, fid, subject, replies, lastpost, MATCH(subject) AGAINST(? IN BOOLEAN MODE) AS score
         FROM threads
         WHERE MATCH(subject) AGAINST(? IN BOOLEAN MODE) AND tid <> ? AND visible = 1 AND closed NOT LIKE 'moved|%'{$where}
         ORDER BY score DESC, lastpost DESC
         LIMIT 50",
        $params,
        1
    );

    $found = [];
    while ($query && ($row = $db->fetch_array($query))) {
        if (!get_forum((int)$row['fid'])) {
            continue;   // the forum is switched off
        }
        $other  = similar_stems((string)$row['subject']);
        $common = similar_common($stems, $other);
        if ($common === 0 || $common / count($stems) < $share) {
            continue;
        }
        $row['likeness'] = 2 * $common / (count($stems) + max(1, count($other)));
        $found[] = $row;
    }
    usort($found, static fn(array $a, array $b): int => [$b['likeness'], $b['lastpost']] <=> [$a['likeness'], $a['lastpost']]);

    return array_slice($found, 0, $limit);
}
