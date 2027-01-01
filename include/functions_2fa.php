<?php

declare(strict_types=1);


// ── Secret generation ─────────────────────────────────────────────────────────

/**
 * Generates a random base32-encoded secret (160 bits = 32 chars).
 */
function totp_generate_secret(): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bytes    = random_bytes(20); // 160 бит энтропии

    // Корректный base32: пакуем биты из всех 20 байт, а не по одному
    // 5-битному куску на байт (иначе теряем 3 бита энтропии на каждый байт).
    $buffer = 0;
    $bits   = 0;
    $secret = '';

    for ($i = 0; $i < 20; $i++) {
        $buffer = ($buffer << 8) | ord($bytes[$i]);
        $bits  += 8;

        while ($bits >= 5) {
            $bits   -= 5;
            $secret .= $alphabet[($buffer >> $bits) & 31];
        }
    }

    if ($bits > 0) {
        $secret .= $alphabet[($buffer << (5 - $bits)) & 31];
    }

    return $secret; // 32 символа
}

// ── Base32 decode ─────────────────────────────────────────────────────────────

function totp_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret   = strtoupper($secret);
    $buffer   = 0;
    $bits     = 0;
    $output   = '';

    for ($i = 0; $i < strlen($secret); $i++) {
        $pos = strpos($alphabet, $secret[$i]);
        if ($pos === false) continue;
        $buffer = ($buffer << 5) | $pos;
        $bits  += 5;
        if ($bits >= 8) {
            $bits  -= 8;
            $output .= chr(($buffer >> $bits) & 0xFF);
        }
    }

    return $output;
}

// ── TOTP code generation ──────────────────────────────────────────────────────

/**
 * Generates a TOTP code for a given secret and timestamp.
 * Uses HMAC-SHA1 per RFC 6238.
 */
function totp_generate_code(string $secret, int $time = 0): string
{
    if ($time === 0) {
        $time = (int)floor(time() / 30);
    }

    $key     = totp_base32_decode($secret);
    $counter = pack('N*', 0) . pack('N*', $time);
    $hash    = hash_hmac('sha1', $counter, $key, true);
    $offset  = ord($hash[19]) & 0xF;
    $code    = (
        ((ord($hash[$offset])     & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8)  |
        ( ord($hash[$offset + 3]) & 0xFF)
    ) % 1_000_000;

    return str_pad((string)$code, 6, '0', STR_PAD_LEFT);
}

// ── TOTP verification ─────────────────────────────────────────────────────────

/**
 * Verifies a user-supplied code against the secret.
 * Allows ±1 time step (30s window) to handle clock skew.
 */
function totp_verify(string $secret, string $code): bool
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) return false;

    $time = (int)floor(time() / 30);

    for ($i = -1; $i <= 1; $i++) {
        if (hash_equals(totp_generate_code($secret, $time + $i), $code)) {
            return true;
        }
    }

    return false;
}

// ── otpauth URI (для QR-кода) ──────────────────────────────────────────────────

/**
 * Возвращает otpauth://-строку для генерации QR-кода НА КЛИЕНТЕ.
 *
 * ВАЖНО: секрет 2FA никогда не должен уходить на сторонний сервер (как было
 * раньше через api.qrserver.com) — это позволяет владельцу того сервиса
 * генерировать валидные 2FA-коды для аккаунта. QR нужно рисовать в браузере,
 * например через qrcode.js (https://github.com/davidshimjs/qrcodejs):
 *
 *   <div id="qr"></div>
 *   <script src="qrcode.min.js"></script>
 *   <script>
 *       new QRCode(document.getElementById('qr'), {
 *           text: '<?= addslashes(totp_get_otpauth_uri($secret, $username, $issuer)) ?>',
 *           width: 200,
 *           height: 200
 *       });
 *   </script>
 */
function totp_get_otpauth_uri(string $secret, string $username, string $issuer): string
{
    $label  = rawurlencode($issuer . ':' . $username);
    $params = http_build_query([
        'secret'    => $secret,
        'issuer'    => $issuer,
        'algorithm' => 'SHA1',
        'digits'    => 6,
        'period'    => 30,
    ]);

    return 'otpauth://totp/' . $label . '?' . $params;
}

// ── DB helpers ────────────────────────────────────────────────────────────────

/**
 * Returns the 2FA row for a user, or null if not set up.
 */
function totp_get(int $uid): ?array
{
    global $db;

    $query = $db->sql_query_prepared("SELECT * FROM `2fa` WHERE uid = ?", [$uid]);
    $row   = $query ? $db->fetch_array($query) : null;

    return $row ?: null;
}

/**
 * Returns true if 2FA is enabled for the user.
 */
function totp_is_enabled(int $uid): bool
{
    $row = totp_get($uid);
    return $row !== null && $row['enabled'] === 'yes';
}

/**
 * Returns the secret for a user (only if enabled).
 */
function totp_get_secret(int $uid): ?string
{
    $row = totp_get($uid);
    if ($row === null || $row['enabled'] !== 'yes') return null;
    return $row['secret'];
}

/**
 * Saves a new secret and marks 2FA as enabled.
 */
function totp_enable(int $uid, string $secret): void
{
    global $db;

    $existing = totp_get($uid);

    if ($existing === null) {
        $db->sql_query_prepared(
            "INSERT INTO `2fa` (`uid`,`secret`,`enabled`,`created_at`) VALUES (?,?,?,?)",
            [$uid, $secret, 'yes', (int)TIMENOW]
        );
    } else {
        $db->sql_query_prepared(
            "UPDATE `2fa` SET secret = ?, enabled = ? WHERE uid = ?",
            [$secret, 'yes', $uid]
        );
    }
}

/**
 * Disables 2FA for a user (keeps the row but marks as disabled).
 */
function totp_disable(int $uid): void
{
    global $db;

    $db->sql_query_prepared("UPDATE `2fa` SET enabled = ? WHERE uid = ?", ['no', $uid]);
}



/**
 * Creates a pending 2FA entry and sets a cookie.
 * Call this after password is verified but before complete_login().
 */
function totp_create_pending(int $uid, string $remember, string $url): string
{
    global $db;

    // Clean up expired pending entries (older than 10 minutes)
    $db->sql_query_prepared("DELETE FROM `2fa_pending` WHERE created_at < ?", [(int)TIMENOW - 600]);

    $token = bin2hex(random_bytes(32));

    $db->sql_query_prepared(
        "INSERT INTO `2fa_pending` (`token`,`uid`,`remember`,`url`,`created_at`) VALUES (?,?,?,?,?)",
        [$token, $uid, substr($remember, 0, 8), substr($url, 0, 512), (int)TIMENOW]
    );

    // Cookie expires in 10 minutes
    setcookie('2fa_token', $token, [
        'expires'  => time() + 600,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    return $token;
}

/**
 * Retrieves and validates a pending 2FA entry from cookie.
 * Returns the row array or null if invalid/expired.
 */
function totp_get_pending(): ?array
{
    global $db;

    $token = $_COOKIE['2fa_token'] ?? '';
    if (empty($token) || strlen($token) !== 64) return null;

    $query = $db->sql_query_prepared(
        "SELECT * FROM `2fa_pending` WHERE token = ? AND created_at > ?",
        [$token, (int)TIMENOW - 600]
    );
    $row = $query ? $db->fetch_array($query) : null;

    return $row ?: null;
}

/**
 * Deletes a pending 2FA entry and clears the cookie.
 */
function totp_clear_pending(string $token): void
{
    global $db;

    $db->sql_query_prepared("DELETE FROM `2fa_pending` WHERE token = ?", [$token]);

    setcookie('2fa_token', '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// ── Login check: TOTP code or a recovery code ─────────────────────────────────

/**
 * Checks what the user typed on the 2FA step of the login.
 * Returns 'totp' (code from the app), 'recovery' (a one-time recovery code, now spent)
 * or null (wrong code / 2FA not enabled). Use it instead of a bare totp_verify() at login.
 */
function totp_check_login(int $uid, string $input): ?string
{
    $secret = totp_get_secret($uid);
    if ($secret === null) {
        return null;
    }

    if (totp_verify($secret, $input)) {
        return 'totp';
    }

    require_once __DIR__ . '/functions_2fa_recovery.php';
    if (recovery_looks_like_code($input) && recovery_use($uid, $input)) {
        return 'recovery';
    }

    return null;
}

// ── Admin gate: 2FA for every page in the admin folder ────────────────────────
// global.php вызывает admin_2fa_gate() для любого скрипта из папки admin, поэтому
// страницы, которые открываются напрямую (managesettings.php, edituser.php,
// nuketorrent.php, AJAX-файлы), закрыты так же, как admin/index.php.
// Гостей и обычных пользователей не трогает: им откажет сама страница.

/** Сколько секунд действует введённый код (8 часов) */
const ADMIN_2FA_TTL = 28800;

require_once __DIR__ . '/functions_admin_sessions.php';   // список входов, пауза после неверных кодов

/** Скрипт лежит в папке admin? */
function admin_2fa_is_admin_script(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $admin  = realpath(TSDIR . '/admin');

    return $script !== false && $admin !== false
        && stripos($script, $admin . DIRECTORY_SEPARATOR) === 0;   // stripos: Windows не различает регистр
}

/** Подстановка {1}, {2}… ($lang->load() превращает {N} в %N$s) */
function admin_2fa_fmt(string $str, string ...$args): string
{
    $map = [];
    foreach ($args as $i => $arg) {
        $n = $i + 1;
        $map['{' . $n . '}']  = $arg;
        $map['%' . $n . '$s'] = $arg;
    }
    return strtr($str, $map);
}

/** Запрос из скрипта страницы (fetch / XHR), а не переход в браузере */
function admin_2fa_is_ajax(): bool
{
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        return true;
    }
    return ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty';
}

/**
 * Пропускает стафф с введённым кодом, остальным показывает форму кода
 * (или просьбу включить 2FA) и останавливает скрипт.
 */
function admin_2fa_gate(): void
{
    global $artcore, $lang, $SITENAME, $BASEURL;
    static $passed = false;

    if ($passed || empty($artcore->user['id']) || !is_mod($artcore->usergroup)) {
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $uid     = (int)$artcore->user['id'];
    $key     = 'admin_2fa_ok_' . $uid;
    $ip      = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $enabled = totp_is_enabled($uid);
    $ok      = $_SESSION[$key] ?? null;

    $tables  = admin_sessions_ready();     // false: sql/admin_sessions.sql ещё не запущен, проверяется только сессия PHP

    if ($enabled && is_array($ok) && (time() - (int)$ok['verified_at']) < ADMIN_2FA_TTL && $ok['ip'] === $ip
        && (!$tables || admin_session_check($uid, (string)($ok['token'] ?? '')))) {
        $passed = true;
        return;
    }

    maxsysop();   // фальшивый стафф: бан, как и раньше, до ввода кода
    $lang->load('staffpanel');

    // Форма кода или предупреждение не должны остаться в кэше браузера
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    $err    = '';
    $locked = $enabled && $tables ? admin_lock_left($uid) : 0;
    if ($enabled && $locked === 0 && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['admin_totp_code'])) {
        $code   = is_string($_POST['admin_totp_code']) ? (string)preg_replace('/\D/', '', $_POST['admin_totp_code']) : '';
        $secret = totp_get_secret($uid);
        $try    = $tables ? admin_attempt_add($uid) : 0;   // сверх ADMIN_MAX_FAILS код уже не проверяется

        if ($secret && $try <= ADMIN_MAX_FAILS && totp_verify($secret, $code)) {
            session_regenerate_id(true);
            $_SESSION[$key] = ['verified_at' => time(), 'ip' => $ip, 'token' => $tables ? admin_session_start($uid) : ''];
            unset($_SESSION['admin_2fa_fail_count']);

            // Возвращаем на ту же страницу обычным GET, чтобы она не приняла код за свою форму
            header('Location: /' . ltrim((string)($_SERVER['REQUEST_URI'] ?? ''), '/\\'), true, 303);
            exit;
        }

        $err = $lang->staffpanel['err_2fa_invalid'];
        $_SESSION['admin_2fa_fail_count'] = ($_SESSION['admin_2fa_fail_count'] ?? 0) + 1;
        write_log(
            "Failed admin 2FA attempt: Username: {$artcore->user['username']}"
            . " - UserID: {$uid}"
            . ' - IP: ' . ($ip !== '' ? $ip : 'unknown')
            . ' - Attempt #: ' . ($tables ? $try : $_SESSION['admin_2fa_fail_count']),
            'Warning: Admin 2FA Failure'
        );
        $locked = $tables ? admin_lock_left($uid) : 0;
    }
    if ($locked > 0) {
        $err = admin_2fa_fmt($lang->staffpanel['err_2fa_locked'], (string)(int)ceil($locked / 60));
    }

    http_response_code(403);

    if (admin_2fa_is_ajax()) {
        $msg = $lang->staffpanel[$enabled ? 'head_2fa' : 'msg_2fa_required'];
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'ok' => false, 'error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $base = rtrim((string)$BASEURL, '/');
    if ($enabled) {
        echo '<!DOCTYPE html>
<html lang="' . htmlspecialchars($lang->staffpanel['html_lang']) . '">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>' . htmlspecialchars($SITENAME) . ' — ' . htmlspecialchars($lang->staffpanel['title_2fa']) . '</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="bg-light">
    <div class="container-md mt-5" style="max-width:420px">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white text-center">
                <h5 class="mb-0">
                    <i class="fa-solid fa-shield-halved me-2"></i>
                    ' . htmlspecialchars($lang->staffpanel['head_2fa']) . '
                </h5>
            </div>
            <div class="card-body">
                ' . ($err ? '<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation me-2"></i>' . htmlspecialchars($err) . '</div>' : '') . '
                ' . ($locked > 0 ? '' : '<p class="text-muted small mb-3">
                    ' . htmlspecialchars($lang->staffpanel['hint_2fa_enter']) . '
                </p>
                <form method="post" action="">
                    <div class="mb-3">
                        <label class="form-label fw-bold">' . htmlspecialchars($lang->staffpanel['lbl_2fa_code']) . '</label>
                        <input type="text" name="admin_totp_code"
                               class="form-control form-control-lg text-center fw-bold"
                               style="letter-spacing:.3rem"
                               placeholder="000 000" maxlength="6"
                               autocomplete="one-time-code" autofocus
                               inputmode="numeric" pattern="[0-9]{6}">
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary btn-lg">
                            <i class="fa-solid fa-right-to-bracket me-2"></i>' . htmlspecialchars($lang->staffpanel['btn_2fa_verify']) . '
                        </button>
                    </div>
                </form>') . '
            </div>
            <div class="card-footer text-center">
                <a href="' . $base . '/index.php" class="small text-muted">
                    <i class="fa-solid fa-arrow-left me-1"></i>' . htmlspecialchars($lang->staffpanel['lnk_back_to_site']) . '
                </a>
                &nbsp;&bull;&nbsp;
                <small class="text-muted">' . admin_2fa_fmt($lang->staffpanel['logged_in_as'], htmlspecialchars($artcore->user['username'])) . '</small>
            </div>
        </div>
    </div>
</body>
</html>';
        exit;
    }

    // 2FA не включена: в админку нельзя, пока её не настроят
    $usercp_link = '<a href="' . $base . '/usercp.php?action=2fa" target="_blank">'
                 . '<i class="fa-solid fa-shield-halved me-1"></i>'
                 . htmlspecialchars($lang->staffpanel['lnk_2fa_usercp'])
                 . '</a>';
    echo '<!DOCTYPE html>
<html lang="' . htmlspecialchars($lang->staffpanel['html_lang']) . '">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>' . htmlspecialchars($SITENAME) . ' — ' . htmlspecialchars($lang->staffpanel['title_2fa_required']) . '</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.3/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="bg-light">
    <div class="container-md mt-5" style="max-width:480px">
        <div class="card shadow-sm border-danger">
            <div class="card-header bg-danger text-white text-center">
                <h5 class="mb-0">
                    <i class="fa-solid fa-shield-halved me-2"></i>
                    ' . htmlspecialchars($lang->staffpanel['head_2fa_required']) . '
                </h5>
            </div>
            <div class="card-body">
                <div class="alert alert-danger">
                    <strong>' . htmlspecialchars($lang->staffpanel['msg_2fa_required']) . '</strong><br>
                    <small>' . htmlspecialchars($lang->staffpanel['msg_2fa_not_enabled']) . '</small>
                </div>
                <p class="text-muted small">
                    ' . admin_2fa_fmt(htmlspecialchars($lang->staffpanel['hint_2fa_setup']), $usercp_link) . '
                </p>
                <a href="' . $base . '/usercp.php?action=2fa" class="btn btn-danger w-100">
                    <i class="fa-solid fa-shield-halved me-2"></i>' . htmlspecialchars($lang->staffpanel['btn_2fa_enable']) . '
                </a>
            </div>
            <div class="card-footer text-center">
                <small class="text-muted">' . admin_2fa_fmt($lang->staffpanel['logged_in_as'], htmlspecialchars($artcore->user['username'])) . '</small>
            </div>
        </div>
    </div>
</body>
</html>';
    exit;
}
