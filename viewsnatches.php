<?php
declare(strict_types=1);


define('IN_ARTCORE', 1);

require_once 'global.php';
include_once INC_PATH . '/functions_ratio.php';
require_once INC_PATH . '/functions_multipage.php';
require_once INC_PATH . '/functions_icons.php';
require_once INC_PATH . '/functions_mkprettytime.php';
require_once INC_PATH . '/datahandler.php';
require_once INC_PATH . '/functions_pm.php';

// Гостю — ничего: иначе запрос ?details=ID отдавал данные о скачавших без входа
if (empty($artcore->user['id'])) {
    print_no_permission();
}

gzip();

define('VS_VERSION', '1.3.9');

// ── Авторизация ───────────────────────────────────────────
$is_mod = is_mod($artcore->usergroup);
if ($snatchmod == 'no' && !$is_mod) {
    stderr($lang->global['notavailable']);
}

$lang->load('viewsnatches');

int_check($_GET['id'] ?? 0);
$id = (int)$_GET['id'];

// ── Функции ───────────────────────────────────────────────

/** Ratio of one snatch; nothing downloaded = INF. */
function snatchRatio(int|float|string|null $uploaded, int|float|string|null $downloaded): float
{
    return (float)$downloaded > 0 ? (float)$uploaded / (float)$downloaded : INF;
}

/**
 * Average [upload, download] speed in bytes/s.
 * snatched.upspeed / downspeed are never filled by announce.php, so it is taken from traffic and time.
 */
function snatchSpeeds(int|float|string|null $uploaded, int|float|string|null $downloaded, int $seedtime, int $leechtime): array
{
    $total = $seedtime + $leechtime;
    return [
        $total > 0     ? (float)$uploaded / $total       : 0.0,
        $leechtime > 0 ? (float)$downloaded / $leechtime : 0.0,
    ];
}

/** CSV: a value starting with = + - @ would be run as a formula by Excel / LibreOffice. */
function csvSafe(mixed $value): string
{
    $value = (string)$value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

function getExtendedStats(int $torrent_id): array
{
    global $db;

    $defaults = [
        'ratio_poor'           => 0,
        'ratio_fair'           => 0,
        'ratio_good'           => 0,
        'ratio_excellent'      => 0,
        'unique_users'         => 0,
        'avg_ratio'            => '0.00',
        'total_speed'          => 0,
        'total_seedtime'       => 0,
        'avg_seedtime'         => 0,
        'users_over_24h'       => 0,
        'warned_users'         => 0,
        'clean_users'          => 0,
        'banned_users'         => 0,
        'seedtime_distribution' => ['poor' => 0, 'fair' => 0, 'good' => 0, 'excellent' => 0],
    ];

    // INNER JOIN users: same set of users as in the table below
    $res = $db->sql_query_prepared("
        SELECT
            s.userid,
            u.enabled,
            SUM(s.uploaded)   AS total_uploaded,
            SUM(s.downloaded) AS total_downloaded,
            SUM(s.seedtime)   AS total_seedtime,
            SUM(s.leechtime)  AS total_leechtime,
            MAX(s.warned)     AS warned
        FROM snatched s
        INNER JOIN users u ON u.id = s.userid
        WHERE s.torrentid = ? AND s.finished = 'yes'
        GROUP BY s.userid, u.enabled",
        [$torrent_id]
    );

    $stats         = $defaults;
    $totalRatio    = 0.0;
    $ratioUsers    = 0;     // users with a finite ratio (downloaded > 0)
    $totalSeedtime = 0;

    while ($row = $db->fetch_array($res)) {
        $stats['unique_users']++;
        $ratio    = snatchRatio($row['total_uploaded'], $row['total_downloaded']);
        $seedtime = (int)$row['total_seedtime'];
        $warned   = (int)$row['warned'];

        // Nothing downloaded = infinite ratio: it must not distort the average
        if (is_finite($ratio)) {
            $totalRatio += $ratio;
            $ratioUsers++;
        }
        $totalSeedtime += $seedtime;
        [$upSpeed, $downSpeed] = snatchSpeeds($row['total_uploaded'], $row['total_downloaded'], $seedtime, (int)$row['total_leechtime']);
        $stats['total_speed'] += $upSpeed + $downSpeed;

        // Ratio distribution
        if      ($ratio < 0.5) $stats['ratio_poor']++;
        elseif  ($ratio < 1.0) $stats['ratio_fair']++;
        elseif  ($ratio < 2.0) $stats['ratio_good']++;
        else                   $stats['ratio_excellent']++;

        // Seedtime distribution
        if      ($seedtime < 3600)  $stats['seedtime_distribution']['poor']++;
        elseif  ($seedtime < 21600) $stats['seedtime_distribution']['fair']++;
        elseif  ($seedtime < 86400) $stats['seedtime_distribution']['good']++;
        else {
            $stats['seedtime_distribution']['excellent']++;
            $stats['users_over_24h']++;
        }

        // H&R distribution: each user falls into exactly one group (same rules as filter_warned and the badge)
        if      ($row['enabled'] === 'no') $stats['banned_users']++;
        elseif  ($warned >= 1)             $stats['warned_users']++;
        else                               $stats['clean_users']++;
    }

    $n = $stats['unique_users'];
    $stats['avg_ratio']      = $ratioUsers > 0 ? number_format($totalRatio / $ratioUsers, 2) : '0.00';
    $stats['total_seedtime'] = $totalSeedtime;
    $stats['avg_seedtime']   = $n > 0 ? (int)($totalSeedtime / $n) : 0;

    return $stats;
}

/**
 * $langKeys = [subjectKey, bodyKey, subjectArg]: take subject/body from viewsnatches.lang.php
 * in each recipient's language (users.language) instead of $subject/$messageTemplate.
 */
function sendPmToUsers(array $userIds, string $subject, string $messageTemplate,
                       string $torrentName, string $torrentUrl, int $senderId, ?array $langKeys = null): int
{
    global $db, $lang;
    if (empty($userIds)) return 0;

    $userIds   = array_map('intval', $userIds);
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $res       = $db->sql_query_prepared("SELECT id, username, language FROM users WHERE id IN ({$placeholders})", $userIds);
    $sentCount = 0;
    $sections  = [];   // language => viewsnatches section

    while ($user = $db->fetch_array($res)) {
        $userSubject = $subject;
        $template    = $messageTemplate;
        if ($langKeys !== null) {
            [$subjKey, $bodyKey, $subjArg] = $langKeys;
            $ul = (string)($user['language'] ?? '');
            if (!isset($sections[$ul])) {
                $sec = method_exists($lang, 'get_section') ? $lang->get_section('viewsnatches', $ul) : null;
                $sections[$ul] = is_array($sec) ? $sec : (array)$lang->viewsnatches;
            }
            $sec         = $sections[$ul];
            $userSubject = str_replace(['{1}', '%1$s'], (string)$subjArg, (string)($sec[$subjKey] ?? $subject));
            // Lang strings may keep line breaks as a literal "\n" (the JS default body does)
            $template    = str_replace('\\n', "\n", (string)($sec[$bodyKey] ?? $messageTemplate));
        }
        $msg = str_replace(
            ['{username}', '{torrentname}', '{torrenturl}'],
            [$user['username'], $torrentName, $torrentUrl],
            $template
        );
        send_pm([
            'subject' => $userSubject,
            'message' => $msg,
            'touid'   => (int)$user['id'],
        ], $senderId, true);
        $sentCount++;
    }
    return $sentCount;
}

function handleMassAction(array $post, int $torrentId): void
{
    global $db, $BASEURL, $artcore;

    $action        = $post['mass_action'] ?? '';
    $selectedUsers = json_decode($post['selected_users'] ?? '[]', true);

    if (empty($selectedUsers) || !is_array($selectedUsers)) {
        header("Location: {$_SERVER['SCRIPT_NAME']}?id={$torrentId}");
        exit;
    }

    $res     = $db->sql_query_prepared("SELECT name FROM torrents WHERE id = ?", [$torrentId]);
    $torrent = $db->fetch_array($res);
    if (!$torrent) {
        header("Location: {$_SERVER['SCRIPT_NAME']}?id={$torrentId}");
        exit;
    }

    $torrentName = $torrent['name'];
    $torrentUrl  = '[url=' . $BASEURL . '/' . get_torrent_link($torrentId) . ']' . $torrentName . '[/url]';

    switch ($action) {
        case 'send_message':
            $subject = trim($post['subject'] ?? '');
            if ($subject === '') {
                $subject = str_replace(['{1}', '%1$s'], $torrentName, (string)($GLOBALS['lang']->viewsnatches['msg_subject_default'] ?? 'Regarding torrent: {1}'));
            }
            $message = trim($post['message'] ?? '');
            if ($message) {
                // Moderator left the default text untouched → each recipient gets it in their own language
                // (js_vs_default_subject / js_vs_default_body of viewsnatches.lang.php).
                // An edited text is the moderator's own words and is sent as written.
                $langKeys = !empty($post['use_default'])
                    ? ['js_vs_default_subject', 'js_vs_default_body', $torrentName]
                    : null;
                sendPmToUsers($selectedUsers, $subject, $message, $torrentName, $torrentUrl, (int)$artcore->user['id'], $langKeys);
            }
            break;

        case 'reseed_request':
            // Subject and text in each recipient's language (msg_reseed_* in viewsnatches.lang.php)
            $subject = "Reseed request (TID: {$torrentId})";
            $message = "Hello {username},\n\nWe noticed that you have downloaded {torrenturl} but are no longer seeding it.\n"
                     . "Could you please help the community by reseeding it? Thank you!\n\nBest regards, Staff";
            sendPmToUsers($selectedUsers, $subject, $message, $torrentName, $torrentUrl, (int)$artcore->user['id'],
                          ['msg_reseed_subject', 'msg_reseed_body', $torrentId]);
            break;

        case 'delete_snatches':
            $userIds = array_map('intval', $selectedUsers);
            $userIds = array_filter($userIds, static fn(int $uid) => $uid > 0);
            if (!empty($userIds)) {
                $placeholders = implode(',', array_fill(0, count($userIds), '?'));
                $params       = array_merge($userIds, [$torrentId]);
                $db->sql_query_prepared(
                    "DELETE FROM snatched WHERE userid IN ({$placeholders}) AND torrentid = ?",
                    $params
                );
            }
            break;
    }

    header("Location: {$_SERVER['SCRIPT_NAME']}?id={$torrentId}");
    exit;
}

function exportSnatchData(int $torrentId, string $format = 'csv'): void
{
    global $db;

    $res = $db->sql_query_prepared("
        SELECT
            u.username, u.email,
            sn.user_sum_uploaded   AS uploaded,
            sn.user_sum_downloaded AS downloaded,
            CASE WHEN sn.user_sum_downloaded = 0 THEN NULL
                 ELSE ROUND(sn.user_sum_uploaded / sn.user_sum_downloaded, 2) END AS ratio,
            sn.last_completedat AS completed,
            sn.last_action,
            sn.seeder,
            sn.connectable,
            sn.last_seedtime  AS seed_time,
            sn.last_leechtime AS leech_time,
            sn.warned
        FROM users u
        INNER JOIN (
            SELECT userid,
                SUM(uploaded)        AS user_sum_uploaded,
                SUM(downloaded)      AS user_sum_downloaded,
                MAX(completedat)     AS last_completedat,
                MAX(last_action)     AS last_action,
                MAX(seeder='yes')    AS seeder,
                MAX(connectable='yes') AS connectable,
                MAX(seedtime)        AS last_seedtime,
                MAX(leechtime)       AS last_leechtime,
                MAX(warned)          AS warned
            FROM snatched
            WHERE torrentid = ? AND finished = 'yes'
            GROUP BY userid
        ) AS sn ON sn.userid = u.id
        ORDER BY sn.last_completedat DESC",
        [$torrentId]
    );

    $data = [];
    while ($row = $db->fetch_array($res)) $data[] = $row;

    if ($format === 'json') {
        header('Content-Type: application/json');
        header("Content-Disposition: attachment; filename=\"snatch_{$torrentId}.json\"");
        echo json_encode($data, JSON_PRETTY_PRINT);
    } else {
        header('Content-Type: text/csv');
        header("Content-Disposition: attachment; filename=\"snatch_{$torrentId}.csv\"");
        $out = fopen('php://output', 'w');
        if (!empty($data)) {
            // $escape is passed explicitly: PHP 8.4+ raises a deprecation without it
            fputcsv($out, array_keys($data[0]), ',', '"', '');
            foreach ($data as $row) fputcsv($out, array_map('csvSafe', $row), ',', '"', '');
        }
        fclose($out);
    }
    exit;
}

/** JSON {html} for the "View Details" window (scripts/viewsnatches.js → showUserDetails). */
function sendUserDetails(int $torrentId, int $userId, bool $isMod): never
{
    global $db, $lang, $dateformat, $timeformat;

    $h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    $L = $lang->viewsnatches;

    $row = $db->fetch_array($db->sql_query_prepared(
        "SELECT s.*, u.username, u.usergroup, u.enabled, t.name AS torrent_name
         FROM snatched s
         INNER JOIN users u    ON u.id = s.userid
         INNER JOIN torrents t ON t.id = s.torrentid
         WHERE s.torrentid = ? AND s.userid = ? AND s.finished = 'yes'
         ORDER BY s.id DESC LIMIT 1",
        [$torrentId, $userId]
    ));

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if (!$row) {
        http_response_code(404);
        echo json_encode(['html' => '<div class="text-center text-muted py-4">' . $h($L['no_snatches'] ?? 'No snatches found') . '</div>']);
        exit;
    }

    $date  = static fn(mixed $ts): string => (int)$ts > 0
        ? my_datee($dateformat, (int)$ts) . ' ' . my_datee($timeformat, (int)$ts)
        : '—';
    $badge = static fn(string $class, string $text): string => '<span class="badge ' . $class . '">' . $h($text) . '</span>';

    $ratio     = snatchRatio($row['uploaded'], $row['downloaded']);
    $ratioText = is_finite($ratio) ? number_format($ratio, 2) : ($row['uploaded'] > 0 ? '∞' : '—');
    [$up, $down] = snatchSpeeds($row['uploaded'], $row['downloaded'], (int)$row['seedtime'], (int)$row['leechtime']);

    $hnr = match (true) {
        $row['enabled'] === 'no'  => $badge('bg-danger', $L['badge_banned'] ?? 'Banned'),
        (int)$row['warned'] >= 1  => $badge('bg-warning text-dark', sprintf($L['badge_warned_x'] ?? 'Warned %1$sx', (int)$row['warned'])),
        default                   => $badge('bg-success', $L['badge_clean'] ?? 'Clean'),
    };

    // label => ready HTML
    $rows = [
        [$L['col_status'] ?? 'Status',
            ($row['seeder'] === 'yes'
                ? $badge('bg-success', $L['badge_seeding'] ?? 'Seeding')
                : $badge('bg-secondary', $L['badge_inactive'] ?? 'Inactive'))
            . ' ' . ($row['connectable'] === 'yes'
                ? $badge('bg-success', $L['badge_connectable'] ?? 'Connectable')
                : $badge('bg-danger', $L['badge_not_connectable'] ?? 'Not Connectable'))],
        [$L['col_hnr'] ?? 'H&R',                $hnr],
        [$L['col_uploaded'] ?? 'Uploaded',      $h(mksize($row['uploaded'])) . ' <small class="text-muted">(' . $h(mksize($up)) . '/s)</small>'],
        [$L['col_downloaded'] ?? 'Downloaded',  $h(mksize($row['downloaded'])) . ' <small class="text-muted">(' . $h(mksize($down)) . '/s)</small>'],
        [$L['col_ratio'] ?? 'Ratio',            $h($ratioText)],
        [$L['detail_left'] ?? 'Left',           $h(mksize($row['to_go']))],
        [$lang->global['started'] ?? 'Started', $date($row['startdat'])],
        [$L['col_finished'] ?? 'Finished',      $date($row['completedat'])],
        [$L['col_last_action'] ?? 'Last Action', $date($row['last_action'])],
        [$L['col_seedtime'] ?? 'Seed Time',     $h(mkprettytime((int)$row['seedtime']))],
        [$L['col_leechtime'] ?? 'Leech Time',   $h(mkprettytime((int)$row['leechtime']))],
    ];
    // Private data: staff only
    if ($isMod) {
        $rows[] = [$L['detail_client'] ?? 'Client', $h($row['agent'] !== '' ? $row['agent'] : '—')];
        $rows[] = [$L['detail_ip'] ?? 'IP address', $h($row['ip'] !== '' ? $row['ip'] : '—')];
        $rows[] = [$L['port'] ?? 'Port',            $h($row['port'])];
    }

    $html = '<div class="mb-3"><a href="' . $h(get_profile_link((int)$row['userid'])) . '" class="fw-bold text-decoration-none">'
          . format_name(htmlspecialchars_uni($row['username']), $row['usergroup']) . '</a>'
          . '<div class="small text-muted text-break">' . $h($row['torrent_name']) . '</div></div>'
          . '<table class="table table-sm align-middle mb-0"><tbody>';
    foreach ($rows as [$label, $value]) {
        $html .= '<tr><th scope="row" class="text-muted fw-normal" style="width:40%">' . $h($label) . '</th><td class="text-break">' . $value . '</td></tr>';
    }
    $html .= '</tbody></table>';

    echo json_encode(['html' => $html], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// ── Детали пользователя (AJAX, до любого вывода) ──────────
if (isset($_GET['details'])) {
    sendUserDetails($id, is_string($_GET['details']) ? (int)$_GET['details'] : 0, $is_mod);
}

// ── Экспорт (до любого вывода) ────────────────────────────
if (isset($_GET['export']) && $is_mod) {
    exportSnatchData($id, $_GET['export'] === 'json' ? 'json' : 'csv');
}

// ── Массовые действия ─────────────────────────────────────
if (isset($_POST['mass_action']) && $is_mod) {
    if (!verify_post_check($_POST['my_post_key'] ?? '', true)) {
        http_response_code(403);
        die(htmlspecialchars((string)($lang->viewsnatches['err_security'] ?? 'Invalid security token. Please go back and try again.'), ENT_QUOTES, 'UTF-8'));
    }
    handleMassAction($_POST, $id);
}

// ── Удаление записи ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete']) && $is_mod) {
    if (!verify_post_check($_POST['my_post_key'] ?? '', true)) {
        http_response_code(403);
        die(htmlspecialchars((string)($lang->viewsnatches['err_security'] ?? 'Invalid security token. Please go back and try again.'), ENT_QUOTES, 'UTF-8'));
    }
    $delUserId = (int)($_POST['userid'] ?? 0);
    if (is_valid_id($delUserId)) {
        $db->sql_query_prepared(
            "DELETE FROM snatched WHERE userid = ? AND torrentid = ?",
            [$delUserId, $id]
        );
        header("Location: {$_SERVER['SCRIPT_NAME']}?id={$id}");
        exit;
    }
}

// ── Данные торрента ───────────────────────────────────────
$res         = $db->sql_query_prepared(
    "SELECT t.name, t.size, t.category, t.seeders, t.times_completed, c.name AS category_name
     FROM torrents t LEFT JOIN categories c ON t.category = c.id
     WHERE t.id = ?",
    [$id]
);
$torrentInfo = $db->fetch_array($res);

if (!$torrentInfo) {
    stderr($lang->viewsnatches['not_found'] ?? 'Torrent not found', '', 404, 'torrent');
}


// ── Статистика ────────────────────────────────────────────
$extStats = getExtendedStats($id);

$resStats = $db->sql_query_prepared(
    "SELECT SUM(uploaded)    AS total_uploaded,
            SUM(downloaded)  AS total_downloaded,
            COUNT(DISTINCT CASE WHEN seeder='yes' THEN userid END)                     AS current_seeders,
            COUNT(DISTINCT CASE WHEN seeder='yes' AND finished='yes' THEN userid END)  AS seeding_snatchers,
            COUNT(DISTINCT CASE WHEN finished='yes' THEN userid END)                   AS finished_users,
            COUNT(DISTINCT CASE WHEN finished='yes' OR to_go > 0 THEN userid END)      AS started_users
     FROM snatched WHERE torrentid=?",
    [$id]
);
// SUM() gives NULL when the torrent has no snatched rows
$stats = array_map(static fn($v) => $v ?? 0, $db->fetch_array($resStats) ?? []);

// Completion = finished / started downloading. The uploader (finished='no', to_go=0) is not a downloader.
$extStats['completion_rate'] = $stats['started_users'] > 0
    ? round($stats['finished_users'] / $stats['started_users'] * 100, 1)
    : 0;

$totalCount = (int)$extStats['unique_users'];   // all snatchers, without filters

// ── Сортировка ────────────────────────────────────────────
$allowedOrders = ['username','uploaded','downloaded','completedat','last_action',
                  'seeder','seedtime','leechtime','connectable','ratio','warned'];
$order    = in_array($_GET['order'] ?? '', $allowedOrders, true) ? $_GET['order'] : 'completedat';
$type     = strtoupper(is_string($_GET['type'] ?? null) ? $_GET['type'] : '') === 'ASC' ? 'ASC' : 'DESC';

// No downloads = infinite ratio: such users sort above everyone else
$ratioSql = '(CASE WHEN sn.user_sum_downloaded = 0 THEN 1e18 ELSE sn.user_sum_uploaded / sn.user_sum_downloaded END)';

$orderBy = match($order) {
    'username'    => 'u.username',
    'ratio'       => $ratioSql,
    'uploaded'    => 'sn.user_sum_uploaded',
    'downloaded'  => 'sn.user_sum_downloaded',
    'completedat' => 'sn.last_completedat',
    'seedtime'    => 'sn.last_seedtime',
    'leechtime'   => 'sn.last_leechtime',
    'warned'      => "(CASE WHEN u.enabled = 'no' THEN 255 ELSE sn.warned END)",
    default       => 'sn.' . $order,   // last_action, seeder, connectable
};

// ── Фильтры ───────────────────────────────────────────────
$filterSql    = '';
$filterParams = [$id];
$activeFilters = [];

if (in_array($_GET['filter_seeder'] ?? '', ['yes','no'], true)) {
    $filterSql         .= ' AND sn.seeder = ?';   // MAX(seeder='yes') gives 1/0, not 'yes'/'no'
    $filterParams[]     = $_GET['filter_seeder'] === 'yes' ? 1 : 0;
    $activeFilters['filter_seeder'] = $_GET['filter_seeder'];
}
if (in_array($_GET['filter_connectable'] ?? '', ['yes','no'], true)) {
    $filterSql         .= ' AND sn.connectable = ?';   // MAX(connectable='yes') gives 1/0, not 'yes'/'no'
    $filterParams[]     = $_GET['filter_connectable'] === 'yes' ? 1 : 0;
    $activeFilters['filter_connectable'] = $_GET['filter_connectable'];
}
if (isset($_GET['filter_ratio'])) {
    $rf = $_GET['filter_ratio'];
    if ($rf === 'poor') {
        $filterSql .= ' AND ' . $ratioSql . ' < 0.5';
        $activeFilters['filter_ratio'] = 'poor';
    } elseif ($rf === 'good') {
        $filterSql .= ' AND ' . $ratioSql . ' >= 1.0';
        $activeFilters['filter_ratio'] = 'good';
    }
}

// ── Фильтр H&R ───────────────────────────────────────────
// Banned = u.enabled = 'no'; snatched.warned is only ever 0 or 1
if (isset($_GET['filter_warned'])) {
    match($_GET['filter_warned']) {
        'warned' => $filterSql .= " AND u.enabled <> 'no' AND sn.warned >= 1",
        'banned' => $filterSql .= " AND u.enabled = 'no'",
        'clean'  => $filterSql .= " AND u.enabled <> 'no' AND sn.warned = 0",
        default  => null,
    };
    if (in_array($_GET['filter_warned'], ['warned','banned','clean'], true)) {
        $activeFilters['filter_warned'] = $_GET['filter_warned'];
    }
}

$filterQs  = $activeFilters ? '&' . http_build_query($activeFilters) : '';

// ── Количество строк с учётом фильтров ────────────────────
// FROM + WHERE shared by the counter and the table, so they can't diverge
$snatchFrom = "
    FROM users u
    INNER JOIN (
        SELECT userid,
               SUM(uploaded)          AS user_sum_uploaded,
               SUM(downloaded)        AS user_sum_downloaded,
               MAX(completedat)       AS last_completedat,
               MAX(seedtime)          AS last_seedtime,
               MAX(leechtime)         AS last_leechtime,
               MAX(last_action)       AS last_action,
               MAX(seeder='yes')      AS seeder,
               MAX(connectable='yes') AS connectable,
               MAX(warned)            AS warned
        FROM snatched
        WHERE torrentid = ? AND finished = 'yes'
        GROUP BY userid
    ) AS sn ON sn.userid = u.id
    WHERE 1=1 {$filterSql}";

$count = $activeFilters
    ? (int)$db->fetch_field($db->sql_query_prepared("SELECT COUNT(*) AS cnt {$snatchFrom}", $filterParams), 'cnt')
    : $totalCount;

// ── Пагинация ─────────────────────────────────────────────
$perpage   = isset($ts_perpage) && $ts_perpage > 0 ? (int)$ts_perpage : 20;
$page      = min(max(1, (int)($_GET['page'] ?? 1)), max(1, (int)ceil($count / $perpage)));
$start     = ($page - 1) * $perpage;
$pageUrl   = "{$_SERVER['SCRIPT_NAME']}?id={$id}&type={$type}&order={$order}{$filterQs}";
$multipage = multipage($count, $perpage, $page, $pageUrl);

// ── Данные для JS (до stdhead) ────────────────────────────
$ratioData  = [(float)$extStats['ratio_poor'], (float)$extStats['ratio_fair'],
               (float)$extStats['ratio_good'], (float)$extStats['ratio_excellent']];
$scriptName = $_SERVER['SCRIPT_NAME'];

// ── HTML ──────────────────────────────────────────────────
stdhead($lang->viewsnatches['headmessage']);
?>

<script src="<?= htmlspecialchars($BASEURL) ?>/scripts/highcharts.js"></script>

<!-- Модальное окно деталей пользователя -->
<div class="modal fade" id="userDetailsModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars($lang->viewsnatches['modal_user_details'] ?? 'User Snatch Details', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="userDetailsContent"><?= htmlspecialchars($lang->viewsnatches['modal_loading'] ?? 'Loading...', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></div>
        </div>
    </div>
</div>

<?php if ($is_mod): ?>
<!-- Панель модератора -->
<div class="container mt-4">
    <div class="card border-0 shadow-sm">
        <div class="card-body p-3">
            <div class="row align-items-center">
                <div class="col-md-3">
                    <h6 class="mb-0 text-primary"><i class="fas fa-tools me-2"></i><?= htmlspecialchars($lang->viewsnatches['mod_tools'] ?? 'Moderator Tools', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h6>
                </div>
                <div class="col-md-3">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light"><i class="fas fa-search text-muted"></i></span>
                        <input type="text" class="form-control" id="searchInput"
                               placeholder="<?= htmlspecialchars($lang->viewsnatches['search_placeholder'] ?? 'Search username...', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                               oninput="quickSearch(this.value)">
                        <span class="input-group-text">
                            <span id="visibleCount" class="badge bg-success"><?= $count ?></span>
                        </span>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="d-flex gap-2 justify-content-end flex-wrap">
                        <button class="btn btn-sm btn-outline-info" onclick="toggleAdvancedFilters()">
                            <i class="fas fa-sliders-h me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_filters'] ?? 'Filters', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            <?php if ($activeFilters): ?>
                            <span class="badge bg-info ms-1"><?= count($activeFilters) ?></span>
                            <?php endif; ?>
                        </button>
                        <?php if ((int)$torrentInfo['seeders'] === 0 && (int)$torrentInfo['times_completed'] > 0): // same rule as in takereseed.php ?>
                        <form method="post" action="<?= htmlspecialchars($BASEURL) ?>/takereseed.php" class="m-0"
                              onsubmit="return confirm(this.dataset.confirm)"
                              data-confirm="<?= htmlspecialchars(($lang->viewsnatches['js_vs_act_reseed'] ?? 'Send reseed requests') . '?', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                            <input type="hidden" name="my_post_key" value="<?= $artcore->post_code ?>">
                            <input type="hidden" name="reseedid" value="<?= $id ?>">
                            <button type="submit" class="btn btn-sm btn-outline-primary">
                                <i class="fas fa-seedling me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_reseed'] ?? 'Reseed', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </button>
                        </form>
                        <?php endif; ?>
                        <a href="<?= htmlspecialchars($BASEURL) ?>/admin/index.php?act=hit_and_run&amp;torrentid=<?= $id ?>"
                           class="btn btn-sm btn-outline-danger">
                            <i class="fas fa-running me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_hnr'] ?? 'H&R', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                        </a>
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-success dropdown-toggle" data-bs-toggle="dropdown">
                                <i class="fas fa-file-export me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_export'] ?? 'Export', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </button>
                            <ul class="dropdown-menu">
                                <li><a class="dropdown-item" href="?id=<?= $id ?>&export=csv">CSV</a></li>
                                <li><a class="dropdown-item" href="?id=<?= $id ?>&export=json">JSON</a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Расширенные фильтры -->
            <div class="row mt-3 <?= $activeFilters ? '' : 'd-none' ?>" id="advancedFilters">
                <div class="col-md-12">
                    <form method="GET" class="row g-2">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <input type="hidden" name="order" value="<?= $order ?>">
                        <input type="hidden" name="type" value="<?= $type ?>">
                        <div class="col-md-2">
                            <select name="filter_seeder" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value=""><?= htmlspecialchars($lang->viewsnatches['filter_all_status'] ?? 'All Status', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="yes" <?= ($activeFilters['filter_seeder'] ?? '') === 'yes' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_seeders_only'] ?? 'Seeders Only', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="no"  <?= ($activeFilters['filter_seeder'] ?? '') === 'no'  ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_non_seeders'] ?? 'Non-Seeders', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select name="filter_connectable" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value=""><?= htmlspecialchars($lang->viewsnatches['filter_all_connectivity'] ?? 'All Connectivity', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="yes" <?= ($activeFilters['filter_connectable'] ?? '') === 'yes' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_connectable'] ?? 'Connectable', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="no"  <?= ($activeFilters['filter_connectable'] ?? '') === 'no'  ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_not_connectable'] ?? 'Not Connectable', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select name="filter_ratio" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value=""><?= htmlspecialchars($lang->viewsnatches['filter_all_ratios'] ?? 'All Ratios', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="poor" <?= ($activeFilters['filter_ratio'] ?? '') === 'poor' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_ratio_poor'] ?? "Ratio < 0.5", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="good" <?= ($activeFilters['filter_ratio'] ?? '') === 'good' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_ratio_good'] ?? "Ratio ≥ 1.0", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                            </select>
                        </div>
                        <!-- H&R фильтр -->
                        <div class="col-md-2">
                            <select name="filter_warned" class="form-select form-select-sm" onchange="this.form.submit()">
                                <option value=""><?= htmlspecialchars($lang->viewsnatches['filter_all_hnr'] ?? 'All H&R', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="clean"  <?= ($activeFilters['filter_warned'] ?? '') === 'clean'  ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_clean'] ?? "Clean", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="warned" <?= ($activeFilters['filter_warned'] ?? '') === 'warned' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_warned'] ?? "Warned", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                                <option value="banned" <?= ($activeFilters['filter_warned'] ?? '') === 'banned' ? 'selected' : '' ?>><?= htmlspecialchars($lang->viewsnatches['filter_banned'] ?? "Banned", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex gap-2">
                            <a href="?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
                                <i class="fas fa-times me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_clear'] ?? 'Clear', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </a>
                            <button type="submit" class="btn btn-sm btn-primary">
                                <i class="fas fa-filter me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_apply'] ?? 'Apply', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Массовые действия -->
            <div class="row mt-3">
                <div class="col-md-12">
                    <div class="d-flex align-items-center gap-3 p-2 bg-light rounded">
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="selectAll"
                                   onchange="selectAllUsers(this.checked)">
                            <label class="form-check-label small" for="selectAll"><?= htmlspecialchars($lang->viewsnatches['select_all'] ?? 'Select All', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></label>
                        </div>
                        <span class="small text-muted"><?= htmlspecialchars($lang->viewsnatches['selected_count'] ?? 'Selected:', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?> <strong id="selectedCount">0</strong></span>
                        <div class="btn-group btn-group-sm">
                            <button class="btn btn-outline-primary" onclick="sendMassMessage()">
                                <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_message'] ?? 'Message', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </button>
                            <button class="btn btn-outline-warning" onclick="quickAction('reseed_request')">
                                <i class="fas fa-seedling me-1"></i><?= htmlspecialchars($lang->viewsnatches['btn_request_reseed'] ?? 'Request Reseed', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div><br>
<?php endif; ?>

<div class="container mt-4">

    <!-- Заголовок -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="text-gradient-primary mb-1">
                <i class="fas fa-users me-2"></i><?= htmlspecialchars($lang->viewsnatches['page_title'] ?? 'Snatch List', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
            </h2>
            <p class="text-muted mb-0"><?= htmlspecialchars($torrentInfo['name']) ?></p>
            <div class="small text-muted">
                <i class="fas fa-hdd me-1"></i><?= htmlspecialchars($lang->viewsnatches['torrent_size'] ?? 'Size', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>: <?= mksize($torrentInfo['size']) ?> |
                <i class="fas fa-tag me-1"></i><?= htmlspecialchars($lang->viewsnatches['torrent_category'] ?? 'Category', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>: <?= htmlspecialchars($torrentInfo['category_name'] ?? ($lang->viewsnatches['torrent_unknown'] ?? 'Unknown')) ?>
            </div>
        </div>
        <div class="text-end">
            <span class="badge bg-primary rounded-pill fs-6">
                <i class="fas fa-download me-1"></i><?= htmlspecialchars(sprintf($lang->viewsnatches['snatches_count'] ?? '%1$s snatches', $totalCount), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
            </span>
        </div>
    </div>

    <!-- Графики -->
    <div class="row mb-4">
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="mb-0"><i class="fas fa-chart-pie me-2"></i><?= htmlspecialchars($lang->viewsnatches['ratio_distribution'] ?? 'Ratio Distribution', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h6>
                </div>
                <div class="card-body d-flex justify-content-center align-items-center">
                    <div id="ratioChart" style="width:100%; height:280px;"></div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="row g-3 h-100">
                <!-- Quick Stats -->
                <div class="col-12">
                    <div class="card">
                        <div class="card-header">
                            <h6 class="mb-0"><i class="fas fa-tachometer-alt me-2"></i><?= htmlspecialchars($lang->viewsnatches['quick_stats'] ?? 'Quick Stats', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h6>
                        </div>
                        <div class="card-body py-2">
                            <div class="row text-center">
                                <?php
                                $quickStats = [
                                    [$extStats['unique_users'],              $lang->viewsnatches['stat_unique_users'] ?? 'Unique Users', 'success'],
                                    [$extStats['avg_ratio'],                 $lang->viewsnatches['stat_avg_ratio']    ?? 'Avg Ratio',    'primary'],
                                    [mksize($extStats['total_speed']) . '/s',$lang->viewsnatches['stat_total_speed']  ?? 'Total Speed',  'info'],
                                    [$extStats['completion_rate'] . '%',     $lang->viewsnatches['stat_completion']   ?? 'Completion',   'warning'],
                                ];
                                foreach ($quickStats as [$val, $label, $color]):
                                ?>
                                <div class="col-6 mb-2">
                                    <div class="text-<?= $color ?>">
                                        <h5 class="mb-0"><?= $val ?></h5>
                                        <small class="text-muted"><?= htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- H&R Stats -->
                <div class="col-12">
                    <div class="card border-warning">
                        <div class="card-header">
                            <h6 class="mb-0">
                                <i class="fas fa-exclamation-triangle me-2 text-warning"></i><?= htmlspecialchars($lang->viewsnatches['hnr_status'] ?? 'H&R Status', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                            </h6>
                        </div>
                        <div class="card-body py-2">
                            <div class="row text-center">
                                <div class="col-4">
                                    <a href="?id=<?= $id ?>&filter_warned=clean" class="text-decoration-none">
                                        <h5 class="text-success mb-0"><?= $extStats['clean_users'] ?></h5>
                                        <small class="text-muted"><?= htmlspecialchars($lang->viewsnatches['hnr_clean'] ?? 'Clean', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                    </a>
                                </div>
                                <div class="col-4">
                                    <a href="?id=<?= $id ?>&filter_warned=warned" class="text-decoration-none">
                                        <h5 class="text-warning mb-0"><?= $extStats['warned_users'] ?></h5>
                                        <small class="text-muted"><?= htmlspecialchars($lang->viewsnatches['hnr_warned'] ?? 'Warned', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                    </a>
                                </div>
                                <div class="col-4">
                                    <a href="?id=<?= $id ?>&filter_warned=banned" class="text-decoration-none">
                                        <h5 class="text-danger mb-0"><?= $extStats['banned_users'] ?></h5>
                                        <small class="text-muted"><?= htmlspecialchars($lang->viewsnatches['hnr_banned'] ?? 'Banned', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                    </a>
                                </div>
                            </div>
                            <!-- Прогресс-бар H&R -->
                            <?php
                            $total_hnr = max($extStats['unique_users'], 1);
                            $pct_clean  = round($extStats['clean_users']  / $total_hnr * 100);
                            $pct_warned = round($extStats['warned_users'] / $total_hnr * 100);
                            $pct_banned = round($extStats['banned_users'] / $total_hnr * 100);
                            ?>
                            <div class="progress mt-2" style="height:8px">
                                <div class="progress-bar bg-success" style="width:<?= $pct_clean ?>%"
                                     title="<?= htmlspecialchars(sprintf($lang->viewsnatches['hnr_title_clean'] ?? 'Clean: %1$s%%', $pct_clean), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"></div>
                                <div class="progress-bar bg-warning" style="width:<?= $pct_warned ?>%"
                                     title="<?= htmlspecialchars(sprintf($lang->viewsnatches['hnr_title_warned'] ?? 'Warned: %1$s%%', $pct_warned), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"></div>
                                <div class="progress-bar bg-danger" style="width:<?= $pct_banned ?>%"
                                     title="<?= htmlspecialchars(sprintf($lang->viewsnatches['hnr_title_banned'] ?? 'Banned: %1$s%%', $pct_banned), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"></div>
                            </div>
                            <div class="d-flex justify-content-between mt-1">
                                <small class="text-muted"><?= $pct_clean ?><?= htmlspecialchars($lang->viewsnatches['hnr_pct_clean'] ?? '% clean', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                <small class="text-muted"><?= $pct_banned ?><?= htmlspecialchars($lang->viewsnatches['hnr_pct_banned'] ?? '% banned', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Карточки статистики -->
    <div class="row mb-4">
        <?php
        $statCards = [
            [$stats['current_seeders'],
             $lang->viewsnatches['stat_current_seeders'] ?? 'Current Seeders', 'success',
             number_format($stats['seeding_snatchers'] / max($totalCount, 1) * 100, 1) . ($lang->viewsnatches['stat_pct_snatchers'] ?? '% of snatchers')],
            [mksize($stats['total_uploaded']),
             $lang->viewsnatches['stat_total_uploaded'] ?? 'Total Uploaded', 'primary',
             mksize($stats['total_uploaded'])],
            [mksize($stats['total_downloaded']),
             $lang->viewsnatches['stat_total_downloaded'] ?? 'Total Downloaded', 'info',
             mksize($stats['total_downloaded'])],
            [mkprettytime($extStats['total_seedtime']),
             $lang->viewsnatches['stat_total_seedtime'] ?? 'Total Seed Time', 'warning',
             sprintf($lang->viewsnatches['stat_users_over_24h'] ?? '%1$s users > 24h', ts_nf($extStats['users_over_24h']))],
        ];
        $statIcons = ['fas fa-seedling','fas fa-upload','fas fa-download','fas fa-clock'];
        foreach ($statCards as $i => [$val, $label, $color, $sub]):
        ?>
        <div class="col-md-3">
            <div class="card text-center border-<?= $color ?>">
                <div class="card-body py-3">
                    <h5 class="card-title text-<?= $color ?> mb-1">
                        <i class="<?= $statIcons[$i] ?> me-1"></i><?= $val ?>
                    </h5>
                    <p class="card-text small text-muted mb-0"><?= htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></p>
                    <small class="text-muted"><?= htmlspecialchars($sub, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Распределение времени сидирования -->
    <div class="row mb-4">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header">
                    <h6 class="mb-0"><i class="fas fa-chart-bar me-2"></i><?= htmlspecialchars($lang->viewsnatches['seedtime_dist'] ?? 'Seed Time Distribution', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h6>
                </div>
                <div class="card-body">
                    <div class="row text-center">
                        <?php
                        $seedDist = [
                            [$extStats['seedtime_distribution']['poor'],      $lang->viewsnatches['seedtime_poor']      ?? '< 1 hour',   'danger'],
                            [$extStats['seedtime_distribution']['fair'],      $lang->viewsnatches['seedtime_fair']      ?? '1-6 hours',  'warning'],
                            [$extStats['seedtime_distribution']['good'],      $lang->viewsnatches['seedtime_good']      ?? '6-24 hours', 'info'],
                            [$extStats['seedtime_distribution']['excellent'], $lang->viewsnatches['seedtime_excellent'] ?? '> 24 hours', 'success'],
                        ];
                        $uniq = max($extStats['unique_users'], 1);
                        foreach ($seedDist as [$val, $label, $color]):
                        ?>
                        <div class="col-md-3">
                            <div class="text-<?= $color ?>">
                                <h4><?= $val ?></h4>
                                <small class="text-muted"><?= htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></small>
                                <div class="small text-muted"><?= number_format($val / $uniq * 100, 1) ?>%</div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Пагинация сверху -->
    <?php if ($count > $perpage): ?>
    <div class="card mb-3">
        <div class="card-body py-2">
            <div class="d-flex justify-content-between align-items-center">
                <div class="small text-muted">
                    <?= htmlspecialchars(sprintf($lang->viewsnatches['page_of'] ?? 'Page %1$s of %2$s', $page, (int)ceil($count / $perpage)), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?> |
                    <?= htmlspecialchars(sprintf($lang->viewsnatches['showing'] ?? 'Showing %1$s–%2$s of %3$s', $start + 1, min($start + $perpage, $count), $count), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                </div>
                <div><?= $multipage ?></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Таблица скачиваний -->
    <?php
    $sortBase   = "{$_SERVER['SCRIPT_NAME']}?id={$id}{$filterQs}";   // active filters survive sorting
    $colHeaders = [
        ['username',    'fa-user',                $lang->viewsnatches['col_user']        ?? 'User'],
        ['uploaded',    'fa-upload',              $lang->viewsnatches['col_uploaded']    ?? 'Uploaded'],
        ['downloaded',  'fa-download',            $lang->viewsnatches['col_downloaded']  ?? 'Downloaded'],
        ['ratio',       'fa-percentage',          $lang->viewsnatches['col_ratio']       ?? 'Ratio'],
        ['completedat', 'fa-flag-checkered',      $lang->viewsnatches['col_finished']    ?? 'Finished'],
        ['last_action', 'fa-clock',               $lang->viewsnatches['col_last_action'] ?? 'Last Action'],
        ['seeder',      'fa-seedling',            $lang->viewsnatches['col_status']      ?? 'Status'],
        ['seedtime',    'fa-clock',               $lang->viewsnatches['col_seedtime']    ?? 'Seed Time'],
        ['leechtime',   'fa-hourglass-half',      $lang->viewsnatches['col_leechtime']   ?? 'Leech Time'],
        ['warned',      'fa-exclamation-triangle', $lang->viewsnatches['col_hnr']        ?? 'H&R'],
    ];
    ?>
	
	
	
	
	
    <div class="card shadow-sm">
        <div class="card-header bg-transparent py-3">
            <h5 class="mb-0"><i class="fas fa-list me-2"></i><?= htmlspecialchars($lang->viewsnatches['snatch_details'] ?? 'Snatch Details', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="snatchTable">
                <thead class="table-light">
                    <tr>
                        <?php if ($is_mod): ?>
                        <th width="30">
                            <input type="checkbox" class="form-check-input"
                                   onchange="selectAllUsers(this.checked)">
                        </th>
                        <?php endif; ?>
                        <?php foreach ($colHeaders as [$col, $icon, $label]): ?>
                        <th>
                            <a href="<?= htmlspecialchars("{$sortBase}&order={$col}&type=" . ($order === $col && $type === 'DESC' ? 'ASC' : 'DESC'), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>"
                               class="text-decoration-none text-dark <?= $order === $col ? 'fw-bold text-primary' : '' ?>">
                                <i class="fas <?= $icon ?> me-1"></i><?= htmlspecialchars($label, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                                <?php if ($order === $col): ?>
                                <i class="fas fa-sort-<?= $type === 'ASC' ? 'up' : 'down' ?> ms-1 text-primary"></i>
                                <?php endif; ?>
                            </a>
                        </th>
                        <?php endforeach; ?>
                        <th class="text-center"><i class="fas fa-cog me-1"></i><?= htmlspecialchars($lang->viewsnatches['col_actions'] ?? 'Actions', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php
                // u.id as the second key keeps the order stable between pages
                $snatchQuery = "
                    SELECT u.*,
                           sn.user_sum_uploaded, sn.user_sum_downloaded,
                           sn.last_seedtime, sn.last_leechtime, sn.last_completedat,
                           sn.last_action, sn.seeder, sn.connectable, sn.warned
                    {$snatchFrom}
                    ORDER BY {$orderBy} {$type}, u.id DESC
                    LIMIT {$start}, {$perpage}";

                $res = $db->sql_query_prepared($snatchQuery, $filterParams);

                if ($db->num_rows($res) > 0):
                    while ($row = $db->fetch_array($res)):
                        $ratio      = snatchRatio($row['user_sum_uploaded'], $row['user_sum_downloaded']);
                        $ratioText  = is_finite($ratio) ? number_format($ratio, 2) : ($row['user_sum_uploaded'] > 0 ? '∞' : '—');
                        [$upSpeed, $downSpeed] = snatchSpeeds($row['user_sum_uploaded'], $row['user_sum_downloaded'], (int)$row['last_seedtime'], (int)$row['last_leechtime']);
                        $ratioClass = $ratio >= 1 ? 'text-success' : ($ratio >= 0.5 ? 'text-warning' : 'text-danger');
                        
						$useravatar  = format_avatar($row['avatar'], $row['avatardimensions']);
                        if (!empty($useravatar['is_html'])) {
                            // Remote avatars are off: 'image' holds a <div>, not a URL → standard placeholder
                            $useravatar = format_avatar('');
                        }
                        $avatarClass = !empty($useravatar['is_placeholder']) ? 'avatar-ring' : 'user-avatar';

                        $avaHtml = '<div class="author_avatar">'
                           . '<img class="' . $avatarClass . '" style="width:50px;height:50px;object-fit:cover;"'
                           . ' src="' . $useravatar['image'] . '" alt="' . htmlspecialchars_uni($row['username']) . '" loading="lazy">'
                           . '</div>';
                        
						
						$status     = $row['seeder']
                            ? "<span class='badge bg-success'><i class='fas fa-seedling me-1'></i>" . htmlspecialchars($lang->viewsnatches['badge_seeding'] ?? 'Seeding', ENT_QUOTES | ENT_HTML5, 'UTF-8') . "</span>"
                            : "<span class='badge bg-secondary'><i class='fas fa-times me-1'></i>" . htmlspecialchars($lang->viewsnatches['badge_inactive'] ?? 'Inactive', ENT_QUOTES | ENT_HTML5, 'UTF-8') . "</span>";
                        $connIcon   = $row['connectable']
                            ? '<i class="fas fa-plug text-success" title="' . htmlspecialchars($lang->viewsnatches['badge_connectable'] ?? 'Connectable', ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"></i>'
                            : '<i class="fas fa-plug text-danger" title="' . htmlspecialchars($lang->viewsnatches['badge_not_connectable'] ?? 'Not Connectable', ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"></i>';
                        $rowClass   = $artcore->user['id'] == $row['id'] ? 'highlight-row' : '';

                        // H&R badge
                        $warnedVal = (int)$row['warned'];
                        if ($row['enabled'] === 'no') {
                            $hnrBadge   = "<span class='badge bg-danger'><i class='fas fa-ban me-1'></i>" . htmlspecialchars($lang->viewsnatches['badge_banned'] ?? 'Banned', ENT_QUOTES | ENT_HTML5, 'UTF-8') . "</span>";
                            $rowClass  .= ' hnr-banned';
                        } elseif ($warnedVal >= 1) {
                            $warned_label = htmlspecialchars(sprintf($lang->viewsnatches['badge_warned_x'] ?? 'Warned %1$sx', $warnedVal), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                            $hnrBadge   = "<span class='badge bg-warning text-dark'>"
                                        . "<i class='fas fa-exclamation-triangle me-1'></i>{$warned_label}</span>";
                            $rowClass  .= ' hnr-warned';
                        } else {
                            $hnrBadge   = "<span class='badge bg-success'><i class='fas fa-check me-1'></i>" . htmlspecialchars($lang->viewsnatches['badge_clean'] ?? 'Clean', ENT_QUOTES | ENT_HTML5, 'UTF-8') . "</span>";
                        }
                ?>
                <tr class="<?= trim($rowClass) ?>">
                    <?php if ($is_mod): ?>
                    <td>
                        <input type="checkbox" class="form-check-input user-checkbox"
                               value="<?= (int)$row['id'] ?>"
                               onchange="updateSelectionCounter()">
                    </td>
                    <?php endif; ?>
                    <td class="ps-4">
                        <div class="d-flex align-items-center">
                            <?= $avaHtml ?>
                            <div>
                                <a href="<?= get_profile_link($row['id']) ?>"
                                   class="fw-bold text-decoration-none">
                                    <?= format_name(htmlspecialchars_uni($row['username']), $row['usergroup']) ?>
                                </a>
                                <div class="small text-muted"><?= $connIcon ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <span class="fw-bold"><?= mksize($row['user_sum_uploaded']) ?></span>
                        <div class="small text-muted"><?= mksize($upSpeed) ?>/s</div>
                    </td>
                    <td>
                        <span class="fw-bold"><?= mksize($row['user_sum_downloaded']) ?></span>
                        <div class="small text-muted"><?= mksize($downSpeed) ?>/s</div>
                    </td>
                    <td><span class="fw-bold <?= $ratioClass ?>"><?= $ratioText ?></span></td>
                    <td>
                        <div class="small"><?= my_datee($dateformat, $row['last_completedat']) ?></div>
                        <div class="small text-muted"><?= my_datee($timeformat, $row['last_completedat']) ?></div>
                    </td>
                    <td>
                        <div class="small"><?= my_datee($dateformat, $row['last_action']) ?></div>
                        <div class="small text-muted"><?= my_datee($timeformat, $row['last_action']) ?></div>
                    </td>
                    <td><?= $status ?></td>
                    <td><span class="small"><?= mkprettytime((int)$row['last_seedtime']) ?></span></td>
                    <td><span class="small"><?= mkprettytime((int)$row['last_leechtime']) ?></span></td>
                    <td><?= $hnrBadge ?></td>
                    <td class="text-center">
                        <button class="btn btn-sm btn-outline-primary me-1"
                                onclick="showUserDetails(<?= (int)$row['id'] ?>)" title="<?= htmlspecialchars($lang->viewsnatches['btn_view_details'] ?? "View Details", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                            <i class="fas fa-eye"></i>
                        </button>
                        <?php if ($is_mod): ?>
                        <form method="POST" style="display:inline"
                              onsubmit="return confirm('<?= addslashes($lang->viewsnatches['confirm_delete'] ?? 'Delete this snatch record?') ?>')">
                            <input type="hidden" name="my_post_key" value="<?= $artcore->post_code ?>">
                            <input type="hidden" name="delete" value="1">
                            <input type="hidden" name="userid" value="<?= (int)$row['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= htmlspecialchars($lang->viewsnatches['btn_delete'] ?? "Delete", ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>">
                                <i class="fas fa-trash"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                <tr>
                    <td colspan="<?= $is_mod ? 12 : 11 ?>" class="text-center py-5">
                        <div class="text-muted">
                            <i class="fas fa-inbox fa-3x mb-3 d-block"></i>
                            <h5><?= htmlspecialchars($lang->viewsnatches['no_snatches'] ?? 'No snatches found', ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></h5>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($count > $perpage): ?>
        <div class="card-footer bg-transparent">
            <div class="d-flex justify-content-between align-items-center">
                <div class="small text-muted">
                    <?= htmlspecialchars(sprintf($lang->viewsnatches['showing'] ?? 'Showing %1$s–%2$s of %3$s', $start + 1, min($start + $perpage, $count), $count), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>
                </div>
                <div><?= $multipage ?></div>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<style>



:root {
    /* Gradients */

	
	/* Avatar ring */
	--ring:#dfe7ff; --accent:#3b82f6; --shadow:0 8px 20px rgba(16,24,40,.06), 0 2px 8px rgba(16,24,40,.04);
}


	

 /* ---------- AVATAR RING + STATUS DOT ---------- */
    .avatar-ring{position:relative; display:inline-block; padding:6px; border-radius:50%; background:
      conic-gradient(from 140deg,#fff 0 20%, var(--ring) 20% 70%, #fff 70% 100%)}
    .avatar-ring>*{display:block; border-radius:50%}


.user-avatar    { width:50px;height:50px;border-radius:50%;object-fit:cover;margin-right:.75rem;border:2px solid #e9ecef;transition:border-color .3s; }
.user-avatar:hover { border-color:#007bff; }
.highlight-row  { background:rgba(13,110,253,.05)!important;border-left:3px solid #007bff; }
.hnr-warned     { background:rgba(255,193,7,.06)!important;border-left:3px solid #ffc107; }
.hnr-banned     { background:rgba(220,53,69,.06)!important;border-left:3px solid #dc3545; }
.text-gradient-primary { background:linear-gradient(135deg,#007bff,#6610f2);-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text; }
.card           { transition:box-shadow .3s ease; }
.card:hover     { box-shadow:0 4px 15px rgba(0,0,0,.1)!important; }
</style>

<script>
window.VS_CONFIG = {
    ratioData:  <?= json_encode($ratioData) ?>,
    baseUrl:    <?= json_encode($BASEURL) ?>,
    torrentId:  <?= (int)$id ?>,
    scriptName: <?= json_encode($scriptName) ?>,
    postCode:   <?= json_encode($artcore->post_code) ?>,
    // js_* keys of viewsnatches.lang.php without the prefix (texts for viewsnatches.js)
    lang:       <?= json_encode((function () use ($lang): array {
        $out = [];
        foreach ((array)$lang->viewsnatches as $k => $v) {
            if (str_starts_with((string)$k, 'js_')) $out[substr((string)$k, 3)] = (string)$v;
        }
        return $out;
    })(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
};
</script>
<script src="<?= $BASEURL ?>/scripts/viewsnatches.js?ver=33"></script>

<?php stdfoot(); ?>