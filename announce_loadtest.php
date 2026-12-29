<?php
declare(strict_types=1);

/**
 * Нагрузочный тест announce.php (ArtCore Tracker).
 *
 * Запуск из консоли на том же сервере, где стоит трекер, или кнопкой на странице admin/loadtest.php:
 *     php announce_loadtest.php --url=http://127.0.0.1/announce.php
 *     php announce_loadtest.php --help            (--lang=ru — на русском)
 *
 * Что делает:
 *   1. создаёт временные торренты и берёт пользователей из базы (сначала тестовых, потом обычных,
 *      кроме тех, кто сейчас что-то раздаёт или качает); их трафик запоминает;
 *   2. гонит started → обычные анонсы ступенями → дубли → completed → stopped;
 *   3. сверяет базу с тем, что отправил: трафик, сиды/личи, times_completed, дубли строк;
 *   4. удаляет за собой всё и возвращает трафик пользователей.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('memory_limit', '1024M'); // десятки тысяч пиров не влезают в обычные 128M
if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_cp_set')) @sapi_windows_cp_set(65001);

const CLI_VERSION = 5; // проверяет admin/loadtest.php
const NAME_PREFIX = '__announce_loadtest__';
const TEST_EMAIL  = '%@loadtest.invalid'; // тестовые аккаунты, их берём в первую очередь
const TEST_NAME   = 'testuser\\_%';
const MIB = 1048576;

// ── Параметры ─────────────────────────────────────────────

$opt = getopt('', ['url:', 'host:', 'root:', 'users:', 'torrents:', 'per-user:', 'seeders:', 'steps:', 'event-c:',
    'timeout:', 'user-like:', 'peer-prefix:', 'agent:', 'insecure', 'fresh', 'keep', 'cleanup', 'help', 'web', 'stop-file:', 'lang:']);
$opt = array_map(fn($v) => is_array($v) ? end($v) : $v, $opt); // параметр указан дважды — берём последний

$ru = ($opt['lang'] ?? 'en') === 'ru';

if (isset($opt['help'])) {
    echo tr(<<<EN
    php announce_loadtest.php [options]

      --url=URL          announce.php address (default: BASEURL/announce.php)
      --host=NAME        Host header, when --url points to 127.0.0.1
      --root=DIR         tracker folder (default: the folder of this script)
      --users=200        how many users to take from the database
      --per-user=5       torrents per user (peers = users x per-user)
      --torrents=20      how many temporary torrents to create
      --seeders=70       percentage of seeders, the rest are downloading
      --steps=5,10,25,50,100   steps: parallel requests
      --event-c=25       parallel requests for started/completed/stopped/duplicates
      --timeout=30       request timeout, seconds
      --user-like=MASK   only users whose name matches the mask, e.g. testuser\_%
      --peer-prefix=-qB5030-   start of the peer_id (8 characters)
      --agent=qBittorrent/5.0.3
      --fresh            new TCP connection for every request, as real clients do
      --insecure         do not verify the SSL certificate
      --keep             leave the test data in place (remove it later with --cleanup)
      --cleanup          only remove what a previous run left behind
      --lang=en          output language: en or ru
      --web, --stop-file=PATH   internal, used by the admin page

    EN, <<<RU
    php announce_loadtest.php [параметры]

      --url=URL          адрес announce.php (по умолчанию BASEURL/announce.php)
      --host=NAME        заголовок Host, если --url указывает на 127.0.0.1
      --root=DIR         папка трекера (по умолчанию папка этого скрипта)
      --users=200        сколько пользователей взять из базы
      --per-user=5       на скольких торрентах сидит каждый (пиров = users × per-user)
      --torrents=20      сколько временных торрентов создать
      --seeders=70       процент сидов, остальные качают
      --steps=5,10,25,50,100   ступени: одновременных запросов
      --event-c=25       одновременных запросов для started/completed/stopped/дублей
      --timeout=30       таймаут запроса, секунд
      --user-like=MASK   взять только имена по маске, например testuser\_%
      --peer-prefix=-qB5030-   начало peer_id (8 символов)
      --agent=qBittorrent/5.0.3
      --fresh            новое TCP-соединение на каждый запрос, как у настоящих клиентов
      --insecure         не проверять SSL-сертификат
      --keep             не убирать за собой (потом запустить с --cleanup)
      --cleanup          только убрать следы прошлого запуска
      --lang=en          язык вывода: en или ru
      --web, --stop-file=PATH   служебные, для страницы в админке

    RU);
    exit(0);
}

$web = isset($opt['web']);
foreach (['curl', 'mysqli'] as $ext) if (!extension_loaded($ext)) fail(tr("the {$ext} PHP extension is missing", "нет расширения PHP: {$ext}"));

$root       = rtrim((string)($opt['root'] ?? __DIR__), '/\\');
$stopFile   = (string)($opt['stop-file'] ?? '');
$stop       = false;
$cacheDir   = $root . '/cache';
if (!is_dir($cacheDir) || !is_writable($cacheDir)) fail(tr("{$cacheDir} does not exist or is not writable", "нет папки {$cacheDir} или в неё нельзя писать"));

// Замок держится до конца процесса и снимается сам, даже если процесс убили
$lock = fopen($cacheDir . '/announce_loadtest.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) fail(tr('a test is already running, only one can run at a time', 'тест уже идёт, второй одновременно запускать нельзя'));

$cfg        = load_config($root);
$userCount  = max(1, (int)($opt['users'] ?? 200));
$torrentCnt = max(1, (int)($opt['torrents'] ?? 20));
$perUser    = max(1, min((int)($opt['per-user'] ?? 5), $torrentCnt));
$seedPct    = max(0, min(100, (int)($opt['seeders'] ?? 70)));
$steps      = array_values(array_filter(array_map('intval', explode(',', (string)($opt['steps'] ?? '5,10,25,50,100'))), fn($n) => $n > 0));
$eventC     = max(1, (int)($opt['event-c'] ?? 25));
$timeout    = max(1, (int)($opt['timeout'] ?? 30));
$userLike   = (string)($opt['user-like'] ?? '%');
$peerPrefix = (string)($opt['peer-prefix'] ?? '-qB5030-');
$agent      = (string)($opt['agent'] ?? 'qBittorrent/5.0.3');
$interval   = max(60, (int)($cfg['announce_interval'] ?? 0) ?: 1800);
$url        = (string)($opt['url'] ?? (rtrim((string)($cfg['BASEURL'] ?? ''), '/') . '/announce.php'));
if (!$steps) fail(tr('--steps is empty', '--steps пустой'));
if (strlen($peerPrefix) !== 8) fail(tr('--peer-prefix must be exactly 8 characters', '--peer-prefix должен быть ровно 8 символов'));
if (!preg_match('~^https?://~i', $url)) fail(tr('the address is not valid, set --url=http://127.0.0.1/announce.php', 'не понятен адрес, укажи --url=http://127.0.0.1/announce.php'));

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($cfg['mysql_host'], $cfg['mysql_user'], $cfg['mysql_pass'], $cfg['mysql_db']);
    $db->set_charset('utf8mb4');
} catch (mysqli_sql_exception $e) {
    fail(tr('cannot connect to the database: ', 'нет подключения к базе: ') . $e->getMessage());
}

// Здесь лежит трафик пользователей до теста: если скрипт оборвётся, следующий запуск всё вернёт.
// Папка cache/ общая для консоли и веб-сервера и закрыта от скачивания через .htaccess.
$stateFile = $cacheDir . '/announce_loadtest_state.json';

if (isset($opt['cleanup'])) { cleanup($db, $stateFile); event(['t' => 'end', 'ok' => true, 'cleanup' => true]); exit(0); }
if (is_file($stateFile)) { say(tr('The previous run did not clean up, doing it now.', 'Прошлый запуск не убрал за собой, убираю.')); cleanup($db, $stateFile); }

// Ctrl+C: доводим до уборки, а не бросаем на полпути
if ($web) {
    // остановка приходит через --stop-file
} elseif (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(function () { $GLOBALS['stop'] = true; });
} elseif (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT,  function () { $GLOBALS['stop'] = true; });
    pcntl_signal(SIGTERM, function () { $GLOBALS['stop'] = true; });
}

$exit = 1;
try {
    $exit = run_test() ? 0 : 1;
} catch (Throwable $e) {
    event(['t' => 'error', 'msg' => $e->getMessage()]);
    say(tr("\nERROR: ", "\nОШИБКА: ") . $e->getMessage() . ($e instanceof RuntimeException && !$e instanceof mysqli_sql_exception ? '' : tr(' (line ', ' (строка ') . $e->getLine() . ')'));
} finally {
    if (isset($opt['keep'])) {
        say(tr("\nTest data was left in place (--keep). To remove it: php ", "\nСледы теста оставлены (--keep). Убрать: php ") . basename(__FILE__) . ' --cleanup');
    } elseif (is_file($stateFile)) {
        sleep(1); // даём серверу дожевать последние запросы
        cleanup($db, $stateFile);
    }
    event(['t' => 'end', 'ok' => $exit === 0, 'stopped' => $stop]);
}
exit($exit);

// ── Тест ──────────────────────────────────────────────────

function run_test(): bool
{
    global $db, $cfg, $url, $steps, $eventC, $interval, $userCount, $torrentCnt, $perUser, $seedPct, $userLike, $peerPrefix, $stateFile, $stop;

    $snatch = ($cfg['snatchmod'] ?? '') === 'yes';
    say(tr("Address:    {$url}", "Адрес:      {$url}"));
    $total = $userCount * $perUser;
    say(tr("Load:       {$userCount} users x {$perUser} torrents = {$total} peers on {$torrentCnt} torrents",
        "Нагрузка:   {$userCount} пользователей × {$perUser} торрентов = {$total} пиров на {$torrentCnt} торрентах"));
    $engines = [];
    foreach ($db->query("SELECT TABLE_NAME n, ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                         AND TABLE_NAME IN ('peers','users','snatched','torrents')") as $r) $engines[] = $r['n'] . '=' . $r['e'];
    say(tr('Database:   ', 'База:       ') . $db->server_info . '; ' . implode(', ', $engines));
    say(tr('Settings:   interval=', 'Настройки:  interval=') . $interval . ', announce_wait=' . (int)($cfg['announce_wait'] ?? 0)
        . ', snatchmod=' . ($cfg['snatchmod'] ?? '') . ', checkconnectable=' . ($cfg['checkconnectable'] ?? '') . ', nc=' . ($cfg['nc'] ?? ''));
    if (!in_array((string)($cfg['checkconnectable'] ?? ''), ['', '0', 'no'], true)) {
        say(tr("WARNING: checkconnectable is on. The announce knocks on the peer's port and waits up to 1.5 s,\n"
          . '            but test peers have no open ports. Reply times will mostly show this waiting.',
            "ВНИМАНИЕ: checkconnectable включён. Анонс стучится на порт пира и ждёт до 1.5 с,\n"
          . '            а портов у тестовых пиров нет. Время ответа покажет в основном это ожидание.'));
    }

    // Не берём: именинников (другой множитель трафика, сверка стала бы неточной)
    // и тех, у кого есть пиры: их настоящий трафик не должен смешаться с тестовым
    $bday = '^(0?' . date('j') . '-0?' . date('n') . '-[0-9]+|[0-9]{4}-0?' . date('n') . '-0?' . date('j') . ')$';
    $testEmail = TEST_EMAIL;
    $testName  = TEST_NAME;
    $st = $db->prepare("SELECT u.id, u.passkey, u.uploaded, u.downloaded, g.canfreeleech
        FROM users u JOIN usergroups g ON g.gid = u.usergroup
        WHERE u.username LIKE ? AND u.enabled = 'yes' AND u.candownload = 1 AND g.isbannedgroup = 0
          AND CHAR_LENGTH(u.passkey) = 32 AND u.birthday NOT REGEXP ?
          AND NOT EXISTS (SELECT 1 FROM peers p WHERE p.userid = u.id)
        ORDER BY (u.email LIKE ? OR u.username LIKE ?) DESC, u.id LIMIT ?");
    $st->bind_param('ssssi', $userLike, $bday, $testEmail, $testName, $userCount);
    $st->execute();
    $users = [];
    foreach ($st->get_result() as $r) $users[(int)$r['id']] = $r;
    if (!$users) throw new RuntimeException(tr("no suitable users for the mask {$userLike}", "нет подходящих пользователей по маске {$userLike}"));
    if (count($users) < $userCount) say(tr('Suitable users found: only ', 'Подходящих пользователей только ') . count($users) . tr(', using that many.', ', беру столько.'));

    // Множители нужны, чтобы при уборке вычесть ровно начисленное тестом
    $mode  = freeleech_mode();
    $mulUp = in_array($mode, ['doubleupload', 'twoupfreeleech', 'twouphalfleech'], true) ? 2 : 1;
    $mulDn = match ($mode) { 'freeleech', 'twoupfreeleech' => 0, 'silverleech', 'twouphalfleech' => 0.5, 'thirtypercentleech' => 0.3, default => 1 };
    $started = time();
    $state = ['started' => $started, 'users' => array_map(fn($u) => [(string)$u['uploaded'], (string)$u['downloaded'],
        $mulUp, $u['canfreeleech'] === 'yes' ? 0 : $mulDn], $users)];
    if (file_put_contents($stateFile, json_encode($state)) === false) throw new RuntimeException(tr("cannot write {$stateFile}", "не пишется {$stateFile}"));

    $torrents = create_torrents($db, $torrentCnt);
    $tids = array_keys($torrents);
    $in   = implode(',', $tids);

    // Пиры: пользователь на одном торренте не больше одного раза, поэтому лимиты клиентов не мешают
    $peers = [];
    $n = 0;
    foreach ($users as $uid => $u) {
        $first = random_int(0, $torrentCnt - 1);
        for ($k = 0; $k < $perUser; $k++) {
            $tid = $tids[($first + $k) % $torrentCnt];
            $peers[] = [
                'uid' => $uid, 'passkey' => $u['passkey'], 'tid' => $tid, 'hash' => $torrents[$tid]['hash'],
                'size' => $torrents[$tid]['size'], 'peer_id' => $peerPrefix . substr(bin2hex(random_bytes(6)), 0, 12),
                'port' => 20000 + ($n++ % 40000), 'seed' => random_int(1, 100) <= $seedPct,
                'up' => 0, 'down' => 0, 'acks' => 0, 'started' => false, 'done' => false, 'stopped' => false, 'doubt' => false,
            ];
        }
    }
    shuffle($peers);

    // Одиночный запрос: если настройки не дают анонсить, лучше узнать сразу
    $r = batch($peers, [0], 'started', 1, false, 'probe');
    if ($r['ok'] !== 1) {
        throw new RuntimeException(tr('the trial announce failed: ', 'пробный анонс не прошёл: ') . array_key_first($r['errors'])
            . tr("\nCheck the address and port (--url, --host), checkip, nc and the client rules in allagents (--peer-prefix, --agent).", "\nПроверь адрес и порт (--url, --host), checkip, nc, а также режим клиентов в allagents (--peer-prefix, --agent)."));
    }
    $peers[0]['started'] = true;

    $before = db_counters($db);
    say("\n" . pad(tr('Stage', 'Этап'), 22) . pad(tr('Parallel', 'Паралл.'), 9) . pad(tr('Total', 'Запр.'), 8) . pad(tr('Errors', 'Ошибок'), 8) . pad(tr('Req/s', 'Запр/с'), 9)
        . pad(tr('p50 ms', 'p50 мс'), 8) . pad(tr('p95 ms', 'p95 мс'), 8) . pad(tr('p99 ms', 'p99 мс'), 8) . tr('max', 'макс'));
    $allErrors = [];
    $report = function (string $id, string $name, int $c, array $r) use (&$allErrors): void {
        foreach ($r['errors'] as $k => $v) $allErrors[$k] = ($allErrors[$k] ?? 0) + $v;
        sort($r['times']);
        $p = fn(float $q) => (string)round(1000 * ($r['times'][(int)floor($q * (count($r['times']) - 1))] ?? 0));
        event(['t' => 'row', 'id' => $id, 'c' => $c, 'total' => $r['total'], 'bad' => $r['total'] - $r['ok'],
            'rps' => (int)round($r['rps']), 'p50' => (int)$p(.5), 'p95' => (int)$p(.95), 'p99' => (int)$p(.99), 'max' => (int)$p(1)]);
        say(pad($name, 22) . pad((string)$c, 9) . pad((string)$r['total'], 8) . pad((string)($r['total'] - $r['ok']), 8)
            . pad((string)round($r['rps']), 9) . pad($p(.5), 8) . pad($p(.95), 8) . pad($p(.99), 8) . $p(1));
    };

    // started
    $report('started', 'started', $eventC, batch($peers, array_slice(array_keys($peers), 1), 'started', $eventC));
    $live = array_keys(array_filter($peers, fn($p) => $p['started']));

    // Обычные анонсы ступенями: за ступень каждый пир анонсится один раз с новым трафиком
    $best = null;
    foreach ($steps as $c) {
        if ($stop) break;
        age_peers($db, $in, $interval);
        foreach ($live as $i) grow($peers[$i], count($steps) + 2);
        shuffle($live);
        $r = batch($peers, $live, '', $c);
        $report('regular', tr('regular announce', 'обычный анонс'), $c, $r);
        if ($r['ok'] >= 0.99 * $r['total'] && ($best === null || $r['rps'] > $best[0])) $best = [$r['rps'], $c];
    }

    // Дубли: один и тот же анонс трижды одновременно. Трафик должен засчитаться один раз.
    if (!$stop) {
        age_peers($db, $in, $interval);
        $dup = array_slice($live, 0, 300);
        $jobs = [];
        foreach ($dup as $i) { grow($peers[$i], count($steps) + 2); array_push($jobs, $i, $i, $i); }
        $report('dup', tr('duplicates x3', 'дубли x3'), $eventC, batch($peers, $jobs, '', $eventC, true));
    }

    // completed: личи докачали
    if (!$stop) {
        age_peers($db, $in, $interval);
        $leech = array_values(array_filter($live, fn($i) => !$peers[$i]['seed']));
        foreach ($leech as $i) $peers[$i]['down'] = $peers[$i]['size'];
        if ($leech) $report('completed', 'completed', $eventC, batch($peers, $leech, 'completed', $eventC));
    }

    say(tr("\nDatabase check", "\nСверка с базой"));
    $good = true;
    $check = function (string $id, string $name, bool $ok, string $detail = '', string $short = '') use (&$good): void {
        if (!$ok) $good = false;
        event(['t' => 'check', 'id' => $id, 'ok' => $ok, 'detail' => $short]);
        say(($ok ? '  [OK]   ' : tr('  [FAIL] ', '  [СБОЙ] ')) . $name . ($detail !== '' ? ': ' . $detail : ''));
    };
    $one = fn(string $sql) => (int)$db->query($sql)->fetch_row()[0];

    $bad = $one("SELECT COUNT(*) FROM torrents t WHERE t.id IN ({$in}) AND (
        t.seeders <> (SELECT COUNT(*) FROM peers WHERE torrent = t.id AND seeder = 'yes') OR
        t.leechers <> (SELECT COUNT(*) FROM peers WHERE torrent = t.id AND seeder = 'no'))");
    $check('counters', tr('seeder and leecher counters match peers', 'счётчики сидов и личей совпадают с peers'), $bad === 0, $bad ? tr("wrong on {$bad} torrents", "расходятся на {$bad} торрентах") : '', $bad ? (string)$bad : '');
    $bad = $one("SELECT COUNT(*) FROM (SELECT 1 FROM peers WHERE torrent IN ({$in}) GROUP BY torrent, userid, peer_id HAVING COUNT(*) > 1) x");
    $check('dup_peers', tr('no duplicate rows in peers', 'нет двойных строк в peers'), $bad === 0, $bad ? tr("pairs: {$bad}", "пар: {$bad}") : '', $bad ? (string)$bad : '');
    if ($snatch) {
        $bad = $one("SELECT COUNT(*) FROM (SELECT 1 FROM snatched WHERE torrentid IN ({$in}) GROUP BY torrentid, userid HAVING COUNT(*) > 1) x");
        $check('dup_snatched', tr('no duplicate rows in snatched', 'нет двойных строк в snatched'), $bad === 0, $bad ? tr("pairs: {$bad}", "пар: {$bad}") : '', $bad ? (string)$bad : '');
    }
    $sent = count(array_filter($peers, fn($p) => $p['done']));
    $got  = $one("SELECT COALESCE(SUM(times_completed), 0) FROM torrents WHERE id IN ({$in})");
    $slack = count(array_filter($peers, fn($p) => !$p['seed'] && $p['doubt']));
    $check('completed', 'times_completed', $got >= $sent && $got <= $sent + $slack, tr("confirmed {$sent}, in the database {$got}", "подтверждено {$sent}, в базе {$got}"), "{$got} / {$sent}");

    // stopped
    say('');
    age_peers($db, $in, $interval);
    $r = batch($peers, $live, 'stopped', $eventC);
    $report('stopped', 'stopped', $eventC, $r);
    $left = $one("SELECT COUNT(*) FROM peers WHERE torrent IN ({$in})");
    $expectLeft = count(array_filter($peers, fn($p) => !$p['stopped']));
    $check('gone', tr('peers removed after stopped', 'после stopped пиры сняты'), $left <= $expectLeft, tr("left {$left}", "осталось {$left}") . ($expectLeft ? tr(" (stopped not confirmed for {$expectLeft})", " (stopped не подтверждён у {$expectLeft})") : ''), (string)(count($peers) - $expectLeft));
    $bad = $one("SELECT COUNT(*) FROM torrents t WHERE t.id IN ({$in}) AND t.seeders + t.leechers <> (SELECT COUNT(*) FROM peers WHERE torrent = t.id)");
    $check('counters_end', tr('counters after stopped', 'счётчики после stopped'), $bad === 0, $bad ? tr("wrong on {$bad} torrents", "расходятся на {$bad} торрентах") : '', $bad ? (string)$bad : '');

    check_traffic($db, $in, $peers, $users, $snatch, $started, $check);

    // Итоги
    if ($allErrors) {
        arsort($allErrors);
        say(tr("\nError replies:", "\nОтветы с ошибкой:"));
        foreach ($allErrors as $msg => $cnt) {
            event(['t' => 'fail', 'msg' => (string)$msg, 'n' => $cnt]);
            say('  ' . pad((string)$cnt, 7) . $msg);
        }
        say(tr('  For the reason of SQL errors, search the PHP error log for "announce.php:".', '  Причины SQL-ошибок ищи в error_log PHP по строке «announce.php:».'));
    }
    $after = db_counters($db);
    $parts = [];
    foreach (['deadlocks' => tr('deadlocks', 'дедлоков'), 'Innodb_row_lock_waits' => tr('row lock waits', 'ожиданий строк'), 'Slow_queries' => tr('slow queries', 'медленных запросов')] as $k => $label) {
        if (isset($before[$k], $after[$k])) $parts[] = $label . ' ' . ($after[$k] - $before[$k]);
    }
    if (isset($after['Max_used_connections'])) $parts[] = tr('peak connections since MySQL started ', 'пик соединений с запуска MySQL ') . $after['Max_used_connections'] . tr(' of ', ' из ') . $after['max_connections'];
    say(tr("\nMySQL during the test: ", "\nMySQL за время теста: ") . implode(', ', $parts));
    $reasons = [];
    foreach ($db->query("SELECT reason, COUNT(*) c FROM cheat_attempts WHERE torrentid IN ({$in}) GROUP BY reason ORDER BY c DESC") as $x) $reasons[] = $x['reason'] . ' ' . $x['c'];
    say(tr('Anti-cheat recorded: ', 'Античит записал: ') . ($reasons ? implode(', ', $reasons) : tr('nothing', 'ничего')));
    if ($best) {
        say(sprintf(tr("Best step without errors: %d req/s at %d parallel. With an interval of %d s that is about %s peers in theory,\n"
            . 'but keep at least a threefold reserve: announces are uneven, and the site needs resources too.',
            "Лучшая ступень без ошибок: %d запр/с при %d одновременных. При интервале %d с это около %s пиров в теории,\n"
            . 'держи запас хотя бы втрое: анонсы приходят неравномерно, и сайт тоже ест ресурсы.'),
            $best[0], $best[1], $interval, number_format($best[0] * $interval, 0, '', ' ')));
    }
    event(['t' => 'sum', 'rps' => $best ? (int)round($best[0]) : null, 'c' => $best[1] ?? null, 'interval' => $interval,
        'deadlocks' => isset($before['deadlocks'], $after['deadlocks']) ? $after['deadlocks'] - $before['deadlocks'] : null,
        'conn' => $after['Max_used_connections'] ?? null, 'max_conn' => $after['max_connections'],
        'cheat' => implode(', ', $reasons), 'good' => $good]);
    if ($stop) say(tr('The test was stopped, the results are incomplete.', 'Тест прерван по команде, итоги неполные.'));
    say(tr("\nRESULT: ", "\nИТОГ: ") . ($good && !$allErrors ? tr('everything matches, no errors', 'всё сошлось, ошибок нет') : ($good ? tr('accounting is correct, but some replies were errors', 'учёт сошёлся, но были ошибки в ответах') : tr('the accounting does not match', 'есть расхождения в учёте'))));
    return $good && !$allErrors;
}

/** Трафик: peers → snatched и users против того, что отправляли клиенты. */
function check_traffic(mysqli $db, string $in, array $peers, array $users, bool $snatch, int $started, callable $check): void
{
    $skip = [];
    $sum  = [];
    foreach ($peers as $p) {
        // Запрос без ответа мог и выполниться, и нет: такого пользователя не сверяем
        if (!$p['stopped'] || $p['doubt']) { $skip[$p['uid']] = true; continue; }
        $s = &$sum[$p['uid']];
        $s ??= [0, 0, 0];
        $s[0] += $p['up']; $s[1] += $p['down']; $s[2] += $p['acks'];
        unset($s);
    }
    $sum = array_diff_key($sum, $skip);
    $note = tr('users checked: ', 'сверено пользователей: ') . count($sum) . ($skip ? tr(', skipped because of errors: ', ', пропущено из-за ошибок: ') . count($skip) : '');
    $short = fn(int $bad): string => (count($sum) - $bad) . ' / ' . count($sum);
    if (!$sum) { $check('traffic_users', tr('traffic', 'трафик'), false, tr('nobody to check, ', 'сверять некого, ') . $note, '0 / ' . count($users)); return; }

    if ($snatch) {
        $db1 = [];
        foreach ($db->query("SELECT userid, SUM(uploaded) u, SUM(downloaded) d FROM snatched WHERE torrentid IN ({$in}) GROUP BY userid") as $r) {
            $db1[(int)$r['userid']] = [(int)$r['u'], (int)$r['d']];
        }
        $bad = 0;
        foreach ($sum as $uid => $s) if (($db1[$uid] ?? null) !== [$s[0], $s[1]]) $bad++;
        $check('traffic_snatched', tr('traffic in snatched', 'трафик в snatched'), $bad === 0, $bad ? tr("wrong for {$bad}; {$note}", "не сошёлся у {$bad}; {$note}") : $note, $short($bad));
    }

    // Кто во время теста качал или раздавал по-настоящему, у того в users не только наш трафик
    $real = real_activity($db, $in, $started, array_keys($sum));
    if ($real) {
        $sum   = array_diff_key($sum, $real);
        $short = fn(int $bad): string => (count($sum) - $bad) . ' / ' . count($sum);
        $note .= tr(', skipped in users because of real traffic: ', ', в users пропущено с настоящим трафиком: ') . count($real);
    }
    if (!$sum) { $check('traffic_users', tr('traffic in users', 'трафик в users'), true, $note, '0 / 0'); return; }

    $mode = freeleech_mode();
    $bad = 0; $diffUp = 0; $diffDown = 0;
    foreach ($db->query('SELECT id, uploaded, downloaded FROM users WHERE id IN (' . implode(',', array_keys($sum)) . ')') as $r) {
        $uid = (int)$r['id'];
        [$up, $down, $acks] = $sum[$uid];
        if (in_array($mode, ['doubleupload', 'twoupfreeleech', 'twouphalfleech'], true)) $up *= 2;
        if (in_array($mode, ['freeleech', 'twoupfreeleech'], true) || $users[$uid]['canfreeleech'] === 'yes') $down = 0;
        elseif (in_array($mode, ['silverleech', 'twouphalfleech'], true)) $down = intdiv($down, 2);
        elseif ($mode === 'thirtypercentleech') $down = (int)($down * 0.3);
        $dUp   = (int)$r['uploaded'] - (int)$users[$uid]['uploaded'] - $up;
        $dDown = (int)$r['downloaded'] - (int)$users[$uid]['downloaded'] - $down;
        // announce округляет каждую дельту вниз, отсюда допуск в байт на анонс при silver/30%
        $tol = in_array($mode, ['silverleech', 'twouphalfleech', 'thirtypercentleech'], true) ? $acks + 1 : 0;
        if ($dUp !== 0 || abs($dDown) > $tol) { $bad++; $diffUp += $dUp; $diffDown += $dDown; }
    }
    $check('traffic_users', tr('traffic in users', 'трафик в users'), $bad === 0, $bad
        ? sprintf(tr('wrong for %d (upload %+.1f MiB, download %+.1f MiB); %s', 'не сошёлся у %d (отдача %+.1f МиБ, скачка %+.1f МиБ); %s'), $bad, $diffUp / MIB, $diffDown / MIB, $note)
        : $note . ($mode ? tr(", {$mode} is active", ", действует {$mode}") : ''), $short($bad));
}

// ── HTTP ──────────────────────────────────────────────────

/** Отправляет анонсы пиров $ids, держа $conc запросов в полёте. */
function batch(array &$peers, array $ids, string $event, int $conc, bool $dup = false, string $id = ''): array
{
    global $stop, $stopFile, $web, $timeout, $agent, $opt, $url;
    static $mh = null, $pool = [];
    $mh ??= curl_multi_init();
    curl_multi_setopt($mh, CURLMOPT_MAXCONNECTS, max(10, $conc));

    $res  = ['total' => 0, 'ok' => 0, 'errors' => [], 'times' => [], 'rps' => 0.0];
    $busy = [];
    $pos  = 0;
    $cnt  = count($ids);
    $t0   = hrtime(true);
    $tick = 0.0;
    $id   = $id ?: ($dup ? 'dup' : ($event ?: 'regular'));
    while (true) {
        if ($web && microtime(true) - $tick > 0.7) {
            $tick = microtime(true);
            event(['t' => 'progress', 'id' => $id, 'c' => $conc, 'done' => $res['total'], 'total' => $cnt]);
            clearstatcache();
            if ($stopFile !== '' && is_file($stopFile)) $stop = true;
        }
        while (count($busy) < $conc && $pos < $cnt && (!$stop || $event === 'stopped')) {
            $i  = $ids[$pos++];
            $ch = array_pop($pool) ?? curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => announce_url($url, $peers[$i], $event),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_USERAGENT      => $agent,
                CURLOPT_PROXY          => '',
                CURLOPT_FORBID_REUSE   => isset($opt['fresh']),
                CURLOPT_FRESH_CONNECT  => isset($opt['fresh']),
                CURLOPT_SSL_VERIFYPEER => !isset($opt['insecure']),
                CURLOPT_SSL_VERIFYHOST => isset($opt['insecure']) ? 0 : 2,
                CURLOPT_HTTPHEADER     => isset($opt['host']) ? ['Host: ' . $opt['host']] : [],
            ]);
            curl_multi_add_handle($mh, $ch);
            $busy[spl_object_id($ch)] = $i;
        }
        if (!$busy) break;
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $i  = $busy[spl_object_id($ch)];
            unset($busy[spl_object_id($ch)]);
            $err = response_error($ch, $info['result']);
            $res['total']++;
            $res['times'][] = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
            // announce_wait законно отбивает второй и третий дубль
            if ($dup && $err !== null && preg_match('/\d+s$/', $err)) $err = null;
            if ($err === null) {
                $res['ok']++;
                $peers[$i]['acks']++;
                if ($event === 'started')   $peers[$i]['started'] = true;
                if ($event === 'completed') $peers[$i]['done'] = true;
                if ($event === 'stopped')   $peers[$i]['stopped'] = true;
            } else {
                $res['errors'][$err] = ($res['errors'][$err] ?? 0) + 1;
                if (str_starts_with($err, tr('no reply', 'нет ответа')) || str_starts_with($err, 'HTTP')) $peers[$i]['doubt'] = true;
            }
            curl_multi_remove_handle($mh, $ch);
            $pool[] = $ch;
        }
        if ($busy) curl_multi_select($mh, 0.05);
    }
    $sec = (hrtime(true) - $t0) / 1e9;
    $res['rps'] = $sec > 0 ? $res['total'] / $sec : 0.0;
    return $res;
}

function announce_url(string $url, array $p, string $event): string
{
    $left = $p['seed'] ? 0 : $p['size'] - $p['down'];
    return $url . (str_contains($url, '?') ? '&' : '?') . 'passkey=' . rawurlencode($p['passkey'])
        . '&info_hash=' . rawurlencode($p['hash']) . '&peer_id=' . rawurlencode($p['peer_id'])
        . "&port={$p['port']}&uploaded={$p['up']}&downloaded={$p['down']}&left={$left}&compact=1&numwant=50"
        . ($event !== '' ? '&event=' . $event : '');
}

/** null — нормальный ответ трекера, иначе текст ошибки. */
function response_error(CurlHandle $ch, int $curlCode): ?string
{
    if ($curlCode !== CURLE_OK) return tr('no reply: ', 'нет ответа: ') . curl_strerror($curlCode);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $body = (string)curl_multi_getcontent($ch);
    if ($code !== 200) return "HTTP {$code}";
    if (str_starts_with($body, 'd8:complete') && str_ends_with($body, 'e')) return null;
    if (preg_match('/^d14:failure reason\d+:(.*)e$/s', $body, $m)) return $m[1];
    return tr('HTTP 200, but not a tracker reply: ', 'HTTP 200, но это не ответ трекера: ') . substr(preg_replace('/[^\x20-\x7e]+/', ' ', strip_tags($body)), 0, 80);
}

/** Пир накачал и раздал ещё немного. Скорости правдоподобные, чтобы античит молчал. */
function grow(array &$p, int $parts): void
{
    $p['up'] += random_int(1, ($p['seed'] ? 200 : 40) * MIB);
    if (!$p['seed']) $p['down'] = min($p['size'] - 1, $p['down'] + intdiv($p['size'], $parts));
}

// ── База ──────────────────────────────────────────────────

function create_torrents(mysqli $db, int $count): array
{
    $out = [];
    $st = $db->prepare("INSERT INTO torrents (info_hash, name, filename, descr, tags, category, size, added, owner, visible, t_link)
                        VALUES (?, ?, 'loadtest.torrent', '', '', 0, ?, ?, 0, 'no', '')");
    for ($i = 1; $i <= $count; $i++) {
        $hash  = random_bytes(20);
        $hex   = bin2hex($hash);
        $name  = NAME_PREFIX . $i;
        $size  = random_int(700, 8000) * MIB;
        $added = time() - 7 * 86400;
        $st->bind_param('ssii', $hex, $name, $size, $added);
        $st->execute();
        $out[(int)$db->insert_id] = ['hash' => $hash, 'size' => $size];
    }
    return $out;
}

/** Делает вид, что с прошлого анонса прошёл целый интервал: не ждём 15 минут и не упираемся в announce_wait. */
function age_peers(mysqli $db, string $in, int $interval): void
{
    $t = time() - $interval;
    $db->query("UPDATE peers SET last_action = LEAST(last_action, {$t}),
        finishedat = IF(finishedat > 0, LEAST(finishedat, {$t}), 0) WHERE torrent IN ({$in})");
    // Если во время теста сработает cron Hit & Run, он не должен выдать предупреждения за временные торренты
    $db->query("UPDATE snatched SET seedtime = GREATEST(seedtime, 100000000) WHERE torrentid IN ({$in})");
}

function db_counters(mysqli $db): array
{
    $out = [];
    foreach ($db->query("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits','Slow_queries','Max_used_connections')") as $r) {
        $out[$r['Variable_name']] = (int)$r['Value'];
    }
    $out['max_connections'] = (int)$db->query('SELECT @@max_connections')->fetch_row()[0];
    try { // нужно право PROCESS; без него просто не показываем
        $row = $db->query("SELECT `COUNT` FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'")->fetch_row();
        if ($row) $out['deadlocks'] = (int)$row[0];
    } catch (mysqli_sql_exception) {
    }
    return $out;
}

/** Кто из $uids анонсил настоящие торренты с момента $since: [id => true]. */
function real_activity(mysqli $db, string $testIn, int $since, array $uids): array
{
    $out = [];
    foreach (array_chunk($uids, 1000) as $part) {
        $u = implode(',', array_map('intval', $part));
        foreach ($db->query("SELECT userid FROM peers WHERE userid IN ({$u}) AND torrent NOT IN ({$testIn}) AND last_action >= {$since}
                             UNION SELECT userid FROM snatched WHERE userid IN ({$u}) AND torrentid NOT IN ({$testIn}) AND last_action >= {$since}") as $r) {
            $out[(int)$r['userid']] = true;
        }
    }
    return $out;
}

function cleanup(mysqli $db, string $stateFile): void
{
    $ids = [];
    $like = addcslashes(NAME_PREFIX, '_%') . '%';
    $st = $db->prepare('SELECT id FROM torrents WHERE name LIKE ?');
    $st->bind_param('s', $like);
    $st->execute();
    foreach ($st->get_result() as $r) $ids[] = (int)$r['id'];
    $in = $ids ? implode(',', $ids) : '0';

    // Сначала трафик: вычитать начисленное тестом можно, только пока целы строки snatched
    $n = 0;
    $state = is_file($stateFile) ? json_decode((string)file_get_contents($stateFile), true) : null;
    if (is_array($state['users'] ?? null)) {
        $real = real_activity($db, $in, (int)($state['started'] ?? 0), array_keys($state['users']));
        $given = [];
        if ($real) {
            foreach ($db->query("SELECT userid, SUM(uploaded) u, SUM(downloaded) d FROM snatched WHERE torrentid IN ({$in})
                                 AND userid IN (" . implode(',', array_keys($real)) . ') GROUP BY userid') as $r) {
                $given[(int)$r['userid']] = [(int)$r['u'], (int)$r['d']];
            }
        }
        $set = $db->prepare('UPDATE users SET uploaded = ?, downloaded = ? WHERE id = ?');
        $sub = $db->prepare('UPDATE users SET uploaded = IF(uploaded > ?, uploaded - ?, 0), downloaded = IF(downloaded > ?, downloaded - ?, 0) WHERE id = ?');
        $db->begin_transaction();
        foreach ($state['users'] as $uid => $u) {
            if (isset($given[$uid])) { // качал или раздавал во время теста: убираем только тестовое
                $up   = $given[$uid][0] * (int)($u[2] ?? 1);
                $down = (int)($given[$uid][1] * ($u[3] ?? 1));
                $sub->bind_param('iiiii', $up, $up, $down, $down, $uid);
                $sub->execute();
            } elseif (!isset($real[$uid]) || ($GLOBALS['cfg']['snatchmod'] ?? '') !== 'yes') {
                $set->bind_param('ssi', $u[0], $u[1], $uid);
                $set->execute();
            }
            $n++;
        }
        $db->commit();
    }
    if ($ids) {
        foreach (['peers' => 'torrent', 'snatched' => 'torrentid', 'cheat_attempts' => 'torrentid', 'torrents' => 'id'] as $table => $col) {
            $db->query("DELETE FROM {$table} WHERE {$col} IN ({$in})");
        }
    }
    if (is_file($stateFile)) unlink($stateFile);
    say(tr("\nRemoved: temporary torrents " . count($ids) . ", traffic restored for users: {$n}",
        "\nУбрано: временных торрентов " . count($ids) . ", трафик возвращён пользователям: {$n}"));
}

// ── Разное ────────────────────────────────────────────────

function load_config(string $root): array
{
    $file = $root . '/include/config_announce.php';
    if (!is_file($file)) fail(tr("{$file} not found. Put the script next to announce.php or set --root=D:\\web", "не найден {$file}. Положи скрипт рядом с announce.php или укажи --root=D:\\web"));
    defined('IN_ANNOUNCE') || define('IN_ANNOUNCE', true);
    $read = static function (string $__f): array { require $__f; return get_defined_vars(); };
    return $read($file);
}

/** Общий фрилич сайта, если он сейчас действует (cache/freeleech.php, как в announce.php). */
function freeleech_mode(): ?string
{
    global $root;
    $file = $root . '/cache/freeleech.php';
    if (!is_file($file)) return null;
    $v = (static function (string $__f): array { include $__f; return get_defined_vars(); })($file);
    if (!isset($v['__F_START'], $v['__F_END'], $v['__FLSTYPE'])) return null;
    $ts = fn($x) => is_numeric($x) ? (int)$x : (int)strtotime((string)$x);
    return time() >= $ts($v['__F_START']) && time() <= $ts($v['__F_END']) ? (string)$v['__FLSTYPE'] : null;
}

function pad(string $s, int $w): string { return $s . str_repeat(' ', max(1, $w - (int)preg_match_all('/./us', $s))); }
function tr(string $en, string $ruText): string { return $GLOBALS['ru'] ? $ruText : $en; }
function say(string $s): void { echo $s, PHP_EOL; }

/** Строка для страницы в админке: @@{json}. В консоли не выводится. */
function event(array $e): void
{
    if ($GLOBALS['web'] ?? false) echo '@@', json_encode($e, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), PHP_EOL;
}

function fail(string $s): never
{
    event(['t' => 'error', 'msg' => $s]);
    event(['t' => 'end', 'ok' => false]);
    fwrite(STDERR, tr('ERROR: ', 'ОШИБКА: ') . $s . PHP_EOL);
    exit(2);
}
