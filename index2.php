<?php
declare(strict_types=1);

define('IN_ARTCORE',    1);
define('THIS_SCRIPT', 'index2.php');
define('SCRIPTNAME',  'index2.php');
define('IN_FORUM',    true);

require_once 'global.php';
require_once INC_PATH . '/functions_forumlist.php';

$lang->load('index');

// ─── Хелперы вёрстки (всё под .st-page) ──────────────────────────────────────
function fx_l(string $key, string $fallback): string
{
    global $lang;
    return (string)($lang->index[$key] ?? $fallback);
}

function fx_fmt(string $key, string $fallback, string|int|float ...$args): string
{
    $s = fx_l($key, $fallback);
    foreach ($args as $i => $a) {
        $n = $i + 1;
        $s = str_replace(['{' . $n . '}', '%' . $n . '$s'], (string)$a, $s);
    }
    return $s;
}

/**
 * KPI-плитка с фоновой иконкой в углу (стили - в <style> ниже).
 * $tone: primary|success|info|warning|muted
 */
function fx_kpi(
    string $icon,
    string $soft,
    string $value,
    string $label,
    string $href = '',
    string $tone = 'primary'
): string {
    $tag = $href !== '' ? 'a href="' . $href . '"' : 'div';
    $end = $href !== '' ? 'a' : 'div';
    return '<' . $tag . ' class="st-kpi st-kpi--' . $tone . '">'
         . '<div class="st-kpi__bg"><i class="fa-solid ' . $icon . '"></i></div>'
         . '<span class="st-ico ' . $soft . '"><i class="fa-solid ' . $icon . '"></i></span>'
         . '<div><div class="st-kpi__val">' . $value . '</div><div class="st-kpi__lbl">' . $label . '</div></div>'
         . '</' . $end . '>';
}

function fx_hstat(string $icon, string $value, string $label, string $mod = ''): string
{
    return '<div class="fx-hstat' . ($mod !== '' ? ' fx-hstat--' . $mod : '') . '">'
         . '<i class="fa-solid ' . $icon . '"></i>'
         . '<div><div class="fx-hstat__val">' . $value . '</div><div class="fx-hstat__lbl">' . $label . '</div></div>'
         . '</div>';
}

function fx_pill(string $href, string $icon, string $text, string $variant = 'btn-outline-secondary'): string
{
    return '<a href="' . $href . '" class="btn btn-sm ' . $variant . ' st-pill fx-pill"><i class="fa-solid ' . $icon . '"></i><span>' . $text . '</span></a>';
}

/* ── Who's Online ────────────────────────────────────────────────────── */
$timesearch  = TIMENOW - (int)$wolcutoffmins * 60;
$membercount = $guestcount = $anoncount = 0;
$forum_viewers = $doneusers = $onlinemembers = [];

// Forum viewer counts (guests per forum)
$q = $db->sql_query_prepared("
    SELECT location1, COUNT(DISTINCT ip) AS guestcount
    FROM sessions
    WHERE uid = 0 AND location1 != 0 AND time > ?
    GROUP BY location1
", [$timesearch]);
while ($q && ($loc = $db->fetch_array($q))) {
    $forum_viewers[$loc['location1']] = ($forum_viewers[$loc['location1']] ?? 0) + $loc['guestcount'];
}

// Total guest count
$q = $db->sql_query_prepared(
    "SELECT COUNT(DISTINCT ip) AS guestcount FROM sessions WHERE uid = 0 AND time > ?",
    [$timesearch]
);
$guestcount = $q ? (int)$db->fetch_field($q, 'guestcount') : 0;

// Members
$q = $db->sql_query_prepared("
    SELECT s.uid, s.time, s.location1,
           u.username, u.invisible, u.usergroup
    FROM sessions s
    LEFT JOIN users u ON s.uid = u.id
    WHERE s.uid != 0 AND s.time > ?
    ORDER BY u.username ASC, s.time DESC
", [$timesearch]);

while ($q && ($user = $db->fetch_array($q))) {
    if ($user['uid'] > 0) {
        if (empty($doneusers[$user['uid']]) || $doneusers[$user['uid']] < $user['time']) {
            if ($user['invisible'] == 1) ++$anoncount;
            ++$membercount;

            $can_see = $user['invisible'] != 1
                || $artcore->usergroup['canviewwolinvis'] == 1
                || $user['uid'] == $artcore->user['id'];

            if ($can_see) {
                $invisiblemark = $user['invisible'] == 1 ? '<span class="fx-invis" title="' . htmlspecialchars_uni(fx_l('lbl_invisible', 'Invisible')) . '">*</span>' : '';
                $user['username']    = format_name(htmlspecialchars_uni($user['username']), (int)($user['usergroup'] ?? 1));
                $user['profilelink'] = build_profile_link($user['username'], $user['uid']);
                $onlinemembers[]     = '<span class="fx-chip">' . $user['profilelink'] . $invisiblemark . '</span>';
            }
            $doneusers[$user['uid']] = $user['time'];
        }
    }

    if ($user['location1']) {
        $forum_viewers[$user['location1']] = ($forum_viewers[$user['location1']] ?? 0) + 1;
    }
}

$onlinecount = $membercount + $guestcount;

/* ── Birthdays ───────────────────────────────────────────────────────── */
$bdays = $birthdays = '';
$bdaycount = $hiddencount = 0;
$bdaydate   = my_datee('j-n', TIMENOW, '', 0);
$year       = (int)my_datee('Y', TIMENOW, '', 0);

$bdaycache = $cache->read('birthdays');
if (!is_array($bdaycache)) {
    $cache->update_birthdays();
    $bdaycache = $cache->read('birthdays');
}

$today_bdays = $bdaycache[$bdaydate]['users']       ?? [];
$hiddencount = (int)($bdaycache[$bdaydate]['hiddencount'] ?? 0);

if (!empty($today_bdays)) {
    $bday_ugs = $cache->read('usergroups') ?: [];
    foreach ($today_bdays as $bdayuser) {
        $bday_gid = (int)($bdayuser['usergroup'] ?? 1);
        if (isset($bday_ugs[$bday_gid]) && (int)($bday_ugs[$bday_gid]['showinbirthdaylist'] ?? 1) !== 1) continue;

        $bday = explode('-', (string)$bdayuser['birthday']);
        $age  = ($year > (int)($bday[2] ?? 0) && !empty($bday[2]))
            ? '<span class="fx-age">' . ($year - (int)$bday[2]) . '</span>'
            : '';

        $bdayuser['username']    = format_name(htmlspecialchars_uni($bdayuser['username']), $bday_gid);
        $bdayuser['profilelink'] = build_profile_link($bdayuser['username'], $bdayuser['id']);
        $bdays .= '<span class="fx-chip fx-chip--bday"><i class="fa-solid fa-cake-candles"></i>' . $bdayuser['profilelink'] . $age . '</span>';
        ++$bdaycount;
    }
}

if ($hiddencount > 0) {
    $bdays .= '<span class="fx-chip fx-chip--muted">' . $hiddencount . ' ' . fx_l('birthdayhidden', 'hidden') . '</span>';
}

if ($bdaycount > 0 || $hiddencount > 0) {
    $birthdays = '<div class="fx-bdays">'
        . '<div class="fx-sub"><i class="fa-solid fa-cake-candles"></i>' . fx_l('todays_birthdays', "Today's birthdays") . '</div>'
        . '<div class="fx-chips">' . $bdays . '</div>'
        . '</div>';
}

/* ── Board Statistics ────────────────────────────────────────────────── */
$stats = $cache->read('stats');
if (!is_array($stats)) $stats = [];

$today_start = strtotime('today');
$q = $db->sql_query_prepared("SELECT COUNT(*) AS cnt FROM users WHERE added >= ?", [$today_start]);
$new_members_today = $q ? (int)$db->fetch_field($q, 'cnt') : 0;

$newestmember = !empty($stats['lastusername'])
    ? build_profile_link(htmlspecialchars_uni($stats['lastusername']), (int)$stats['lastuid'])
    : '—';

$onlinestats = $cache->read('onlinestats');
if (!is_array($onlinestats)) {
    $onlinestats = [];
}
$most_ever      = (int)($onlinestats['most_ever'] ?? 0);
$most_ever_time = (int)($onlinestats['most_ever_time'] ?? 0);

/* ── Forum list ──────────────────────────────────────────────────────── */
if (($artcore->user['id'] ?? 0) == 0) {
    $q = $db->sql_query_prepared("SELECT * FROM forums WHERE active!=0 ORDER BY pid, disporder");
    $forumsread = [];
    if (isset($artcore->cookies['artcore']['forumread'])) {
        $forumsread = my_unserialize($artcore->cookies['artcore']['forumread'], false);
    }
} else {
    $q = $db->sql_query_prepared("
        SELECT f.*, fr.dateline AS lastread
        FROM forums f
        LEFT JOIN forumsread fr ON (fr.fid = f.fid AND fr.uid = ?)
        WHERE f.active != 0
        ORDER BY pid, disporder
    ", [$artcore->user['id']]);
}

$fcache = [];

while ($q && ($forum = $db->fetch_array($q))) {
    if (($artcore->user['id'] ?? 0) == 0 && !empty($forumsread[$forum['fid']])) {
        $forum['lastread'] = $forumsread[$forum['fid']];
    }
    $fcache[$forum['pid']][$forum['disporder']][$forum['fid']] = $forum;
}

$forumpermissions = forum_permissions();
$showdepth        = 3;

$forum_list = build_forumbits(0, 1);
$forums = (!empty($forum_list) && !empty($forum_list['forum_list']))
    ? $forum_list['forum_list']
    : '<section class="st-card"><div class="st-empty"><div class="st-ico st-soft-muted"><i class="fa-regular fa-comments"></i></div>'
      . fx_l('lbl_no_forums', 'No forums found') . '</div></section>';

/* ── DST auto-detection ──────────────────────────────────────────────── */
$auto_dst_detection = '';
if ($artcore->user['id'] > 0 && $artcore->user['dstcorrection'] == 2) {
    $timezone = (float)$artcore->user['timezone'] + $artcore->user['dst'];
    $auto_dst_detection = '<script>var USER_TIMEZONE = ' . json_encode((string)$timezone) . ';</script>'
                        . '<script src="' . $BASEURL . '/scripts/dst.js"></script>';
}

/* ── Нижние ссылки ───────────────────────────────────────────────────── */
$links = fx_pill($BASEURL . '/contactstaff.php', 'fa-envelope', $lang->index['bottomlinks_contactus'])
       . fx_pill('showteam.php', 'fa-address-book', $lang->index['bottomlinks_forumteam'])
       . fx_pill($BASEURL . '/misc.php?action=markread&amp;my_post_key=' . $artcore->post_code, 'fa-check-double', $lang->global['bottomlinks_markread'])
       . fx_pill($BASEURL . '/misc.php?action=syndication', 'fa-square-rss', $lang->global['bottomlinks_syndication'])
       . fx_pill('#top', 'fa-circle-arrow-up', $lang->global['bottomlinks_returntop']);

/* ── Блоки страницы ──────────────────────────────────────────────────── */
$page_head = '<header class="st-card st-head fx-head">'
    . '<div class="fx-head__top">'
    .   '<div class="st-head__icon st-soft-primary"><i class="fa-solid fa-comments"></i></div>'
    .   '<div class="fx-head__text min-w-0 flex-grow-1">'
    .     '<h1 class="st-title">' . htmlspecialchars_uni(fx_l('sec_forums', 'Forums')) . '</h1>'
    .     '<div class="st-head__meta">' . htmlspecialchars_uni(strip_tags((string)$SITENAME)) . '</div>'
    .   '</div>'
    .   '<div class="fx-head__actions">'
    .     fx_pill('search.php?action=getnew', 'fa-bolt', fx_l('lnk_new_posts', 'New posts'), 'btn-primary')
    .     fx_pill('search.php', 'fa-magnifying-glass', fx_l('lnk_search', 'Search'))
    .   '</div>'
    . '</div>'
    . '<div class="fx-hstats">'
    .   fx_hstat('fa-message', ts_nf((int)($stats['numposts'] ?? 0)), fx_l('lbl_total_posts', 'Posts'))
    .   fx_hstat('fa-comments', ts_nf((int)($stats['numthreads'] ?? 0)), fx_l('lbl_total_threads', 'Threads'))
    .   fx_hstat('fa-user-group', ts_nf((int)($stats['numusers'] ?? 0)), fx_l('lbl_total_members', 'Members'))
    .   fx_hstat('fa-circle', ts_nf($onlinecount), fx_l('lbl_online', 'Online'), 'online')
    . '</div>'
    . '</header>';

$whosonline = '<section class="st-card fx-online">'
    . '<div class="st-card__head">'
    .   '<span class="st-ico st-soft-success"><i class="fa-solid fa-users"></i></span>'
    .   '<span>' . fx_l('sec_whos_online', 'Who\'s online') . '</span>'
    .   '<span class="ms-auto fx-muted">' . fx_fmt('lbl_active_minutes', 'active in the last {1} minutes', (int)$wolcutoffmins) . '</span>'
    . '</div>'
    . '<div class="st-card__body">'
    .   '<div class="fx-kpis">'
    .     fx_kpi('fa-user', 'st-soft-primary', ts_nf($membercount), fx_l('lbl_members', 'Members'), '', 'primary')
    .     fx_kpi('fa-user-secret', 'st-soft-muted', ts_nf($guestcount), fx_l('lbl_guests', 'Guests'), '', 'muted')
    .     fx_kpi('fa-eye-slash', 'st-soft-info', ts_nf($anoncount), fx_l('lbl_invisible', 'Invisible'), '', 'info')
    .   '</div>'
    .   ($onlinemembers
            ? '<div class="fx-chips">' . implode('', $onlinemembers) . '</div>'
            : '<div class="fx-muted fx-nobody">' . fx_l('lbl_nobody_online', 'No members online right now') . '</div>')
    .   $birthdays
    . '</div>'
    . '</section>';

$boardstats = '<section class="st-card fx-stats">'
    . '<div class="st-card__head">'
    .   '<span class="st-ico st-soft-info"><i class="fa-solid fa-chart-line"></i></span>'
    .   '<span>' . fx_l('sec_board_stats', 'Board statistics') . '</span>'
    .   '<a href="' . $BASEURL . '/stats.php" class="ms-auto fx-head-link fx-muted">' . fx_l('btn_full_stats', 'Full statistics') . ' <i class="fa-solid fa-arrow-right"></i></a>'
    . '</div>'
    . '<div class="st-card__body">'
    .   '<div class="fx-kpis fx-kpis--2">'
    .     fx_kpi('fa-user-plus', 'st-soft-success', ts_nf($new_members_today), fx_l('lbl_new_today', 'New today'), '', 'success')
    .     fx_kpi('fa-trophy', 'st-soft-warning', ts_nf($most_ever), fx_l('lbl_peak_online', 'Peak online'), '', 'warning')
    .   '</div>'
    .   ($most_ever > 0 ? '<div class="fx-peak"><i class="fa-regular fa-calendar"></i>' . my_datee($dateformat, $most_ever_time) . ', ' . my_datee($timeformat, $most_ever_time) . '</div>' : '')
    .   '<div class="fx-newest"><span class="fx-newest__lbl"><i class="fa-solid fa-star"></i>' . fx_l('lbl_newest_member', 'Newest member') . '</span>'
    .   '<span class="fx-newest__val">' . $newestmember . '</span></div>'
    . '</div>'
    . '</section>';

/* ── Output ──────────────────────────────────────────────────────────── */
stdhead($SITENAME . ' FORUMS');

echo '
<style>
/* ═════ Визуальный слой: градиентная шапка, тонированные заголовки,
        фоновая иконка KPI ═════ */

/* 1. Градиентная шапка */
.st-page .st-head {
  background: linear-gradient(120deg, var(--bs-primary-bg-subtle) 0%, var(--bs-body-bg) 65%);
}

/* 2. Подкрашенные заголовки карточек */
.st-page .st-card > .st-card__head { background: var(--bs-tertiary-bg); }

/* 3. KPI с полупрозрачной иконкой в углу */
.st-page .st-kpi { position: relative; overflow: hidden; }
.st-page .st-kpi__bg {
  position: absolute; right: -.4rem; bottom: -.7rem; font-size: 4.2rem;
  opacity: .07; transform: rotate(-12deg); pointer-events: none;
}
.st-page .st-kpi--primary { background: color-mix(in srgb, var(--bs-primary-bg-subtle) 45%, var(--bs-body-bg)); border-color: var(--bs-primary-border-subtle); }
.st-page .st-kpi--success { background: color-mix(in srgb, var(--bs-success-bg-subtle) 45%, var(--bs-body-bg)); border-color: var(--bs-success-border-subtle); }
.st-page .st-kpi--info    { background: color-mix(in srgb, var(--bs-info-bg-subtle) 45%, var(--bs-body-bg));    border-color: var(--bs-info-border-subtle); }
.st-page .st-kpi--warning { background: color-mix(in srgb, var(--bs-warning-bg-subtle) 45%, var(--bs-body-bg)); border-color: var(--bs-warning-border-subtle); }
.st-page .st-kpi--muted   { background: var(--bs-tertiary-bg); }
</style>
';

echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=62">';
echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/index2.css?ver=13">';
require_once INC_PATH . '/functions_usercard.php';
echo user_card_assets();   // карточка при наведении на ник
echo '<script src="' . $BASEURL . '/scripts/forum.js?ver=2" data-cookie="' . htmlspecialchars_uni((string)$cookieprefix) . 'collapsed"></script>';

echo '<div class="container-md st-page fx-page">'
   . $page_head
   . '<div class="fx-forums">' . $forums . '</div>'
   . '<div class="fx-bottom">' . $whosonline . $boardstats . '</div>'
   . '<nav class="st-card st-toolbar fx-links">' . $links . '</nav>'
   . $auto_dst_detection
   . '</div>';

stdfoot();