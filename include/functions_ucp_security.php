<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Кабинет (usercp.php): история входов и блок «Защита аккаунта» на главной.
   Данные — login_log (пишет log_login(), хранится 30 дней) и user_devices.
   ============================================================================= */

/** За сколько дней считаем неудачные попытки и сколько из них — уже повод насторожиться */
const UCP_FAIL_DAYS  = 7;
const UCP_FAIL_ALARM = 5;
/** Резервных кодов осталось меньше — пора создать новые */
const UCP_CODES_LOW  = 3;
/** Устройство не использовалось дольше (дней) — советуем убрать */
const UCP_DEVICE_OLD = 180;

/** Текст из usercp.lang.php или английский по умолчанию */
function ucps_l(string $key, string $fallback, string|int ...$args): string
{
    global $lang;
    $s = (string)($lang->usercp[$key] ?? $fallback);
    foreach ($args as $i => $a) {
        $s = str_replace(['{' . ($i + 1) . '}', '%' . ($i + 1) . '$s'], (string)$a, $s);
    }
    return $s;
}

/** User-Agent → [браузер, ОС, иконка] */
function ucp_parse_ua(string $ua): array
{
    global $lang;

    $b = $lang->usercp['lbl_unknown_browser'];
    if (preg_match('/Edg\/([\d.]+)/i', $ua, $m))         { $b = 'Microsoft Edge ' . $m[1]; }
    elseif (preg_match('/OPR\/([\d.]+)/i', $ua, $m))     { $b = 'Opera ' . $m[1]; }
    elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m)) { $b = 'Firefox ' . $m[1]; }
    elseif (preg_match('/Chrome\/([\d.]+)/i', $ua, $m))  { $b = 'Chrome ' . $m[1]; }
    elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m)) { $b = 'Safari ' . $m[1]; }
    elseif (preg_match('/Safari\/([\d.]+)/i', $ua, $m))  { $b = 'Safari ' . $m[1]; }

    $o = $lang->usercp['lbl_unknown_os'];
    if (str_contains($ua, 'Windows NT 10.0'))      { $o = 'Windows 10/11'; }
    elseif (str_contains($ua, 'Windows NT 6.3'))   { $o = 'Windows 8.1'; }
    elseif (str_contains($ua, 'Windows NT 6.1'))   { $o = 'Windows 7'; }
    elseif (str_contains($ua, 'Windows'))          { $o = 'Windows'; }
    elseif (str_contains($ua, 'Android'))          { $o = 'Android'; }
    elseif (preg_match('/iPhone|iPad|iPod/', $ua)) { $o = 'iOS'; }
    elseif (str_contains($ua, 'Mac OS X'))         { $o = 'macOS'; }
    elseif (str_contains($ua, 'Linux'))            { $o = 'Linux'; }

    return [$b, $o, ($o === 'Android' || $o === 'iOS') ? 'fa-mobile-screen' : 'fa-desktop'];
}

/** Неудачные попытки за UCP_FAIL_DAYS дней, входы из новой страны и время последнего входа — одним запросом */
function ucp_login_summary(int $uid): array
{
    global $db;
    $q = $db->sql_query_prepared(
        "SELECT SUM(status = 'fail' AND datetime > ?) AS fails,
                SUM(status = 'success' AND suspicious = 'yes') AS strange,
                MAX(IF(status = 'success' AND type = 'login', datetime, 0)) AS last_ok
         FROM login_log WHERE uid = ?",
        [TIMENOW - UCP_FAIL_DAYS * 86400, $uid]
    );
    $r = $q ? $db->fetch_array($q) : null;

    return ['fails' => (int)($r['fails'] ?? 0), 'strange' => (int)($r['strange'] ?? 0), 'last_ok' => (int)($r['last_ok'] ?? 0)];
}

/** Страница «История входов» (содержимое между ucp_open() и ucp_close()) */
function ucp_logins_html(int $uid): string
{
    global $db, $artcore, $lang;

    $show    = $artcore->get_input('show');
    $show    = in_array($show, ['success', 'fail'], true) ? $show : '';
    $where   = 'uid = ?' . ($show !== '' ? ' AND status = ?' : '');
    $params  = $show !== '' ? [$uid, $show] : [$uid];
    $perpage = 20;

    $q     = $db->sql_query_prepared("SELECT COUNT(*) AS c FROM login_log WHERE {$where}", $params);
    $total = $q ? (int)$db->fetch_field($q, 'c') : 0;
    $page  = min(max(1, $artcore->get_input('page', ArtCore::INPUT_INT)), max(1, (int)ceil($total / $perpage)));

    $rows = [];
    $q = $db->sql_query_prepared(
        "SELECT ip, country, city, user_agent, fingerprint, datetime, type, status, suspicious
         FROM login_log WHERE {$where} ORDER BY datetime DESC, id DESC LIMIT ?, ?",
        [...$params, ($page - 1) * $perpage, $perpage]
    );
    while ($q && ($row = $db->fetch_array($q))) {
        // Неудачные попытки подряд с одного адреса и браузера — одной строкой ×N
        $last = array_key_last($rows);
        if ($last !== null && $row['status'] === 'fail' && $rows[$last]['status'] === 'fail'
            && $row['ip'] === $rows[$last]['ip'] && $row['user_agent'] === $rows[$last]['user_agent'] && $row['type'] === $rows[$last]['type']
            && (int)$rows[$last]['datetime'] - (int)$row['datetime'] < 86400) {
            $rows[$last]['times']++;
            continue;
        }
        $rows[] = $row + ['times' => 1];
    }

    // Тот же отпечаток, что пишет log_login()
    $ua      = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $my_fp   = substr(hash('sha256', $ua . '|' . ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 0, 32);
    $my_ip   = get_ip();
    $badge   = static fn(string $tone, string $icon, string $text): string =>
        '<span class="st-badge st-soft-' . $tone . '"><i class="fa-solid ' . $icon . '"></i>' . $text . '</span>';

    $list = '';
    foreach ($rows as $r) {
        [$browser, $os, $icon] = ucp_parse_ua((string)$r['user_agent']);
        $ok     = $r['status'] === 'success';
        $here   = $ok && hash_equals($my_fp, (string)$r['fingerprint']) && $r['ip'] === $my_ip;
        $place  = $r['country'] === 'Local'
            ? ucps_l('lbl_login_local', 'Local network')
            : (implode(', ', array_filter([(string)$r['city'], (string)$r['country']])) ?: $lang->usercp['lbl_unknown_location']);

        $list .= '<div class="st-dev">'
            . '<span class="st-ico st-soft-' . ($ok ? ($here ? 'success' : 'muted') : 'danger') . '"><i class="fa-solid ' . $icon . '"></i></span>'
            . '<div class="st-dev__body">'
            .   '<div class="st-dev__name">' . htmlspecialchars(sprintf($lang->usercp['lbl_browser_on_os'], $browser, $os))
            .     ($here ? ' ' . $badge('success', 'fa-circle-check', $lang->usercp['lbl_this_device']) : '')
            .     ($ok && $r['suspicious'] === 'yes' ? ' ' . $badge('warning', 'fa-earth-europe', ucps_l('lbl_login_strange', 'New country')) : '') . '</div>'
            .   '<div class="st-meta">' . htmlspecialchars($place) . ' &bull; ' . htmlspecialchars((string)$r['ip'] ?: $lang->usercp['lbl_unknown_ip'])
            .     ' &bull; ' . my_datee('relative', (int)$r['datetime']) . '</div>'
            . '</div>'
            . '<div class="flex-shrink-0">' . match (true) {
                !$ok                      => $badge('danger', 'fa-xmark', ucps_l('lbl_login_fail', 'Failed') . ((int)$r['times'] > 1 ? ' ×' . (int)$r['times'] : '')),
                $r['type'] === 'recover'  => $badge('info', 'fa-key', ucps_l('lbl_login_recover', 'Password reset')),
                default                   => $badge('success', 'fa-check', ucps_l('lbl_login_ok', 'Signed in')),
            } . '</div></div>';
    }
    if ($list === '') {
        $list = '<div class="st-empty"><div class="st-ico st-soft-muted"><i class="fa-solid fa-clock-rotate-left"></i></div>'
              . ucps_l('msg_logins_empty', 'Nothing here yet.') . '</div>';
    }

    $sum    = ucp_login_summary($uid);
    $notice = '';
    if ($sum['fails'] > 0) {
        $notice = '<div class="st-notice st-soft-' . ($sum['fails'] >= UCP_FAIL_ALARM ? 'danger' : 'warning') . ' mb-3"><i class="fa-solid fa-triangle-exclamation"></i>'
            . '<div><strong>' . ucps_l('msg_login_fails', 'Failed sign-ins in the last {2} days: {1}', $sum['fails'], UCP_FAIL_DAYS) . '</strong><br>'
            . ucps_l('hint_login_fails', 'If it was not you, <a href="usercp.php?action=password">change your password</a> and turn on <a href="usercp.php?action=2fa">two-factor authentication</a>.')
            . '</div></div>';
    }

    $pills = '';
    foreach (['' => ucps_l('lbl_logins_all', 'All'), 'success' => ucps_l('lbl_logins_ok', 'Successful'), 'fail' => ucps_l('lbl_logins_fail', 'Failed')] as $key => $label) {
        $pills .= '<a href="usercp.php?action=logins' . ($key !== '' ? '&amp;show=' . $key : '') . '" class="btn btn-sm st-pill ' . ($show === $key ? 'btn-primary' : 'btn-outline-secondary') . '"'
                . ($show === $key ? ' aria-current="true"' : '') . '>' . $label . '</a>';
    }
    $pager = multipage($total, $perpage, $page, 'usercp.php?action=logins' . ($show !== '' ? '&show=' . $show : ''));

    return $notice
        . '<div class="st-card st-form-card">'
        .   '<div class="st-card__head"><span class="st-ico st-soft-primary"><i class="fa-solid fa-clock-rotate-left"></i></span>'
        .     '<span>' . ucps_l('sec_logins', 'Sign-in history') . '</span><span class="st-meta ms-auto">' . ucps_l('lbl_logins_period', 'last 30 days') . '</span></div>'
        .   '<div class="st-optbar">' . $pills . '</div>'
        .   '<div class="border-top">' . $list . '</div>'
        . '</div>'
        . ($pager !== '' ? '<div class="st-pager d-flex justify-content-center mt-3">' . $pager . '</div>' : '');
}

/** Блок «Защита аккаунта» на главной кабинета */
function ucp_security_html(int $uid): string
{
    global $db;

    require_once INC_PATH . '/functions_2fa.php';
    require_once INC_PATH . '/functions_2fa_recovery.php';

    $checks = [];   // [всё хорошо?, заголовок, пояснение, ссылка, текст кнопки]

    $tfa = totp_is_enabled($uid);
    $checks[] = $tfa
        ? [true,  ucps_l('sec_2fa_on', 'Two-factor authentication is on'), ucps_l('hint_sec_2fa_on', 'A code from the app is asked at every sign-in'), '', '']
        : [false, ucps_l('sec_2fa_off', 'Two-factor authentication is off'), ucps_l('hint_sec_2fa_off', 'The password alone is enough to sign in'), 'usercp.php?action=2fa', ucps_l('btn_sec_enable', 'Turn on')];

    if ($tfa) {
        $left     = recovery_count_left($uid);
        $checks[] = $left >= UCP_CODES_LOW
            ? [true,  ucps_l('sec_codes', 'Recovery codes left: {1}', $left), ucps_l('hint_sec_codes', 'They let you in without the phone'), '', '']
            : [false, ucps_l('sec_codes', 'Recovery codes left: {1}', $left), ucps_l('hint_sec_codes_low', 'Without the phone and the codes you cannot sign in'), 'usercp.php?action=2fa', ucps_l('btn_sec_codes', 'New codes')];
    }

    $sum      = ucp_login_summary($uid);
    $last     = $sum['last_ok'] > 0 ? ucps_l('hint_sec_last', 'Last sign-in: {1}', my_datee('relative', $sum['last_ok'])) : ucps_l('hint_sec_nolast', 'No sign-ins in the last 30 days');
    $history  = ucps_l('btn_sec_history', 'History');
    $checks[] = match (true) {
        $sum['strange'] > 0              => [false, ucps_l('sec_strange', 'Sign-in from a new country'), ucps_l('hint_sec_strange', 'Check that it was you'), 'usercp.php?action=logins&amp;show=success', $history],
        $sum['fails'] >= UCP_FAIL_ALARM  => [false, ucps_l('sec_fails', 'Many failed sign-ins: {1}', $sum['fails']), ucps_l('hint_sec_fails', 'Someone may be guessing your password'), 'usercp.php?action=logins&amp;show=fail', $history],
        default                          => [true,  ucps_l('sec_logins_ok', 'Nothing suspicious in sign-ins'), $last, 'usercp.php?action=logins', $history],
    };

    $q   = $db->sql_query_prepared("SELECT COUNT(*) AS n, SUM(last_seen < ?) AS old FROM user_devices WHERE uid = ?", [TIMENOW - UCP_DEVICE_OLD * 86400, $uid]);
    $dev = $q ? $db->fetch_array($q) : null;
    $old = (int)($dev['old'] ?? 0);
    $checks[] = [$old === 0,
        $old === 0 ? ucps_l('sec_devices', 'Known devices: {1}', (int)($dev['n'] ?? 0)) : ucps_l('sec_devices_old', 'Old devices: {1}', $old),
        $old === 0 ? ucps_l('hint_sec_devices', 'A sign-in from a new one is reported to you') : ucps_l('hint_sec_devices_old', 'Remove the ones you no longer use'),
        'usercp.php?action=sessions', ucps_l('btn_sec_devices', 'Devices')];

    $good = count(array_filter($checks, static fn(array $c): bool => $c[0]));
    $all  = count($checks);
    [$tone, $verdict] = match (true) {
        $good === $all    => ['success', ucps_l('sec_level_good', 'Well protected')],
        !$tfa             => ['danger',  ucps_l('sec_level_weak', 'Weak protection')],
        default           => ['warning', ucps_l('sec_level_mid', 'There is something to fix')],
    };

    $rows = '';
    foreach ($checks as [$ok, $title, $hint, $href, $btn]) {
        $rows .= '<div class="st-dev">'
            . '<span class="st-ico st-soft-' . ($ok ? 'success' : 'warning') . '"><i class="fa-solid ' . ($ok ? 'fa-check' : 'fa-exclamation') . '"></i></span>'
            . '<div class="st-dev__body"><div class="st-dev__name">' . $title . '</div><div class="st-meta">' . $hint . '</div></div>'
            . ($href !== '' ? '<a href="' . $href . '" class="btn btn-sm st-pill flex-shrink-0 ' . ($ok ? 'btn-outline-secondary' : 'btn-primary') . '">' . $btn . '</a>' : '')
            . '</div>';
    }

    return '<div class="st-card st-form-card mt-3">'
        . '<div class="st-card__head"><span class="st-ico st-soft-' . $tone . '"><i class="fa-solid fa-shield-halved"></i></span><span>' . ucps_l('sec_protection', 'Account protection') . '</span></div>'
        . '<div class="px-3 pt-3 pb-2"><div class="d-flex justify-content-between gap-2 mb-1"><strong>' . $verdict . '</strong><span class="st-meta">' . ucps_l('sec_score', '{1} of {2}', $good, $all) . '</span></div>'
        . '<div class="progress" style="height:.5rem" role="progressbar" aria-valuenow="' . $good . '" aria-valuemin="0" aria-valuemax="' . $all . '"><div class="progress-bar bg-' . $tone . '" style="width:' . (int)round($good * 100 / $all) . '%"></div></div></div>'
        . '<div class="border-top">' . $rows . '</div></div>';
}
