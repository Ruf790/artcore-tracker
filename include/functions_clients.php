<?php
declare(strict_types=1);

/**
 * BitTorrent client rules (admin/allagents.php) — shared by announce.php and the staff page.
 * No dependencies: announce.php loads it without global.php.
 *
 * Rules live in settings.client_rules (JSON) and in cache/client_rules.php (read by announce.php):
 *   ['mode' => 'off'|'blacklist'|'whitelist',
 *    'rules' => ['qB' => ['name' => 'qBittorrent', 'allow' => true, 'min' => '4.3'], ...]]
 * blacklist: a client without a rule is let in; whitelist: it is refused.
 * '?' is the rule for peer IDs in an unknown format.
 */

const CLIENT_RULES_CACHE = 'cache/client_rules.php';

/** Client codes of the peer ID → names (Azureus style, then Mainline style) */
const CLIENT_NAMES = [
    'Ag' => 'ArtCore Client',
    'qB' => 'qBittorrent',  'UT' => 'µTorrent',     'UM' => 'µTorrent Mac', 'UW' => 'µTorrent Web',
    'TR' => 'Transmission', 'DE' => 'Deluge',       'lt' => 'rTorrent',     'LT' => 'libtorrent',
    'BI' => 'BiglyBT',      'AZ' => 'Vuze',         'BT' => 'BitTorrent',   'BW' => 'BitTorrent Web',
    'TX' => 'Tixati',       'KT' => 'KTorrent',     'WW' => 'WebTorrent',   'WD' => 'WebTorrent Desktop',
    'PI' => 'PicoTorrent',  'BC' => 'BitComet',     'FD' => 'Free Download Manager', 'FL' => 'Folx',
    'XL' => 'Xunlei',       'SD' => 'Thunder',      'TL' => 'Tribler',      'FW' => 'FrostWire',
    'LW' => 'LimeWire',     'MG' => 'MediaGet',     'HL' => 'Halite',       'AG' => 'Ares',
    'A~' => 'Ares',         'BL' => 'BitLord',      'ZT' => 'ZipTorrent',   'TT' => 'TuoTu',
    'M'  => 'BitTorrent Mainline', 'T' => 'BitTornado', 'S' => 'Shadow', 'O' => 'Osprey', 'Q' => 'BTQueue', 'A' => 'ABC',
];

/**
 * Client code and version from a peer ID.
 * Azureus style "-qB4650-" → ['qB', [4,6,5,0]]; Mainline style "M7-4-3--" → ['M', [7,4,3]].
 * Unknown format → ['?', []].
 */
function client_parse(string $peerId): array
{
    if (preg_match('/^-([A-Za-z~]{2})([0-9A-Za-z]{4})-/', $peerId, $m)) {
        $code = $m[1];
        $v    = $m[2];
        // BitComet / BitLord: two digits major, two digits minor ("-BC0210-" = 2.10)
        if (in_array($code, ['BC', 'BL'], true) && ctype_digit($v)) {
            return [$code, [(int)substr($v, 0, 2), (int)substr($v, 2, 2)]];
        }
        $ver = [];
        for ($i = 0; $i < 4; $i++) {
            $c = $v[$i];
            if (ctype_digit($c)) {
                $ver[] = (int)$c;
            } elseif ($i < 3 && ctype_upper($c)) {
                $ver[] = ord($c) - 55;          // A = 10, B = 11 … (libtorrent style)
            } else {
                break;                          // last char as a build tag ("355S", "211s")
            }
        }
        return [$code, $ver];
    }
    if (preg_match('/^([A-Z])(\d{1,3})-(\d{1,3})-(\d{1,3})-/', $peerId, $m)) {
        return [$m[1], [(int)$m[2], (int)$m[3], (int)$m[4]]];
    }
    return ['?', []];
}

/** "4.3.1" → [4,3,1]; anything else → [] */
function client_version_parse(string $s): array
{
    $s = trim($s);
    if ($s === '' || !preg_match('/^\d{1,3}(\.\d{1,3}){0,3}$/', $s)) return [];
    return array_map('intval', explode('.', $s));
}

/** [4,6,5,0] → "4.6.5" (trailing zeros dropped, at least two parts) */
function client_version_str(array $v): string
{
    while (count($v) > 2 && end($v) === 0) array_pop($v);
    return $v ? implode('.', $v) : '';
}

/** <0, 0, >0 like strcmp; shorter versions are padded with zeros */
function client_version_cmp(array $a, array $b): int
{
    $n = max(count($a), count($b));
    for ($i = 0; $i < $n; $i++) {
        $d = ($a[$i] ?? 0) <=> ($b[$i] ?? 0);
        if ($d !== 0) return $d;
    }
    return 0;
}

/**
 * Why this peer ID is refused, or null when it is let in.
 * $cfg — the array from cache/client_rules.php.
 */
function client_refusal(string $peerId, array $cfg): ?string
{
    $mode = $cfg['mode'] ?? 'off';
    if ($mode !== 'blacklist' && $mode !== 'whitelist') return null;

    [$code, $ver] = client_parse($peerId);
    $rule = $cfg['rules'][$code] ?? null;
    $name = (string)($rule['name'] ?? ($code === '?' ? 'Unknown client' : (CLIENT_NAMES[$code] ?? $code)));
    $label = trim($name . ' ' . client_version_str($ver));

    if ($rule === null) {
        return $mode === 'whitelist' ? "Client not allowed on this tracker: {$label}" : null;
    }
    if (empty($rule['allow'])) {
        return "Client not allowed on this tracker: {$label}"
            . (!empty($rule['reason']) ? ' (' . $rule['reason'] . ')' : '');
    }
    $min = client_version_parse((string)($rule['min'] ?? ''));
    if ($min && $ver && client_version_cmp($ver, $min) < 0) {
        return "Client version too old: {$label}. Minimum allowed: {$name} " . client_version_str($min) . '. Please update.';
    }
    return null;
}

/** Writes cache/client_rules.php atomically (announce.php may read it at the same moment). */
function client_rules_write_cache(string $rootDir, array $cfg): bool
{
    $path = rtrim($rootDir, '/\\') . '/' . CLIENT_RULES_CACHE;
    $php  = "<?php\n// Generated by admin/allagents.php — edit there, not here.\nreturn "
          . var_export($cfg, true) . ";\n";
    $tmp  = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $php, LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return file_put_contents($path, $php, LOCK_EX) !== false;
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
    return true;
}
