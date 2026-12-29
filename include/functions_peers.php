<?php

declare(strict_types=1);

/**
 * Peer list of details.php (seeders and leechers) and the cheat flags for staff.
 * Search box: filterPeers() in details.js.
 */

require_once INC_PATH . '/functions_getagent.php';

// $lang->load() turns {1} into %1$s, so both forms are substituted.
if (!function_exists('ags_fmt')) {
    function ags_fmt(string $str, string|int|float ...$args): string
    {
        $map = [];
        foreach ($args as $i => $arg) {
            $n = $i + 1;
            $map['{' . $n . '}']  = (string)$arg;
            $map['%' . $n . '$s'] = (string)$arg;
        }
        return $map ? strtr($str, $map) : $str;
    }
}

// Plural form from a lang string: "one|other" (English) or "one|few|many" (Russian).
if (!function_exists('ags_plural')) {
    function ags_plural(int $n, string $forms): string
    {
        $f = explode('|', $forms);
        $n = abs($n);

        if (count($f) < 3) {
            return $n === 1 ? $f[0] : ($f[1] ?? $f[0]);
        }
        $m10  = $n % 10;
        $m100 = $n % 100;
        return match (true) {
            $m10 === 1 && $m100 !== 11                           => $f[0],
            $m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14) => $f[1],
            default                                              => $f[2],
        };
    }
}

/** Escaped string of the 'details' lang. */
function pl_lang(string $key): string
{
    global $lang;
    if (empty($lang->details)) {
        $lang->load('details');
    }
    return htmlspecialchars((string)($lang->details[$key] ?? $key), ENT_QUOTES);
}

/**
 * Traffic and times of the current session. The offset is the client's counter at the
 * moment the peer appeared (or was reset), so the rest was sent since then.
 *
 * @return array{up:int,down:int,secs:int,up_speed:int,down_speed:int}
 */
function pl_session(array $e): array
{
    $start = (int)($e['st'] ?? TIMENOW);
    $last  = (int)($e['la'] ?? TIMENOW);
    $up    = max(0, (int)$e['uploaded'] - (int)($e['uploadoffset'] ?? 0));
    $down  = max(0, (int)$e['downloaded'] - (int)($e['downloadoffset'] ?? 0));

    // A seeder stopped downloading when it finished
    $finished = (int)($e['finishedat'] ?? 0);
    $dl_end   = $e['seeder'] === 'yes' && $finished > $start ? $finished : $last;

    return [
        'up'         => $up,
        'down'       => $down,
        'secs'       => max(1, $last - $start),
        'up_speed'   => intdiv($up, max(1, $last - $start)),
        'down_speed' => intdiv($down, max(1, $dl_end - $start)),
    ];
}

/** Percent of the torrent this peer has. */
function pl_progress(array $e, array $torrent): float
{
    return min(100.0, max(0.0, 100.0 * (1.0 - (int)$e['to_go'] / max(1, (int)($torrent['size'] ?? 1)))));
}

/* ── Cheat flags (staff only) ───────────────────────────────────────────── */

/**
 * Suspicious behaviour of a peer: list of [code, severity, args].
 * Texts: 'cf_<code>_label' and 'cf_<code>_detail' in details.lang.php.
 */
function detect_ratio_cheat(array $e, array $torrent): array
{
    $mb       = 1024 * 1024;
    $flags    = [];
    $s        = pl_session($e);
    $up       = (int)$e['uploaded'];
    $down     = (int)$e['downloaded'];
    $size     = max(1, (int)($torrent['size'] ?? 1));
    $progress = pl_progress($e, $torrent);
    $pct      = sprintf('%.1f', $progress);
    $leecher  = $e['seeder'] !== 'yes';

    if ($leecher && $progress < 1.0 && $up > 100 * $mb) {
        $flags[] = ['zero_progress_ul', 'high', [$pct, mksize($up)]];
    } elseif ($leecher && $up > 50 * $mb && $down < $mb) {
        // With part of the files on disk (client restarted) this is possible, without them it is not
        $flags[] = ['ul_no_dl', $progress < 5.0 ? 'high' : 'low', [mksize($up)]];
    }

    // Average above 1 Gbps; the first minute is too short to judge
    if ($s['secs'] >= 60 && $s['up_speed'] > 125 * $mb) {
        $flags[] = ['impossible_speed', 'high', [mksize($s['up_speed'])]];
    }

    // More than the whole torrent within an hour: normal for a seeder with several leechers
    if ($s['up'] > $size && $s['secs'] < 3600) {
        $flags[] = ['ul_exceeds_size', $leecher ? 'high' : 'low', [mksize($s['up']), mksize($size)]];
    }

    if ($down > 0 && $up > 10 * $mb) {
        $ratio = $up / $down;
        if ($ratio > 1.0 && abs($ratio - round($ratio)) < 0.001) {
            $flags[] = ['perfect_ratio', 'low', [number_format($ratio, 3)]];
        }
    }

    // A seeder nobody downloads from is fine, a leecher without traffic is not
    if ($leecher && $s['secs'] > 86400 && $up < 1024 && $down < 1024) {
        $flags[] = ['ghost_peer', 'medium', [mkprettytime($s['secs'])]];
    }

    if ($leecher && $progress > 10.0 && $down > $size * $progress / 100 * 3) {
        $flags[] = ['dl_progress_mismatch', 'medium', [mksize($down), $pct, mksize((int)($size * $progress / 100))]];
    }

    return $flags;
}

/** A cheat program, or at least one flag of high severity. */
function pl_is_cheat(array $client, array $flags): bool
{
    return $client['is_cheat'] || in_array('high', array_column($flags, 1), true);
}

function render_cheat_flags_html(array $flags): string
{
    if (!$flags) {
        return '';
    }
    $look = [
        'high'   => ['danger', 'bi-shield-fill-exclamation'],
        'medium' => ['warning', 'bi-exclamation-triangle-fill'],
        'low'    => ['secondary', 'bi-info-circle-fill'],
    ];
    $items = '';
    foreach ($flags as [$code, $severity, $args]) {
        [$color, $icon] = $look[$severity];
        $items .= '<li class="mb-1"><span class="badge bg-' . $color . ' me-1"><i class="bi ' . $icon . ' me-1"></i>' . pl_lang('cf_sev_' . $severity) . '</span>'
                . '<strong>' . pl_lang("cf_{$code}_label") . '</strong> <span class="text-muted">— '
                . ags_fmt(pl_lang("cf_{$code}_detail"), ...array_map('htmlspecialchars', $args)) . '</span></li>';
    }
    return '<div class="mt-2 p-2 border border-danger border-opacity-25 rounded bg-danger bg-opacity-10">'
         . '<p class="mb-1 small fw-bold text-danger"><i class="bi bi-shield-exclamation me-1"></i>' . pl_lang('cf_title') . '</p>'
         . '<ul class="mb-0 ps-3 small">' . $items . '</ul></div>';
}

/* ── Peer list ──────────────────────────────────────────────────────────── */

/** NEW / JUST JOINED / VETERAN next to the name. */
function get_peer_age_badge(int $connected_at): string
{
    $secs = TIMENOW - $connected_at;
    $days = intdiv($secs, 86400);

    [$color, $icon, $text, $tip] = match (true) {
        $secs < 60  => ['bg-success', 'bi-lightning-charge-fill', pl_lang('pl_age_new'), pl_lang('pl_age_new_tip')],
        $secs < 300 => ['bg-info bg-opacity-75', 'bi-clock', pl_lang('pl_age_joined'), ags_fmt(pl_lang('pl_age_joined_tip'), mkprettytime($secs))],
        $days >= 7  => ['bg-primary bg-opacity-75', 'bi-star-fill', ags_fmt(pl_lang('pl_age_veteran'), $days), ags_fmt(ags_plural($days, pl_lang('pl_age_veteran_tip')), $days)],
        default     => ['', '', '', ''],
    };
    return $color === '' ? '' :
        '<span class="badge ' . $color . ' rounded-pill px-2 py-1 ms-2" title="' . $tip . '"><i class="bi ' . $icon . ' me-1"></i>' . $text . '</span>';
}

/** 203.0.113.7 → 203.0.***, 2a01:5a8:300::1 → 2a01:5a8:*** */
function pl_mask_ip(string $ip): string
{
    $sep   = str_contains($ip, ':') ? ':' : '.';
    $parts = explode($sep, $ip);
    return count($parts) > 2 ? $parts[0] . $sep . $parts[1] . $sep . '***' : '***';
}

/** Look of the cards; dltable() prints it once per page. */
const PL_CSS = <<<'CSS'
<style>
.peers-grid{max-height:640px;overflow-y:auto;padding-right:6px}
.peers-grid::-webkit-scrollbar{width:5px}
.peers-grid::-webkit-scrollbar-track{background:#f5f5f5;border-radius:8px}
.peers-grid::-webkit-scrollbar-thumb{background:#ccc;border-radius:8px}
.peers-grid::-webkit-scrollbar-thumb:hover{background:#999}
.peer-card{border-left:3px solid transparent!important;border-radius:8px;transition:transform .18s ease,box-shadow .18s ease,border-left-color .18s ease}
.peer-card:hover{transform:translateX(4px) translateY(-2px);border-left-color:#0d6efd!important;box-shadow:0 4px 14px rgba(0,0,0,.08)}
.peer-card.border-danger{border-left-color:#dc3545!important}
.current-user-card{background:linear-gradient(to right,rgba(13,110,253,.03),transparent)}
.avatar-image-custom{width:50px;height:50px;border-radius:10px;object-fit:cover;border:2px solid #fff;box-shadow:0 2px 8px rgba(0,0,0,.1)}
.avatar-placeholder-custom{width:50px;height:50px;border-radius:10px;background:linear-gradient(135deg,#667eea22,#764ba222);display:flex;align-items:center;justify-content:center;font-size:1.3rem;color:#667eea;border:2px solid #fff;box-shadow:0 2px 8px rgba(0,0,0,.1)}
.anonymous-avatar-wrapper{width:50px;height:50px;border-radius:10px;background:#f8f9fa;display:flex;align-items:center;justify-content:center;border:2px solid #e9ecef;color:#adb5bd;font-size:1.3rem}
.current-user-badge{position:absolute;top:-6px;right:-6px;background:#0d6efd;color:#fff;font-size:8px;font-weight:700;padding:2px 6px;border-radius:10px;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.2)}
@media(max-width:600px){
  .peer-card .d-flex{flex-direction:column}
  .peer-card .me-3{margin-right:0!important;margin-bottom:12px}
  .peer-card .ms-3{margin-left:0!important;margin-top:12px}
  .d-flex.gap-3{flex-wrap:wrap;gap:8px!important}
}
/* details.css makes the avatars small and round and frames the list */
.dt-page .peer-card .avatar-image-custom,.dt-page .peer-card .avatar-placeholder-custom{width:50px;height:50px;border-radius:10px}
.dt-page .peers-grid{border:0;border-radius:0}
</style>
CSS;

function dltable(string $name, ?array $arr, array $torrent, bool $is_seeders = false): string
{
    global $is_mod;

    require_once INC_PATH . '/functions_ratio.php';

    $staff  = !empty($is_mod);
    $rows   = '';
    $count  = $cheats = $up = $down = 0;

    foreach ($arr ?? [] as $e) {
        $client = ags_client_detect((string)($e['agent'] ?? ''), (string)($e['peer_id'] ?? ''));
        // Cheat programs are known to staff only: others get neither the row nor its numbers
        if (!$staff && $client['is_cheat']) {
            continue;
        }
        $flags = $staff ? detect_ratio_cheat($e, $torrent) : [];
        $cheat = $staff && pl_is_cheat($client, $flags);
        $s     = pl_session($e);

        $count++;
        $cheats += (int)$cheat;
        $up     += $s['up_speed'];
        $down   += $e['seeder'] === 'yes' ? 0 : $s['down_speed']; // a seeder downloads nothing now
        $rows   .= render_peer_card($e, $torrent, $s, $flags, $cheat);
    }

    static $css_printed = false;
    $html        = $css_printed ? '' : PL_CSS;
    $css_printed = true;

    $html .= '<div class="peers-header mb-4"><div class="d-flex align-items-center flex-wrap gap-2">'
           . '<h4 class="fw-light mb-0 me-2">' . htmlspecialchars($name) . '</h4>'
           . '<span class="badge bg-dark rounded-0 px-3 py-2">' . ags_fmt(ags_plural($count, pl_lang('pl_count')), $count) . '</span>'
           . '<span class="badge bg-' . ($is_seeders ? 'success' : 'danger') . ' rounded-0 px-3 py-2">' . pl_lang($is_seeders ? 'pl_type_seeding' : 'pl_type_leeching') . '</span>'
           . '</div><hr class="my-3 opacity-25"><div class="d-flex gap-3 small text-muted mb-3">'
           . '<span><i class="bi bi-arrow-up-circle text-success me-1"></i>' . pl_lang('pl_total_up') . ' <strong>' . mksize($up) . '/s</strong></span>'
           . '<span><i class="bi bi-arrow-down-circle text-info me-1"></i>' . pl_lang('pl_total_down') . ' <strong>' . mksize($down) . '/s</strong></span>'
           . '</div>';
    if ($cheats > 0) {
        $html .= '<div class="alert alert-danger d-flex align-items-center gap-2 py-2 mb-3 rounded-0 border-0 border-start border-danger border-3">'
               . '<i class="bi bi-shield-exclamation fs-5"></i><span>'
               . ags_fmt(pl_lang('pl_cheat_alert'), '<strong>' . ags_fmt(ags_plural($cheats, pl_lang('pl_cheat_count')), $cheats) . '</strong>')
               . '</span></div>';
    }
    if ($count > 4) {
        $html .= '<div class="input-group input-group-sm mb-3">'
               . '<span class="input-group-text bg-transparent border-end-0"><i class="bi bi-search text-muted"></i></span>'
               . '<input type="text" class="form-control border-start-0" placeholder="' . pl_lang('pl_ph_filter') . '" oninput="filterPeers(this)"></div>';
    }
    $html .= '</div>';

    if ($count === 0) {
        return $html . '<div class="text-center py-5 bg-body-tertiary rounded-3">'
             . '<div class="mb-3 fs-1 text-body-tertiary"><i class="bi bi-cloud-slash"></i></div>'
             . '<p class="fw-semibold mb-1">' . pl_lang('pl_empty_title') . '</p>'
             . '<p class="text-muted small mb-0">' . pl_lang('pl_empty_text') . '</p></div>';
    }
    return $html . '<div class="peers-grid" id="peers-grid-' . ($is_seeders ? 'seed' : 'leech') . '">' . $rows . '</div>';
}

/** One card. $s: pl_session(), $flags: detect_ratio_cheat() (empty for everyone but staff). */
function render_peer_card(array $e, array $torrent, array $s, array $flags, bool $cheat): string
{
    global $artcore, $is_mod;

    $staff = !empty($is_mod);
    $uid   = (int)($e['id'] ?? 0); // 0: the account is deleted
    $me    = $uid > 0 && $uid === (int)($artcore->user['id'] ?? 0);

    // Who may know who this is: staff and the peer himself always, others unless he is
    // invisible or is the uploader of an anonymous torrent
    $hidden = !$staff && !$me && (int)($e['invisible'] ?? 0) === 1;
    $anon   = !$staff && ($torrent['anonymous'] ?? '') === 'yes' && $uid === (int)($torrent['owner'] ?? 0);
    $known  = $uid > 0 && !$hidden && !$anon;

    $avatar = $known
        ? '<div class="avatar-placeholder-custom"><i class="bi bi-person"></i></div>'
        : '<div class="anonymous-avatar-wrapper"><i class="bi bi-incognito"></i></div>';
    // For the search box: only what this viewer can read on the page anyway
    $data_user = $data_ip = '';

    if ($known) {
        $ip        = (string)($e['ip'] ?? '');
        $ip        = $staff || $me ? $ip : pl_mask_ip($ip);
        $data_user = htmlspecialchars(mb_strtolower((string)$e['username']), ENT_QUOTES);
        $data_ip   = htmlspecialchars(strtolower($ip), ENT_QUOTES);

        $a   = format_avatar($e['avatar'] ?? '', $e['avatardimensions'] ?? '', '50x50');
        $img = (string)($a['image'] ?? '');
        if ($img !== '' && $img[0] !== '<' && empty($a['is_placeholder'])) {
            $avatar = '<img class="avatar-image-custom" src="' . $img . '" alt="" loading="lazy">';
        }

        $who = '<div class="d-flex align-items-center flex-wrap gap-1"><a href="' . get_profile_link($uid) . '" class="text-decoration-none fw-bold">'
             . format_name(htmlspecialchars_uni((string)$e['username']), $e['usergroup'] ?? '') . '</a>'
             . get_peer_age_badge((int)$e['st']) . '</div>'
             . '<div class="mt-1"><small class="badge ' . ($staff ? 'bg-dark bg-opacity-25 text-dark' : 'bg-light text-muted') . '"><i class="bi ' . ($staff ? 'bi-globe' : 'bi-eye') . ' me-1"></i>' . $data_ip . ':' . (int)($e['port'] ?? 0) . '</small>'
             . ' <span><i class="bi bi-arrow-up text-success"></i> ' . mksize($e['uploaded']) . '</span>'
             . ' <span><i class="bi bi-arrow-down text-info"></i> ' . mksize($e['downloaded']) . '</span></div>'
             . render_cheat_flags_html($flags);
    } else {
        $who = '<span class="text-muted"><i class="bi bi-incognito me-2"></i>' . pl_lang($hidden ? 'pl_invisible_user' : ($anon ? 'pl_anonymous' : 'unknown')) . '</span>'
             . render_cheat_flags_html($flags);
    }
    if ($me) {
        $avatar .= '<span class="current-user-badge">' . pl_lang('pl_you') . '</span>';
    }

    $stat = static fn(string $icon, string $label, string $value): string =>
        '<div><span class="text-secondary d-block"><i class="bi ' . $icon . ' me-1"></i>' . pl_lang($label) . '</span>' . $value . '</div>';
    $time = static fn(int $since): string => '<span class="fw-bold">' . mkprettytime(max(0, TIMENOW - $since)) . '</span>';

    $times = $stat('bi-clock-history', 'pl_connected', $time((int)$e['st']))
           . $stat('bi-hourglass-split', 'pl_idle', $time((int)$e['la']));

    if ($hidden) {
        $stats = $times;
        $badge = '<span class="badge bg-secondary rounded-0 px-3 py-2"><i class="bi bi-incognito me-1"></i>' . pl_lang('pl_invisible_badge') . '</span>';
    } else {
        if ((int)$e['downloaded'] > 0) {
            $r     = floor((int)$e['uploaded'] / (int)$e['downloaded'] * 100) / 100;
            $icon  = $r >= 1.0 ? 'bi-arrow-up-right-circle' : ($r >= 0.5 ? 'bi-arrow-right-circle' : 'bi-arrow-down-right-circle');
            $ratio = '<span class="fw-bold" style="color:' . get_ratio_color($r) . '"><i class="bi ' . $icon . ' me-1"></i>' . number_format($r, 2) . '</span>';
        } else {
            $ratio = (int)$e['uploaded'] > 0 ? '<span class="badge bg-success"><i class="bi bi-infinity"></i></span>' : '<span class="text-muted">---</span>';
        }

        $stats = $stat('bi-speedometer', 'pl_up', '<span class="badge bg-success bg-opacity-75 text-white"><i class="bi bi-speedometer me-1"></i>' . mksize($s['up_speed']) . '/s</span>')
               . $stat('bi-speedometer2', 'pl_down', '<span class="badge bg-danger bg-opacity-75 text-white"><i class="bi bi-speedometer2 me-1"></i>' . mksize($s['down_speed']) . '/s</span>')
               . $stat('bi-percent', 'pl_ratio', $ratio)
               . $times
               . $stat('bi-laptop', 'pl_client', '<span class="fw-bold">' . getagent($e['agent'] ?? '', $e['peer_id'] ?? '', $staff) . '</span>');

        $ok    = $e['connectable'] === 'yes';
        $badge = '<span class="badge ' . ($ok ? 'bg-success' : 'bg-danger') . ' rounded-0 px-3 py-2">' . pl_lang($ok ? 'pl_connectable' : 'pl_firewalled') . '</span>';
    }

    $class    = $me ? 'border-primary shadow current-user-card' : ($cheat ? 'border-danger' : 'border-light');
    $progress = sprintf('%.1f', pl_progress($e, $torrent));
    $bar      = $e['seeder'] === 'yes' ? 'success' : 'info';
    $label    = pl_lang('progress');

    return <<<HTML
<div class="peer-card mb-3 p-3 bg-body border {$class}" data-user="{$data_user}" data-ip="{$data_ip}">
  <div class="d-flex align-items-start">
    <div class="me-3 position-relative">{$avatar}</div>
    <div class="flex-grow-1 d-flex justify-content-between align-items-start">
      <div class="w-100">
        {$who}
        <div class="d-flex flex-wrap gap-3 small text-secondary mt-2">{$stats}</div>
      </div>
      <div class="text-end ms-3">
        {$badge}
        <div class="mt-2" style="min-width:120px">
          <div class="d-flex justify-content-between gap-2 small mb-1"><span>{$label}</span><span class="fw-bold">{$progress}%</span></div>
          <div class="progress" style="height:4px"><div class="progress-bar bg-{$bar}" style="width:{$progress}%"></div></div>
        </div>
      </div>
    </div>
  </div>
</div>
HTML;
}
