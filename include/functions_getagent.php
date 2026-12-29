<?php

declare(strict_types=1);

/**
 * Torrent client of a peer: name, icon and version from its User-Agent or peer ID.
 *
 *   functions_getagent.php — which client it is (this file)
 *   functions_peers.php    — peer list of details.php: dltable(), cheat flags
 *   functions_clients.php  — peer ID parser, shared with announce.php
 */

require_once INC_PATH . '/functions_clients.php';

/**
 * [pattern, name, icon, badge]. The first match wins, so the order matters:
 * cheat programs first (they also carry the name of a real client), then clients whose
 * name contains another one's, the libtorrent library last (many clients mention it).
 */
const AGS_CLIENTS = [
    ['/RatioMaster|\bRM\d/i',          'Ratio Master',          '⚠️', 'cheat'],
    ['/mRator/i',                      'mRator',                '⚠️', 'cheat'],
    ['/shuMod/i',                      'shuMod',                '⚠️', 'cheat'],

    ['/ArtCore/i',                     'ArtCore Client',        '🅰️', 'windows'],
    ['/qBittorrent|\bqB\/\d/i',        'qBittorrent',           '⚡', ''],
    ['/(?:µ|μ|\bu)Torrent|\bUT\d/iu',  'µTorrent',              '⛏️', ''],
    ['/iTransmission/i',               'iTransmission',         '🔄', 'ios'],
    ['/Transmission/i',                'Transmission',          '🔄', ''],
    ['/Deluge/i',                      'Deluge',                '🌊', ''],
    ['/BiglyBT/i',                     'BiglyBT',               '🦋', 'oss'],
    ['/Vuze|Azureus/i',                'Vuze',                  '💎', ''],
    ['/BitComet/i',                    'BitComet',              '☄️', 'windows'],
    ['/Tixati/i',                      'Tixati',                '🌐', ''],
    ['/aria2/i',                       'Aria2',                 '🛠️', ''],
    ['/KTorrent/i',                    'KTorrent',              '🐧', 'linux'],
    ['/FrostWire/i',                   'FrostWire',             '❄️', ''],
    ['/PicoTorrent/i',                 'PicoTorrent',           '🔬', ''],
    ['/Tribler/i',                     'Tribler',               '🕸️', ''],
    ['/Shareaza|\bRaza\b/i',           'Shareaza',              '🦅', 'p2p'],
    ['/BitSpirit/i',                   'BitSpirit',             '👻', 'windows'],
    ['/BitLord/i',                     'BitLord',               '👑', 'windows'],
    ['/Xunlei|Thunder/i',              'Xunlei',                '⚡', 'cn'],
    ['/Free Download Manager|\bFDM\b/i', 'Free Download Manager', '📥', 'download'],
    ['/MLDonkey/i',                    'MLDonkey',              '🐴', 'p2p'],
    ['/BitTornado/i',                  'BitTornado',            '🌪️', ''],
    ['/BitRocket/i',                   'BitRocket',             '🚀', 'mac'],
    ['/XTorrent/i',                    'XTorrent',              '🦋', 'mac'],
    ['/TomatoTorrent/i',               'TomatoTorrent',         '🍅', 'mac'],
    ['/Flud/i',                        'Flud',                  '💧', 'android'],
    ['/LibreTorrent/i',                'LibreTorrent',          '📚', 'android'],
    ['/\btTorrent/i',                  'tTorrent',              '📱', 'android'],
    ['/\baTorrent/i',                  'aTorrent',              '📲', 'android'],
    ['/\biTorrent/i',                  'iTorrent',              '🍎', 'ios'],
    ['/FoxTorrent/i',                  'FoxTorrent',            '🦊', 'ios'],
    ['/SwiftyTorrent/i',               'SwiftyTorrent',         '⚡', 'ios'],
    ['/Popcorn.?Time/i',               'Popcorn Time',          '🍿', 'stream'],
    ['/AceStream/i',                   'Ace Stream',            '🅰️', 'stream'],
    ['/WebTorrent/i',                  'WebTorrent',            '🌐', 'web'],
    ['/BitTorrent/i',                  'BitTorrent',            '🧲', ''],
    ['/rTorrent/i',                    'rTorrent',              '🐧', 'cli'],
    ['/libtorrent/i',                  'libtorrent',            '🐧', 'cli'],
];

/** Badge after the name: code => [text, Bootstrap colour] */
const AGS_CLIENT_BADGES = [
    'cheat'    => ['⚠️ CHEAT', 'danger'],    'windows' => ['🪟', 'secondary'],
    'oss'      => ['OSS', 'success'],        'cli'     => ['CLI', 'dark'],
    'web'      => ['WEB', 'warning'],        'android' => ['ANDROID', 'success'],
    'ios'      => ['iOS', 'primary'],        'mac'     => ['MAC', 'secondary'],
    'linux'    => ['LINUX', 'dark'],         'stream'  => ['STREAM', 'secondary'],
    'cn'       => ['CN', 'secondary'],       'p2p'     => ['P2P', 'secondary'],
    'download' => ['DL MGR', 'info'],
];

/** Row of AGS_CLIENTS for this text, or null. */
function ags_client_find(string $text): ?array
{
    if ($text !== '') {
        foreach (AGS_CLIENTS as $c) {
            if (preg_match($c[0], $text)) {
                return $c;
            }
        }
    }
    return null;
}

/**
 * Client of a peer. Peers of one page mostly share a few clients: each pair is parsed once.
 *
 * @return array{html:string,is_cheat:bool} html is ready to print, '' = client unknown
 */
function ags_client_detect(string $agent, string $peer_id): array
{
    static $cache = [];

    $key = $agent . "\0" . $peer_id;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $client  = ags_client_find($agent);
    $version = $client !== null && preg_match('/\d+\.\d+(?:\.\d+){0,2}/', $agent, $m) ? $m[0] : '';

    // No (or strange) User-Agent: the peer ID tells the client too. It also has the version
    // when the User-Agent has none ("uTorrent/3550")
    if ($client === null || $version === '') {
        [$code, $ver] = client_parse($peer_id);
        if ($client === null && $code !== '?') {
            $name   = $code === 'RM' ? 'RatioMaster' : (CLIENT_NAMES[$code] ?? "Unknown ({$code})");
            $client = ags_client_find($name) ?? ['', $name, '❓', ''];
        }
        if ($client !== null) {
            $version = client_version_str($ver);
        }
    }

    if ($client === null) {
        // Unknown program: its own text, printable characters only
        $raw  = trim((string)preg_replace('/[^\x20-\x7E]/', '', $agent));
        $html = htmlspecialchars(strlen($raw) > 50 ? substr($raw, 0, 47) . '...' : $raw);
        return $cache[$key] = ['html' => $html, 'is_cheat' => false];
    }

    [, $name, $icon, $badge] = $client;
    $html = $icon . ' ' . htmlspecialchars($name) . ($version !== '' ? ' ' . $version : '');
    if (isset(AGS_CLIENT_BADGES[$badge])) {
        [$text, $color] = AGS_CLIENT_BADGES[$badge];
        $html .= " <span class=\"badge bg-{$color} bg-opacity-10 text-{$color} border border-{$color} border-opacity-25\" style=\"font-size:.6em\">{$text}</span>";
    }

    return $cache[$key] = ['html' => $html, 'is_cheat' => $badge === 'cheat'];
}

/**
 * Client as HTML. $show_cheat = false (not staff): a cheat program is shown as "Unknown".
 */
function getagent(?string $agent = '', ?string $peer_id = '', bool $show_cheat = true): string
{
    $c = ags_client_detect((string)$agent, (string)$peer_id);
    if ($c['html'] === '' || ($c['is_cheat'] && !$show_cheat)) {
        return '💻 ' . pl_lang('unknown');
    }
    return $c['html'];
}

// details.php includes this file only; the peer list itself is next to it
require_once INC_PATH . '/functions_peers.php';
