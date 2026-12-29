<?php
declare(strict_types=1);

// Буферизуем вывод на случай случайного вывода
ob_start();

// ── Константы ─────────────────────────────────────────────

define('IN_ANNOUNCE', true);
define('TIMENOW',     time());
define('TSDIR',       dirname(__FILE__));


const BANNED_PORTS = [
    21, 22, 411, 412, 413,
    1214, 4662, 6346, 6347, 6699,
    6881, 6882, 6883, 6884, 6885,
    6886, 6887, 6889, 65535,
];



// ── Функции ───────────────────────────────────────────────

function stop(string $msg): never
{
    ob_end_clean();
    header('Content-Type: text/plain');
    header('Pragma: no-cache');
    exit('d14:failure reason' . strlen($msg) . ':' . $msg . 'e');
}

// Выполнение запроса с записью ошибки в error_log.
// Ответ клиенту не прерываем (трекер не должен падать из-за статистики), но сбой больше не теряется.
function dbx(mysqli_stmt $stmt, string $ctx): bool
{
    for ($try = 1; ; $try++) {
        if (mysqli_stmt_execute($stmt)) return true;
        // 1213 — дедлок: InnoDB откатил этот запрос целиком, его можно безопасно повторить
        if (mysqli_stmt_errno($stmt) !== 1213 || $try >= 5) break;
        usleep(random_int(5000, 30000) * $try);
    }
    error_log('announce.php: ' . $ctx . ': ' . mysqli_stmt_error($stmt));
    return false;
}

// Выполняет SELECT и безопасно получает результат. При SQL-сбое возвращает false,
// чтобы вызывающий код не пытался читать результат неудачного запроса.
function dbx_result(mysqli_stmt $stmt, string $ctx): mysqli_result|false
{
    if (!dbx($stmt, $ctx)) return false;
    $result = mysqli_stmt_get_result($stmt);
    if ($result === false) {
        error_log('announce.php: ' . $ctx . ': get_result failed: ' . mysqli_stmt_error($stmt));
    }
    return $result;
}

/**
 * Атомарно фиксирует одну дельту без транзакций.
 * Один multi-table UPDATE обновляет peers + users (+ snatched), поэтому при InnoDB
 * либо фиксируются все изменения этого SQL-оператора, либо ни одно.
 */
function account_peer_update(
    mysqli $db, int $torrentId, int $userId, string $peerId,
    string $ip, int $port, string $agent, string $connectable,
    int $uploaded, int $downloaded, int $left, string $seeder,
    int $now, int $prevAction, int $upOffset, int $downOffset,
    int $userUploadDelta, int $userDownloadDelta,
    int $rawUploadDelta, int $rawDownloadDelta,
    bool $snatchMode, string $oldSeeder, int $interval,
    int $finishedAt = 0, bool $countCompletion = false
): bool {
    // Все числовые значения получены из проверенных int; строки передаются bind_param.
    $sets = [
        "u.uploaded = u.uploaded + {$userUploadDelta}",
        "u.downloaded = u.downloaded + {$userDownloadDelta}",
        'p.ip = ?', 'p.port = ?', 'p.agent = ?', 'p.connectable = ?',
        'p.uploaded = ?', 'p.downloaded = ?', 'p.to_go = ?',
        'p.last_action = ?', 'p.prev_action = ?', 'p.seeder = ?',
        'p.uploadoffset = ?', 'p.downloadoffset = ?',
    ];
    if ($finishedAt > 0) $sets[] = "p.finishedat = {$finishedAt}";

    $joins = 'UPDATE peers p JOIN users u ON u.id = p.userid ';
    if ($countCompletion) {
        $joins .= 'JOIN torrents t ON t.id = p.torrent ';
        $sets[] = 't.times_completed = t.times_completed + 1';
    }
    if ($snatchMode) {
        $joins .= 'JOIN snatched s ON s.torrentid = p.torrent AND s.userid = p.userid ';
        $timeCol = ($oldSeeder === 'yes') ? 'seedtime' : 'leechtime';
        $elapsed = max(0, min($interval, $now - $prevAction));
        $sets[] = "s.uploaded = s.uploaded + {$rawUploadDelta}";
        $sets[] = "s.downloaded = s.downloaded + {$rawDownloadDelta}";
        $sets[] = 's.seeder = ?';
        $sets[] = 's.connectable = ?';
        $sets[] = 's.last_action = ?';
        $sets[] = 's.port = ?';
        $sets[] = 's.agent = ?';
        $sets[] = 's.ip = ?';
        $sets[] = 's.to_go = ?';
        $sets[] = "s.{$timeCol} = s.{$timeCol} + {$elapsed}";
    }
    $where = ' WHERE p.torrent = ? AND p.userid = ? AND p.peer_id = ?';
    if ($countCompletion) $where .= " AND p.seeder = 'no'";
    $sql = $joins . 'SET ' . implode(', ', $sets) . $where;
    $stmt = mysqli_prepare($db, $sql);
    if (!$stmt) {
        error_log('announce.php: atomic peer accounting prepare: ' . mysqli_error($db));
        return false;
    }

    $types = 'sissiiiiisii';
    $params = [$ip, $port, $agent, $connectable, $uploaded, $downloaded, $left,
        $now, $prevAction, $seeder, $upOffset, $downOffset];
    if ($snatchMode) {
        $types .= 'ssiissi';
        array_push($params, $seeder, $connectable, $now, $port, substr($agent, 0, 32), $ip, $left);
    }
    $types .= 'iis';
    array_push($params, $torrentId, $userId, $peerId);
    $bindArgs = [$stmt, $types];
    foreach ($params as $k => &$value) $bindArgs[] = &$value;
    unset($value);
    $bound = call_user_func_array('mysqli_stmt_bind_param', $bindArgs);
    $ok = $bound && dbx($stmt, 'atomic peer/user/snatched update');
    $noRows = $ok && mysqli_stmt_affected_rows($stmt) < 1;
    mysqli_stmt_close($stmt);
    if ($noRows) {
        $checkSql = 'SELECT 1 FROM peers p JOIN users u ON u.id=p.userid ' .
            ($snatchMode ? 'JOIN snatched s ON s.torrentid=p.torrent AND s.userid=p.userid ' : '') .
            'WHERE p.torrent=? AND p.userid=? AND p.peer_id=? LIMIT 1';
        $check = mysqli_prepare($db, $checkSql);
        if (!$check) return false;
        mysqli_stmt_bind_param($check, 'iis', $torrentId, $userId, $peerId);
        $checkResult = dbx_result($check, 'atomic peer update existence check');
        $ok = $checkResult !== false && mysqli_num_rows($checkResult) > 0;
        mysqli_stmt_close($check);
    }
    return $ok;
}

/**
 * Для stopped: начисление и фиксация новых счётчиков выполняются одним UPDATE.
 * Повторный stopped после успешного UPDATE получит нулевую дельту.
 */
function account_peer_stop(
    mysqli $db, int $torrentId, int $userId, string $peerId,
    int $uploaded, int $downloaded, int $left, int $upOffset, int $downOffset,
    int $userUploadDelta, int $userDownloadDelta,
    int $rawUploadDelta, int $rawDownloadDelta,
    bool $snatchMode, string $oldSeeder, int $now, int $interval, int $lastAction
): bool {
    $sets = [
        "u.uploaded = u.uploaded + {$userUploadDelta}",
        "u.downloaded = u.downloaded + {$userDownloadDelta}",
        'p.uploaded = ?', 'p.downloaded = ?', 'p.to_go = ?',
        'p.uploadoffset = ?', 'p.downloadoffset = ?',
    ];
    $joins = 'UPDATE peers p JOIN users u ON u.id = p.userid ';
    if ($snatchMode) {
        $joins .= 'JOIN snatched s ON s.torrentid = p.torrent AND s.userid = p.userid ';
        $timeCol = ($oldSeeder === 'yes') ? 'seedtime' : 'leechtime';
        $elapsed = max(0, min($interval, $now - $lastAction));
        $sets[] = "s.uploaded = s.uploaded + {$rawUploadDelta}";
        $sets[] = "s.downloaded = s.downloaded + {$rawDownloadDelta}";
        $sets[] = "s.{$timeCol} = s.{$timeCol} + {$elapsed}";
        $sets[] = "s.seeder = 'no'";
        $sets[] = "s.last_action = {$now}";
        $sets[] = 's.to_go = ?';
    }
    $sql = $joins . 'SET ' . implode(', ', $sets) . ' WHERE p.torrent = ? AND p.userid = ? AND p.peer_id = ?';
    $stmt = mysqli_prepare($db, $sql);
    if (!$stmt) {
        error_log('announce.php: atomic stopped accounting prepare: ' . mysqli_error($db));
        return false;
    }
    $types = 'iiiii';
    $params = [$uploaded, $downloaded, $left, $upOffset, $downOffset];
    if ($snatchMode) { $types .= 'i'; $params[] = $left; }
    $types .= 'iis';
    array_push($params, $torrentId, $userId, $peerId);
    $bindArgs = [$stmt, $types];
    foreach ($params as $k => &$value) $bindArgs[] = &$value;
    unset($value);
    $bound = call_user_func_array('mysqli_stmt_bind_param', $bindArgs);
    $ok = $bound && dbx($stmt, 'atomic stopped accounting');
    $noRows = $ok && mysqli_stmt_affected_rows($stmt) < 1;
    mysqli_stmt_close($stmt);
    if ($noRows) {
        $checkSql = 'SELECT 1 FROM peers p JOIN users u ON u.id=p.userid ' .
            ($snatchMode ? 'JOIN snatched s ON s.torrentid=p.torrent AND s.userid=p.userid ' : '') .
            'WHERE p.torrent=? AND p.userid=? AND p.peer_id=? LIMIT 1';
        $check = mysqli_prepare($db, $checkSql);
        if (!$check) return false;
        mysqli_stmt_bind_param($check, 'iis', $torrentId, $userId, $peerId);
        $checkResult = dbx_result($check, 'atomic stopped existence check');
        $ok = $checkResult !== false && mysqli_num_rows($checkResult) > 0;
        mysqli_stmt_close($check);
    }
    return $ok;
}

function checkconnect(string $host, int $port): string
{
    global $checkconnectable;
    if (!$checkconnectable || $checkconnectable === 'no') return 'yes';
    // IPv6-адрес для fsockopen нужен в квадратных скобках
    if (str_contains($host, ':')) $host = '[' . $host . ']';
    $fp = @fsockopen($host, $port, $errno, $errstr, 1.5);
    if ($fp) { fclose($fp); return 'yes'; }
    return 'no';
}

function apply_freeleech_mode(string $type, array &$Result): void
{
    match($type) {
        'freeleech'           => ($Result['free'] = $Result['canfreeleech'] = 'yes'),
        'silverleech'         => ($Result['silver']      = 'yes'),
        'thirtypercentleech'  => ($Result['thirtypercent'] = 'yes'),
        'doubleupload'        => ($Result['doubleupload'] = 'yes'),
        'twoupfreeleech'      => ($Result['free'] = $Result['canfreeleech'] = $Result['doubleupload'] = 'yes'),
        'twouphalfleech'      => ($Result['silver'] = $Result['doubleupload'] = 'yes'),
        default               => null,
    };
}

/**
 * Why the torrent + user lookup found nothing. Runs only on that failure path, so a normal
 * announce still costs one query. Lets the client show the real reason instead of one
 * generic "Invalid Torrent or User Hash!".
 */
function lookup_error(mysqli $db, string $passkey, string $info_hash_hex, array $l): string
{
    $stmt = mysqli_prepare($db,
        'SELECT u.enabled, g.gid, g.isbannedgroup
         FROM users u
         LEFT JOIN usergroups g ON g.gid = u.usergroup
         WHERE u.passkey = ?
         LIMIT 1'
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 's', $passkey);
        $userResult = dbx_result($stmt, 'lookup_error user SELECT');
        $user = $userResult ? mysqli_fetch_assoc($userResult) : null;
        mysqli_stmt_close($stmt);

        // SQL-сбой не выдаём за «неверный passkey»
        if ($userResult === false) {
            return $l['sqlerror'] . ' TU3';
        }
        if (!$user) {
            return $l['tu_passkey'] ?? 'Invalid passkey. Download the .torrent file from the site again.';
        }
        if (($user['enabled'] ?? '') !== 'yes' || (int)($user['isbannedgroup'] ?? 0) === 1) {
            return $l['tu_disabled'] ?? 'Your account is disabled (banned). Check your messages on the site.';
        }
        if ($user['gid'] === null) {
            return $l['tu_group'] ?? 'Your account has an invalid user group. Contact the staff.';
        }
    }

    $stmt = mysqli_prepare($db, 'SELECT 1 FROM torrents WHERE info_hash = ? LIMIT 1');
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 's', $info_hash_hex);
        $torrentResult = dbx_result($stmt, 'lookup_error torrent SELECT');
        $found = $torrentResult ? $torrentResult->num_rows > 0 : true; // SQL-сбой не маскируем под отсутствующий торрент.
        mysqli_stmt_close($stmt);
        if (!$found) {
            return $l['tu_torrent'] ?? 'Torrent not registered on this tracker (deleted or re-uploaded).';
        }
    }

    return $l['tuerror'];
}

// Создаёт строку snatched, если её нет. Без неё JOIN snatched в account_peer_update/account_peer_stop
// не находит пира и анонс завершается ошибкой. Вызывать только под GET_LOCK.
function ensure_snatched(mysqli $db, int $torrentId, int $userId, int $port, string $agent, string $ip, array $l): void
{
    $stmt = mysqli_prepare($db, 'SELECT 1 FROM snatched WHERE torrentid = ? AND userid = ? LIMIT 1');
    if (!$stmt) stop($l['sqlerror'] . ' SN0');
    mysqli_stmt_bind_param($stmt, 'ii', $torrentId, $userId);
    $result = dbx_result($stmt, 'snatched existence SELECT');
    mysqli_stmt_close($stmt);
    if ($result === false) stop($l['sqlerror'] . ' SN0A');
    if (mysqli_num_rows($result) > 0) return;

    $stmt = mysqli_prepare($db,
        'INSERT INTO snatched (torrentid, userid, port, startdat, last_action, agent, ip)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) stop($l['sqlerror'] . ' SN0B');
    $now = TIMENOW;
    $shortAgent = substr($agent, 0, 32);
    mysqli_stmt_bind_param($stmt, 'iiiiiss', $torrentId, $userId, $port, $now, $now, $shortAgent, $ip);
    $ok = dbx($stmt, 'snatched INSERT');
    mysqli_stmt_close($stmt);
    if (!$ok) stop($l['sqlerror'] . ' SN1');
}

// ── Конфигурация ──────────────────────────────────────────

require TSDIR . '/include/config_announce.php';

// Сколько клиентов одного пользователя допускается на одном торренте
// (Settings → Announce; в config_announce.php их ещё нет — старые 3 и 1)
$maxPeersPerUser = max(1, (int)($max_peers_per_user ?? 0) ?: 3);   // всего
$maxLeechPerUser = max(1, (int)($max_leech_per_user ?? 0) ?: 1);   // одновременно скачивающих

$langFile = TSDIR . '/include/languages/english/announce.lang.php';
if (file_exists($langFile)) require $langFile;
$l_defaults = [
        'error'         => 'Invalid request',
        'registerfirst' => 'Please register at ',
        'cerror'        => 'Database error',
        'sqlerror'      => 'SQL error',
        'tuerror'       => 'Torrent or user not found',
        'qerror1'       => 'Download forbidden',
        'invalidip'     => 'Invalid IP',
        'invalidagent'  => 'Invalid client',
        'bannedclient'  => 'Client not allowed',
        'invalidport'   => 'Invalid port',
        'conerror'      => 'Not connectable',
        'antispam'      => 'Please wait before re-announcing.',
        'maxleech'      => 'You are already downloading this torrent from another client.',
        'maxseedip'     => 'You cannot seed this torrent from more than one client on the same IP.',
        'maxpeers'      => 'You are already using this torrent from {1} clients. Stop one of them first.',
];
// Недостающие ключи в языковом файле добираем значениями по умолчанию
$l = array_merge($l_defaults, (isset($l) && is_array($l)) ? $l : []);

// ── Входные параметры ─────────────────────────────────────

// Строковые параметры не должны быть массивами (passkey[]=... даёт TypeError в PHP 8)
foreach (['passkey', 'info_hash', 'peer_id', 'event', 'compact', 'port', 'downloaded', 'uploaded', 'left', 'numwant', 'num_want'] as $__k) {
    if (isset($_GET[$__k]) && !is_string($_GET[$__k])) {
        stop($l['error']);
    }
}
unset($__k);

// Отрицательный трафик не отклоняем сразу: запоминаем, чтобы записать в cheat_attempts,
// когда будут известны пользователь и торрент.
$negative = [];
$readUInt = static function(string $key, int $default = 0) use (&$negative): int {
    if (!isset($_GET[$key])) return $default;
    $value = $_GET[$key];
    if (in_array($key, ['uploaded', 'downloaded', 'left'], true)
        && is_string($value) && preg_match('/^-[0-9]{1,19}$/D', $value)) {
        $negative[$key] = $value;
        return 0;
    }
    if (!is_string($value) || !preg_match('/^[0-9]{1,19}$/D', $value)) stop('Invalid numeric parameter: ' . $key);
    if (strlen($value) > strlen((string)PHP_INT_MAX)
        || (strlen($value) === strlen((string)PHP_INT_MAX) && strcmp($value, (string)PHP_INT_MAX) > 0)) {
        stop('Numeric parameter out of range: ' . $key);
    }
    return (int)$value;
};
$compact    = $readUInt('compact', 0);
$peer_id    = $_GET['peer_id'] ?? '';
$port       = $readUInt('port', 0);
$event      = $_GET['event'] ?? '';
$downloaded = $readUInt('downloaded', 0);
$uploaded   = $readUInt('uploaded', 0);
$left       = $readUInt('left', 0);
$numwant    = max(0, min($readUInt('numwant', $readUInt('num_want', 50)), 50));
if (!in_array($compact, [0, 1], true)) stop($l['error']);

if (!in_array($event, ['', 'started', 'completed', 'stopped'], true)) {
    stop($l['error']);
}

if (isset($_GET['passkey']) && str_contains($_GET['passkey'], '?')) {
    [$_GET['passkey'], $rest] = explode('?', $_GET['passkey'], 2);
    $parts = explode('=', $rest, 2);
    if (count($parts) === 2) $_GET['info_hash'] = $parts[1];
}

$passkey    = $_GET['passkey']   ?? '';
$info_hash  = $_GET['info_hash'] ?? '';
$info_hash2 = bin2hex($info_hash);
$ip         = trim($_SERVER['REMOTE_ADDR'] ?? '');
if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) stop($l['invalidip']);
$agent      = substr(trim($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 80);
$seeder     = ($left === 0 ? 'yes' : 'no');

// ── Базовые проверки ──────────────────────────────────────

if (!(strlen($passkey) === 32 && strlen($info_hash) === 20 && strlen($peer_id) === 20
      && $port > 0 && $port <= 65535)) {
    stop($l['error']);
}

// Запрещённые порты — для всех пиров (и новых, и существующих)
if (in_array($port, BANNED_PORTS, true)) {
    stop($l['invalidport']);
}

// ── Проверка клиентов (admin/allagents.php → cache/client_rules.php) ──
// Единственный выключатель — режим на странице allagents (Выкл. / чёрный / белый список).
// От него же зависит отказ клиентам без User-Agent (проверка 9 ниже).
// До подключения к базе. Нет файла правил — проверка выключена. stopped пропускаем,
// чтобы запрещённый клиент всё равно снялся с раздачи и его трафик засчитался.
$clientCfg  = is_file(TSDIR . '/cache/client_rules.php') ? include TSDIR . '/cache/client_rules.php' : null;
$clientMode = is_array($clientCfg) ? (string)($clientCfg['mode'] ?? 'off') : 'off';
if ($clientMode !== 'off' && $event !== 'stopped') {
    require_once TSDIR . '/include/functions_clients.php';
    if (($clientWhy = client_refusal($peer_id, $clientCfg)) !== null) {
        stop($clientWhy);
    }
}

if ($passkey === 'tssespecialtorrentv1byxamsep2007') {
    stop(($l['registerfirst']) . ($BASEURL ?? '') . '/signup.php');
}

// ── Подключение к БД (прямое mysqli — как в оригинале) ────

// Без исключений: иначе на PHP 8.1+ любая SQL-ошибка даёт fatal и проверки возвращаемых значений не работают
mysqli_report(MYSQLI_REPORT_OFF);
$db = @mysqli_connect($mysql_host, $mysql_user, $mysql_pass, $mysql_db);
if (!$db) {
    error_log('announce.php: connect: ' . mysqli_connect_errno() . ' ' . mysqli_connect_error());
    stop($l['cerror']);
}
mysqli_set_charset($db, 'utf8mb4');

// ── Загрузка торрента и пользователя ─────────────────────

$stmt = mysqli_prepare($db,
    'SELECT t.id AS tid, t.visible, t.banned, t.free, t.silver, t.doubleupload, t.thirtypercent,
            t.seeders, t.leechers, t.times_completed, t.size, t.added, t.owner,
            u.id AS userid, u.enabled, u.uploaded, u.downloaded,
            u.usergroup, u.birthday, u.regip, u.candownload,
            g.isbannedgroup, g.canfreeleech
     FROM torrents t
     INNER JOIN users      u ON u.passkey   = ?
     INNER JOIN usergroups g ON u.usergroup = g.gid
     WHERE t.info_hash = ?
     LIMIT 1'
);
if (!$stmt) stop($l['sqlerror'] . ' TU1');

mysqli_stmt_bind_param($stmt, 'ss', $passkey, $info_hash2);
$mainResult = dbx_result($stmt, 'torrent/user lookup');
if ($mainResult === false) {
    mysqli_stmt_close($stmt);
    stop($l['sqlerror'] . ' TU2');
}
$Result = mysqli_fetch_assoc($mainResult);
mysqli_stmt_close($stmt);

if (!$Result || !($Result['tid'] ?? null) || ($Result['enabled'] ?? '') !== 'yes'
    || (int)($Result['isbannedgroup'] ?? 0) === 1) {
    stop(lookup_error($db, $passkey, $info_hash2, $l));
}

$Tid    = (int)$Result['tid'];
$userId = (int)$Result['userid'];

// Интервал анонса: не меньше настроенного, для старых раздач больше
$real_interval = (int)($announce_interval ?? 1800);


// Функция записи в cheat_attempts
$write_cheat = function(string $reason, string $detail, string $severity = 'high') use ($db, $Result, $Tid, $ip, $agent): void {
    $added      = TIMENOW;
    $uid        = (int)$Result['userid'];
    $torrentid  = (int)$Tid;
    $agent_str  = substr((string)$agent, 0, 32); // cheat_attempts.agent — char(32)
    $ip_str     = (string)$ip;
    $reason_str = substr($reason, 0, 64);
    $detail_str = substr($detail, 0, 512);
    if (!in_array($severity, ['low', 'medium', 'high'], true)) $severity = 'high';

    // Не дублировать одинаковую причину за последние 60 секунд
    $check = mysqli_prepare($db,
        'SELECT id FROM cheat_attempts WHERE uid=? AND torrentid=? AND reason=? AND added>? LIMIT 1'
    );
    if ($check) {
        $since = TIMENOW - 60;
        mysqli_stmt_bind_param($check, 'iisi', $uid, $torrentid, $reason_str, $since);
        $checkResult = dbx_result($check, 'cheat_attempts duplicate SELECT');
        $exists = $checkResult ? $checkResult->num_rows > 0 : false;
        mysqli_stmt_close($check);
        if ($exists) return;
    }

    $stmt = mysqli_prepare($db,
        'INSERT INTO cheat_attempts
         (added, uid, agent, ip, torrentid, reason, detail, severity)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'iississs',
            $added, $uid, $agent_str, $ip_str,
            $torrentid, $reason_str, $detail_str, $severity
        );
        dbx($stmt, 'cheat_attempts INSERT');
        mysqli_stmt_close($stmt);
    }
};

// Отрицательный трафик: пишем в античит и отказываем
if ($negative) {
    $write_cheat(
        'negative_values',
        http_build_query($negative, '', ' ')
    );
    stop($l['error']);
}

// Забаненный торрент и запрет на скачивание. 'stopped' пропускаем, чтобы пир снялся и трафик засчитался.
if ($event !== 'stopped'
    && (($Result['banned'] ?? '') === 'yes' || ($left > 0 && (int)($Result['candownload'] ?? 1) !== 1))) {
    stop($l['qerror1']);
}

// ── Проверки клиента ──────────────────────────────────────

if (($checkip ?? '') === 'yes' && ($Result['regip'] ?? '') !== $ip
    && ($Result['regip'] ?? '') !== (string)@inet_pton($ip)) {
    stop($l['invalidip']);
}


// ── Блокировка ────────────────────────────────────────────
// Параллельные анонсы одного пользователя по одному торренту идут строго по очереди,
// иначе одна и та же дельта трафика засчитывается несколько раз.
// Снимается сама при закрытии соединения (конец скрипта).
$stmt_lock = mysqli_prepare($db, 'SELECT GET_LOCK(?, 8)');
if (!$stmt_lock) stop($l['sqlerror'] . ' LK1');
$lockName = "announce:{$Tid}:{$userId}";
mysqli_stmt_bind_param($stmt_lock, 's', $lockName);
$lockResult = dbx_result($stmt_lock, 'GET_LOCK');
$lockRow = $lockResult ? mysqli_fetch_row($lockResult) : null;
mysqli_stmt_close($stmt_lock);
// SQL-сбой (false или NULL от GET_LOCK) — не «подождите»: 0 = блокировку держит другой анонс
if ($lockResult === false || !isset($lockRow[0])) stop($l['sqlerror'] . ' LK2');
if ((int)$lockRow[0] !== 1) stop($l['antispam']);

// ── Загрузка пиров ────────────────────────────────────────

$fields    = 'seeder, peer_id, ip, port, uploaded, downloaded, uploadoffset, downloadoffset,
              userid, last_action,
              (' . TIMENOW . ' - CAST(last_action AS SIGNED)) AS announcetime,
              last_action AS ts, prev_action AS prevts, connectable, finishedat';
$gp_eq     = (($nc ?? '') === 'yes' ? " AND connectable = 'yes'" : '');
$wantseeds = ($seeder === 'yes' ? " AND seeder = 'no'" : '');

// Выбор пиров без ORDER BY RAND() (полный filesort на горячем пути).
// Берём случайный срез окна, отсортированного по свежести: и распределение по рою,
// и дешёвый индексный проход вместо сортировки всей выборки.
$peerCond   = "torrent = ? AND userid != ? AND last_action > " . (TIMENOW - $real_interval * 2) . "{$gp_eq}{$wantseeds}";
$peerOffset = 0;
$cntStmt = mysqli_prepare($db, "SELECT COUNT(*) FROM peers WHERE {$peerCond}");
if ($cntStmt) {
    mysqli_stmt_bind_param($cntStmt, 'ii', $Tid, $userId);
    if (dbx($cntStmt, 'peers COUNT')) {
        mysqli_stmt_bind_result($cntStmt, $peerTotal);
        mysqli_stmt_fetch($cntStmt);
        if ((int)$peerTotal > $numwant) {
            $peerOffset = random_int(0, (int)$peerTotal - $numwant);
        }
    }
    mysqli_stmt_close($cntStmt);
}

$stmt_peers = mysqli_prepare($db,
    "SELECT {$fields} FROM peers WHERE {$peerCond} ORDER BY last_action DESC LIMIT ? OFFSET ?"
);

$self = null;

// ── Строим ответ ──────────────────────────────────────────

$resp = 'd8:completei'      . ($Result['seeders']         ?? 0)
      . 'e10:downloadedi'   . ($Result['times_completed'] ?? 0)
      . 'e10:incompletei'   . ($Result['leechers']        ?? 0)
      . 'e8:intervali'      . $real_interval
      . 'e12:min intervali' . ($announce_interval         ?? 1800)
      . 'e5:peers'          . ($compact !== 1 ? 'l' : '');

$compactPeers  = [];
$compactPeers6 = [];

if ($stmt_peers) {
    mysqli_stmt_bind_param($stmt_peers, 'iiii', $Tid, $userId, $numwant, $peerOffset);
    $query_peers = dbx_result($stmt_peers, 'peers SELECT');
    mysqli_stmt_close($stmt_peers);

    while ($query_peers && ($peer = mysqli_fetch_assoc($query_peers))) {
        if ($compact !== 1) {
            $resp .= 'd2:ip' . strlen((string)$peer['ip']) . ':' . $peer['ip']
                  . '7:peer id20:' . $peer['peer_id']
                  . '4:porti' . (int)$peer['port'] . 'ee';
        } else {
            $bin = @inet_pton((string)$peer['ip']);
            if ($bin === false) continue;
            // IPv4-mapped IPv6 (::ffff:a.b.c.d) -> обычный IPv4
            if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
                $bin = substr($bin, 12);
            }
            $packedPort = pack('n', (int)$peer['port']);
            if (strlen($bin) === 4) {
                $compactPeers[] = $bin . $packedPort;
            } elseif (strlen($bin) === 16) {
                $compactPeers6[] = $bin . $packedPort; // BEP 7
            }
        }
    }
} else {
    error_log('announce.php: peers SELECT prepare: ' . mysqli_error($db));
}

if ($compact !== 1) {
    $resp .= 'e'; // закрываем список пиров
    if (($privatetrackerpatch ?? '') === 'yes') $resp .= '7:privatei1e';
    $resp .= 'e'; // закрываем корневой словарь
} else {
    $packed = implode('', $compactPeers);
    $resp  .= strlen($packed) . ':' . $packed;
    if (!empty($compactPeers6)) {
        $packed6 = implode('', $compactPeers6);
        $resp   .= '6:peers6' . strlen($packed6) . ':' . $packed6;
    }
    $resp  .= 'e';
}

// Своя запись: у каждого клиента (peer_id) отдельная строка
$stmt_self = mysqli_prepare($db,
    "SELECT {$fields} FROM peers WHERE torrent = ? AND userid = ? AND peer_id = ? LIMIT 1"
);
if (!$stmt_self) stop($l['sqlerror'] . ' SP1');
mysqli_stmt_bind_param($stmt_self, 'iis', $Tid, $userId, $peer_id);
$res_self = dbx_result($stmt_self, 'self peer SELECT');
if ($res_self === false) stop($l['sqlerror'] . ' SP2'); // сбой не должен выглядеть как «новый пир»
$self = mysqli_fetch_assoc($res_self) ?: null;
mysqli_stmt_close($stmt_self);

// ── Антиспам ─────────────────────────────────────────────

if ($self && (int)($announce_wait ?? 0) > 0 && !in_array($event, ['stopped', 'completed'], true)) {
    $last_announce = (int)($self['ts'] ?? 0);
    $time_since    = (int)$_SERVER['REQUEST_TIME'] - $last_announce;
    if ($last_announce > 0 && $time_since < (int)$announce_wait) {
        $wait_more = (int)$announce_wait - $time_since;
        stop($l['antispam'] . ' ' . $wait_more . 's');
    }
}

// ── Freeleech / Birthday ──────────────────────────────────
if (is_file(TSDIR . '/cache/freeleech.php')) require_once TSDIR . '/cache/freeleech.php';

if (isset($__F_START, $__F_END, $__FLSTYPE)) {
    $flStart = is_numeric($__F_START) ? (int)$__F_START : strtotime((string)$__F_START);
    $flEnd   = is_numeric($__F_END)   ? (int)$__F_END   : strtotime((string)$__F_END);
    if (TIMENOW >= $flStart && TIMENOW <= $flEnd) {
        apply_freeleech_mode($__FLSTYPE, $Result);
    }
}

if (($bdayreward ?? '') === 'yes' && !empty($bdayrewardtype) && !empty($Result['birthday'])) {
    $birthday = trim((string)$Result['birthday']);
    $bday = explode('-', $birthday);
    if (count($bday) === 3) {
        // В текущей БД дата хранится как D-M-YYYY (например, 18-3-1977).
        // Также поддерживаем ISO YYYY-MM-DD на случай миграции/изменения типа поля.
        if (strlen(trim($bday[0])) === 4) {
            $birthdayYear  = (int)$bday[0];
            $birthdayMonth = (int)$bday[1];
            $birthdayDay   = (int)$bday[2];
        } else {
            $birthdayDay   = (int)$bday[0];
            $birthdayMonth = (int)$bday[1];
            $birthdayYear  = (int)$bday[2];
        }

        if ($birthdayYear > 0 && checkdate($birthdayMonth, $birthdayDay, $birthdayYear)
            && (int)date('j') === $birthdayDay && (int)date('n') === $birthdayMonth) {
            apply_freeleech_mode($bdayrewardtype, $Result);
        }
    }
}

// ── Дельты трафика ────────────────────────────────────────

$update_torrent = [];
$recount        = ($event !== ''); // пересчитать seeders/leechers из peers
$realupload     = 0;
$downthis       = 0;

$upReset    = false;
$downReset  = false;
$upTooFast  = false;

if ($self) {
    $storedUp   = (int)($self['uploaded'] ?? 0);
    $storedDown = (int)($self['downloaded'] ?? 0);
    $upOffset   = (int)($self['uploadoffset'] ?? 0);
    $downOffset = (int)($self['downloadoffset'] ?? 0);
    $announce_time = max(1, (int)($self['announcetime'] ?? 1));

    // Сброс счётчика клиента переносит предыдущий счётчик в offset.
    // Повторный рост после рестарта засчитывает только байты нового запуска.
    $upReset   = $uploaded < $storedUp;
    $downReset = $downloaded < $storedDown;
    $newUpOffset = $upOffset + ($upReset ? $storedUp : 0);
    $newDownOffset = $downOffset + ($downReset ? $storedDown : 0);
    $realupload = $upReset ? $uploaded : max(0, $uploaded - $storedUp);
    $downthis   = $downReset ? $downloaded : max(0, $downloaded - $storedDown);

    // Потолок отдачи в байтах/с ($max_upload_bps в config_announce.php, по умолчанию 10 Gbit/s).
    // Превышение логируется и не кредитуется.
    $plausible_bps = (int)($max_upload_bps ?? 0) ?: 1250000000;
    $claimedUpload = $realupload;
    $maxUploadDelta = $plausible_bps * min($announce_time, 86400);
    $upTooFast = $realupload > $maxUploadDelta;
    if ($upTooFast) $realupload = $maxUploadDelta;

    $upthis = (($Result['doubleupload'] ?? '') === 'yes')
        ? ($realupload > intdiv(PHP_INT_MAX, 2) ? PHP_INT_MAX : $realupload * 2)
        : $realupload;

    // 30% раньше 50%: если акция сайта и акция раздачи совпали, действует более выгодная
    $dled = match (true) {
        ($Result['thirtypercent'] ?? '') === 'yes' => (int)($downthis * 0.3),
        ($Result['silver'] ?? '') === 'yes'        => (int)($downthis / 2),
        default                                     => $downthis,
    };
    if (($Result['free'] ?? '') === 'yes' || ($Result['canfreeleech'] ?? '') === 'yes') {
        $dled = 0;
    }
}

// completed с ненулевым left некорректен независимо от наличия текущей записи peers.
if ($event === 'completed' && $left > 0) {
    $write_cheat('fake_completed_event', "Sent 'completed' but left={$left} bytes remaining");
    stop($l['error']);
}

// ── Античит проверки ─────────────────────────────────────
// Только математически точные — без ложных срабатываний

// Проверки, не требующие существующей записи peers — выполняются для каждого анонса,
// включая первый анонс нового пира.

// Проверка 3: left больше размера торрента — физически невозможно
// (прежнее условие seeder=yes && left>0 никогда не выполнялось: seeder считается из left===0)
$size_chk = (int)($Result['size'] ?? 0);
if ($size_chk > 0 && $left > $size_chk) {
    $write_cheat(
        'left_exceeds_size',
        "left={$left} but torrent_size={$size_chk}",
        'medium'
    );
    stop($l['error']);
}

// Проверка 5: подозрительный peer_id (тестовые/фейковые значения)
if (preg_match('/^(A{8}|0{8}|test|fake)/i', $peer_id)) {
    $write_cheat(
        'suspicious_peer_id',
        "peer_id=" . bin2hex($peer_id)
    );
}

// Проверка 9: пустой User-Agent
if (empty($agent) && $clientMode !== 'off') {
    $write_cheat('empty_user_agent', 'No User-Agent header');
    stop($l['invalidagent']);
}

// Проверка 12: один peer_id с разных IP
$stmt_multi = mysqli_prepare($db,
    'SELECT COUNT(DISTINCT ip) FROM peers WHERE peer_id = ? AND userid != ? AND last_action > ?'
);
if ($stmt_multi) {
    $time_ago_multi = TIMENOW - 300;
    $multi_ip_count = 0;
    mysqli_stmt_bind_param($stmt_multi, 'sii', $peer_id, $userId, $time_ago_multi);
    if (dbx($stmt_multi, 'multi-IP peer SELECT')) {
        mysqli_stmt_bind_result($stmt_multi, $multi_ip_count);
        mysqli_stmt_fetch($stmt_multi);
    }
    mysqli_stmt_close($stmt_multi);

    if ($multi_ip_count >= 2) {
        $write_cheat(
            'multi_ip_same_peer_id',
            "Same peer_id from {$multi_ip_count} different IPs"
        );
    }
}

// Проверка 13: читерские клиенты по User-Agent
$cheat_agents = ['mRatio', 'Ratio Faker', 'RatioMaster', 'shuMod'];
foreach ($cheat_agents as $bad_agent) {
    if (stripos($agent, $bad_agent) !== false) {
        $write_cheat('banned_cheat_client', "agent={$agent}");
        stop($l['bannedclient']);
    }
}


if ($self) {

    // (Проверка 6 — отрицательные значения — перенесена выше: выполняется до этого блока, для всех анонсов)

    // Проверка 7: мгновенный stop после complete
    if ($event === 'stopped' && isset($self['finishedat']) && (int)$self['finishedat'] > 0) {
        $time_as_seed = TIMENOW - (int)$self['finishedat'];
        if ($time_as_seed > 0 && $time_as_seed < 5) {
            $write_cheat(
                'instant_stop_after_complete',
                "Stopped seeding after only {$time_as_seed}s"
            );
        }
    }

    // Проверка 8: невозможный ratio на новом торренте
    // torrents.added — unix-время (int). Считаем только при заметном скачивании за интервал (>= 50 MiB):
    // на крошечной дельте (последний кусок) отношение отдачи к скачиванию бывает огромным у честного личера.
    // Автора раздачи не проверяем — он отдаёт, ничего не скачивая.
    $min_down_for_ratio = 50 * 1024 * 1024;
    if ($downthis >= $min_down_for_ratio && $realupload > 0 && (int)($Result['added'] ?? 0) > 0
        && (int)($Result['owner'] ?? 0) !== $userId) {
        $torrent_age = TIMENOW - (int)$Result['added'];
        $ratio       = round($realupload / $downthis, 2);

        if ($torrent_age >= 0 && $torrent_age < 3600 && $ratio > 3) {
            $write_cheat(
                'impossible_ratio_new_torrent',
                "ratio={$ratio} (up={$realupload} down={$downthis}) on torrent {$torrent_age}s old",
                'medium'
            );
        }

        if ($ratio > 100) {
            $write_cheat(
                'extreme_ratio',
                "ratio={$ratio} (up={$realupload} down={$downthis})"
            );
        }
    }

    // (Проверки 10 и 11 удалены: №10 дублировала №3 fake_seeding,
    //  №11 — подмножество №1 fake_completed_event; обе плодили лишние строки в cheat_attempts.)

    // Проверка 14: анонс слишком часто (< 10 сек)
    if ($event === '') {
        $time_since_last = TIMENOW - (int)($self['ts'] ?? 0);
        if ($time_since_last > 0 && $time_since_last < 10) {
            $write_cheat(
                'announce_spam',
                "Only {$time_since_last}s between announces"
            );
        }
    }

    // Проверка 15: сброс счётчика клиента (подпись «пилы»/фарма отдачи).
    // Честный рестарт даёт один такой лог редко; фарм сыпет пачками на одном торренте.
    if ($upReset || $downReset) {
        $write_cheat(
            'counter_reset',
            "up {$storedUp}->{$uploaded}, down {$storedDown}->{$downloaded}",
            'medium'
        );
    }

    // Проверка 16: отдача выше физически возможной за интервал — превышение не начисляется.
    if ($upTooFast) {
        $write_cheat(
            'upload_rate_exceeded',
            "claimed={$claimedUpload}B; credited={$realupload}B over {$announce_time}s (> {$plausible_bps} B/s)",
            'high'
        );
    }
}

// ── Событие stopped ───────────────────────────────────────

if ($event === 'stopped' && $self) {
    $oldSeeder = (string)($self['seeder'] ?? 'no');
    $interval = (int)($announce_interval ?? 1800);
    if (isset($self['announcetime']) && (int)$self['announcetime'] > 0 && (int)$self['announcetime'] < $real_interval * 2) {
        $interval = (int)$self['announcetime'];
    }
    if (($snatchmod ?? '') === 'yes') {
        ensure_snatched($db, $Tid, $userId, $port, $agent, $ip, $l);
    }
    $okAccounting = account_peer_stop(
        $db, $Tid, $userId, $peer_id, $uploaded, $downloaded, $left,
        $newUpOffset ?? (int)($self['uploadoffset'] ?? 0),
        $newDownOffset ?? (int)($self['downloadoffset'] ?? 0),
        $upthis ?? 0, $dled ?? 0, $realupload, $downthis,
        ($snatchmod ?? '') === 'yes', $oldSeeder, TIMENOW, $interval,
        (int)($self['last_action'] ?? TIMENOW)
    );
    if (!$okAccounting) stop($l['sqlerror'] . ' ST1');

    // После фиксации дельты повторный stopped уже не сможет начислить её повторно.
    $stmt = mysqli_prepare($db, 'DELETE FROM peers WHERE torrent = ? AND userid = ? AND peer_id = ?');
    if (!$stmt) stop($l['sqlerror'] . ' ST2');
    mysqli_stmt_bind_param($stmt, 'iis', $Tid, $userId, $peer_id);
    $deleteOk = dbx($stmt, 'peers stopped DELETE');
    $affected = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    if (!$deleteOk) stop($l['sqlerror'] . ' ST3');
    if ($affected > 0) $recount = true;

} elseif ($event === 'stopped') {

    // Пир уже отсутствует в peers (истёк по TTL или гонка запросов).
    // Клиент прощается — нового пира НЕ создаём, просто ничего не делаем.

} else {

// ── Существующий или новый пир ────────────────────────────

    $torrent_id = $Tid;
    $user_id    = $userId;

    // Засчитывание завершения ОДНИМ SQL-запросом (работает и на MyISAM, транзакции не нужны):
    // многотабличный UPDATE одновременно ставит признак завершения и увеличивает times_completed,
    // а условие в WHERE не даёт засчитать завершение второй раз (в т.ч. при параллельных запросах).
    // snatchmod=yes — признак snatched.finished; иначе — переход peers.seeder no→yes.
    $claim_completion = function (bool $viaSnatched) use ($db, $torrent_id, $user_id, $peer_id): bool {
        $t   = TIMENOW;
        $sql = $viaSnatched
            ? "UPDATE snatched s INNER JOIN torrents t ON t.id = s.torrentid
               SET s.finished = 'yes', s.completedat = ?, t.times_completed = t.times_completed + 1
               WHERE s.torrentid = ? AND s.userid = ? AND (s.finished IS NULL OR s.finished <> 'yes')"
            : "UPDATE peers p INNER JOIN torrents t ON t.id = p.torrent
               SET p.seeder = 'yes', p.to_go = 0, p.finishedat = ?, t.times_completed = t.times_completed + 1
               WHERE p.torrent = ? AND p.userid = ? AND p.peer_id = ? AND p.seeder = 'no'";
        $stmt = mysqli_prepare($db, $sql);
        if (!$stmt) {
            error_log('announce.php: completion prepare: ' . mysqli_error($db));
            return false;
        }
        if ($viaSnatched) {
            mysqli_stmt_bind_param($stmt, 'iii', $t, $torrent_id, $user_id);
        } else {
            mysqli_stmt_bind_param($stmt, 'iiis', $t, $torrent_id, $user_id, $peer_id);
        }
        $ok = dbx($stmt, 'completion claim') && mysqli_stmt_affected_rows($stmt) > 0;
        mysqli_stmt_close($stmt);
        return $ok;
    };

    $completion_candidate = ($event === 'completed' && $left === 0
        && (!$self || ($self['seeder'] ?? '') === 'no'));
    $completion_allowed = true;
    if ($completion_candidate && ($snatchmod ?? '') === 'yes' && (int)($Result['size'] ?? 0) > 0) {
        $checkSn = mysqli_prepare($db, 'SELECT downloaded FROM snatched WHERE torrentid=? AND userid=? ORDER BY id ASC LIMIT 1');
        if (!$checkSn) stop($l['sqlerror'] . ' CP0');
        {
            mysqli_stmt_bind_param($checkSn, 'ii', $Tid, $userId);
            $checkSnResult = dbx_result($checkSn, 'completion downloaded validation');
            if ($checkSnResult === false) { mysqli_stmt_close($checkSn); stop($l['sqlerror'] . ' CP1'); }
            $snRow = mysqli_fetch_assoc($checkSnResult) ?: null;
            mysqli_stmt_close($checkSn);
            // Отсутствие записи snatched не является подтверждением скачивания.
            if (!$snRow) {
                $completion_allowed = false;
                $write_cheat(
                    'completed_without_snatch_record',
                    'No snatched row exists for completed event',
                    'medium'
                );
            } else {
                $tracked = (int)$snRow['downloaded'] + $downthis;
                if ($tracked < (int)ceil((int)$Result['size'] * 0.90)) {
                    $completion_allowed = false;
                    $write_cheat(
                        'completed_without_download',
                        "tracked_downloaded={$tracked}; torrent_size=" . (int)$Result['size'],
                        'medium'
                    );
                }
            }
        }
    }
    // Отказываем в completed целиком: иначе пир мог бы стать seeder=yes,
    // хотя завершение не подтверждено и times_completed не увеличился.
    if (!$completion_allowed) stop($l['error']);
    $is_completion = false;

    if ($self) {

        // Один атомарный multi-table UPDATE: peers + users + (при snatchmod) snatched.
        // Это обеспечивает согласованность без BEGIN/COMMIT/ROLLBACK.
        $same_endpoint = ((string)($self['ip'] ?? '') === $ip && (int)($self['port'] ?? 0) === $port);
        $connectable = (($self['connectable'] ?? 'no') === 'yes' && $same_endpoint)
            ? 'yes' : checkconnect($ip, $port);
        if ($connectable === 'no' && ($nc ?? '') === 'yes') stop($l['conerror']);
        $prev_action = (int)($self['last_action'] ?? TIMENOW);
        $became_seeder = ($seeder === 'yes' && ($self['seeder'] ?? 'no') !== 'yes');
        $interval = (int)($announce_interval ?? 1800);
        if (isset($self['announcetime']) && (int)$self['announcetime'] > 0 && (int)$self['announcetime'] < $real_interval * 2) {
            $interval = (int)$self['announcetime'];
        }
        if (($snatchmod ?? '') === 'yes') {
            ensure_snatched($db, $torrent_id, $user_id, $port, $agent, $ip, $l);
        }
        $accountOk = account_peer_update(
            $db, $torrent_id, $user_id, $peer_id, $ip, $port, $agent, $connectable,
            $uploaded, $downloaded, $left, $seeder, TIMENOW, $prev_action,
            $newUpOffset ?? (int)($self['uploadoffset'] ?? 0),
            $newDownOffset ?? (int)($self['downloadoffset'] ?? 0),
            $upthis ?? 0, $dled ?? 0, $realupload, $downthis,
            ($snatchmod ?? '') === 'yes', (string)($self['seeder'] ?? 'no'), $interval,
            $became_seeder ? (int)$_SERVER['REQUEST_TIME'] : 0,
            $completion_candidate && ($snatchmod ?? '') !== 'yes'
        );
        if (!$accountOk) stop($l['sqlerror'] . ' PU1');
        if ($completion_candidate && ($snatchmod ?? '') === 'yes') {
            $is_completion = $claim_completion(true);
        }
        if (($self['seeder'] ?? '') !== $seeder) $recount = true;

    } else {

        // Новый пир
        // Клиент перезапустился без stopped (сбой, выключили ПК): peer_id новый, ip и порт прежние.
        // Двух живых клиентов на одном ip:port не бывает, значит старая строка мёртвая. Убираем её,
        // иначе сидер получает maxseedip, пока она не протухнет, а сиды считаются дважды.
        $stmt = mysqli_prepare($db, 'DELETE FROM peers WHERE torrent = ? AND userid = ? AND ip = ? AND port = ? AND peer_id <> ?');
        if (!$stmt) stop($l['sqlerror'] . ' RS1');
        mysqli_stmt_bind_param($stmt, 'iisis', $torrent_id, $user_id, $ip, $port, $peer_id);
        if (!dbx($stmt, 'restarted client DELETE')) stop($l['sqlerror'] . ' RS2');
        mysqli_stmt_close($stmt);

        $stmt = mysqli_prepare($db, 'SELECT COUNT(*) FROM peers WHERE torrent = ? AND userid = ? AND last_action > ' . (TIMENOW - $real_interval * 2));
        if (!$stmt) stop($l['sqlerror'] . ' PC1');
        mysqli_stmt_bind_param($stmt, 'ii', $torrent_id, $user_id);
        $countResult = dbx_result($stmt, 'own peers COUNT');
        if ($countResult === false) stop($l['sqlerror'] . ' PC2');
        $own_peers = (int)mysqli_fetch_row($countResult)[0];
        mysqli_stmt_close($stmt);
        if ($own_peers >= $maxPeersPerUser) stop(str_replace(['{1}', '%1$s'], (string)$maxPeersPerUser, $l['maxpeers']));

        if ($seeder === 'no') {
            // Протухшие строки и тот же ip:port (перезапуск клиента) не считаем
            $stmt = mysqli_prepare($db,
                "SELECT COUNT(*) FROM peers WHERE torrent = ? AND userid = ? AND seeder = 'no'
                 AND last_action > ? AND NOT (ip = ? AND port = ?)"
            );
            if (!$stmt) stop($l['sqlerror'] . ' LC1');
            $alive_since = TIMENOW - $real_interval * 2;
            mysqli_stmt_bind_param($stmt, 'iiisi', $torrent_id, $user_id, $alive_since, $ip, $port);
            $leechResult = dbx_result($stmt, 'own leechers COUNT');
            if ($leechResult === false) stop($l['sqlerror'] . ' LC2');
            $own_leech = (int)mysqli_fetch_row($leechResult)[0];
            mysqli_stmt_close($stmt);
            if ($own_leech >= $maxLeechPerUser) stop($l['maxleech']);
        } else {
            // Сидер: нельзя сидировать один торрент несколькими клиентами с одного IP
            // (накрутка числа сидов / бонусов с одной машины). Протухшие строки игнорируем.
            $stmt = mysqli_prepare($db,
                "SELECT 1 FROM peers WHERE torrent = ? AND userid = ? AND ip = ? AND last_action > ? LIMIT 1"
            );
            if (!$stmt) stop($l['sqlerror'] . ' SIP1');
            $alive_since = TIMENOW - $real_interval * 2;
            mysqli_stmt_bind_param($stmt, 'iisi', $torrent_id, $user_id, $ip, $alive_since);
            $sameIpResult = dbx_result($stmt, 'same-IP seed check');
            if ($sameIpResult === false) stop($l['sqlerror'] . ' SIP2');
            $sameIpSeed = mysqli_num_rows($sameIpResult) > 0;
            mysqli_stmt_close($stmt);
            if ($sameIpSeed) stop($l['maxseedip']);
        }

        $connectable = checkconnect($ip, $port);
        if ($connectable === 'no' && ($nc ?? '') === 'yes') stop($l['conerror']);

        if (($snatchmod ?? '') === 'yes') {
            ensure_snatched($db, $torrent_id, $user_id, $port, $agent, $ip, $l);
        }

        // INSERT peers выполняется до засчитывания completed: если вставка не удастся,
        // завершение не должно попасть в snatched/torrents.
        //
        // INSERT peers
        $stmt = mysqli_prepare($db,
            'INSERT INTO peers
             (connectable, torrent, peer_id, ip, port, uploaded, downloaded, to_go,
              started, last_action, seeder, userid, agent, uploadoffset, downloadoffset, passkey, finishedat)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if ($stmt) {
            $p_now     = TIMENOW;
            $p_up_off  = $uploaded;
            $p_dl_off  = $downloaded;
            $p_finishedat = ($completion_candidate ? (int)$_SERVER['REQUEST_TIME'] : 0);
            $insert_seeder = ($completion_candidate && ($snatchmod ?? '') !== 'yes') ? 'no' : $seeder;
            mysqli_stmt_bind_param($stmt, 'sissiiiiiisisiisi',
                $connectable, $torrent_id, $peer_id, $ip, $port,
                $uploaded, $downloaded, $left,
                $p_now, $p_now, $insert_seeder, $user_id, $agent,
                $p_up_off, $p_dl_off, $passkey, $p_finishedat
            );
            $peerInsertOk = dbx($stmt, 'peers INSERT');
            if ($peerInsertOk) {
                $recount = true;
                if ($completion_candidate) {
                    $is_completion = $claim_completion(($snatchmod ?? '') === 'yes');
                    if (($snatchmod ?? '') !== 'yes' && !$is_completion) stop($l['sqlerror'] . ' CP2');
                }
            }
            mysqli_stmt_close($stmt);
            if (!$peerInsertOk) stop($l['sqlerror'] . ' PI1');
        } else {
            stop($l['sqlerror'] . ' PI0');
        }
    }

    // UPDATE torrents
    if ($seeder === 'yes') {
        if (($Result['banned'] ?? '') !== 'yes' && ($Result['visible'] ?? '') === 'no') {
            $update_torrent[] = "visible = 'yes'";
        }
        $update_torrent[] = 'last_action = ' . TIMENOW;
        $update_torrent[] = 'mtime = '       . (int)$_SERVER['REQUEST_TIME'];
    }

    if (!empty($update_torrent)) {
        $stmt = mysqli_prepare($db, 'UPDATE torrents SET ' . implode(',', $update_torrent) . ' WHERE id = ?');
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 'i', $torrent_id);
            dbx($stmt, 'torrents UPDATE');
            mysqli_stmt_close($stmt);
        }
    }

}

// ── Счётчики торрента ─────────────────────────────────────
if ($recount) {
    $stmt = mysqli_prepare($db,
        "UPDATE torrents SET
            seeders  = (SELECT COUNT(*) FROM peers WHERE torrent = ? AND seeder = 'yes'),
            leechers = (SELECT COUNT(*) FROM peers WHERE torrent = ? AND seeder = 'no')
         WHERE id = ?"
    );
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 'iii', $Tid, $Tid, $Tid);
        dbx($stmt, 'torrents recount');
        mysqli_stmt_close($stmt);
    }
}

// Статистика users обновляется атомарно вместе с peers в account_peer_update/account_peer_stop.

// ── Ответ клиенту ─────────────────────────────────────────

ob_end_clean();

header('Expires: Sat, 1 Jan 2000 01:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
// Бинарный ответ — без charset, иначе PHP портит compact peers данные
header('Content-Type: text/plain');

$acceptGzip = str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip');
if ($compact !== 1 && $acceptGzip && ($gzipcompress ?? '') === 'yes') {
    header('Content-Encoding: gzip');
    echo gzencode($resp, 9, FORCE_GZIP);
} else {
    echo $resp;
}

// Явно освобождаем named lock до закрытия соединения.
$release = mysqli_prepare($db, 'SELECT RELEASE_LOCK(?)');
if ($release) {
    mysqli_stmt_bind_param($release, 's', $lockName);
    dbx($release, 'RELEASE_LOCK');
    mysqli_stmt_close($release);
}
mysqli_close($db);

