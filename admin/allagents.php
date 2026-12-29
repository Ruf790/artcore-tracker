<?php
declare(strict_types=1);

if (!defined('STAFF_PANEL')) {
    exit('<font face=\'verdana\' size=\'2\' color=\'darkred\'><b>Error!</b> Direct initialization of this file is not allowed.</font>');
}

const AA_VERSION   = '1.0';
const AA_ASSET_VER = 3;

global $db, $artcore, $BASEURL, $allowed_clients, $bannedclientdetect, $_this_script_, $lang;

$lang->load('allagents');
require_once INC_PATH . '/functions_clients.php';

// Placeholder substitution: {1} in the lang file, %1$s after $lang->load() converted it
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

$aaEsc = static fn(string $s): string => htmlspecialchars_uni($s);
// Lang string with an English fallback (new keys of v1.0)
$aaL = static fn(string $k, string $fb): string => (string)($lang->allagents[$k] ?? $fb);

// Post/Redirect/Get: every POST ends with a redirect, so F5 never re-submits
$aaRedirect = static function (string $status) use (&$_this_script_): never {
    $url = html_entity_decode((string)$_this_script_, ENT_QUOTES);
    $sep = str_contains($url, '?') ? '&' : '?';
    header('Location: ' . $url . $sep . 'aa=' . rawurlencode($status), true, 303);
    exit;
};

$aaKnown = CLIENT_NAMES;
$aaUnknownName = $aaL('lbl_unknown_client', 'Unknown client');

/* ------------------------------------------------------------------ *
 *  Saved rules: settings.client_rules (JSON). First run: built from the
 *  old prefix whitelist ($allowed_clients), mode from $bannedclientdetect.
 * ------------------------------------------------------------------ */
$aaCfg = null;
$res = $db->sql_query_prepared("SELECT value FROM settings WHERE name = 'client_rules' LIMIT 1");
if ($res !== false && ($row = $db->fetch_array($res))) {
    $decoded = json_decode((string)$row['value'], true);
    if (is_array($decoded)) $aaCfg = $decoded;
}
$aaFirstRun = $aaCfg === null;
if ($aaFirstRun) {
    $aaCfg = ['mode' => ($bannedclientdetect ?? 'no') === 'yes' ? 'whitelist' : 'off', 'rules' => []];
    foreach (array_filter(array_map('trim', explode(',', (string)$allowed_clients))) as $p) {
        [$code] = client_parse($p);
        $aaCfg['rules'][$code] ??= ['name' => $aaKnown[$code] ?? $code, 'allow' => true, 'min' => ''];
    }
}
$aaCfg['mode']  = in_array($aaCfg['mode'] ?? '', ['off', 'blacklist', 'whitelist'], true) ? $aaCfg['mode'] : 'off';
$aaCfg['rules'] = is_array($aaCfg['rules'] ?? null) ? $aaCfg['rules'] : [];

// announce.php reads only the cache file: put it back if it was wiped
if (!$aaFirstRun && !is_file(TSDIR . '/' . CLIENT_RULES_CACHE)) {
    client_rules_write_cache(TSDIR, $aaCfg);
}

/* ------------------------------------------------------------------ *
 *  Save
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $artcore->get_input('do') === 'save') {
    if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
        $aaRedirect('csrf');
    }

    $validCode = static fn($c): bool => is_string($c) && ($c === '?' || preg_match('/^[A-Za-z~]{1,2}$/D', $c) === 1);

    $mode    = (string)$artcore->get_input('mode');
    $mode    = in_array($mode, ['off', 'blacklist', 'whitelist'], true) ? $mode : 'off';
    $codes   = array_values(array_unique(array_filter((array)($_POST['codes'] ?? []), $validCode)));
    $allowed = array_filter((array)($_POST['client'] ?? []), $validCode);
    $mins    = (array)($_POST['min'] ?? []);

    // A client typed in by hand (not seen on the tracker yet)
    $newCode = trim((string)$artcore->get_input('new_code'));
    if ($newCode !== '') {
        if (!$validCode($newCode)) $aaRedirect('badcode');
        if (!in_array($newCode, $codes, true)) {
            $codes[] = $newCode;
            if ($artcore->get_input('new_allow') === '1') $allowed[] = $newCode;
            $mins[$newCode] = (string)$artcore->get_input('new_min');
        }
    }

    $rules = [];
    foreach ($codes as $code) {
        $minRaw = is_string($mins[$code] ?? null) ? trim($mins[$code]) : '';
        $min    = client_version_str(client_version_parse($minRaw));
        $old    = $aaCfg['rules'][$code] ?? [];
        $rules[$code] = [
            // announce.php shows the name in the client's error: English, not the admin's language
            'name'  => $code === '?' ? 'Unknown client' : (string)($old['name'] ?? ($aaKnown[$code] ?? $code)),
            'allow' => in_array($code, $allowed, true),
            'min'   => $min,
        ];
        if (!empty($old['reason'])) $rules[$code]['reason'] = (string)$old['reason'];
    }
    ksort($rules, SORT_STRING);
    $new = ['mode' => $mode, 'rules' => $rules];

    if (!$aaFirstRun && $new == $aaCfg) {
        $aaRedirect('nochange');
    }

    $ok = $db->sql_query_prepared(
        "INSERT INTO settings (name, value) VALUES ('client_rules', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)",
        [json_encode($new, JSON_UNESCAPED_UNICODE)]
    );
    if ($ok === false) $aaRedirect('dberror');
    if (!client_rules_write_cache(TSDIR, $new)) $aaRedirect('cacheerror');

    // Log line: what changed
    $parts = [];
    if ($new['mode'] !== $aaCfg['mode']) $parts[] = 'mode ' . $aaCfg['mode'] . ' → ' . $new['mode'];
    foreach ($rules as $code => $r) {
        $o = $aaCfg['rules'][$code] ?? null;
        if ($o === null || (bool)$o['allow'] !== $r['allow'] || (string)($o['min'] ?? '') !== $r['min']) {
            $parts[] = $r['name'] . ': ' . ($r['allow'] ? 'allowed' . ($r['min'] !== '' ? ' from ' . $r['min'] : '') : 'banned');
        }
    }
    write_log('Client rules changed by ' . (string)($artcore->user['username'] ?? 'unknown') . ($parts ? ' (' . implode('; ', $parts) . ')' : ''));

    $aaRedirect('saved');
}

/* ------------------------------------------------------------------ *
 *  Data: one row per client code, versions seen on the tracker now
 * ------------------------------------------------------------------ */
$aaClients = [];
$res = $db->sql_query_prepared(
    "SELECT LEFT(peer_id, 8) AS prefix, agent, COUNT(*) AS peers
       FROM peers
      GROUP BY prefix, agent"
);
if ($res !== false) {
    while ($r = $db->fetch_array($res)) {
        [$code, $ver] = client_parse((string)$r['prefix']);
        $c = &$aaClients[$code];
        $c ??= ['agents' => [], 'peers' => 0, 'versions' => []];
        $agent = trim((string)$r['agent']);
        if ($agent !== '' && !in_array($agent, $c['agents'], true)) $c['agents'][] = $agent;
        $c['peers'] += (int)$r['peers'];
        $vs = client_version_str($ver);
        $c['versions'][$vs] = ($c['versions'][$vs] ?? 0) + (int)$r['peers'];
        unset($c);
    }
}
// Clients that have a rule stay on the list without active peers
foreach (array_keys($aaCfg['rules']) as $code) {
    $aaClients[(string)$code] ??= ['agents' => [], 'peers' => 0, 'versions' => []];
}
uksort($aaClients, static function ($a, $b) use ($aaClients): int {
    return [$aaClients[$b]['peers'], (string)$a] <=> [$aaClients[$a]['peers'], (string)$b];
});

$aaName = static function (string $code, array $c) use ($aaCfg, $aaKnown, $aaUnknownName): string {
    if ($code === '?') return $aaUnknownName;
    if (isset($aaCfg['rules'][$code]['name'])) return (string)$aaCfg['rules'][$code]['name'];
    if (isset($aaKnown[$code])) return $aaKnown[$code];
    $first = $c['agents'] !== [] ? strtok((string)$c['agents'][0], '/ ') : false;
    return ($first !== false && $first !== '') ? $first : $code;
};
$aaIsAllowed = static fn(string $code): bool => isset($aaCfg['rules'][$code])
    ? (bool)$aaCfg['rules'][$code]['allow']
    : $aaCfg['mode'] !== 'whitelist';

$aaTotal = count($aaClients);
$aaAllowed = 0;
$aaPeers = 0;
foreach ($aaClients as $code => $c) {
    if ($aaIsAllowed((string)$code)) $aaAllowed++;
    $aaPeers += $c['peers'];
}
$aaBlocked = $aaTotal - $aaAllowed;

/* ------------------------------------------------------------------ *
 *  Output
 * ------------------------------------------------------------------ */
stdhead($lang->allagents['page_title']);

$aaFlash = match ($artcore->get_input('aa')) {
    'saved'      => ['success', 'fa-circle-check',         $lang->allagents['flash_saved']],
    'nochange'   => ['info',    'fa-circle-info',          $lang->allagents['flash_nochange']],
    'csrf'       => ['danger',  'fa-shield-halved',        $lang->allagents['flash_csrf']],
    'dberror'    => ['danger',  'fa-triangle-exclamation', $lang->allagents['flash_dberror']],
    'cacheerror' => ['danger',  'fa-triangle-exclamation', $aaL('flash_cacheerror', 'Saved in the database, but cache/client_rules.php could not be written: the tracker keeps the old rules. Check that the cache folder is writable.')],
    'badcode'    => ['danger',  'fa-triangle-exclamation', $aaL('flash_badcode', 'A client code is one or two letters, as in the peer ID: qB for -qB4650-.')],
    default      => null,
};
$aaModes = [
    'off'       => ['fa-power-off',     $aaL('mode_off', 'Off'),             $aaL('mode_off_hint', 'Every client is let in.')],
    'blacklist' => ['fa-ban',           $aaL('mode_blacklist', 'Blacklist'), $aaL('mode_blacklist_hint', 'Every client is let in, except the banned ones and versions below the minimum.')],
    'whitelist' => ['fa-shield-halved', $aaL('mode_whitelist', 'Whitelist'), $aaL('mode_whitelist_hint', 'Only allowed clients are let in. A client that is not on the list is refused.')],
];
?>
<link rel="stylesheet" href="<?= $BASEURL ?>/include/templates/default/style/sweetalert2.min.css">
<link rel="stylesheet" href="<?= $BASEURL ?>/admin/templates/allagents.css?ver=<?= AA_ASSET_VER ?>">

<div class="aa-page container mt-4 mb-5">

    <div class="aa-header card">
        <div class="card-body">
            <div class="aa-header-icon"><i class="fa-solid fa-plug-circle-check"></i></div>
            <div class="aa-header-text">
                <h1 class="aa-title"><?= $aaEsc($lang->allagents['sec_title']) ?> <span class="aa-version">v<?= AA_VERSION ?></span></h1>
                <p class="aa-subtitle"><?= $aaEsc($aaL('sec_subtitle2', 'Which BitTorrent clients the tracker accepts. A new version of an allowed client is let in by itself; set a minimum version to stop old ones.')) ?></p>
            </div>
        </div>
    </div>

    <?php if ($aaFlash !== null): ?>
    <div class="aa-flash aa-flash-<?= $aaFlash[0] ?>" role="status">
        <i class="fa-solid <?= $aaFlash[1] ?>"></i>
        <span><?= $aaEsc($aaFlash[2]) ?></span>
    </div>
    <?php endif; ?>
    <?php if ($aaFirstRun): ?>
    <div class="aa-flash aa-flash-info" role="status">
        <i class="fa-solid fa-circle-info"></i>
        <span><?= $aaEsc($aaL('flash_firstrun', 'The old prefix list was turned into rules. Check them and save: until then the tracker keeps working as before.')) ?></span>
    </div>
    <?php endif; ?>

    <form method="post" action="<?= $_this_script_ ?>" id="agentsForm">
        <input type="hidden" name="do" value="save">
        <input type="hidden" name="my_post_key" value="<?= $artcore->post_code ?>">

        <div class="aa-modes" role="radiogroup" aria-label="<?= $aaEsc($aaL('lbl_mode', 'Mode')) ?>">
            <?php foreach ($aaModes as $m => [$icon, $title, $hint]): ?>
            <label class="aa-mode aa-mode-<?= $m ?>">
                <input type="radio" name="mode" value="<?= $m ?>" data-aa-track <?= $aaCfg['mode'] === $m ? 'checked' : '' ?>>
                <span class="aa-mode-body">
                    <span class="aa-mode-title"><i class="fa-solid <?= $icon ?>"></i><?= $aaEsc($title) ?></span>
                    <span class="aa-mode-hint"><?= $aaEsc($hint) ?></span>
                </span>
            </label>
            <?php endforeach; ?>
        </div>

        <div class="aa-kpis">
            <div class="aa-kpi aa-tone-primary">
                <div class="aa-kpi-icon"><i class="fa-solid fa-plug"></i></div>
                <div><div class="aa-kpi-value" data-kpi="total"><?= $aaTotal ?></div><div class="aa-kpi-label"><?= $aaEsc($lang->allagents['kpi_clients']) ?></div></div>
            </div>
            <div class="aa-kpi aa-tone-success">
                <div class="aa-kpi-icon"><i class="fa-solid fa-circle-check"></i></div>
                <div><div class="aa-kpi-value" data-kpi="allowed"><?= $aaAllowed ?></div><div class="aa-kpi-label"><?= $aaEsc($lang->allagents['kpi_allowed']) ?></div></div>
            </div>
            <div class="aa-kpi aa-tone-danger">
                <div class="aa-kpi-icon"><i class="fa-solid fa-ban"></i></div>
                <div><div class="aa-kpi-value" data-kpi="blocked"><?= $aaBlocked ?></div><div class="aa-kpi-label"><?= $aaEsc($lang->allagents['kpi_blocked']) ?></div></div>
            </div>
            <div class="aa-kpi aa-tone-info">
                <div class="aa-kpi-icon"><i class="fa-solid fa-users"></i></div>
                <div><div class="aa-kpi-value"><?= number_format($aaPeers) ?></div><div class="aa-kpi-label"><?= $aaEsc($lang->allagents['kpi_peers']) ?></div></div>
            </div>
        </div>

        <div class="aa-list card">
            <?php if ($aaTotal > 0): ?>
            <div class="aa-toolbar">
                <div class="aa-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" id="aaSearch" class="form-control" placeholder="<?= $aaEsc($lang->allagents['ph_search']) ?>" autocomplete="off">
                </div>
                <div class="aa-filters" role="group" aria-label="<?= $aaEsc($lang->allagents['aria_filters']) ?>">
                    <button type="button" class="aa-pill is-active" data-aa-filter="all"><i class="fa-solid fa-layer-group"></i><?= $aaEsc($lang->allagents['opt_all']) ?></button>
                    <button type="button" class="aa-pill" data-aa-filter="allowed"><i class="fa-solid fa-circle-check"></i><?= $aaEsc($lang->allagents['opt_allowed']) ?></button>
                    <button type="button" class="aa-pill" data-aa-filter="blocked"><i class="fa-solid fa-ban"></i><?= $aaEsc($lang->allagents['opt_blocked']) ?></button>
                </div>
                <div class="aa-bulk">
                    <button type="button" class="aa-pill aa-pill-soft-success" data-aa-bulk="allow" title="<?= $aaEsc($lang->allagents['tip_allow_shown']) ?>"><i class="fa-solid fa-check-double"></i><?= $aaEsc($lang->allagents['btn_allow_shown']) ?></button>
                    <button type="button" class="aa-pill aa-pill-soft-danger" data-aa-bulk="block" title="<?= $aaEsc($lang->allagents['tip_block_shown']) ?>"><i class="fa-solid fa-xmark"></i><?= $aaEsc($lang->allagents['btn_block_shown']) ?></button>
                </div>
            </div>

            <div class="table-responsive">
                <table class="aa-table">
                    <thead>
                        <tr>
                            <th><i class="fa-solid fa-desktop"></i><?= $aaEsc($lang->allagents['col_client']) ?></th>
                            <th><i class="fa-solid fa-code-branch"></i><?= $aaEsc($aaL('col_versions', 'Versions now')) ?></th>
                            <th class="text-end"><i class="fa-solid fa-users"></i><?= $aaEsc($lang->allagents['col_peers']) ?></th>
                            <th><i class="fa-solid fa-arrow-up-wide-short"></i><?= $aaEsc($aaL('col_min', 'Minimum version')) ?></th>
                            <th class="text-center"><i class="fa-solid fa-toggle-on"></i><?= $aaEsc($lang->allagents['col_access']) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $aaTones = ['primary', 'success', 'info', 'warning', 'danger', 'secondary'];
                    $i = 0;
                    foreach ($aaClients as $code => $c):
                        $code      = (string)$code;
                        $i++;
                        $isAllowed = $aaIsAllowed($code);
                        $name      = $aaName($code, $c);
                        $min       = (string)($aaCfg['rules'][$code]['min'] ?? '');
                        $minV      = client_version_parse($min);
                        $initials  = $code === '?' ? '?' : $code;
                        $tone      = $aaTones[crc32($code) % count($aaTones)];
                        $search    = mb_strtolower($name . ' ' . $code . ' ' . implode(' ', $c['agents']) . ' ' . implode(' ', array_keys($c['versions'])));
                        $shown     = array_slice($c['agents'], 0, 3);
                        $more      = count($c['agents']) - count($shown);
                        uksort($c['versions'], static fn($a, $b) => client_version_cmp(client_version_parse((string)$b), client_version_parse((string)$a)));
                    ?>
                        <tr class="aa-row" data-state="<?= $isAllowed ? 'allowed' : 'blocked' ?>" data-search="<?= $aaEsc($search) ?>">
                            <td>
                                <input type="hidden" name="codes[]" value="<?= $aaEsc($code) ?>">
                                <div class="aa-client">
                                    <span class="aa-avatar aa-tone-<?= $tone ?>"><?= $aaEsc($initials) ?></span>
                                    <div class="aa-client-text">
                                        <div class="aa-name"><?= $aaEsc($name) ?> <code class="aa-prefix"><?= $aaEsc($code === '?' ? '?' : '-' . $code . '…') ?></code></div>
                                        <?php if ($shown !== []): ?>
                                        <div class="aa-agents">
                                            <?php foreach ($shown as $a): ?><span class="aa-chip"><?= $aaEsc($a) ?></span><?php endforeach; ?>
                                            <?php if ($more > 0): ?><span class="aa-chip aa-chip-more" title="<?= $aaEsc(implode("\n", array_slice($c['agents'], 3))) ?>"><?= $aaEsc(ags_fmt($lang->allagents['lbl_more'], $more)) ?></span><?php endif; ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="aa-versions">
                                <?php foreach ($c['versions'] as $v => $n):
                                    $old = $minV && $v !== '' && client_version_cmp(client_version_parse((string)$v), $minV) < 0; ?>
                                    <span class="aa-ver<?= $old ? ' is-old' : '' ?>" title="<?= $aaEsc(ags_fmt($aaL('tip_ver_peers', '{1} peers'), $n)) ?>"><?= $aaEsc($v !== '' ? (string)$v : '—') ?><small><?= (int)$n ?></small></span>
                                <?php endforeach; ?>
                                <?php if ($c['versions'] === []): ?><span class="aa-offline"><i class="fa-solid fa-moon"></i><?= $aaEsc($lang->allagents['lbl_no_peers']) ?></span><?php endif; ?>
                                </div>
                            </td>
                            <td class="text-end"><span class="aa-peers"><?= number_format($c['peers']) ?></span></td>
                            <td>
                                <?php if ($code !== '?'): ?>
                                <input type="text" class="form-control form-control-sm aa-min" name="min[<?= $aaEsc($code) ?>]" value="<?= $aaEsc($min) ?>"
                                       placeholder="<?= $aaEsc($aaL('ph_min', 'any')) ?>" pattern="\d{1,3}(\.\d{1,3}){0,3}" inputmode="decimal" data-aa-track
                                       aria-label="<?= $aaEsc($aaL('col_min', 'Minimum version') . ': ' . $name) ?>">
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch aa-switch">
                                    <input class="form-check-input" type="checkbox" role="switch" value="<?= $aaEsc($code) ?>" name="client[]"
                                           id="agent_<?= $i ?>" data-client="<?= $aaEsc($code) ?>" <?= $isAllowed ? 'checked' : '' ?>>
                                    <label class="form-check-label aa-state" for="agent_<?= $i ?>">
                                        <?= $isAllowed
                                            ? '<i class="fa-solid fa-circle-check"></i><span>' . $aaEsc($lang->allagents['lbl_state_allowed']) . '</span>'
                                            : '<i class="fa-solid fa-ban"></i><span>' . $aaEsc($lang->allagents['lbl_state_blocked']) . '</span>' ?>
                                    </label>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="aa-empty" id="aaNoResults" hidden>
                <i class="fa-solid fa-filter-circle-xmark"></i>
                <p><?= $aaEsc($lang->allagents['empty_no_match']) ?></p>
            </div>
            <?php else: ?>
            <div class="aa-empty">
                <i class="fa-solid fa-satellite-dish"></i>
                <p><?= $aaEsc($lang->allagents['empty_no_clients']) ?></p>
            </div>
            <?php endif; ?>

            <div class="aa-addrow">
                <span class="aa-addrow-title"><i class="fa-solid fa-plus"></i><?= $aaEsc($aaL('lbl_add', 'Add a client that is not on the list')) ?></span>
                <input type="text" class="form-control form-control-sm" name="new_code" maxlength="2" placeholder="<?= $aaEsc($aaL('ph_code', 'code, e.g. XL')) ?>" data-aa-track>
                <input type="text" class="form-control form-control-sm aa-min" name="new_min" placeholder="<?= $aaEsc($aaL('ph_min', 'any')) ?>" data-aa-track>
                <select class="form-select form-select-sm" name="new_allow" data-aa-track>
                    <option value="0" selected><?= $aaEsc($lang->allagents['lbl_state_blocked']) ?></option>
                    <option value="1"><?= $aaEsc($lang->allagents['lbl_state_allowed']) ?></option>
                </select>
            </div>
        </div>

        <div class="aa-savebar">
            <div class="aa-savebar-status" id="aaDirty">
                <i class="fa-solid fa-circle-check"></i><span><?= $aaEsc($lang->allagents['lbl_no_unsaved']) ?></span>
            </div>
            <div class="aa-savebar-actions">
                <button type="reset" class="aa-pill aa-pill-outline"><i class="fa-solid fa-rotate-left"></i><?= $aaEsc($lang->allagents['btn_reset']) ?></button>
                <button type="submit" class="aa-pill aa-pill-primary"><i class="fa-solid fa-floppy-disk"></i><?= $aaEsc($lang->allagents['btn_save']) ?></button>
            </div>
        </div>
    </form>
</div>

<?php
// js_* keys go to the script without the prefix
$aaJsLang = [];
foreach ($lang->allagents as $k => $v) {
    if (str_starts_with((string)$k, 'js_')) {
        $aaJsLang[substr((string)$k, 3)] = (string)$v;
    }
}
?>
<script>const AGS_LANG = <?= json_encode($aaJsLang, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= $BASEURL ?>/scripts/sweetalert2.min.js"></script>
<script src="<?= $BASEURL ?>/admin/scripts/allagents.js?ver=<?= AA_ASSET_VER ?>"></script>
<?php
stdfoot();
