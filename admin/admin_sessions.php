<?php
declare(strict_types=1);

/* Входы в админку: кто сейчас внутри, закрыть вход, снять паузу после неверных кодов (include/functions_admin_sessions.php) */

if (!defined('STAFF_PANEL')) {
    exit('<div class="alert alert-danger">Error! Direct initialization of this file is not allowed.</div>');
}

global $artcore, $db, $lang, $BASEURL;

$lang->load('admin_sessions');
$lang->load('usercp');   // названия «Неизвестный браузер» для ucp_parse_ua()
require_once INC_PATH . '/functions_admin_sessions.php';
require_once INC_PATH . '/functions_ucp_security.php';

if (!is_mod($artcore->usergroup)) {
    print_no_permission();
}

const AS_URL = 'index.php?act=admin_sessions';

$as_e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$L    = array_map($as_e, $lang->admin_sessions);
$me   = (int)$artcore->user['id'];
$mine = hash('sha256', (string)($_SESSION['admin_2fa_ok_' . $me]['token'] ?? ''));

$css = '<link rel="stylesheet" href="' . $BASEURL . '/admin/templates/attachment_types.css">';
$top = '<div class="container mt-3 mb-4 at"><div class="at-card mb-3"><div class="at-head"><span class="at-head-icon"><i class="fa-solid fa-user-shield"></i></span>'
     . '<div><h1 class="at-title">' . $L['page_title'] . '</h1><div class="at-sub">'
     . $as_e(ags_fmt($lang->admin_sessions['sub'], (int)(ADMIN_IDLE_TTL / 60), (int)(ADMIN_2FA_TTL / 3600), ADMIN_MAX_FAILS, (int)(ADMIN_LOCK_TIME / 60))) . '</div></div></div></div>';

if (!admin_sessions_ready()) {
    stdhead($lang->admin_sessions['page_title']);
    echo $css . $top . '<div class="alert alert-warning"><i class="fa-solid fa-database me-2"></i>' . $L['err_no_table'] . '</div></div>';
    stdfoot();
    return;
}

// ── Действия (только POST со своим ключом) ────────────────────────────────────
$do = $artcore->get_input('do');
if ($do !== '') {
    if ($artcore->request_method !== 'post' || !verify_post_check($artcore->get_input('my_post_key'), true)) {
        flash_message($lang->admin_sessions['err_token'], 'error');
        admin_redirect(AS_URL);
    }
    $id = $artcore->get_input('id', ArtCore::INPUT_INT);

    if ($do === 'end' || $do === 'end_others') {
        // Свой текущий вход отсюда не закрывается: для этого есть выход с сайта
        $sql    = $do === 'end' ? 'id = ? AND token <> ?' : 'token <> ?';
        $db->sql_query_prepared("DELETE FROM admin_sessions WHERE {$sql}", $do === 'end' ? [$id, $mine] : [$mine]);
        if ($db->affected_rows() > 0) {
            write_log("Admin sessions closed by {$artcore->user['username']}: " . ($do === 'end' ? "#{$id}" : 'all except own'), 'Admin sessions');
        }
        flash_message($lang->admin_sessions['flash_ended'], 'success');
    } elseif ($do === 'unlock') {
        $db->sql_query_prepared("DELETE FROM admin_attempts WHERE uid = ?", [$id]);
        write_log("Admin 2FA pause removed by {$artcore->user['username']}: user #{$id}", 'Admin sessions');
        flash_message($lang->admin_sessions['flash_unlocked'], 'success');
    }
    admin_redirect(AS_URL);
}

/** Кнопка-форма */
$button = static function (string $do, int $id, string $class, string $icon, string $text) use ($as_e, $artcore): string {
    return '<form method="post" action="' . AS_URL . '" class="d-inline"><input type="hidden" name="my_post_key" value="' . $as_e($artcore->post_code) . '">'
         . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">'
         . '<button type="submit" class="btn btn-sm rounded-pill px-3 ' . $class . '"><i class="fa-solid ' . $icon . ' me-1"></i>' . $text . '</button></form>';
};
$user = static function (array $row) use ($as_e): string {
    return $row['username'] !== null
        ? '<a href="../' . get_profile_link((int)$row['uid']) . '">' . format_name($as_e($row['username']), (int)$row['usergroup']) . '</a>'
        : '#' . (int)$row['uid'];
};

// ── Кто сейчас в админке ──────────────────────────────────────────────────────
[$alive, $params] = admin_session_alive_sql('s.');
$rows   = '';
$others = 0;
$query  = $db->sql_query_prepared("SELECT s.*, u.username, u.usergroup FROM admin_sessions s LEFT JOIN users u ON (u.id = s.uid) WHERE {$alive} ORDER BY s.lastactive DESC, s.id DESC", $params);
while ($query && ($s = $db->fetch_array($query))) {
    [$browser, $os, $icon] = ucp_parse_ua((string)$s['useragent']);
    $own     = hash_equals($mine, (string)$s['token']);
    $others += $own ? 0 : 1;
    $rows   .= '<tr><td>' . $user($s) . ($own ? ' <span class="at-pill p-on ms-1">' . $L['this_one'] . '</span>' : '') . '</td>'
             . '<td title="' . $as_e($s['useragent']) . '"><i class="fa-solid ' . $icon . ' me-2 text-body-secondary"></i>' . $as_e($browser) . '<span class="at-help">' . $as_e($os) . '</span></td>'
             . '<td class="font-monospace">' . $as_e($s['ip']) . '</td>'
             . '<td>' . my_datee('relative', (int)$s['created']) . '</td><td>' . my_datee('relative', (int)$s['lastactive']) . '</td>'
             . '<td class="text-end">' . ($own ? '' : $button('end', (int)$s['id'], 'btn-outline-danger', 'fa-right-from-bracket', $L['btn_end'])) . '</td></tr>';
}

// ── Неверные коды ─────────────────────────────────────────────────────────────
$fails = '';
$query = $db->sql_query_prepared("SELECT a.*, u.username, u.usergroup FROM admin_attempts a LEFT JOIN users u ON (u.id = a.uid) WHERE a.last_fail > ? ORDER BY a.last_fail DESC", [TIMENOW - 86400]);
while ($query && ($a = $db->fetch_array($query))) {
    $left   = (int)$a['locked_until'] - TIMENOW;
    $fails .= '<tr><td>' . $user($a) . '</td><td class="font-monospace">' . $as_e($a['ip']) . '</td>'
            . '<td>' . ((int)$a['fails'] > 0 ? min((int)$a['fails'], ADMIN_MAX_FAILS) : '<span class="at-pill p-on">' . $L['then_ok'] . '</span>') . '</td><td>' . my_datee('relative', (int)$a['last_fail']) . '</td>'
            . '<td>' . ($left > 0 ? '<span class="at-pill p-off"><i class="fa-solid fa-lock"></i>' . $as_e(ags_fmt($lang->admin_sessions['locked_for'], (int)ceil($left / 60))) . '</span>' : '—') . '</td>'
            . '<td class="text-end">' . ($left > 0 ? $button('unlock', (int)$a['uid'], 'btn-outline-secondary', 'fa-lock-open', $L['btn_unlock']) : '') . '</td></tr>';
}

stdhead($lang->admin_sessions['page_title']);
$card = static fn(string $icon, string $title, string $right, string $heads, string $body): string =>
    '<div class="at-card overflow-hidden mb-3"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-3 py-2 border-bottom">'
    . '<span class="fw-bold"><i class="fa-solid ' . $icon . ' me-2 text-body-secondary"></i>' . $title . '</span>' . $right . '</div>'
    . '<div class="table-responsive"><table class="table at-table"><thead><tr>' . $heads . '</tr></thead><tbody>' . $body . '</tbody></table></div></div>';
$th   = static fn(string ...$keys): string => implode('', array_map(static fn(string $k): string => '<th>' . ($k !== '' ? $L[$k] : '') . '</th>', $keys));

echo $css . $top
   . $card('fa-door-open', $L['sec_now'], $others > 0 ? $button('end_others', 0, 'btn-danger', 'fa-right-from-bracket', $L['btn_end_others']) : '',
         $th('th_user', 'th_browser', 'th_ip', 'th_created', 'th_active', ''), $rows)
   . $card('fa-triangle-exclamation', $L['sec_fails'], '', $th('th_user', 'th_ip', 'th_fails', 'th_last', 'th_lock', ''),
         $fails !== '' ? $fails : '<tr><td colspan="6"><div class="at-empty"><i class="fa-solid fa-circle-check"></i>' . $L['no_fails'] . '</div></td></tr>')
   . '</div>';
stdfoot();
