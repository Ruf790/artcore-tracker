<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Закладки на посты форума с заметкой (таблица post_bookmarks, sql/post_bookmarks.sql).
   Кнопка — в подвале поста (showthread.php), список — usercp.php?action=postbookmarks,
   сохранение — xmlhttp.php?action=post_bookmark, окошко — scripts/post_bookmarks.js.
   Закладку и заметку видит только их владелец.
   ============================================================================= */

/** Длина заметки, как у колонки note */
const PBM_NOTE_MAX = 150;

/** Подключение на странице с кнопками или списком. $torrents — закладки раздач (details.php, usercp.php?action=bookmarks) */
function pbm_assets(bool $torrents = false): string
{
    global $BASEURL, $artcore, $lang;

    $lang->load('postbookmarks');
    $L    = $lang->postbookmarks;
    $base = htmlspecialchars((string)$BASEURL, ENT_QUOTES);
    $cfg  = ['endpoint' => $BASEURL . '/xmlhttp.php', 'key' => (string)$artcore->post_code, 'max' => PBM_NOTE_MAX, 'torrent' => $BASEURL . '/bookmark.php', 'lang' => []];
    foreach (['btn_add', 'btn_on', 'pop_saved', 'pop_note', 'note_ph', 'note_hint', 'btn_done', 'btn_remove', 'confirm_remove', 'err_network'] as $k) {
        $cfg['lang'][$k] = (string)$L[$k];
    }
    if ($torrents) {
        $cfg['lang']['note_ph']  = (string)($L['note_ph_torrent'] ?? 'For example: wait for 4K');
        $cfg['lang']['btn_note'] = (string)($L['btn_note'] ?? 'Add a note');
    }

    return '<link rel="stylesheet" href="' . $base . '/include/templates/default/style/post_bookmarks.css?ver=1">'
         . '<script>window.AGS_PBM = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
         . '<script src="' . $base . '/scripts/post_bookmarks.js?ver=2" defer></script>';
}

/** Закладки текущего пользователя на эти посты: [pid => заметка]. null — гость или таблицы ещё нет: кнопок не будет. */
function pbm_load(array $pids): ?array
{
    global $db, $artcore;

    $uid = (int)($artcore->user['id'] ?? 0);
    if ($uid <= 0 || !$pids) {
        return null;
    }
    $ph    = implode(',', array_fill(0, count($pids), '?'));
    $query = $db->sql_query_prepared("SELECT pid, note FROM post_bookmarks WHERE uid = ? AND pid IN ({$ph})", [$uid, ...array_map('intval', array_values($pids))], 1);
    if (!$query) {
        return null;
    }
    $notes = [];
    while ($row = $db->fetch_array($query)) {
        $notes[(int)$row['pid']] = (string)$row['note'];
    }
    return $notes;
}

/** Кнопка под постом. showthread.php загружает закладки всей страницы заранее, быстрый ответ — только свою. */
function pbm_button(int $pid): string
{
    global $lang;

    if ($pid <= 0) {
        return '';
    }
    $notes = array_key_exists('postbit_bookmarks', $GLOBALS) ? $GLOBALS['postbit_bookmarks'] : pbm_load([$pid]);
    if ($notes === null) {
        return '';
    }
    $lang->load('postbookmarks');
    $on   = isset($notes[$pid]);
    $note = $on ? htmlspecialchars_uni($notes[$pid]) : '';

    return '<button type="button" class="pb-act pbm-btn' . ($on ? ' is-on' : '') . '" data-pid="' . $pid . '" data-note="' . $note . '"' . ($note !== '' ? ' title="' . $note . '"' : '') . '>'
         . '<i class="fa-' . ($on ? 'solid' : 'regular') . ' fa-bookmark"></i><span>' . $lang->postbookmarks[$on ? 'btn_on' : 'btn_add'] . '</span></button>';
}

/** Условие SQL «пользователь может читать пост»: те же правила, что в showthread.php (p — posts, t — threads) */
function pbm_can_read_sql(): string
{
    global $artcore;

    $states = is_mod($artcore->usergroup) ? '0,1' : '1';
    $sql    = "p.visible IN ({$states}) AND t.visible IN ({$states})";

    $closed = get_unviewable_forums(true);   // права и пароли разделов
    if ($closed !== '') {
        $sql .= " AND t.fid NOT IN ({$closed})";
    }
    $own = [];
    foreach ((array)forum_permissions() as $fid => $perms) {
        if (!empty($perms['canonlyviewownthreads'])) {
            $own[] = (int)$fid;
        }
    }
    if ($own) {
        $sql .= ' AND (t.fid NOT IN (' . implode(',', $own) . ') OR t.uid = ' . (int)$artcore->user['id'] . ')';
    }
    return "({$sql})";
}

/** xmlhttp.php?action=post_bookmark  POST do=save|remove, pid, note, my_post_key → {ok, note} */
function pbm_ajax(): never
{
    global $db, $artcore, $lang, $charset;

    $lang->load('postbookmarks');
    $answer = static function (array $data) use ($charset): never {
        header("Content-type: application/json; charset={$charset}");
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if ($artcore->request_method !== 'post' || !verify_post_check($artcore->get_input('my_post_key'), true)) {
        $answer(['ok' => false, 'error' => $lang->postbookmarks['err_token']]);
    }

    $uid = (int)$artcore->user['id'];
    $pid = $artcore->get_input('pid', ArtCore::INPUT_INT);

    // Убрать можно и ту закладку, чей пост больше не виден
    if ($artcore->get_input('do') === 'remove') {
        $db->sql_query_prepared("DELETE FROM post_bookmarks WHERE uid = ? AND pid = ?", [$uid, $pid]);
        $answer(['ok' => true]);
    }

    $query = $db->sql_query_prepared("SELECT p.pid FROM posts p INNER JOIN threads t ON (t.tid = p.tid) WHERE p.pid = ? AND " . pbm_can_read_sql(), [$pid]);
    if (!$query || !$db->fetch_array($query)) {
        $answer(['ok' => false, 'error' => $lang->postbookmarks['err_post']]);
    }
    $note = mb_substr(trim(preg_replace('~\s+~u', ' ', $artcore->get_input('note')) ?? ''), 0, PBM_NOTE_MAX);
    $db->sql_query_prepared(
        "INSERT INTO post_bookmarks (uid, pid, note, dateline) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE note = ?",
        [$uid, $pid, $note, TIMENOW, $note]
    );
    $answer(['ok' => true, 'note' => $note]);
}

/** Посты удаляются: закладки тоже. $into_pid > 0 — посты объединены, закладки переходят на общий пост. */
function pbm_posts_deleted(array $pids, int $into_pid = 0): void
{
    global $db;

    $pids = array_values(array_filter(array_map('intval', $pids)));
    if (!$pids) {
        return;
    }
    $ph = implode(',', array_fill(0, count($pids), '?'));
    if ($into_pid > 0) {
        $db->sql_query_prepared("UPDATE IGNORE post_bookmarks SET pid = ? WHERE pid IN ({$ph})", [$into_pid, ...$pids], 1);
    }
    $db->sql_query_prepared("DELETE FROM post_bookmarks WHERE pid IN ({$ph})", $pids, 1);
}

/** Содержимое страницы «Закладки постов» в кабинете: [сколько всего, HTML] */
function pbm_list(int $page, string $search): array
{
    global $db, $artcore, $lang;

    $lang->load('postbookmarks');
    $L        = $lang->postbookmarks;
    $uid      = (int)$artcore->user['id'];
    $can_read = pbm_can_read_sql();
    $from     = "FROM post_bookmarks b INNER JOIN posts p ON (p.pid = b.pid) INNER JOIN threads t ON (t.tid = p.tid) LEFT JOIN users u ON (u.id = p.uid) WHERE b.uid = ?";
    $params   = [$uid];

    $query = $db->sql_query_prepared("SELECT COUNT(*) AS n {$from}", $params, 1);
    if (!$query) {   // sql/post_bookmarks.sql ещё не запущен
        return [0, '<div class="st-empty">' . $L['err_no_table'] . '</div>'];
    }
    $total = $found = (int)$db->fetch_field($query, 'n');

    if ($search !== '') {
        // Название закрытой темы в поиске не участвует, иначе его можно было бы угадать
        $like    = '%' . addcslashes($search, '\\%_') . '%';
        $from   .= " AND (b.note LIKE ? OR ({$can_read} AND t.subject LIKE ?))";
        $params  = [$uid, $like, $like];
        $query   = $db->sql_query_prepared("SELECT COUNT(*) AS n {$from}", $params);
        $found   = (int)$db->fetch_field($query, 'n');
    }

    $per_page = 20;
    $page     = min(max(1, $page), max(1, (int)ceil($found / $per_page)));
    $start    = ($page - 1) * $per_page;
    $query    = $db->sql_query_prepared(
        "SELECT b.pid, b.note, b.dateline, p.tid, p.message, p.username, t.subject, u.id AS userid, u.username AS userusername, u.usergroup, {$can_read} AS can_read
         {$from} ORDER BY b.dateline DESC, b.pid DESC LIMIT {$start}, {$per_page}",
        $params
    );

    require_once INC_PATH . '/functions_thread_preview.php';   // начало поста без разметки
    $rows = '';
    while ($query && ($b = $db->fetch_array($query))) {
        $pid  = (int)$b['pid'];
        $note = htmlspecialchars_uni((string)$b['note']);
        $read = (int)$b['can_read'] === 1;

        if ($read) {
            $link    = get_post_link($pid, (int)$b['tid']) . '#pid' . $pid;
            $subject = htmlspecialchars_uni((string)$b['subject']);
            $title   = '<a href="' . $link . '" class="pbm-title" data-subject="' . $subject . '">' . ($note !== '' ? $note : $subject) . '</a>';
            $name    = htmlspecialchars_uni((string)($b['userusername'] ?: $b['username']));
            $who     = $b['userusername'] ? build_profile_link(format_name($name, (int)$b['usergroup']), (int)$b['userid']) : $name;
            $body    = '<div class="pbm-text">' . htmlspecialchars_uni(thread_preview_text((string)$b['message'], 160)) . '</div>'
                     . '<div class="pbm-meta"><span class="pbm-thread"' . ($note === '' ? ' hidden' : '') . '><i class="fa-solid fa-comments"></i>' . $subject . '</span>'
                     . '<span><i class="fa-solid fa-user"></i>' . $who . '</span>'
                     . '<span title="' . $L['lbl_added'] . '"><i class="fa-solid fa-bookmark"></i>' . my_datee('relative', (int)$b['dateline']) . '</span></div>';
        } else {
            $title = '<span class="pbm-title" data-subject="' . $L['lbl_closed'] . '">' . ($note !== '' ? $note : $L['lbl_closed']) . '</span>';
            $body  = '<div class="pbm-text">' . $L['hint_closed'] . '</div>';
        }

        $rows .= '<div class="pbm-row"><span class="st-ico st-soft-warning"><i class="fa-solid fa-' . ($read ? 'bookmark' : 'lock') . '"></i></span>'
               . '<div class="pbm-body">' . $title . $body . '</div><div class="pbm-acts">'
               . ($read ? '<button type="button" class="st-icon-btn pbm-btn is-on" data-pid="' . $pid . '" data-note="' . $note . '" title="' . $L['tip_edit'] . '" aria-label="' . $L['tip_edit'] . '"><i class="fa-solid fa-pen"></i></button>' : '')
               . '<button type="button" class="st-icon-btn pbm-del" data-pid="' . $pid . '" title="' . $L['btn_remove'] . '" aria-label="' . $L['btn_remove'] . '"><i class="fa-solid fa-trash"></i></button></div></div>';
    }

    if ($rows === '') {
        $rows = '<div class="st-empty"><div class="st-ico st-soft-muted"><i class="fa-regular fa-bookmark"></i></div>'
              . '<strong>' . $L[$search !== '' ? 'empty_search' : 'empty'] . '</strong>'
              . ($search === '' ? '<div class="st-meta mt-1">' . $L['empty_hint'] . '</div>' : '') . '</div>';
    }

    $form = $total > 0
        ? '<form action="usercp.php" method="get" class="pbm-search"><input type="hidden" name="action" value="postbookmarks">'
          . '<input type="search" name="q" maxlength="100" class="form-control form-control-sm" value="' . htmlspecialchars_uni($search) . '" placeholder="' . $L['search_ph'] . '" aria-label="' . $L['search_ph'] . '"></form>'
        : '';
    $pager = multipage($found, $per_page, $page, 'usercp.php?action=postbookmarks' . ($search !== '' ? '&amp;q=' . urlencode($search) : ''));

    return [$total, '<div class="st-card mb-3 pbm-list"><div class="st-card__head"><span class="st-ico st-soft-warning"><i class="fa-solid fa-bookmark"></i></span>'
        . '<span>' . $L['page_title'] . '</span><span class="st-badge st-soft-warning" id="pbmCount">' . $found . '</span>' . $form . '</div>' . $rows . '</div>'
        . ($pager !== '' ? '<div class="st-pager d-flex justify-content-center">' . $pager . '</div>' : '')];
}
