<?php
declare(strict_types=1);

/**
 * Announce Load Test — запуск announce_loadtest.php из админки.
 *
 * Тест идёт отдельным процессом php: страница его только запускает, останавливает и показывает ход.
 * Поэтому таймауты Nginx/Apache и закрытая вкладка ему не мешают.
 * Нагрузка возможна только на свой трекер: адрес берётся из BASEURL или это 127.0.0.1.
 */

if (!defined('STAFF_PANEL')) {
    http_response_code(403);
    exit('<div class="alert alert-danger m-3" role="alert"><strong>Access denied.</strong> Direct initialization of this file is not allowed.</div>');
}

global $BASEURL, $artcore, $artcore, $lang, $db, $cache, $_this_script_;

// Страница запускает процесс на сервере — только для сисопа, независимо от групп в staffpanel
if ((int)($artcore->user['usergroup'] ?? 0) !== UC_SYSOP) {
    print_no_permission(true);
    exit;
}

$lang->load('loadtest');

const LT_VERSION   = '1.3';
const LT_ASSET_VER = 3;
/** Путь к консольному PHP, если он не находится сам. Пример: 'C:\\php\\php.exe' */
const LT_PHP_BIN   = '';

const LT_CLI  = TSDIR . '/announce_loadtest.php';
const LT_LOG  = TSDIR . '/cache/announce_loadtest.log';
const LT_STOP = TSDIR . '/cache/announce_loadtest.stop';
const LT_LOCK = TSDIR . '/cache/announce_loadtest.lock';
/** Сколько секунд ждём, пока запущенный процесс возьмёт замок */
const LT_START_WAIT = 10;

/** Поле => [минимум, максимум, по умолчанию] */
const LT_LIMITS = [
    'users'    => [1, 20000, 200],
    'per_user' => [1, 20, 5],
    'torrents' => [1, 200, 20],
    'seeders'  => [0, 100, 70],
    'event_c'  => [1, 200, 25],
];
/** По этому домену тестовые аккаунты отличаются от настоящих. Зона .invalid не существует, письма на неё никуда не уйдут. */
const LT_EMAIL_DOMAIN = 'loadtest.invalid';
const LT_USERS_MAX    = 20000; // всего тестовых аккаунтов
const LT_ADD_CHUNK    = 1000;  // за один запрос, чтобы не упереться в таймаут
const LT_DEL_CHUNK    = 500;
const LT_STEPS_DEFAULT = '5,10,25,50,100';

function lt_php_bin(): ?string
{
    $exe  = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
    $dirs = [dirname(PHP_BINARY), PHP_BINDIR];
    if ($ini = php_ini_loaded_file()) $dirs[] = dirname($ini);
    if ($ext = realpath((string)ini_get('extension_dir'))) $dirs[] = dirname($ext);
    if (PHP_OS_FAMILY !== 'Windows') $dirs[] = '/usr/bin';

    $cand = LT_PHP_BIN !== '' ? [LT_PHP_BIN] : array_map(static fn(string $d): string => $d . DIRECTORY_SEPARATOR . $exe, $dirs);
    foreach ($cand as $f) {
        if (@is_file($f)) return $f;
    }
    return null;
}

/** Замок держит сам тест, поэтому «идёт или нет» верно даже после падения процесса. */
function lt_locked(): bool
{
    $h = @fopen(LT_LOCK, 'c');
    if (!$h) return false;
    $free = flock($h, LOCK_EX | LOCK_NB);
    if ($free) flock($h, LOCK_UN);
    fclose($h);
    return !$free;
}

/** @return array{state:string, events:list<array>, progress:?array, log:string, launch:?array} */
function lt_status(): array
{
    $events = [];
    $text = [];
    $progress = $launch = $end = null;
    $raw = is_file(LT_LOG) ? (string)@file_get_contents(LT_LOG) : '';
    foreach (preg_split('/\r\n|\n|\r/', $raw) ?: [] as $line) {
        if (!str_starts_with($line, '@@')) { $text[] = $line; continue; }
        $e = json_decode(substr($line, 2), true);
        if (!is_array($e)) continue;
        switch ($e['t'] ?? '') {
            case 'launch':   $launch = $e; break;
            case 'progress': $progress = $e; break;
            case 'end':      $end = $e; break;
            default:         $events[] = $e;
        }
    }
    $state = match (true) {
        $end !== null    => 'done',
        lt_locked()      => is_file(LT_STOP) ? 'stopping' : 'running',
        $launch === null => 'idle',
        time() - (int)($launch['time'] ?? 0) < LT_START_WAIT => 'running',
        default          => 'crashed',
    };
    return [
        'state'    => $state,
        'end'      => $end,
        'events'   => $events,
        'progress' => $progress,
        'launch'   => $launch,
        'log'      => mb_scrub(trim(implode("\n", $text)), 'UTF-8'),
    ];
}

/** Запускает процесс и не ждёт его. $args уже проверены, здесь только экранируются. */
function lt_launch(string $php, array $args): bool
{
    $cmd = [escapeshellarg($php)];
    // Тот же php.ini и те же расширения, что у сайта
    if ($ini = php_ini_loaded_file()) array_push($cmd, '-c', escapeshellarg($ini));
    if ($ext = realpath((string)ini_get('extension_dir'))) array_push($cmd, '-d', escapeshellarg('extension_dir=' . $ext));
    $cmd[] = escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, LT_CLI));
    foreach ([...$args, '--web', '--stop-file=' . LT_STOP, '--lang=' . (($GLOBALS['lang']->loadtest['log_lang'] ?? '') === 'ru' ? 'ru' : 'en')] as $a) $cmd[] = escapeshellarg($a);
    $line = implode(' ', $cmd);
    $log  = escapeshellarg(str_replace('/', DIRECTORY_SEPARATOR, LT_LOG));

    if (PHP_OS_FAMILY === 'Windows') {
        $p = @popen("start \"\" /B {$line} >> {$log} 2>&1 < NUL", 'r');
    } else {
        $p = @popen("nohup {$line} >> {$log} 2>&1 < /dev/null &", 'r');
    }
    if (!$p) return false;
    pclose($p);
    return true;
}

/** @return array{0:list<string>, 1:?string} аргументы и ключ ошибки */
function lt_args(array $in): array
{
    global $BASEURL;

    $args = [];
    foreach (LT_LIMITS as $k => [$min, $max]) {
        $v = $in[$k] ?? null;
        if (!is_string($v) || !ctype_digit($v) || (int)$v < $min || (int)$v > $max) return [[], 'err_range'];
        $args[] = '--' . str_replace('_', '-', $k) . '=' . (int)$v;
    }
    $steps = is_string($in['steps'] ?? null) ? preg_replace('/\s+/', '', $in['steps']) : '';
    if (!preg_match('/^\d{1,3}(,\d{1,3}){0,7}$/D', $steps)) return [[], 'err_steps'];
    foreach (explode(',', $steps) as $s) if ((int)$s < 1 || (int)$s > 500) return [[], 'err_steps'];
    $args[] = '--steps=' . $steps;

    $port = is_string($in['port'] ?? null) ? trim($in['port']) : '';
    if ($port !== '' && (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535)) return [[], 'err_port'];

    $base = parse_url((string)$BASEURL);
    $host = (string)($base['host'] ?? '');
    $path = rtrim((string)($base['path'] ?? ''), '/') . '/announce.php';
    if (!preg_match('/^[A-Za-z0-9.\-]+$/D', $host) || !preg_match('~^[A-Za-z0-9._/\-]+$~D', $path)) return [[], 'err_baseurl'];

    $route  = (string)($in['route'] ?? '');
    $scheme = match ($route) { 'local_http' => 'http', 'local_https' => 'https', default => '' };
    if ($scheme !== '') {
        $args[] = "--url={$scheme}://127.0.0.1" . ($port !== '' ? ':' . (int)$port : '') . $path;
        $args[] = '--host=' . $host;
        if ($scheme === 'https') $args[] = '--insecure'; // сертификат выписан на домен, а не на 127.0.0.1
    } else {
        $own    = isset($base['port']) ? ':' . $base['port'] : '';
        $args[] = '--url=' . (($base['scheme'] ?? '') === 'http' ? 'http' : 'https') . '://' . $host . $own . $path;
    }
    if (($in['fresh'] ?? '') === '1') $args[] = '--fresh';
    return [$args, null];
}

/** Скольких пользователей тест может взять: те же условия, что в announce_loadtest.php (кроме именинников). */
function lt_users_available(): int
{
    global $db;
    $q = $db->sql_query_prepared("SELECT COUNT(*) AS c FROM users u JOIN usergroups g ON g.gid = u.usergroup
        WHERE u.enabled = 'yes' AND u.candownload = 1 AND g.isbannedgroup = 0 AND CHAR_LENGTH(u.passkey) = 32
          AND NOT EXISTS (SELECT 1 FROM peers p WHERE p.userid = u.id)");
    return $q ? (int)($db->fetch_array($q)['c'] ?? 0) : 0;
}

/** Сколько тестовых аккаунтов создано на этой странице (старые testuser_* не считаются). */
function lt_users_count(): int
{
    global $db;
    $q = $db->sql_query_prepared('SELECT COUNT(*) AS c FROM users WHERE email LIKE ?', ['%@' . LT_EMAIL_DOMAIN]);
    return $q ? (int)($db->fetch_array($q)['c'] ?? 0) : 0;
}

/** Случайное имя: DarkWolf84, neo_hunter, xSilentFoxx… Только латиница, цифры и «_», 6–24 символа. */
function lt_random_name(): string
{
    static $a = ['Dark', 'Silent', 'Crazy', 'Iron', 'Neon', 'Frozen', 'Lucky', 'Wild', 'Cyber', 'Golden', 'Black', 'Red', 'Blue', 'Electric',
        'Mad', 'Old', 'Turbo', 'Hyper', 'Lost', 'Royal', 'Rusty', 'Sonic', 'Toxic', 'Velvet', 'Atomic', 'Binary', 'Cosmic', 'Digital', 'Epic',
        'Fast', 'Ghost', 'Heavy', 'Icy', 'Jolly', 'Lazy', 'Magic', 'Night', 'Quiet', 'Rapid', 'Secret', 'Solar', 'Storm', 'Urban', 'Vivid', 'Zen'];
    static $b = ['Wolf', 'Fox', 'Raven', 'Tiger', 'Hunter', 'Rider', 'Pilot', 'Ninja', 'Wizard', 'Dragon', 'Eagle', 'Falcon', 'Bear', 'Shark',
        'Viper', 'Cobra', 'Panda', 'Ranger', 'Knight', 'Pirate', 'Samurai', 'Monk', 'Baron', 'Driver', 'Coder', 'Gamer', 'Seeder', 'Beats',
        'Bass', 'Vinyl', 'Tape', 'Pixel', 'Robot', 'Rocket', 'Comet', 'Planet', 'River', 'Mountain', 'Forest', 'Thunder', 'Shadow', 'Blade',
        'Hammer', 'Anvil', 'Signal'];
    static $n = ['alex', 'ivan', 'maria', 'georgi', 'nikola', 'elena', 'stefan', 'petar', 'dimitar', 'viktor', 'boris', 'anna', 'martin', 'simona',
        'kalin', 'radost', 'emil', 'tom', 'lukas', 'nina', 'oscar', 'hugo', 'felix', 'clara', 'marco', 'paolo', 'jonas', 'erik', 'sven', 'milan'];
    $x = $a[array_rand($a)];
    $y = $b[array_rand($b)];
    $p = $n[array_rand($n)];
    $num = (string)random_int(1, 9999);
    return match (random_int(1, 8)) {
        1 => $x . $y . $num,
        2 => strtolower($x . '_' . $y) . random_int(1, 99),
        3 => $p . '_' . strtolower($y) . random_int(1, 99),
        4 => $p . random_int(1960, 2008) . substr(strtolower($x), 0, 3),
        5 => 'x' . $x . $y . 'x' . random_int(1, 99),
        6 => ucfirst($p) . $x . random_int(1, 999),
        7 => strtolower($y) . '_' . $p . $num,
        default => $x . ucfirst($p) . $num,
    };
}

/** Создаёт $count аккаунтов одним-двумя десятками INSERT. Возвращает, сколько создано. */
function lt_users_add(int $count): int
{
    global $db;

    $taken = [];
    $q = $db->sql_query_prepared('SELECT username FROM users');
    while ($q && ($r = $db->fetch_array($q))) $taken[strtolower((string)$r['username'])] = true;

    // Один хэш случайного пароля на всех: пароль нигде не сохраняется, войти под этими аккаунтами нельзя
    $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT);
    $cols = ['username', 'password', 'loginkey', 'email', 'ustatus', 'enabled', 'added', 'lastactive', 'lastvisit', 'regip', 'lastip',
        'passkey', 'usergroup', 'language', 'ignorelist', 'buddylist', 'pmfolders'];
    $ph   = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $made = 0;
    while ($made < $count) {
        $n = min(200, $count - $made);
        $params = [];
        for ($i = 0; $i < $n; $i++) {
            do { $name = lt_random_name(); } while (strlen($name) < 6 || strlen($name) > 24 || isset($taken[strtolower($name)]));
            $taken[strtolower($name)] = true;
            // Регистрация в прошлом, чтобы «последний зарегистрированный» на сайте не поменялся
            $added = TIMENOW - random_int(2 * 86400, 365 * 86400);
            $seen  = random_int($added, TIMENOW - 86400);
            $ip    = inet_pton('10.' . random_int(0, 255) . '.' . random_int(0, 255) . '.' . random_int(1, 254));
            array_push($params, $name, $hash, bin2hex(random_bytes(25)), strtolower($name) . '@' . LT_EMAIL_DOMAIN, 'confirmed', 'yes',
                $added, $seen, $seen, $ip, $ip, bin2hex(random_bytes(16)), UC_USER, 'english', '', '',
                '0**$%%$1**$%%$2**$%%$3**$%%$4**');
        }
        $ok = $db->sql_query_prepared('INSERT INTO users (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', array_fill(0, $n, $ph)), $params);
        if ($ok === false) break;
        $made += $n;
    }
    if ($made > 0) update_stats(['numusers' => '+' . $made]);
    return $made;
}

/** Удаляет до $count тестовых аккаунтов штатным обработчиком сайта, вместе со всем, что к ним привязано. */
function lt_users_delete(int $count): int
{
    global $db;
    $ids = [];
    $q = $db->sql_query_prepared('SELECT id FROM users WHERE email LIKE ? ORDER BY id LIMIT ' . $count, ['%@' . LT_EMAIL_DOMAIN]);
    while ($q && ($r = $db->fetch_array($q))) $ids[] = (int)$r['id'];
    if (!$ids) return 0;
    require_once INC_PATH . '/datahandler.php';
    require_once INC_PATH . '/datahandlers/user.php';
    $handler = new UserDataHandler('delete');
    return (int)($handler->delete_user($ids)['deleted_users'] ?? 0);
}

$ltT = static fn(string $k): string => (string)($lang->loadtest[$k] ?? $k);

// ── AJAX ──────────────────────────────────────────────────

$ltAjax = (string)($_GET['ajax'] ?? '');
if ($ltAjax !== '') {
    $reply = static function (array $data): never {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    };
    if ($ltAjax === 'status') $reply(['ok' => true] + lt_status());

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check((string)$artcore->get_input('my_post_key'), true)) {
        $reply(['ok' => false, 'error' => $ltT('err_csrf')]);
    }
    $who = (string)($artcore->user['username'] ?? 'unknown');

    if ($ltAjax === 'users_add' || $ltAjax === 'users_del') {
        // Во время теста трафик пользователей ещё не возвращён на место, трогать их нельзя
        if (lt_locked()) $reply(['ok' => false, 'error' => $ltT('err_busy')]);
        @set_time_limit(120);
        $have = lt_users_count();
        if ($ltAjax === 'users_add') {
            $want = $_POST['count'] ?? '';
            if (!is_string($want) || !ctype_digit($want) || (int)$want < 1 || $have + (int)$want > LT_USERS_MAX) {
                $reply(['ok' => false, 'error' => $ltT('err_users_max')]);
            }
            $done = lt_users_add(min((int)$want, LT_ADD_CHUNK));
            if ($done > 0) write_log("Announce load test: {$done} test accounts created by {$who}");
        } else {
            $done = lt_users_delete(LT_DEL_CHUNK);
            if ($done > 0) write_log("Announce load test: {$done} test accounts deleted by {$who}");
        }
        $left = lt_users_count();
        // Ничего не сделано, хотя было что делать: иначе страница повторяла бы запрос бесконечно
        if ($done < 1 && ($ltAjax === 'users_add' || $left > 0)) $reply(['ok' => false, 'error' => $ltT('err_users_db')]);
        $reply(['ok' => true, 'done' => $done, 'users' => $left, 'available' => lt_users_available()]);
    }

    if ($ltAjax === 'stop') {
        if (lt_locked()) {
            @touch(LT_STOP);
            write_log("Announce load test stopped by {$who}");
        }
        $reply(['ok' => true] + lt_status());
    }

    if ($ltAjax === 'start' || $ltAjax === 'cleanup') {
        if (in_array(lt_status()['state'], ['running', 'stopping'], true) || lt_locked()) $reply(['ok' => false, 'error' => $ltT('err_busy')]);
        $php = lt_php_bin();
        if ($php === null) $reply(['ok' => false, 'error' => $ltT('err_php')]);
        if (!is_file(LT_CLI) || !str_contains((string)file_get_contents(LT_CLI), 'const CLI_VERSION = 5;')) {
            $reply(['ok' => false, 'error' => $ltT('err_cli')]);
        }
        if ($ltAjax === 'cleanup') {
            $args = ['--cleanup'];
        } else {
            [$args, $err] = lt_args($_POST);
            if ($err !== null) $reply(['ok' => false, 'error' => $ltT($err)]);
        }
        @unlink(LT_STOP);
        $launch = ['t' => 'launch', 'time' => time(), 'by' => $who, 'cleanup' => $ltAjax === 'cleanup'];
        if (@file_put_contents(LT_LOG, '@@' . json_encode($launch, JSON_UNESCAPED_UNICODE) . "\n") === false) {
            $reply(['ok' => false, 'error' => $ltT('err_cache')]);
        }
        if (!lt_launch($php, $args)) {
            @unlink(LT_LOG);
            $reply(['ok' => false, 'error' => $ltT('err_launch')]);
        }
        write_log($ltAjax === 'cleanup'
            ? "Announce load test: leftovers removed by {$who}"
            : "Announce load test started by {$who} (" . implode(' ', $args) . ')');
        $reply(['ok' => true] + lt_status());
    }
    $reply(['ok' => false, 'error' => 'unknown action']);
}

// ── Страница ──────────────────────────────────────────────

$ltE   = static fn(string $k): string => htmlspecialchars((string)($lang->loadtest[$k] ?? $k), ENT_QUOTES);
$ltUrl = html_entity_decode((string)$_this_script_, ENT_QUOTES);

$ltWarn = [];
if (lt_php_bin() === null) $ltWarn[] = $ltE('err_php');
if (!is_file(LT_CLI) || !str_contains((string)file_get_contents(LT_CLI), 'const CLI_VERSION = 5;')) $ltWarn[] = $ltE('err_cli');
if (!is_writable(TSDIR . '/cache')) $ltWarn[] = $ltE('err_cache');

$ltJs = [];
foreach ((array)$lang->loadtest as $k => $v) {
    if (str_starts_with((string)$k, 'js_')) $ltJs[substr((string)$k, 3)] = (string)$v;
}
$ltPresets = [
    'quick'  => ['users' => 50,   'per_user' => 5, 'torrents' => 10, 'steps' => '5,10,25',         'event_c' => 10],
    'normal' => ['users' => 200,  'per_user' => 5, 'torrents' => 20, 'steps' => LT_STEPS_DEFAULT,  'event_c' => 25],
    'heavy'  => ['users' => 1000, 'per_user' => 5, 'torrents' => 50, 'steps' => '25,50,100,200',   'event_c' => 50],
];
$ltHost = htmlspecialchars((string)parse_url((string)$BASEURL, PHP_URL_HOST), ENT_QUOTES);
$ltFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

stdhead($lang->loadtest['page_title'] ?? 'Announce Load Test');
?>
<link rel="stylesheet" href="<?= $BASEURL ?>/include/templates/default/style/sweetalert2.min.css">
<link rel="stylesheet" href="<?= $BASEURL ?>/admin/templates/loadtest.css?ver=<?= LT_ASSET_VER ?>">

<div class="ltp-page container mt-4 mb-5" id="ltPage" data-url="<?= htmlspecialchars($ltUrl, ENT_QUOTES) ?>" data-key="<?= htmlspecialchars((string)$artcore->post_code, ENT_QUOTES) ?>">

    <div class="ltp-card ltp-header">
        <div class="ltp-header-icon"><i class="fa-solid fa-gauge-high"></i></div>
        <div>
            <h1 class="ltp-title"><?= $ltE('sec_title') ?> <span class="ltp-version">v<?= LT_VERSION ?></span></h1>
            <p class="ltp-subtitle"><?= $ltE('sec_subtitle') ?></p>
        </div>
    </div>

    <?php foreach ($ltWarn as $w): ?>
    <div class="ltp-note ltp-danger" role="alert"><i class="fa-solid fa-triangle-exclamation"></i><span><?= $w ?></span></div>
    <?php endforeach; ?>

    <div class="ltp-note ltp-warning"><i class="fa-solid fa-triangle-exclamation"></i><span><?= $ltE('warn_live') ?></span></div>

    <div class="ltp-kpis">
        <?php foreach ([
            ['rps',       'fa-bolt',                'primary', 'kpi_rps'],
            ['p95',       'fa-stopwatch',           'info',    'kpi_p95'],
            ['errors',    'fa-triangle-exclamation', 'danger', 'kpi_errors'],
            ['deadlocks', 'fa-lock',                'warning', 'kpi_deadlocks'],
        ] as [$id, $icon, $tone, $label]): ?>
        <div class="ltp-card ltp-kpi ltp-tone-<?= $tone ?>">
            <div class="ltp-kpi-icon"><i class="fa-solid <?= $icon ?>"></i></div>
            <div><div class="ltp-kpi-value" data-kpi="<?= $id ?>">—</div><div class="ltp-kpi-label"><?= $ltE($label) ?></div></div>
        </div>
        <?php endforeach; ?>
    </div>

    <form id="ltForm" class="ltp-card" autocomplete="off">
        <div class="ltp-card-head">
            <h2><?= $ltE('sec_settings') ?></h2>
            <div class="ltp-presets" role="group" aria-label="<?= $ltE('lbl_preset') ?>">
                <?php foreach ($ltPresets as $id => $p): ?>
                <button type="button" class="ltp-pill<?= $id === 'normal' ? ' is-active' : '' ?>" data-preset='<?= json_encode($p, $ltFlags) ?>'><?= $ltE('opt_' . $id) ?></button>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="ltp-fields">
            <?php foreach (['users', 'per_user', 'torrents', 'seeders', 'event_c'] as $k): [$min, $max, $def] = LT_LIMITS[$k]; ?>
            <label class="ltp-field">
                <span><?= $ltE('lbl_' . $k) ?><?php if ($k === 'users'): ?> (<?= $ltE('lbl_available') ?> <b id="ltAvailable"><?= number_format(lt_users_available()) ?></b>)<?php endif; ?></span>
                <input type="number" class="form-control" name="<?= $k ?>" min="<?= $min ?>" max="<?= $max ?>" value="<?= $def ?>" required>
            </label>
            <?php endforeach; ?>
            <label class="ltp-field">
                <span><?= $ltE('lbl_steps') ?></span>
                <input type="text" class="form-control" name="steps" value="<?= LT_STEPS_DEFAULT ?>" pattern="\s*\d{1,3}(\s*,\s*\d{1,3}){0,7}\s*" required>
            </label>
            <label class="ltp-field ltp-wide">
                <span><?= $ltE('lbl_route') ?></span>
                <select class="form-select" name="route">
                    <option value="local_http">http://127.0.0.1</option>
                    <option value="local_https">https://127.0.0.1</option>
                    <option value="site"><?= $ltHost ?></option>
                </select>
            </label>
            <label class="ltp-field">
                <span><?= $ltE('lbl_port') ?></span>
                <input type="number" class="form-control" name="port" min="1" max="65535" placeholder="<?= $ltE('ph_port') ?>">
            </label>
        </div>
        <label class="ltp-check form-check">
            <input class="form-check-input" type="checkbox" name="fresh" value="1">
            <span><?= $ltE('lbl_fresh') ?></span>
        </label>
        <p class="ltp-hint"><i class="fa-solid fa-circle-info"></i><?= $ltE('hint_who') ?> <?= $ltE('hint_settings') ?></p>
    </form>

    <form id="ltUsers" class="ltp-card" autocomplete="off">
        <div class="ltp-card-head"><h2><?= $ltE('sec_users') ?></h2><span class="ltp-count"><?= $ltE('lbl_users_have') ?> <b id="ltUsersHave"><?= number_format(lt_users_count()) ?></b></span></div>
        <div class="ltp-users">
            <label class="ltp-field">
                <span><?= $ltE('lbl_users_add') ?></span>
                <input type="number" class="form-control" name="count" min="1" max="<?= LT_USERS_MAX ?>" value="5000" required>
            </label>
            <button type="submit" class="ltp-pill ltp-pill-primary" id="ltUsersAdd"><i class="fa-solid fa-user-plus"></i><?= $ltE('btn_users_add') ?></button>
            <button type="button" class="ltp-pill ltp-pill-danger" id="ltUsersDel"><i class="fa-solid fa-user-minus"></i><?= $ltE('btn_users_del') ?></button>
            <span class="ltp-users-status" id="ltUsersStatus" role="status"></span>
        </div>
        <p class="ltp-hint"><i class="fa-solid fa-circle-info"></i><?= $ltE('hint_users') ?></p>
    </form>

    <div class="ltp-note" id="ltVerdict" role="status" hidden><i class="fa-solid"></i><span></span></div>

    <div class="ltp-card" id="ltResults" hidden>
        <div class="ltp-card-head"><h2><?= $ltE('sec_results') ?></h2></div>
        <div class="table-responsive">
            <table class="ltp-table">
                <thead><tr>
                    <th><?= $ltE('col_stage') ?></th>
                    <?php foreach (['col_conc', 'col_total', 'col_bad', 'col_rps', 'col_p50', 'col_p95', 'col_p99', 'col_max'] as $c): ?>
                    <th class="text-end"><?= $ltE($c) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody id="ltRows"></tbody>
            </table>
        </div>
        <div class="ltp-cols">
            <div><h3><?= $ltE('sec_checks') ?></h3><ul class="ltp-list" id="ltChecks"></ul></div>
            <div><h3><?= $ltE('sec_fails') ?></h3><ul class="ltp-list" id="ltFails"></ul></div>
        </div>
        <details class="ltp-log"><summary><?= $ltE('sec_log') ?></summary><pre id="ltLog"></pre></details>
    </div>

    <div class="ltp-bar">
        <div class="ltp-bar-status">
            <span id="ltStatus"><?= $ltE('js_st_idle') ?></span>
            <div class="ltp-progress" id="ltProgress" hidden><div></div></div>
        </div>
        <div class="ltp-bar-actions">
            <button type="button" class="ltp-pill" id="ltCleanup" title="<?= $ltE('tip_cleanup') ?>"><i class="fa-solid fa-broom"></i><?= $ltE('btn_cleanup') ?></button>
            <button type="button" class="ltp-pill ltp-pill-danger" id="ltStop" hidden><i class="fa-solid fa-stop"></i><?= $ltE('btn_stop') ?></button>
            <button type="submit" form="ltForm" class="ltp-pill ltp-pill-primary" id="ltStart"<?= $ltWarn ? ' disabled' : '' ?>><i class="fa-solid fa-play"></i><?= $ltE('btn_start') ?></button>
        </div>
    </div>
</div>

<script>const AGS_LANG = <?= json_encode($ltJs, $ltFlags) ?>;</script>
<script src="<?= $BASEURL ?>/scripts/sweetalert2.min.js"></script>
<script src="<?= $BASEURL ?>/admin/scripts/loadtest.js?ver=<?= LT_ASSET_VER ?>"></script>
<?php
stdfoot();
