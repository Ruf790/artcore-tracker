<?php

declare(strict_types=1);

/**
 * Фильтры RSS-ленты: общие для rss.php (сама лента) и getrss.php (создание ссылки),
 * чтобы предпросмотр на странице и лента всегда отбирали одно и то же.
 */

if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

const RSS_MAX_WORDS = 10;   // слов в одном поле
const RSS_MAX_GB    = 100000;

/** Параметр запроса строкой: ?x[]=1 даёт массив, и строгая типизация роняла страницу */
function rss_param(array $in, string $key, string $default = ''): string
{
    $v = $in[$key] ?? $default;
    return is_scalar($v) ? trim((string)$v) : $default;
}

/** «1080p, HEVC» → ['1080p', 'HEVC'] */
function rss_words(string $raw): array
{
    $words = preg_split('/[\s,;]+/u', mb_substr($raw, 0, 200), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    // Слово из одних знаков ничего не значит
    $words = array_filter($words, static fn(string $w): bool => preg_match('/[\p{L}\p{N}]/u', $w) === 1);
    return array_slice(array_values(array_unique($words)), 0, RSS_MAX_WORDS);
}

/** Размер в ГБ: «1,5» и «1.5»; 0 — без ограничения */
function rss_gb(string $raw): float
{
    $raw = str_replace(',', '.', $raw);
    return is_numeric($raw) ? round(max(0.0, min((float)$raw, RSS_MAX_GB)), 2) : 0.0;
}

/**
 * @return array{cats:int[],q:string[],not:string[],smin:float,smax:float,free:bool,nonuke:bool}
 */
function rss_filters(array $in): array
{
    $cats = [];
    foreach (explode(',', rss_param($in, 'categories', 'all')) as $c) {
        if (ctype_digit($c) && (int)$c > 0) {
            $cats[(int)$c] = (int)$c;
        }
    }

    $smin = rss_gb(rss_param($in, 'smin'));
    $smax = rss_gb(rss_param($in, 'smax'));
    if ($smax > 0 && $smin > $smax) {
        [$smin, $smax] = [$smax, $smin];   // перепутали местами
    }

    return [
        'cats'   => array_values($cats),
        'q'      => rss_words(rss_param($in, 'q')),
        'not'    => rss_words(rss_param($in, 'not')),
        'smin'   => $smin,
        'smax'   => $smax,
        'free'   => rss_param($in, 'free') === '1',
        'nonuke' => rss_param($in, 'nonuke') === '1',
    ];
}

/**
 * Условие для таблицы torrents.
 * @return array{0:string,1:array} SQL и параметры
 */
function rss_where(array $f): array
{
    $sql    = ["torrents.visible = 'yes'", "torrents.banned = 'no'"];
    $params = [];

    if ($f['cats']) {
        $sql[] = 'torrents.category IN (' . implode(',', array_map('intval', $f['cats'])) . ')';
    }
    foreach ($f['q'] as $w) {
        // часть слова тоже подходит: «1080» найдёт «1080p»; % и _ ищутся буквально
        $sql[]    = 'torrents.name LIKE ?';
        $params[] = '%' . addcslashes($w, '\\%_') . '%';
    }
    foreach ($f['not'] as $w) {
        $w = trim(strtr($w, ['^' => '', '[' => '', ']' => '', '\\' => '']), '.-_:()');
        // только целое слово: «CAM» не должно убирать «Camera»
        $sql[]    = "COALESCE(torrents.name, '') NOT REGEXP ?";
        $params[] = '(^|[^[:alnum:]])' . preg_replace('/[^\p{L}\p{N}]/u', '[$0]', $w) . '([^[:alnum:]]|$)';
    }
    if ($f['smin'] > 0) {
        $sql[]    = 'torrents.size >= ?';
        $params[] = (int)round($f['smin'] * 1073741824);
    }
    if ($f['smax'] > 0) {
        $sql[]    = 'torrents.size <= ?';
        $params[] = (int)round($f['smax'] * 1073741824);
    }
    if ($f['free']) {
        $sql[] = "torrents.free = 'yes'";
    }
    if ($f['nonuke']) {
        $sql[] = "torrents.isnuked = 'no'";
    }

    return [implode(' AND ', $sql), $params];
}

/** Фильтры обратно в параметры ссылки: пустые не попадают */
function rss_query(array $f): array
{
    $num = static fn(float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

    return array_filter([
        'categories' => $f['cats'] ? implode(',', $f['cats']) : 'all',
        'q'          => implode(' ', $f['q']),
        'not'        => implode(' ', $f['not']),
        'smin'       => $f['smin'] > 0 ? $num($f['smin']) : '',
        'smax'       => $f['smax'] > 0 ? $num($f['smax']) : '',
        'free'       => $f['free'] ? '1' : '',
        'nonuke'     => $f['nonuke'] ? '1' : '',
    ], static fn(string $v): bool => $v !== '');
}
