<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Входы в админку (таблица admin_sessions) и неверные коды 2FA (admin_attempts).
   Проверка — admin_2fa_gate() в functions_2fa.php, список — admin/index.php?act=admin_sessions.
   В сессии PHP лежит случайный ключ входа, в базе — только его хеш: закрытый вход в списке
   перестаёт работать сразу. Пока sql/admin_sessions.sql не запущен, вход работает по-старому.

   Закрыли вход самому себе? Удалите свою строку из admin_attempts (uid = ваш номер).
   ============================================================================= */

/** Сколько секунд без действий вход остаётся открытым (1 час). Больше ADMIN_2FA_TTL он не живёт в любом случае. */
const ADMIN_IDLE_TTL = 3600;

/** Столько неверных кодов подряд, потом пауза на ADMIN_LOCK_TIME секунд */
const ADMIN_MAX_FAILS = 5;
const ADMIN_LOCK_TIME = 900;

/** Условие SQL «вход ещё открыт» и его параметры; $t — имя таблицы в запросе с JOIN ('s.') */
function admin_session_alive_sql(string $t = ''): array
{
    return ["{$t}created > ? AND {$t}lastactive > ?", [TIMENOW - ADMIN_2FA_TTL, TIMENOW - ADMIN_IDLE_TTL]];
}

/** Таблицы есть? Ответ запоминается на время запроса. */
function admin_sessions_ready(): bool
{
    global $db;
    static $ready = null;

    return $ready ??= (bool)$db->sql_query_prepared("SELECT 1 FROM admin_sessions, admin_attempts LIMIT 1", [], 1);
}

/** Вход с этим ключом открыт? Заодно отмечает активность, не чаще раза в минуту. */
function admin_session_check(int $uid, string $token): bool
{
    global $db;

    if ($token === '') {
        return false;
    }
    [$alive, $params] = admin_session_alive_sql();
    $query = $db->sql_query_prepared("SELECT id, lastactive FROM admin_sessions WHERE token = ? AND uid = ? AND {$alive}", [hash('sha256', $token), $uid, ...$params]);
    $row   = $query ? $db->fetch_array($query) : null;
    if (!$row) {
        return false;
    }
    if (TIMENOW - (int)$row['lastactive'] >= 60) {
        $db->sql_query_prepared("UPDATE admin_sessions SET lastactive = ? WHERE id = ?", [TIMENOW, (int)$row['id']]);
    }
    return true;
}

/** Код верный: новый вход. Возвращает ключ для сессии PHP. */
function admin_session_start(int $uid): string
{
    global $db;

    [$alive, $params] = admin_session_alive_sql();
    $db->sql_query_prepared("DELETE FROM admin_sessions WHERE NOT ({$alive})", $params);
    admin_attempts_reset($uid);

    $token = bin2hex(random_bytes(32));
    $db->sql_query_prepared(
        "INSERT INTO admin_sessions (token, uid, ip, useragent, created, lastactive) VALUES (?, ?, ?, ?, ?, ?)",
        [hash('sha256', $token), $uid, get_ip(), mb_substr(mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255), TIMENOW, TIMENOW]
    );
    return $token;
}

/** Выход с сайта: закрыть вход в админку в этом браузере, с $all — и на всех остальных */
function admin_session_logout(int $uid, bool $all = false): void
{
    global $db;

    // member.php и usercp.php сами сессию PHP не открывают: без этого ключ входа не найти и не стереть
    if (session_status() === PHP_SESSION_NONE && isset($_COOKIE[session_name()]) && !headers_sent()) {
        session_start();
    }
    $token = $_SESSION['admin_2fa_ok_' . $uid]['token'] ?? '';
    if ($all) {
        $db->sql_query_prepared("DELETE FROM admin_sessions WHERE uid = ?", [$uid], 1);
    } elseif (is_string($token) && $token !== '') {
        $db->sql_query_prepared("DELETE FROM admin_sessions WHERE uid = ? AND token = ?", [$uid, hash('sha256', $token)], 1);
    }
    unset($_SESSION['admin_2fa_ok_' . $uid], $_SESSION['admin_2fa_fail_count']);
}

/** Сколько секунд осталось до конца паузы; 0 — паузы нет */
function admin_lock_left(int $uid): int
{
    global $db;

    $query = $db->sql_query_prepared("SELECT locked_until FROM admin_attempts WHERE uid = ?", [$uid]);
    $until = $query ? (int)$db->fetch_field($query, 'locked_until') : 0;

    return max(0, $until - TIMENOW);
}

/** Последняя неверная попытка до этого запроса: [время, IP] или null. Запоминает admin_attempt_add(). */
function admin_last_fail(int $uid, bool $read = false): ?array
{
    global $db;
    static $last = [];

    if ($read) {
        $query = $db->sql_query_prepared("SELECT last_fail, ip FROM admin_attempts WHERE uid = ?", [$uid]);
        $row   = $query ? $db->fetch_array($query) : null;
        $last[$uid] = $row ? [(int)$row['last_fail'], (string)$row['ip']] : null;
    }
    return $last[$uid] ?? null;
}

/** Верный код: счёт снова с нуля. Сама ошибка остаётся в списке админки сутки (fails = 0 — потом вошёл). */
function admin_attempts_reset(int $uid): void
{
    global $db;

    $last = admin_last_fail($uid);
    if ($last !== null && $last[0] > TIMENOW - 86400) {
        $db->sql_query_prepared("UPDATE admin_attempts SET fails = 0, locked_until = 0, last_fail = ?, ip = ? WHERE uid = ?", [$last[0], $last[1], $uid]);
    } else {
        $db->sql_query_prepared("DELETE FROM admin_attempts WHERE uid = ?", [$uid]);
    }
}

/**
 * Попытка засчитывается ДО проверки кода: несколько запросов сразу не получат лишних попыток.
 * Верный код обнуляет счёт (admin_attempts_reset). Возвращает номер попытки; больше ADMIN_MAX_FAILS — код не проверять.
 */
function admin_attempt_add(int $uid): int
{
    global $db;

    admin_last_fail($uid, true);   // до записи: верный код вернёт это на место

    // Присваивания выполняются по порядку: locked_until видит уже новое значение fails
    $db->sql_query_prepared(
        "INSERT INTO admin_attempts (uid, fails, last_fail, locked_until, ip) VALUES (?, 1, ?, 0, ?)
         ON DUPLICATE KEY UPDATE
            fails        = IF(last_fail <= ?, 1, LEAST(fails + 1, 250)),
            locked_until = IF(fails = ?, ?, IF(fails < ?, 0, locked_until)),
            last_fail    = IF(fails > ?, last_fail, ?),
            ip           = VALUES(ip)",
        [$uid, TIMENOW, get_ip(), TIMENOW - ADMIN_LOCK_TIME, ADMIN_MAX_FAILS, TIMENOW + ADMIN_LOCK_TIME, ADMIN_MAX_FAILS, ADMIN_MAX_FAILS, TIMENOW]
    );
    $query = $db->sql_query_prepared("SELECT fails FROM admin_attempts WHERE uid = ?", [$uid]);

    return $query ? (int)$db->fetch_field($query, 'fails') : ADMIN_MAX_FAILS + 1;
}
