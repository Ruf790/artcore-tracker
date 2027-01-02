<?php
declare(strict_types=1);

/** Edit history of a forum post (?pid=N, table post_edits) or of a torrent comment (?cid=N, table comment_edits). Staff only. */

define("IN_ARTCORE", 1);
define('THIS_SCRIPT', 'posthistory.php');
define("SCRIPTNAME", "posthistory.php");
define('IN_FORUM', true);

require_once 'global.php';
require_once INC_PATH . '/functions_post.php';
require_once INC_PATH . '/functions_compose.php';

$lang->load('showthread');
$L = $lang->showthread;

if (!is_mod($artcore->usergroup)) {
    print_no_permission();
}

$cid   = $artcore->get_input('cid', ArtCore::INPUT_INT);
$edits = [];

if ($cid > 0) {
    // ── Комментарий к раздаче ──
    $lang->load('details');
    $query = $db->sql_query_prepared(
        "SELECT c.id, c.torrent, c.text AS message, u.username, t.name
         FROM comments c LEFT JOIN users u ON (u.id = c.user) LEFT JOIN torrents t ON (t.id = c.torrent)
         WHERE c.id = ?",
        [$cid]
    );
    $post = $query ? $db->fetch_array($query) : null;
    if (!$post) {
        stderr($lang->details['comment_not_found']);
    }
    $query = $db->sql_query_prepared(
        "SELECT e.*, '' AS subject, u.username, u.usergroup FROM comment_edits e LEFT JOIN users u ON (u.id = e.uid)
         WHERE e.cid = ? ORDER BY e.id DESC",
        [$cid],
        1
    );
    $post['subject'] = '';   // у комментария нет темы
    $none     = $lang->details['ct_history_none'];
    $subject  = htmlspecialchars_uni((string)($post['name'] ?? '#' . (int)$post['torrent']));
    $postlink = get_comment_link($cid, (int)$post['torrent']) . '#pid' . $cid;
    add_breadcrumb($subject, get_torrent_link((int)$post['torrent']));
} else {
    // ── Пост форума ──
    $post   = get_post($artcore->get_input('pid', ArtCore::INPUT_INT));
    $thread = $post ? get_thread((int)$post['tid']) : false;
    if (!$post || !$thread) {
        stderr($L['invalid_post']);
    }
    $fid = (int)$thread['fid'];
    $fp  = forum_permissions($fid);
    if (empty($fp['canview']) || empty($fp['canviewthreads'])) {
        print_no_permission();
    }
    check_forum_password($fid);

    $query = $db->sql_query_prepared(
        "SELECT e.*, u.username, u.usergroup FROM post_edits e LEFT JOIN users u ON (u.id = e.uid)
         WHERE e.pid = ? ORDER BY e.id DESC",
        [(int)$post['pid']],
        1
    );

    $none     = $L['edit_history_none'];
    $subject  = htmlspecialchars_uni((string)$thread['subject']);
    $postlink = get_post_link((int)$post['pid'], (int)$post['tid']) . '#pid' . (int)$post['pid'];
    build_forum_breadcrumb($fid);
    add_breadcrumb($subject, get_thread_link((int)$thread['tid']));
}
while ($query && ($row = $db->fetch_array($query))) {
    $edits[] = $row;
}

/** Old and new text as one: removed words in <del>, added ones in <ins>. Safe HTML. */
function history_diff(string $old, string $new): string
{
    $split = static fn(string $s): array => preg_split('~(\s+)~u', str_replace("\r\n", "\n", $s), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $esc   = static fn(array $words): string => nl2br(htmlspecialchars(implode('', $words), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    $del   = static fn(array $w): string => $w ? '<del class="bg-danger-subtle text-danger-emphasis">' . $esc($w) . '</del>' : '';
    $ins   = static fn(array $w): string => $w ? '<ins class="bg-success-subtle text-success-emphasis">' . $esc($w) . '</ins>' : '';

    $a = $split($old);
    $b = $split($new);

    // The same beginning and end are not compared
    $head = [];
    while ($a && $b && $a[0] === $b[0]) {
        $head[] = array_shift($a);
        array_shift($b);
    }
    $tail = [];
    while ($a && $b && end($a) === end($b)) {
        $tail[] = array_pop($a);
        array_pop($b);
    }
    $tail = array_reverse($tail);
    $n = count($a);
    $m = count($b);

    // Two long, completely different texts: shown whole, word by word would take too much memory
    if ($n === 0 || $m === 0 || $n * $m > 1000000) {
        return $esc($head) . $del($a) . $ins($b) . $esc($tail);
    }

    // Longest common subsequence
    $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
        }
    }
    $html = $esc($head);
    $old_words = $new_words = [];
    $i = $j = 0;
    while ($i < $n || $j < $m) {
        if ($i < $n && $j < $m && $a[$i] === $b[$j]) {
            $html .= $del($old_words) . $ins($new_words) . $esc([$a[$i]]);
            $old_words = $new_words = [];
            $i++;
            $j++;
        } elseif ($j >= $m || ($i < $n && $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
            $old_words[] = $a[$i++];
        } else {
            $new_words[] = $b[$j++];
        }
    }
    return $html . $del($old_words) . $ins($new_words) . $esc($tail);
}

add_breadcrumb($L['edit_history']);

stdhead($L['edit_history']);
echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=6">';
build_breadcrumb();

$html = '';
$newer_message = (string)$post['message'];   // what the edit turned the text into
$newer_subject = (string)$post['subject'];
$number = count($edits);
foreach ($edits as $e) {
    $name = $e['username'] !== null
        ? build_profile_link(format_name(htmlspecialchars_uni((string)$e['username']), (int)$e['usergroup']), (int)$e['uid'])
        : '#' . (int)$e['uid'];
    // Склейка комментариев: CommentDataHandler пишет merged:N, текст - на языке того, кто смотрит
    if ($cid > 0 && preg_match('/^merged:(\d+)$/', (string)$e['reason'], $m)) {
        $e['reason'] = sprintf($lang->details['ct_history_merged'], $m[1]);
    }
    $reason = trim((string)$e['reason']) !== '' ? compose_meta('fa-comment-dots', htmlspecialchars_uni((string)$e['reason'])) : '';
    $title  = (string)$e['subject'] !== $newer_subject
        ? '<div class="fw-semibold mb-2 text-break">' . history_diff((string)$e['subject'], $newer_subject) . '</div>'
        : '';

    $html .= '<div class="st-card mb-3"><div class="st-card__head flex-wrap">'
        . '<span class="st-badge st-soft-primary">#' . $number-- . '</span>'
        . '<div class="st-head__meta m-0">' . compose_meta('fa-user', $name) . compose_meta('fa-clock', my_datee('relative', (int)$e['dateline'])) . $reason . '</div>'
        . '</div><div class="st-card__body text-break">' . $title . history_diff((string)$e['message'], $newer_message) . '</div></div>';

    $newer_message = (string)$e['message'];
    $newer_subject = (string)$e['subject'];
}

$author = htmlspecialchars_uni((string)($post['username'] ?? ''));
echo '<div class="container-md st-page">'
    . compose_head('fa-clock-rotate-left', 'st-soft-primary', $L['edit_history'],
        compose_meta($cid > 0 ? 'fa-magnet' : 'fa-comments', '<a href="' . $postlink . '">' . $subject . '</a>') . compose_meta('fa-user', $author))
    . ($html !== ''
        ? '<p class="small text-body-secondary mt-3 mb-3"><del class="bg-danger-subtle text-danger-emphasis">' . $L['edit_history_old'] . '</del> · <ins class="bg-success-subtle text-success-emphasis">' . $L['edit_history_new'] . '</ins></p>' . $html
        : '<div class="st-card"><div class="st-card__body">' . $none . '</div></div>')
    . '</div>';
stdfoot();
