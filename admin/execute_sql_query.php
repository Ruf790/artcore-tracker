<?php
declare(strict_types=1);

if (!defined('STAFF_PANEL')) {
    http_response_code(403);
    exit('<div class="alert alert-danger m-3" role="alert">
            <h4 class="alert-heading"><i class="fas fa-ban me-2"></i>Access Denied</h4>
            <p class="mb-0">Direct initialization of this file is not allowed.</p>
          </div>');
}

$lang->load('execute_sql_query');

// Подстановка {1}, {2}… в строки ланга. $lang->load() превращает {1} в %1$s,
// поэтому заменяем оба формата.
if (!function_exists('ags_fmt')) {
    function ags_fmt(string $str, string|int|float ...$args): string
    {
        $map = [];
        foreach ($args as $i => $arg) {
            $n = $i + 1;
            $map['{' . $n . '}']  = (string)$arg;
            $map['%' . $n . '$s'] = (string)$arg;
        }
        return strtr($str, $map);
    }
}

// ── Session history ───────────────────────────────────────────────────────────
if (!isset($_SESSION['query_history'])) {
    $_SESSION['query_history'] = [];
}

// Clear history
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'ts_clear_history') {
    if (!isset($_POST['my_post_key']) || !verify_post_check($_POST['my_post_key'])) {
        stdhead($lang->execute_sql_query['page_title']);
        echo '<div class="container mt-4"><div class="alert alert-danger">' . htmlspecialchars($lang->execute_sql_query['flash_csrf_failed']) . '</div></div>';
        stdfoot();
        exit;
    }
    $_SESSION['query_history'] = [];
    header('Location: ' . $_this_script_);
    exit;
}

// ── DB connection ─────────────────────────────────────────────────────────────
if (!isset($GLOBALS['mysqli']) || !($GLOBALS['mysqli'] instanceof mysqli)) {
    $GLOBALS['mysqli'] = new mysqli(
        $config['database']['hostname'],
        $config['database']['username'],
        $config['database']['password'],
        $config['database']['database']
    );
}

$mysqli   = $GLOBALS['mysqli'];
$db_ok    = !$mysqli->connect_errno;
$db_name  = $config['database']['database'];

if (!$db_ok) {
    write_log('SQL Query Editor: DB connection failed — ' . $mysqli->connect_error);
}

// ── Query execution ───────────────────────────────────────────────────────────
$query       = '';
$alert       = '';
$table       = '';
$exec_time   = null;
$rows_info   = '';
$needsConfirm = false;

// Пропускаем пробелы И SQL-комментарии (/* */, --, #) перед разрушительным
// ключевым словом - раньше "/* x */ DROP TABLE ..." обходил подтверждение,
// потому что \s* пропускал только пробелы, не комментарии.
const DESTRUCTIVE_QUERY_PATTERN = '/^(?:\s+|--[^\n]*(?:\n|$)|#[^\n]*(?:\n|$)|\/\*[\s\S]*?\*\/)*(DROP|DELETE|TRUNCATE|UPDATE|ALTER)\b/i';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['do'] ?? '') === 'ts_execute_sql_query') {
    if (!isset($_POST['my_post_key']) || !verify_post_check($_POST['my_post_key'])) {
        stdhead($lang->execute_sql_query['page_title']);
        echo '<div class="container mt-4"><div class="alert alert-danger">' . htmlspecialchars($lang->execute_sql_query['flash_csrf_failed']) . '</div></div>';
        stdfoot();
        exit;
    }

    $query = trim($_POST['query'] ?? '');

    if (!empty($query) && preg_match(DESTRUCTIVE_QUERY_PATTERN, $query) && ($_POST['confirm_destructive'] ?? '') !== '1') {
        $alert = 'warning';
        $rows_info = $lang->execute_sql_query['flash_destructive'];
        $needsConfirm = true;
    } elseif (!empty($query)) {
        // Save to history
        array_unshift($_SESSION['query_history'], [
            'query'     => $query,
            'timestamp' => time(),
        ]);
        $_SESSION['query_history'] = array_slice($_SESSION['query_history'], 0, 20);

        // Аудит: кто и какой именно SQL выполнил — отдельно от истории в сессии,
        // которая пропадает вместе с сессией и не видна другим админам.
        write_log('SQL Query Editor: ' . $artcore->user['username'] . ' executed: ' . str_replace(["\r", "\n"], ' ', $query));

        $t0      = microtime(true);
        // С PHP 8.1 mysqli бросает исключение вместо false: опечатка в запросе роняла страницу
        $query_error = '';
        try {
            $result = $mysqli->query($query);
        } catch (\mysqli_sql_exception $ex) {
            $result      = false;
            $query_error = $ex->getMessage();
        }
        $exec_time = round((microtime(true) - $t0) * 1000, 2);

        if ($result === false) {
            $alert = 'danger';
            // Сырой текст — экранируется один раз при выводе (раньше было двойное экранирование)
            $rows_info = $query_error !== '' ? $query_error : $mysqli->error;
        } elseif ($result instanceof \mysqli_result) {
            $num = $result->num_rows;
            $alert = 'success';
            $rows_info = ags_fmt($lang->execute_sql_query['flash_rows_returned'], $num);

            if ($num > 0) {
                $table = '<div class="qe-result-scroll"><table class="qe-table" id="qeResultTable">';
                $first = true;
                $rowNum = 0;
                while ($row = $result->fetch_assoc()) {
                    $rowNum++;
                    if ($first) {
                        $table .= '<thead><tr><th class="qe-col-num">#</th>';
                        foreach (array_keys($row) as $col) {
                            $table .= '<th>' . htmlspecialchars($col) . '</th>';
                        }
                        $table .= '</tr></thead><tbody>';
                        $first = false;
                    }
                    $table .= '<tr><td class="qe-col-num">' . $rowNum . '</td>';
                    foreach ($row as $val) {
                        $display = $val === null ? '<em class="qe-null">NULL</em>' : htmlspecialchars((string)$val);
                        $table .= '<td>' . $display . '</td>';
                    }
                    $table .= '</tr>';
                }
                $table .= '</tbody></table></div>';
            } else {
                $alert = 'info';
                $rows_info = $lang->execute_sql_query['flash_no_rows'];
            }
        } else {
            $affected = $mysqli->affected_rows;
            $alert    = 'success';
            $rows_info = ags_fmt($lang->execute_sql_query['flash_rows_affected'], max(0, $affected));
        }
    } else {
        $alert     = 'warning';
        $rows_info = $lang->execute_sql_query['flash_empty_query'];
    }
}

// ── KPI stats ─────────────────────────────────────────────────────────────────
// Считаем после выполнения запроса, чтобы плитки отражали изменения (CREATE/DROP и т.п.)
$kpi = ['version' => '—', 'tables' => 0, 'size' => 0, 'rows' => 0];
if ($db_ok) {
    $kpi['version'] = (string)$mysqli->server_info;
    $kres = $mysqli->query(
        'SELECT COUNT(*) AS t, COALESCE(SUM(data_length + index_length), 0) AS sz, COALESCE(SUM(table_rows), 0) AS rw
           FROM information_schema.tables
          WHERE table_schema = DATABASE()'
    );
    if ($kres instanceof \mysqli_result) {
        $k = $kres->fetch_assoc() ?: [];
        $kpi['tables'] = (int)($k['t']  ?? 0);
        $kpi['size']   = (int)($k['sz'] ?? 0);
        $kpi['rows']   = (int)($k['rw'] ?? 0);
        $kres->free();
    }
}

$qe_bytes = static function (int $b): string {
    global $lang;
    $L = $lang->execute_sql_query;
    $u = [$L['unit_b'], $L['unit_kb'], $L['unit_mb'], $L['unit_gb'], $L['unit_tb']];
    $i = 0;
    $v = (float)$b;
    while ($v >= 1024 && $i < count($u) - 1) {
        $v /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)$b : number_format($v, 2)) . ' ' . $u[$i];
};

$historyCount = count($_SESSION['query_history']);

$alertIcon = match ($alert) {
    'success' => 'fa-circle-check',
    'danger'  => 'fa-circle-xmark',
    'warning' => 'fa-triangle-exclamation',
    default   => 'fa-circle-info',
};

// ── Шпаргалки ─────────────────────────────────────────────────────────────────
// 'read' только показывают, 'write' меняют данные. В 'write' почти везде стоит id = 0 (tid, cronid):
// пока номер не заменён, запрос не затронет ни одной строки. Сразу срабатывают
// только set_group_zero и unset_free_all. Название кнопки: opt_ex_<ключ>.
$examples = [
    'users' => [
        'icon'  => 'fa-users',
        'read'  => [
            'all_users' => "SELECT * FROM users LIMIT 20;",
            'active_users' => "SELECT id, username, email FROM users WHERE enabled = 'yes' LIMIT 50;",
            'user_by_name' => "SELECT id, username, email, usergroup, enabled, ustatus\nFROM users WHERE username LIKE '%name%';",
            'group_zero' => "SELECT id, username, email, usergroup FROM users WHERE usergroup = 1;",
            'group_missing' => "SELECT u.id, u.username, u.usergroup\nFROM users u LEFT JOIN usergroups g ON g.gid = u.usergroup\nWHERE g.gid IS NULL;",
            'users_by_group' => "SELECT g.gid, g.title, COUNT(u.id) AS users\nFROM usergroups g LEFT JOIN users u ON u.usergroup = g.gid\nGROUP BY g.gid, g.title ORDER BY g.gid;",
            'new_users' => "SELECT id, username, email, FROM_UNIXTIME(added) AS registered\nFROM users WHERE added > UNIX_TIMESTAMP() - 7 * 86400\nORDER BY added DESC;",
            'inactive_users' => "SELECT id, username, FROM_UNIXTIME(lastactive) AS last_seen\nFROM users WHERE lastactive < UNIX_TIMESTAMP() - 90 * 86400\nORDER BY lastactive LIMIT 100;",
            'unconfirmed' => "SELECT id, username, email, FROM_UNIXTIME(added) AS registered\nFROM users WHERE ustatus = 'pending';",
            'disabled_users' => "SELECT id, username, usergroup FROM users WHERE enabled = 'no';",
            'warned_users' => "SELECT id, username, warned, leechwarn, FROM_UNIXTIME(warneduntil) AS warned_until\nFROM users WHERE warned = 'yes' OR leechwarn = 'yes';",
            'same_ip' => "SELECT INET6_NTOA(lastip) AS ip, COUNT(*) AS users, GROUP_CONCAT(username SEPARATOR ', ') AS names\nFROM users WHERE lastip IS NOT NULL AND lastip <> ''\nGROUP BY lastip HAVING COUNT(*) > 1 ORDER BY users DESC;",
            'top_upload' => "SELECT id, username, ROUND(uploaded / POW(1024, 3), 2) AS up_gb, ROUND(downloaded / POW(1024, 3), 2) AS down_gb\nFROM users ORDER BY uploaded DESC LIMIT 20;",
            'low_ratio' => "SELECT id, username, ROUND(uploaded / downloaded, 2) AS ratio\nFROM users WHERE downloaded > 0 AND uploaded / downloaded < 0.5\nORDER BY ratio LIMIT 50;",
        ],
        'write' => [
            'set_group_zero' => "UPDATE users SET usergroup = 2 WHERE usergroup = 0;",
            'set_group_one' => "UPDATE users SET usergroup = 2 WHERE id = 0;",
            'set_confirmed' => "UPDATE users SET ustatus = 'confirmed' WHERE id = 0;",
            'set_enabled' => "UPDATE users SET enabled = 'yes' WHERE id = 0;",
            'reset_lockout' => "UPDATE users SET loginattempts = 0, loginlockoutexpiry = 0 WHERE id = 0;",
            'clear_warning' => "UPDATE users SET warned = 'no', leechwarn = 'no', warneduntil = 0, leechwarnuntil = 0 WHERE id = 0;",
            'add_upload' => "UPDATE users SET uploaded = uploaded + 10 * 1024 * 1024 * 1024 WHERE id = 0;",
            'add_bonus' => "UPDATE users SET seedbonus = seedbonus + 100 WHERE id = 0;",
            'add_invite' => "UPDATE users SET invites = invites + 1 WHERE id = 0;",
        ],
    ],
    'torrents' => [
        'icon'  => 'fa-magnet',
        'read'  => [
            'new_torrents' => "SELECT t.id, t.name, u.username, FROM_UNIXTIME(t.added) AS added\nFROM torrents t LEFT JOIN users u ON u.id = t.owner\nORDER BY t.added DESC LIMIT 20;",
            'dead_torrents' => "SELECT id, name, leechers, FROM_UNIXTIME(last_action) AS last_action\nFROM torrents WHERE seeders = 0 ORDER BY last_action LIMIT 100;",
            'big_torrents' => "SELECT id, name, ROUND(size / POW(1024, 3), 2) AS size_gb\nFROM torrents ORDER BY size DESC LIMIT 20;",
            'top_torrents' => "SELECT id, name, times_completed, seeders, leechers\nFROM torrents ORDER BY times_completed DESC LIMIT 20;",
            'free_torrents' => "SELECT id, name, free, silver, doubleupload FROM torrents WHERE free = 'yes';",
            'by_category' => "SELECT c.id, c.name, COUNT(t.id) AS torrents\nFROM categories c LEFT JOIN torrents t ON t.category = c.id\nGROUP BY c.id, c.name ORDER BY torrents DESC;",
            'top_uploaders' => "SELECT u.id, u.username, COUNT(*) AS torrents\nFROM torrents t JOIN users u ON u.id = t.owner\nGROUP BY u.id, u.username ORDER BY torrents DESC LIMIT 20;",
            'no_owner' => "SELECT t.id, t.name, t.owner\nFROM torrents t LEFT JOIN users u ON u.id = t.owner\nWHERE u.id IS NULL;",
            'active_peers' => "SELECT u.username, t.name, p.seeder, p.agent, FROM_UNIXTIME(p.last_action) AS last_action\nFROM peers p LEFT JOIN users u ON u.id = p.userid LEFT JOIN torrents t ON t.id = p.torrent\nORDER BY p.last_action DESC LIMIT 50;",
        ],
        'write' => [
            'set_free' => "UPDATE torrents SET free = 'yes' WHERE id = 0;",
            'unset_free_all' => "UPDATE torrents SET free = 'no' WHERE free = 'yes';",
            'set_sticky' => "UPDATE torrents SET sticky = 'yes' WHERE id = 0;",
            'set_category' => "UPDATE torrents SET category = 1 WHERE id = 0;",
            'set_owner' => "UPDATE torrents SET owner = 1 WHERE id = 0;",
        ],
    ],
    'forum' => [
        'icon'  => 'fa-comments',
        'read'  => [
            'last_threads' => "SELECT tid, subject, username, replies, FROM_UNIXTIME(dateline) AS created\nFROM threads WHERE visible = 1 ORDER BY dateline DESC LIMIT 20;",
            'last_posts' => "SELECT pid, tid, username, LEFT(message, 100) AS message, FROM_UNIXTIME(dateline) AS created\nFROM posts WHERE visible = 1 ORDER BY dateline DESC LIMIT 20;",
            'forum_ids' => "SELECT fid, name, type, pid, threads, posts FROM forums ORDER BY pid, disporder;",
            'unapproved' => "SELECT p.pid, p.tid, p.username, t.subject\nFROM posts p JOIN threads t ON t.tid = p.tid\nWHERE p.visible = 0 OR t.visible = 0;",
            'redirects' => "SELECT tid, fid, subject, closed FROM threads WHERE closed LIKE 'moved|%';",
            'delayed_tasks' => "SELECT did, type, tids, fid, FROM_UNIXTIME(delaydateline) AS runs_at\nFROM delayedmoderation ORDER BY delaydateline;",
        ],
        'write' => [
            'close_thread' => "UPDATE threads SET closed = '1' WHERE tid = 0 AND closed NOT LIKE 'moved|%';",
            'open_thread' => "UPDATE threads SET closed = '' WHERE tid = 0 AND closed NOT LIKE 'moved|%';",
            'stick_thread' => "UPDATE threads SET sticky = 1 WHERE tid = 0;",
        ],
    ],
    'system' => [
        'icon'  => 'fa-gears',
        'read'  => [
            'show_tables' => "SHOW TABLES;",
            'table_sizes' => "SELECT table_name, ROUND((data_length+index_length)/1024/1024,2) AS size_mb FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY size_mb DESC;",
            'describe' => "DESCRIBE users;",
            'show_index' => "SHOW INDEX FROM users;",
            'groups' => "SELECT gid, title, isbannedgroup, isvipgroup, canstaffpanel FROM usergroups ORDER BY gid;",
            'find_setting' => "SELECT sid, name, value FROM settings WHERE name LIKE '%name%';",
            'cron_jobs' => "SELECT cronid, filename, active, ROUND(minutes / 60) AS every_min, FROM_UNIXTIME(nextrun) AS next_run\nFROM cron ORDER BY nextrun;",
            'site_log' => "SELECT id, FROM_UNIXTIME(added) AS added, uid, txt FROM sitelog ORDER BY id DESC LIMIT 50;",
            'failed_logins' => "SELECT FROM_UNIXTIME(l.datetime) AS date, u.username, l.ip, l.country, l.user_agent\nFROM login_log l LEFT JOIN users u ON u.id = l.uid\nWHERE l.status = 'fail' ORDER BY l.id DESC LIMIT 50;",
            'thread_status' => "SHOW STATUS LIKE 'Threads%';",
            'process_list' => "SHOW FULL PROCESSLIST;",
            'check_table' => "CHECK TABLE users;",
        ],
        'write' => [
            'run_cron' => "UPDATE cron SET nextrun = 0 WHERE cronid = 0;",
        ],
    ],
];

// Строки для JS: ключи js_* без префикса
$qe_js_lang = [];
foreach ($lang->execute_sql_query as $k => $v) {
    if (str_starts_with((string)$k, 'js_')) {
        $qe_js_lang[substr((string)$k, 3)] = $v;
    }
}

stdhead($lang->execute_sql_query['page_title']);
?>
<link rel="stylesheet" href="<?= $BASEURL ?>/include/templates/default/style/sweetalert2.min.css">
<link rel="stylesheet" href="<?= $BASEURL ?>/admin/templates/execute_sql_query.css?ver=3">

<div class="qe-wrap">

    <!-- Header -->
    <div class="qe-panel qe-header">
        <div class="qe-header-icon"><i class="fa-solid fa-terminal"></i></div>
        <div class="qe-header-text">
            <h2><?= htmlspecialchars($lang->execute_sql_query['page_title']) ?></h2>
            <p><?= htmlspecialchars($lang->execute_sql_query['sub_header']) ?></p>
        </div>
        <span class="qe-conn <?= $db_ok ? 'qe-conn-ok' : 'qe-conn-err' ?>">
            <i class="fa-solid <?= $db_ok ? 'fa-plug-circle-check' : 'fa-plug-circle-xmark' ?>"></i>
            <?= htmlspecialchars($db_ok ? $lang->execute_sql_query['conn_ok'] : $lang->execute_sql_query['conn_off']) ?>
        </span>
    </div>

    <!-- KPI tiles -->
    <div class="qe-kpis">
        <div class="qe-kpi">
            <div class="qe-kpi-icon qe-soft-<?= $db_ok ? 'success' : 'danger' ?>"><i class="fa-solid fa-database"></i></div>
            <div class="qe-kpi-body">
                <div class="qe-kpi-label"><?= htmlspecialchars($lang->execute_sql_query['lbl_database']) ?></div>
                <div class="qe-kpi-value" title="<?= htmlspecialchars($db_name) ?>"><?= htmlspecialchars($db_name) ?></div>
            </div>
        </div>
        <div class="qe-kpi">
            <div class="qe-kpi-icon qe-soft-primary"><i class="fa-solid fa-server"></i></div>
            <div class="qe-kpi-body">
                <div class="qe-kpi-label"><?= htmlspecialchars($lang->execute_sql_query['lbl_mysql_version']) ?></div>
                <div class="qe-kpi-value"><?= htmlspecialchars($kpi['version']) ?></div>
            </div>
        </div>
        <div class="qe-kpi">
            <div class="qe-kpi-icon qe-soft-info"><i class="fa-solid fa-table"></i></div>
            <div class="qe-kpi-body">
                <div class="qe-kpi-label"><?= htmlspecialchars($lang->execute_sql_query['lbl_tables']) ?></div>
                <div class="qe-kpi-value"><?= number_format($kpi['tables']) ?></div>
                <div class="qe-kpi-sub"><?= htmlspecialchars(ags_fmt($lang->execute_sql_query['sub_rows'], number_format($kpi['rows']))) ?></div>
            </div>
        </div>
        <div class="qe-kpi">
            <div class="qe-kpi-icon qe-soft-warning"><i class="fa-solid fa-hard-drive"></i></div>
            <div class="qe-kpi-body">
                <div class="qe-kpi-label"><?= htmlspecialchars($lang->execute_sql_query['lbl_size']) ?></div>
                <div class="qe-kpi-value"><?= htmlspecialchars($qe_bytes($kpi['size'])) ?></div>
                <div class="qe-kpi-sub"><?= htmlspecialchars($lang->execute_sql_query['sub_size']) ?></div>
            </div>
        </div>
    </div>

    <?php if (!$db_ok): ?>
    <div class="qe-msg qe-msg-danger qe-mb">
        <i class="fa-solid fa-circle-xmark"></i>
        <span><?= htmlspecialchars($lang->execute_sql_query['flash_db_failed']) ?></span>
    </div>
    <?php endif; ?>

    <!-- Editor -->
    <div class="qe-panel qe-editor-panel">
        <form method="post" id="qeForm">
            <input type="hidden" name="do" value="ts_execute_sql_query">
            <input type="hidden" name="my_post_key" value="<?= $artcore->post_code ?>">
            <input type="hidden" name="confirm_destructive" id="confirmDestructive" value="0">

            <div class="qe-editor-head">
                <span class="qe-dots" aria-hidden="true"><i></i><i></i><i></i></span>
                <span class="qe-editor-title"><i class="fa-solid fa-code"></i> query.sql</span>
                <span class="qe-editor-db"><i class="fa-solid fa-database"></i> <?= htmlspecialchars($db_name) ?></span>
            </div>

            <textarea name="query" id="query" spellcheck="false"
                      placeholder="-- <?= htmlspecialchars($lang->execute_sql_query['ph_query']) ?>&#10;SELECT * FROM users LIMIT 10;"
            ><?= htmlspecialchars($query) ?></textarea>

            <div class="qe-toolbar">
                <div class="qe-tool-group">
                    <button type="button" class="qe-btn qe-btn-ghost" id="qeFormat">
                        <i class="fa-solid fa-align-left"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_format']) ?>
                    </button>
                    <button type="button" class="qe-btn qe-btn-ghost" id="qeHistory"
                            data-bs-toggle="modal" data-bs-target="#histModal">
                        <i class="fa-solid fa-clock-rotate-left"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_history']) ?>
                        <?php if ($historyCount > 0): ?>
                        <span class="qe-count"><?= $historyCount ?></span>
                        <?php endif; ?>
                    </button>
                    <button type="button" class="qe-btn qe-btn-ghost" id="qeClear">
                        <i class="fa-solid fa-eraser"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_clear']) ?>
                    </button>
                </div>
                <button type="submit" class="qe-btn qe-btn-run">
                    <i class="fa-solid fa-play"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_execute']) ?>
                </button>
            </div>
        </form>
    </div>

    <!-- Examples -->
    <div class="qe-panel qe-examples">
        <div class="qe-section-title"><i class="fa-solid fa-lightbulb"></i> <?= htmlspecialchars($lang->execute_sql_query['sec_examples']) ?></div>
        <div class="qe-ex-tabs" role="tablist">
            <?php foreach ($examples as $key => $group): ?>
            <button type="button" class="qe-ex-tab<?= $key === 'users' ? ' active' : '' ?>" role="tab"
                    data-bs-toggle="pill" data-bs-target="#qeEx-<?= $key ?>"
                    aria-controls="qeEx-<?= $key ?>" aria-selected="<?= $key === 'users' ? 'true' : 'false' ?>">
                <i class="fa-solid <?= $group['icon'] ?>"></i> <?= htmlspecialchars($lang->execute_sql_query['tab_ex_' . $key]) ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="tab-content">
            <?php foreach ($examples as $key => $group): ?>
            <div class="tab-pane<?= $key === 'users' ? ' active' : '' ?>" id="qeEx-<?= $key ?>" role="tabpanel">
                <?php foreach (['read' => 'fa-magnifying-glass', 'write' => 'fa-pen'] as $kind => $icon): ?>
                <div class="qe-ex-label"><?= htmlspecialchars($lang->execute_sql_query['lbl_ex_' . $kind]) ?></div>
                <div class="qe-ex-list">
                    <?php foreach ($group[$kind] as $name => $sql): ?>
                    <button type="button" class="qe-ex-btn qe-ex-<?= $kind ?>" data-q="<?= htmlspecialchars($sql) ?>" title="<?= htmlspecialchars($sql) ?>">
                        <i class="fa-solid <?= $icon ?>"></i> <?= htmlspecialchars($lang->execute_sql_query['opt_ex_' . $name]) ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Results -->
    <?php if (!empty($alert)): ?>
    <div class="qe-panel qe-result">
        <div class="qe-result-head">
            <div class="qe-section-title"><i class="fa-solid fa-table-cells"></i> <?= htmlspecialchars($lang->execute_sql_query['sec_result']) ?></div>
            <div class="qe-result-meta">
                <?php if ($exec_time !== null): ?>
                <span class="qe-badge qe-soft-secondary">
                    <i class="fa-solid fa-stopwatch"></i> <?= htmlspecialchars(ags_fmt($lang->execute_sql_query['lbl_exec_ms'], $exec_time)) ?>
                </span>
                <?php endif; ?>
                <span class="qe-badge qe-soft-<?= $alert ?>">
                    <i class="fa-solid <?= $alertIcon ?>"></i>
                    <?= htmlspecialchars($alert === 'danger' ? $lang->execute_sql_query['lbl_error'] : $rows_info) ?>
                </span>
                <?php if (!empty($table)): ?>
                <button type="button" class="qe-btn qe-btn-ghost qe-btn-sm" id="qeCopyCsv">
                    <i class="fa-solid fa-file-csv"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_copy_csv']) ?>
                </button>
                <?php endif; ?>
            </div>
        </div>
        <div class="qe-result-body">
            <?php if (empty($table)): ?>
            <div class="qe-msg qe-msg-<?= $alert ?>">
                <i class="fa-solid <?= $alertIcon ?>"></i>
                <span><?= htmlspecialchars($rows_info) ?></span>
            </div>
            <?php endif; ?>
            <?= $table ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- History Modal -->
    <div class="modal fade qe-modal" id="histModal" tabindex="-1" aria-labelledby="histModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div class="qe-header-icon qe-header-icon-sm"><i class="fa-solid fa-clock-rotate-left"></i></div>
                    <h5 class="modal-title" id="histModalLabel"><?= htmlspecialchars($lang->execute_sql_query['sec_history']) ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars($lang->execute_sql_query['btn_close']) ?>"></button>
                </div>
                <div class="modal-body p-0">
                    <?php if ($historyCount > 0): ?>
                        <?php foreach ($_SESSION['query_history'] as $i => $h): ?>
                        <div class="qe-history-item" data-q="<?= htmlspecialchars($h['query']) ?>" title="<?= htmlspecialchars($lang->execute_sql_query['tip_load_query']) ?>">
                            <div class="qe-history-num">#<?= $historyCount - $i ?></div>
                            <div class="qe-history-main">
                                <div class="qe-history-meta">
                                    <i class="fa-regular fa-clock"></i> <?= date('Y-m-d H:i:s', $h['timestamp']) ?>
                                </div>
                                <div class="qe-history-query">
                                    <?= htmlspecialchars(mb_substr($h['query'], 0, 120))
                                        . (mb_strlen($h['query']) > 120 ? '…' : '') ?>
                                </div>
                            </div>
                            <i class="fa-solid fa-arrow-turn-up qe-history-load"></i>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="qe-empty">
                            <i class="fa-solid fa-inbox"></i>
                            <p><?= htmlspecialchars($lang->execute_sql_query['hint_history_empty']) ?></p>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <?php if ($historyCount > 0): ?>
                    <form method="post" id="qeClearHistoryForm" class="me-auto">
                        <input type="hidden" name="do" value="ts_clear_history">
                        <input type="hidden" name="my_post_key" value="<?= $artcore->post_code ?>">
                        <button type="submit" class="qe-btn qe-btn-danger qe-btn-sm">
                            <i class="fa-solid fa-trash-can"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_clear_history']) ?>
                        </button>
                    </form>
                    <?php endif; ?>
                    <button type="button" class="qe-btn qe-btn-ghost qe-btn-sm" data-bs-dismiss="modal">
                        <i class="fa-solid fa-xmark"></i> <?= htmlspecialchars($lang->execute_sql_query['btn_close']) ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

</div><!-- /.qe-wrap -->

<script>
const AGS_LANG = <?= json_encode($qe_js_lang, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= $BASEURL ?>/scripts/sweetalert2.min.js"></script>
<script src="<?= $BASEURL ?>/admin/scripts/execute_sql_query.js?ver=3"></script>

<?php stdfoot(); ?>
