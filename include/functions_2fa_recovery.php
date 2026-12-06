<?php
declare(strict_types=1);

/**
 * 2FA recovery (backup) codes — GitHub style: 16 one-time codes "xxxxx-xxxxx" (10 hex chars).
 *
 * The codes are shown to the user ONCE; the database keeps only password_hash() of each code
 * (bcrypt), so a leaked table does not give working codes. A code is spent on use (used_at).
 *
 * Table: sql/2fa_recovery.sql
 */

const RECOVERY_CODES_COUNT = 16;

/** "9C7E6 13c2e", "9c7e6-13c2e" → "9c7e613c2e" (what is hashed and checked). */
function recovery_normalize(string $code): string
{
    return preg_replace('/[^0-9a-f]/', '', strtolower($code)) ?? '';
}

/** Is the input shaped like a recovery code (and not a 6-digit TOTP code)? */
function recovery_looks_like_code(string $input): bool
{
    return strlen(recovery_normalize($input)) === 10 && !preg_match('/^\s*\d{6}\s*$/', $input);
}

/**
 * New set of codes for the user: the old ones (used or not) are removed.
 * Returns the plain codes to show once, formatted "xxxxx-xxxxx".
 */
function recovery_generate(int $uid): array
{
    global $db;

    $db->sql_query_prepared("DELETE FROM user_2fa_recovery WHERE uid = ?", [$uid]);

    // Список, а не массив с кодом в ключе: код из одних цифр стал бы int-ключом
    $raws = [];
    while (count($raws) < RECOVERY_CODES_COUNT) {
        $raw = bin2hex(random_bytes(5));            // 10 hex chars = 40 bits
        if (!in_array($raw, $raws, true)) {
            $raws[] = $raw;
        }
    }

    $codes = [];
    foreach ($raws as $raw) {
        $db->sql_query_prepared(
            "INSERT INTO user_2fa_recovery (`uid`,`code_hash`,`created_at`) VALUES (?,?,?)",
            [$uid, password_hash($raw, PASSWORD_DEFAULT), TIMENOW]
        );
        $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
    }

    return $codes;
}

/** How many unused codes the user still has. */
function recovery_count_left(int $uid): int
{
    global $db;
    $q = $db->sql_query_prepared("SELECT COUNT(*) AS cnt FROM user_2fa_recovery WHERE uid = ? AND used_at IS NULL", [$uid]);
    return $q ? (int)$db->fetch_field($q, 'cnt') : 0;
}

/**
 * Check a code typed at login and spend it. True only for a valid, not yet used code.
 * The UPDATE ... AND used_at IS NULL makes a code work once even with two parallel logins.
 */
function recovery_use(int $uid, string $input): bool
{
    global $db;

    $code = recovery_normalize($input);
    if (strlen($code) !== 10) {
        return false;
    }

    $q = $db->sql_query_prepared("SELECT id, code_hash FROM user_2fa_recovery WHERE uid = ? AND used_at IS NULL", [$uid]);
    while ($q && ($row = $db->fetch_array($q))) {
        if (password_verify($code, (string)$row['code_hash'])) {
            // Помечаем код использованным и перечитываем строку: так не зависим от того,
            // отдаёт ли обёртка БД affected_rows для подготовленных запросов
            $db->sql_query_prepared(
                "UPDATE user_2fa_recovery SET used_at = ? WHERE id = ? AND used_at IS NULL",
                [TIMENOW, (int)$row['id']]
            );
            $chk = $db->sql_query_prepared("SELECT used_at FROM user_2fa_recovery WHERE id = ?", [(int)$row['id']]);
            $now = $chk ? $db->fetch_array($chk) : null;
            return $now !== null && (int)($now['used_at'] ?? 0) === (int)TIMENOW;
        }
    }
    return false;
}

/** 2FA turned off: the codes go too. */
function recovery_delete_all(int $uid): void
{
    global $db;
    $db->sql_query_prepared("DELETE FROM user_2fa_recovery WHERE uid = ?", [$uid]);
}
