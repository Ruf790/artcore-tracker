<?php

declare(strict_types=1);

define("IN_MYBB", 1);
define('THIS_SCRIPT', 'browse.php');
define('B_VERSION', '6.6.3');
define("SCRIPTNAME", "browse.php");


require './global.php';

$lang->load('browse');


require_once INC_PATH . '/functions_multipage.php';
require_once INC_PATH . '/functions_bookmark.php';

// Флаги для безопасного вывода строк в <script>
$agsJsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

maxsysop();


if (empty($CURUSER['id'])) {
    print_no_permission();
}


// Страницы с query-параметрами (?search_type=...&keywords=...&page=...) -
// это дубли одного и того же browse.php, поисковики их индексировать не должны.
if (!empty($_SERVER['QUERY_STRING'])) {
    header('X-Robots-Tag: noindex, follow');
}

$is_mod = is_mod($usergroups);

// browse.php не принимает массивы в параметрах: ?sort[]=x и т.п. раньше роняли
// страницу (TypeError в trim()/htmlspecialchars()/array_key_exists() -> 500).
foreach ([&$_GET, &$_POST] as &$agsInput) {
    foreach ($agsInput as $agsKey => $agsVal) {
        if (!is_string($agsVal)) {
            unset($agsInput[$agsKey]);
        }
    }
}
unset($agsInput, $agsKey, $agsVal);

$e = static fn($s): string => htmlspecialchars_uni((string)$s);

$category = (int)($_POST['category'] ?? $_GET['category'] ?? 0);
$keywords = $_POST['keywords'] ?? $_GET['keywords'] ?? '';

if (!is_string($keywords)) {
    $keywords = '';
}


$search_type = trim($_POST['search_type'] ?? $_GET['search_type'] ?? '');

$special_search        = trim($_GET['special_search']        ?? $_POST['special_search']        ?? '');
$include_dead_torrents = trim($_GET['include_dead_torrents'] ?? $_POST['include_dead_torrents'] ?? '');


$Links = [];
require_once INC_PATH . '/functions_mkprettytime.php';


// ── Плашка акции (глобальный фрилич / сильверлич / x2) или бонус ко дню рождения ──
$_freelechmod = $_silverleechmod = $_x2mod = false;
$___notice = '';
include TSDIR . '/cache/freeleech.php';

/**
 * Плашка акции в стиле st-ui: карточка с цветной полоской слева.
 * $title/$text - уже готовый HTML (экранирован вызывающим кодом).
 */
function browse_promo_card(string $tone, string $icon, string $title, string $text): string
{
    return '<div class="st-card br-promo br-promo--' . $tone . ' mb-3" role="status">'
        . '<span class="st-ico st-soft-' . $tone . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i></span>'
        . '<div class="min-w-0"><div class="br-promo__title">' . $title . '</div>'
        . '<div class="br-promo__text">' . $text . '</div></div>'
        . '</div>';
}

if ($__F_START < get_date_time() && $__F_END > get_date_time()) {
    $promo = match ($__FLSTYPE) {
        'freeleech'    => ['success', 'fa-gift',            'pane_global_freeleech',    'f_leech'],
        'silverleech'  => ['info',    'fa-coins',           'pane_global_silverleech',  's_leech'],
        'doubleupload' => ['primary', 'fa-angles-up',       'pane_global_doubleupload', 'd_leech'],
        default        => null,
    };
    if ($promo !== null) {
        [$tone, $icon, $titleKey, $textKey] = $promo;
        $___notice = browse_promo_card(
            $tone,
            $icon,
            $lang->browse[$titleKey],
            sprintf($lang->browse[$textKey], $e($__F_START), $e($__F_END))
        );
        $_freelechmod    = ($__FLSTYPE === 'freeleech');
        $_silverleechmod = ($__FLSTYPE === 'silverleech');
        $_x2mod          = ($__FLSTYPE === 'doubleupload');
    }
} elseif ($bdayreward === 'yes' && $bdayrewardtype) {
    // birthday хранится как «день-месяц-год» (j-n-Y)
    $curuserbday = !empty($CURUSER['birthday']) ? explode('-', (string)$CURUSER['birthday']) : [];
    if (isset($curuserbday[0], $curuserbday[1]) && date('j-n') === (int)$curuserbday[0] . '-' . (int)$curuserbday[1]) {
        $___notice = browse_bday_notice((string)$bdayrewardtype, (string)($CURUSER['username'] ?? ''));
    }
}

/**
 * Плашка бонуса ко дню рождения (фрилич / сильверлич / x2 аплоад).
 * Бонус действует до конца сегодняшнего дня по времени сервера.
 */
function browse_bday_notice(string $type, string $username): string
{
    global $lang;

    $L = static fn(string $key, string $fallback): string =>
        htmlspecialchars_uni((string)($lang->browse[$key] ?? $fallback));

    $types = [
        'freeleech'    => ['fa-gift',          $L('bday_fl_badge', 'Freeleech'),     $L('bday_fl_text', 'Downloads today do not count toward your ratio — grab what you have been saving for.')],
        'silverleech'  => ['fa-coins',         $L('bday_sl_badge', 'Silverleech'),   $L('bday_sl_text', 'Only half of what you download today counts toward your ratio.')],
        'doubleupload' => ['fa-angles-up',     $L('bday_du_badge', 'Double upload'), $L('bday_du_text', 'Everything you upload today counts twice.')],
    ];
    if (!isset($types[$type])) {
        return '';
    }
    [$icon, $badge, $text] = $types[$type];

    $end      = strtotime('tomorrow') - 1;
    $left     = max(0, $end - TIMENOW);
    $lefttext = ags_fmt_safe($L('bday_left', 'Ends in {1} h {2} min'), intdiv($left, 3600), intdiv($left % 3600, 60));

    $title = ags_fmt_safe($L('bday_title', 'Happy birthday, {1}!'), htmlspecialchars_uni($username)) . ' 🎉';
    $until = ags_fmt_safe($L('bday_until', 'Today until 23:59'));
    $hnr   = $L('bday_hnr', 'Please no hit\'n\'run — keep seeding after you finish!');

    $text = '<span class="st-badge st-soft-warning me-1"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>' . $badge . '</span>'
          . '<span class="br-promo__when"><i class="fa-regular fa-clock me-1" aria-hidden="true"></i>' . $until . ' · ' . $lefttext . '</span>'
          . '<div class="mt-1">' . $text . ' ' . $hnr . '</div>';

    return browse_promo_card('warning', 'fa-cake-candles', $title, $text);
}

/** {1}, {2}… и %1$s… в уже экранированной строке ланга */
function ags_fmt_safe(string $str, string|int ...$args): string
{
    $map = [];
    foreach ($args as $i => $arg) {
        $map['{' . ($i + 1) . '}']   = (string)$arg;
        $map['%' . ($i + 1) . '$s'] = (string)$arg;
    }
    return strtr($str, $map);
}


// ── Категории ────────────────────────────────────────────────────────────────
require TSDIR . '/cache/categories.php';
$subcategories = [];
$notifs = (string)($CURUSER['notifs'] ?? '');

if (count($_categoriesS) > 0) {
    foreach ($_categoriesS as $sc) {
        $scId = (int)$sc['id'];
        // (int): id из кеша приходит строкой - строгое сравнение раньше
        // никогда не срабатывало, выбранная подкатегория не подсвечивалась
        $isActive = ($category === $scId);
        $isNotif  = (!$category && str_contains($notifs, '[cat' . $scId . ']'));

        $subcategories[(int)$sc['pid']][] =
            '<a href="' . get_category_link($scId) . '" id="category' . $scId . '"'
            . ' class="br-subcat' . ($isActive ? ' is-active' : '') . ($isNotif ? ' is-notif' : '') . '"'
            . ($isActive ? ' aria-current="page"' : '') . '>' . $e($sc['name']) . '</a>';
    }

    unset($_categoriesS);
}

$catIconMap = [];
$catName = $lang->browse['lbl_crumb_all'];
$catTiles = '';
if (count($_categoriesC) > 0) {
    foreach ($_categoriesC as $c) {
        $cId = (int)$c['id'];
        $catIconMap[$cId] = $c['icon'];

        $cname    = $e($c['name']);
        $SEOLinkC = get_category_link($cId);
        $isActive = ($category === $cId);
        $isNotif  = (!$category && str_contains($notifs, '[cat' . $cId . ']'));
        if ($isActive) {
            $catName = (string)$c['name'];
        }

        $catTiles .= '
        <div class="br-cat category-container' . ($isActive ? ' is-active' : '') . ($isNotif ? ' is-notif' : '') . '" data-category-id="' . $cId . '">
            <a href="' . $SEOLinkC . '" class="br-cat__ico" tabindex="-1" aria-hidden="true"><i class="' . $e($c['icon']) . '"></i></a>
            <div class="min-w-0">
                <a href="' . $SEOLinkC . '" id="category' . $cId . '" class="br-cat__name category-link" data-cat-id="' . $cId . '" title="' . $cname . '"'
                    . ($isActive ? ' aria-current="page"' : '') . '>' . $cname
                    . ($isNotif ? ' <i class="fa-solid fa-bell br-cat__bell" aria-hidden="true"></i>' : '') . '</a>
                ' . (isset($subcategories[$cId]) ? '<div class="br-cat__subs">' . implode('', $subcategories[$cId]) . '</div>' : '') . '
            </div>
        </div>';
    }

    unset($_categoriesC);
}

$categories = '
<section class="st-card br-cats-card mb-3">
    <div class="st-card__head">
        <span class="st-ico st-soft-info"><i class="fa-solid fa-layer-group"></i></span>
        <span>' . $lang->browse['tcategory'] . '</span>
        ' . ($category ? '<a href="' . $BASEURL . '/browse.php" class="ms-auto btn btn-sm btn-outline-secondary st-pill"><i class="fa-solid fa-border-all me-1"></i>' . $e($lang->browse['lbl_crumb_all']) . '</a>' : '') . '
    </div>
    <div class="br-cats">' . $catTiles . '</div>
</section>';


require_once INC_PATH . '/functions_category.php';
$catdropdown = ts_category_list('category', ($category ?? ''), '<option value="0" style="color: gray;">' . $lang->browse['alltypes'] . '</option>', 'categories');
// Отдельный список для «Переместить в…» в модалке модерации: свой id (раньше оба были
// id="categories"), без пункта «Все типы» и без предвыбора текущего фильтра.
// value="0" остаётся заглушкой - browse-moderation.js не даст применить move с ней.
$catdropdownMove = ts_category_list('category', 0, '<option value="0" selected="selected" style="color: gray;">' . $e($lang->browse['opt_choose_category'] ?? '— Choose category —') . '</option>', 'movecategory');


// ── Фильтры формы поиска ─────────────────────────────────────────────────────
$size_min = $_GET['size_min'] ?? '';
$size_max = $_GET['size_max'] ?? '';
$min_seeders = $_GET['min_seeders'] ?? '';
$health_filter = (($_GET['health'] ?? '') === 'seeded') ? 'seeded' : '';
$freeleech_only = (($_GET['freeleech_only'] ?? '') === '1');
$no_seeders_only = (($_GET['no_seeders'] ?? '') === '1');
$seeders_gt_leechers = (($_GET['seeders_gt_leechers'] ?? '') === '1');
$hide_downloaded = (($_GET['hide_downloaded'] ?? '') === '1');
$imdb_min = in_array($_GET['imdb_min'] ?? '', ['7', '8', '9'], true) ? (int)$_GET['imdb_min'] : 0;

/** <select> из массива value => label */
$buildSelect = static function (string $name, array $options, string $current, string $id = ''): string {
    $html = '<select class="form-select" name="' . $name . '"' . ($id !== '' ? ' id="' . $id . '"' : '') . '>';
    foreach ($options as $val => $label) {
        $selected = ((string)$current === (string)$val) ? ' selected' : '';
        $html .= '<option value="' . $val . '"' . $selected . '>' . htmlspecialchars_uni((string)$label) . '</option>';
    }
    return $html . '</select>';
};

$seeders_select = $buildSelect('min_seeders', [
    ''    => $lang->browse['opt_any_seeders'],
    '1'   => '1+',
    '5'   => '5+',
    '10'  => '10+',
    '25'  => '25+',
    '50'  => '50+',
    '100' => '100+',
], (string)$min_seeders);

// "0.5 GB" -> "0,5 ГБ" и т.п. по языку
$fmtGb = static function (string $n): string {
    global $lang;
    return sprintf($lang->browse['opt_size_gb'], str_replace('.', $lang->browse['lbl_num_dec_point'], $n));
};

$sizeSteps = [
    '536870912'   => '0.5',
    '1073741824'  => '1',
    '2147483648'  => '2',
    '5368709120'  => '5',
    '10737418240' => '10',
    '21474836480' => '20',
    '53687091200' => '50',
];
$size_options_min = ['' => $lang->browse['opt_min_size']] + array_map($fmtGb, $sizeSteps);
$size_options_max = ['' => $lang->browse['opt_max_size']] + array_map($fmtGb, $sizeSteps + ['107374182400' => '100']);

$size_min_select = $buildSelect('size_min', $size_options_min, (string)$size_min);
$size_max_select = $buildSelect('size_max', $size_options_max, (string)$size_max);


$daysprune = isset($_GET['daysprune']) ? (int)$_GET['daysprune'] : (int)($_POST['daysprune'] ?? 0);

// Диапазон дат добавления (от/до конкретной даты) - отдельно от daysprune
// ("последние N дней"). Та же строгая проверка формата, что в usersearch.php.
$to_ts_browse = function (?string $d, bool $end = false): int {
    if (!$d) return 0;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return 0;
    return (int)strtotime($d . ($end ? ' 23:59:59' : ' 00:00:00'));
};
$added_from = $to_ts_browse($_GET['added_from'] ?? null, false);
$added_to   = $to_ts_browse($_GET['added_to'] ?? null, true);

$daysprune_options = [
    0   => $lang->browse['opt_days_any'],
    1   => $lang->browse['opt_days_1'],
    7   => $lang->browse['opt_days_7'],
    30  => $lang->browse['opt_days_30'],
    90  => $lang->browse['opt_days_90'],
    180 => $lang->browse['opt_days_180'],
    365 => $lang->browse['opt_days_365'],
];
$daysprune_select = $buildSelect('daysprune', $daysprune_options, (string)$daysprune, 'daysprune');


// Хелпер: собрать URL без одного параметра из текущего $_GET
if (!function_exists('browse_url_without')) {
    function browse_url_without(string $script, array $get, string $param): string {
        $q = $get;
        unset($q[$param], $q['page']);
        $qs = http_build_query($q);
        return $script . ($qs !== '' ? '?' . $qs : '');
    }
}

// Активные фильтры (для чипов с ×)
$size_min_val    = ($size_min !== '') ? (int)$size_min : null;
$size_max_val    = ($size_max !== '') ? (int)$size_max : null;
$min_seeders_val = ($min_seeders !== '') ? (int)$min_seeders : null;

// Подпись типа поиска из ланга ("Аплоадер"), а не внутреннее значение (t_uploader)
$searchTypeLabels = [
    't_name'        => $lang->browse['t_name'],
    't_description' => $lang->browse['t_description'],
    't_tags'        => $lang->browse['opt_tags'],
    't_uploader'    => $lang->browse['t_uploader'],
    't_genre'       => $lang->browse['t_genre'],
];
$searchTypeLabel = $e($searchTypeLabels[$search_type] ?? $search_type);

$activeFilters = [];
if ($category) {
    // Имя категории, а не её id ("Категория: Фильмы", а не "Категория: 7")
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_category'], $e($catName)), 'param' => 'category'];
}
if ($size_min_val) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_size_min'], mksize($size_min_val)), 'param' => 'size_min'];
}
if ($size_max_val) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_size_max'], mksize($size_max_val)), 'param' => 'size_max'];
}
if ($min_seeders_val) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_seeders_min'], $min_seeders_val), 'param' => 'min_seeders'];
}
if ($health_filter === 'seeded') {
    $activeFilters[] = ['label' => $lang->browse['qf_has_seeders'], 'param' => 'health'];
}
if ($keywords !== '') {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_search'], $e($keywords)), 'param' => 'keywords'];
}
if ($search_type !== '' && $search_type !== 't_both') {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_type'], $searchTypeLabel), 'param' => 'search_type'];
}
if ($special_search !== '') {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_special'], $e($special_search)), 'param' => 'special_search'];
}
if ($include_dead_torrents === 'yes') {
    $activeFilters[] = ['label' => $lang->browse['flt_include_dead'], 'param' => 'include_dead_torrents'];
}
if ($freeleech_only) {
    $activeFilters[] = ['label' => $lang->browse['flt_freeleech_only'], 'param' => 'freeleech_only'];
}
if ($no_seeders_only) {
    $activeFilters[] = ['label' => $lang->browse['flt_no_seeders'], 'param' => 'no_seeders'];
}
if ($seeders_gt_leechers) {
    $activeFilters[] = ['label' => $lang->browse['flt_seeders_gt_leechers'], 'param' => 'seeders_gt_leechers'];
}
if ($hide_downloaded) {
    $activeFilters[] = ['label' => $lang->browse['flt_hide_downloaded'], 'param' => 'hide_downloaded'];
}
if ($imdb_min > 0) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_imdb_min'], $imdb_min), 'param' => 'imdb_min'];
}
if ($daysprune > 0) {
    $daysLabel = $e($daysprune_options[$daysprune] ?? sprintf($lang->browse['flt_last_n_days'], $daysprune));
    $activeFilters[] = ['label' => $daysLabel, 'param' => 'daysprune'];
}
if ($added_from) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_added_from'], $e($_GET['added_from'])), 'param' => 'added_from'];
}
if ($added_to) {
    $activeFilters[] = ['label' => sprintf($lang->browse['flt_added_to'], $e($_GET['added_to'])), 'param' => 'added_to'];
}

// Группа фильтра -> иконка + мягкий цвет st-ui
$filterGroups = [
    'search'   => ['fa-magnifying-glass', 'primary'],
    'category' => ['fa-folder',           'info'],
    'health'   => ['fa-heart-pulse',      'success'],
    'size'     => ['fa-hard-drive',       'warning'],
    'date'     => ['fa-calendar',         'muted'],
    'promo'    => ['fa-gift',             'danger'],
    'rating'   => ['fa-star',             'warning'],
    'personal' => ['fa-user',             'muted'],
];

$activeFiltersHtml = '';
if (!empty($activeFilters)) {
    $activeFiltersHtml = '<div class="br-active">';
    foreach ($activeFilters as $f) {
        $group = match (true) {
            in_array($f['param'], ['keywords', 'search_type'], true) => 'search',
            $f['param'] === 'category' => 'category',
            str_contains($f['param'], 'size') => 'size',
            str_contains($f['param'], 'seeders'), $f['param'] === 'health' => 'health',
            in_array($f['param'], ['daysprune', 'added_from', 'added_to'], true) => 'date',
            str_contains($f['param'], 'freeleech') => 'promo',
            $f['param'] === 'imdb_min' => 'rating',
            in_array($f['param'], ['special_search', 'hide_downloaded', 'include_dead_torrents'], true) => 'personal',
            default => 'search',
        };
        [$gIcon, $gTone] = $filterGroups[$group];
        $rmUrl = browse_url_without($_SERVER['SCRIPT_NAME'], $_GET, $f['param']);
        $activeFiltersHtml .=
            '<a href="' . htmlspecialchars($rmUrl, ENT_QUOTES) . '" class="st-badge st-soft-' . $gTone . ' br-active__chip">'
            . '<i class="fa-solid ' . $gIcon . '" aria-hidden="true"></i>' . $f['label']
            . '<i class="fa-solid fa-xmark br-active__x" aria-hidden="true"></i></a>';
    }
    $activeFiltersHtml .= '</div>';
}


// ── Быстрые фильтры (пресеты поверх существующих фильтров) ───────────────────
// По умолчанию включены - выключить можно через smart_browse=0.
$smartBrowse = (($_GET['smart_browse'] ?? '1') !== '0');

$smartPreset = static function (array $changes): string {
    $params = $_GET;
    unset($params['page']);   // пресет меняет выборку - со 2-й страницы раньше можно было уйти в пустоту
    foreach ($changes as $key => $value) {
        if ($value === null) {
            unset($params[$key]);
        } else {
            $params[$key] = $value;
        }
    }
    $params['smart_browse'] = '1';
    return htmlspecialchars($_SERVER['SCRIPT_NAME'] . '?' . http_build_query($params), ENT_QUOTES);
};

// Активная подсветка пресета
$smartPresetActive = static function (array $changes): bool {
    foreach ($changes as $key => $value) {
        $current = $_GET[$key] ?? null;
        if ($value === null) {
            if ($current !== null) {
                return false;
            }
        } elseif ((string)$current !== (string)$value) {
            return false;
        }
    }
    return true;
};

/** Чип быстрого фильтра. $label - готовый HTML из ланга, $count - число или null */
$qfChip = static function (array $changes, string $icon, string $label, ?int $count = null) use ($smartPreset, $smartPresetActive): string {
    $active = $smartPresetActive($changes);
    return '<a class="br-chip' . ($active ? ' is-active' : '') . '" href="' . $smartPreset($changes) . '"' . ($active ? ' aria-current="true"' : '') . '>'
        . '<i class="' . $icon . '" aria-hidden="true"></i><span>' . $label . '</span>'
        . ($count !== null ? '<span class="br-chip__count">' . ts_nf($count) . '</span>' : '')
        . '</a>';
};

/** Строка группы: подпись слева, чипы справа */
$qfGroup = static fn(string $label, string $chips): string =>
    '<div class="br-qf__group"><div class="br-qf__lbl">' . $label . '</div><div class="br-qf__chips">' . $chips . '</div></div>';


// ── WHERE ────────────────────────────────────────────────────────────────────
$WHERE = " WHERE" . ($include_dead_torrents === 'yes' ? '' : " t.visible = 'yes' AND") . " t.banned = 'no'";
$Links[] = 'include_dead_torrents=' . ($include_dead_torrents === 'yes' ? 'yes' : 'no');

$innerjoin = '';
$params = [];

if ($special_search === 'myreseeds') {
    $Links[] = 'special_search=myreseeds';
    $WHERE .= ' AND t.seeders = 0 AND t.leechers > 0 AND t.owner = ?';
    $params[] = $CURUSER['id'];
} elseif ($special_search === 'mybookmarks') {
    $Links[] = 'special_search=mybookmarks';
    $innerjoin = ' INNER JOIN bookmarks b ON (b.torrentid = t.id)';
    $WHERE .= ' AND b.userid = ?';
    $params[] = $CURUSER['id'];
} elseif ($special_search === 'mytorrents') {
    $Links[] = 'special_search=mytorrents';
    $WHERE .= ' AND t.owner = ?';
    $params[] = $CURUSER['id'];
} elseif ($special_search === 'weaktorrents') {
    $Links[] = 'special_search=weaktorrents';
    $WHERE .= " AND (t.visible = 'no' OR (t.leechers > 0 AND t.seeders = 0) OR (t.leechers = 0 AND t.seeders = 0))";
}

$extraquery = [];
$extra_params = [];

if ($keywords && $search_type) {
    $OrjKeywords = $keywords;
    $Links[] = 'keywords=' . urlencode($keywords);
    $Links[] = 'search_type=' . urlencode($search_type);

    $fulltextsearch = 'no';

    if ($fulltextsearch === 'yes') {
        require INC_PATH . '/function_search_clean.php';
        $keywords = clean_keywords_ft($keywords);
    }

    if ($keywords) {
        // % и _ из запроса ищутся буквально, а не как шаблоны LIKE
        $likeKw = '%' . addcslashes($keywords, '\\%_') . '%';
        switch ($search_type) {
            case 't_name':
                if ($fulltextsearch === 'yes') {
                    $extraquery[] = "(MATCH(t.name) AGAINST(? IN BOOLEAN MODE))";
                    $extra_params[] = $keywords;
                } else {
                    $extraquery[] = "(t.name LIKE ?)";
                    $extra_params[] = $likeKw;
                }
                break;

            case 't_description':
                if ($fulltextsearch === 'yes') {
                    $extraquery[] = "(MATCH(t.descr) AGAINST(? IN BOOLEAN MODE))";
                    $extra_params[] = $keywords;
                } else {
                    $extraquery[] = "(t.descr LIKE ?)";
                    $extra_params[] = $likeKw;
                }
                break;

            case 't_tags':
                if ($fulltextsearch === 'yes') {
                    $extraquery[] = "(MATCH(t.tags) AGAINST(? IN BOOLEAN MODE))";
                    $extra_params[] = $keywords;
                } else {
                    $extraquery[] = "(t.tags LIKE ?)";
                    $extra_params[] = $likeKw;
                }
                break;

            case 't_both':
                if ($fulltextsearch === 'yes') {
                    $extraquery[] = "(MATCH(t.name) AGAINST(? IN BOOLEAN MODE) OR MATCH(t.descr) AGAINST(? IN BOOLEAN MODE))";
                    $extra_params[] = $keywords;
                    $extra_params[] = $keywords;
                } else {
                    $extraquery[] = "(t.name LIKE ? OR t.descr LIKE ?)";
                    $extra_params[] = $likeKw;
                    $extra_params[] = $likeKw;
                }
                break;

            case 't_uploader':
                $user_query = $db->sql_query_prepared(
                    "SELECT id FROM users WHERE UPPER(username) = ? LIMIT 1",
                    [strtoupper($OrjKeywords)]
                );

                if ($db->num_rows($user_query) > 0) {
                    $user = $db->fetch_array($user_query);
                    $extraquery[] = "t.owner = ?";
                    $extra_params[] = $user['id'];
                    if (!$is_mod) {
                        $extraquery[] = "t.anonymous != 'yes'";
                    }
                } else {
                    // Пользователь не найден - пустой результат. Раньше строка уходила
                    // в t.owner = ?, и число в поиске («5») показывало торренты юзера
                    // с id 5, включая анонимные.
                    $extraquery[] = '1 = 0';
                }
                break;

            case 't_genre':
                if ($fulltextsearch === 'yes') {
                    $extraquery[] = "(MATCH(t.t_link) AGAINST(? IN BOOLEAN MODE))";
                    $extra_params[] = $keywords;
                } else {
                    $extraquery[] = "(t.t_link LIKE ?)";
                    $extra_params[] = $likeKw;
                }
                break;
        }
        $keywords = $OrjKeywords;
    }
}

if ($category) {
    $cat_query = $db->sql_query_prepared(
        "SELECT id FROM categories WHERE type='s' AND pid = ?",
        [$category]
    );

    if ($db->num_rows($cat_query) > 0) {
        $squerycats = [];

        while ($squery = $db->fetch_array($cat_query)) {
            $squerycats[] = (int)$squery['id'];
        }
        $catIds = array_merge([$category], $squerycats);
        $extraquery[] = 't.category IN (' . implode(',', array_fill(0, count($catIds), '?')) . ')';
        $extra_params = array_merge($extra_params, $catIds);

    } else {
        $extraquery[] = "t.category = ?";
        $extra_params[] = $category;
    }
    $Links[] = 'category=' . $category;
}


if ($size_min_val !== null && $size_min_val > 0) {
    $extraquery[] = 't.size >= ?';
    $extra_params[] = $size_min_val;
    $Links[] = 'size_min=' . $size_min_val;
}

if ($size_max_val !== null && $size_max_val > 0) {
    $extraquery[] = 't.size <= ?';
    $extra_params[] = $size_max_val;
    $Links[] = 'size_max=' . $size_max_val;
}

if ($health_filter === 'seeded') {
    $extraquery[] = 't.seeders > 0';
    $Links[] = 'health=seeded';
}

if ($freeleech_only) {
    $extraquery[] = "t.free = 'yes'";
    $Links[] = 'freeleech_only=1';
}

if ($no_seeders_only) {
    $extraquery[] = 't.seeders = 0';
    $Links[] = 'no_seeders=1';
}

if ($seeders_gt_leechers) {
    $extraquery[] = 't.seeders > t.leechers';
    $Links[] = 'seeders_gt_leechers=1';
}

if ($hide_downloaded && $CURUSER['id']) {
    $extraquery[] = "t.id NOT IN (SELECT torrentid FROM snatched WHERE userid = ? AND finished = 'yes')";
    $extra_params[] = $CURUSER['id'];
    $Links[] = 'hide_downloaded=1';
}

if ($imdb_min > 0) {
    // t_link хранит весь HTML-блок IMDB.php целиком, не чистую колонку
    // рейтинга - быстро, но хрупко: если формат вывода парсера изменится,
    // фильтр молча перестанет находить рейтинг (пустой список, без ошибки).
    // $imdb_min ограничен whitelist'ом ['7','8','9'] выше.
    $imdbDigits = range($imdb_min, 9);
    $imdbAlternatives = array_map(fn($d) => $d . '\\.[0-9]', $imdbDigits);
    $imdbAlternatives[] = '10\\.0';
    $imdbPattern = "IMDb Rating:</strong>\\s*<span[^>]*>(" . implode('|', $imdbAlternatives) . ")/10";
    $extraquery[] = 't.t_link REGEXP ?';
    $extra_params[] = $imdbPattern;
    $Links[] = 'imdb_min=' . $imdb_min;
}

if ($min_seeders_val !== null && $min_seeders_val > 0) {
    $extraquery[] = 't.seeders >= ?';
    $extra_params[] = $min_seeders_val;
    $Links[] = 'min_seeders=' . $min_seeders_val;
}

// Фильтр по дате добавления (daysprune)
if ($daysprune > 0) {
    $extraquery[]   = 't.added >= ?';
    $extra_params[] = TIMENOW - ($daysprune * 86400);
    $Links[]        = 'daysprune=' . $daysprune;
}

// Диапазон дат добавления (от/до конкретной даты)
if ($added_from) {
    $extraquery[]   = 't.added >= ?';
    $extra_params[] = $added_from;
    $Links[]        = 'added_from=' . urlencode($_GET['added_from']);
}
if ($added_to) {
    $extraquery[]   = 't.added <= ?';
    $extra_params[] = $added_to;
    $Links[]        = 'added_to=' . urlencode($_GET['added_to']);
}


if (count($extraquery) > 0) {
    $WHERE .= ' AND ' . implode(' AND ', $extraquery);
    $params = array_merge($params, $extra_params);
    $Links[] = 'do=search';
}


// Сортировка по клику на заголовок колонки. Whitelist колонок -
// $_GET['sort'] никогда не идёт в SQL напрямую.
$sortColumns = [
    'name'     => 't.name',
    'size'     => 't.size',
    'snatched' => 't.times_completed',
    'seeders'  => 't.seeders',
    'leechers' => 't.leechers',
    'added'    => 't.added',
];
$sortBy  = isset($_GET['sort']) && array_key_exists($_GET['sort'], $sortColumns) ? $_GET['sort'] : null;
$sortDir = (isset($_GET['dir']) && $_GET['dir'] === 'asc') ? 'asc' : 'desc';

if ($sortBy !== null) {
    $orderby = 't.sticky, ' . $sortColumns[$sortBy] . ' ' . strtoupper($sortDir);
} else {
    $orderby = 't.sticky, t.added DESC';
}


$torrentsperpage = ($CURUSER['torrentsperpage'] <> 0 ? (int)$CURUSER['torrentsperpage'] : $ts_perpage);

// Счётчик и сводка для плиток/быстрых фильтров - ОДНИМ запросом по тому же WHERE.
// WHERE ссылается только на t.* и b.* (bookmarks), поэтому LEFT JOIN users /
// usergroups / categories, которые здесь раньше были, на результат не влияли -
// только замедляли оба запроса. Убраны.
$smartStats = ['total' => 0, 'active' => 0, 'dead' => 0, 'new_today' => 0,
    'last_7d' => 0, 'last_30d' => 0, 'big_size' => 0, 'freeleech' => 0];
$smartStatsSql = 'SELECT
    COUNT(*) AS total_count,
    COALESCE(SUM(CASE WHEN t.seeders > 0 THEN 1 ELSE 0 END), 0) AS active_count,
    COALESCE(SUM(CASE WHEN t.seeders = 0 THEN 1 ELSE 0 END), 0) AS dead_count,
    COALESCE(SUM(CASE WHEN t.added >= ? THEN 1 ELSE 0 END), 0) AS new_today_count,
    COALESCE(SUM(CASE WHEN t.added >= ? THEN 1 ELSE 0 END), 0) AS last_7d_count,
    COALESCE(SUM(CASE WHEN t.added >= ? THEN 1 ELSE 0 END), 0) AS last_30d_count,
    COALESCE(SUM(CASE WHEN t.size >= 5368709120 THEN 1 ELSE 0 END), 0) AS big_size_count,
    COALESCE(SUM(CASE WHEN t.free = \'yes\' THEN 1 ELSE 0 END), 0) AS freeleech_count
    FROM torrents t' . $innerjoin . $WHERE;
$smartStatsParams = array_merge(
    [TIMENOW - 86400, TIMENOW - 7 * 86400, TIMENOW - 30 * 86400],
    $params
);
$smartStatsQuery = $db->sql_query_prepared($smartStatsSql, $smartStatsParams);
if ($smartStatsQuery && ($smartStatsRow = $db->fetch_array($smartStatsQuery))) {
    $smartStats['total']     = (int)$smartStatsRow['total_count'];
    $smartStats['active']    = (int)$smartStatsRow['active_count'];
    $smartStats['dead']      = (int)$smartStatsRow['dead_count'];
    $smartStats['new_today'] = (int)$smartStatsRow['new_today_count'];
    $smartStats['last_7d']   = (int)$smartStatsRow['last_7d_count'];
    $smartStats['last_30d']  = (int)$smartStatsRow['last_30d_count'];
    $smartStats['big_size']  = (int)$smartStatsRow['big_size_count'];
    $smartStats['freeleech'] = (int)$smartStatsRow['freeleech_count'];
}
$threadcount = $smartStats['total'];


// ── Быстрые фильтры: разметка ────────────────────────────────────────────────
$smartBrowseHtml = '';
if ($smartBrowse) {
    $dec = $lang->browse['lbl_num_dec_point'];
    $smartBrowseHtml = '
<section class="st-card br-qf mb-3">
    <div class="st-card__head">
        <span class="st-ico st-soft-primary"><i class="fa-solid fa-wand-magic-sparkles"></i></span>
        <span>' . $lang->browse['sec_quick_filters'] . '</span>
        <a class="ms-auto btn btn-sm btn-outline-secondary st-pill" href="' . $smartPreset(['min_seeders' => null, 'daysprune' => null, 'size_min' => null, 'size_max' => null, 'health' => null, 'freeleech_only' => null, 'no_seeders' => null, 'seeders_gt_leechers' => null, 'hide_downloaded' => null, 'special_search' => null, 'include_dead_torrents' => null, 'imdb_min' => null, 'added_from' => null, 'added_to' => null, 'sort' => null, 'dir' => null]) . '"><i class="fa-solid fa-rotate-left me-1"></i><span class="br-hide-sm">' . $lang->browse['qf_clear'] . '</span></a>
    </div>
    <div class="st-card__body br-qf__body">'
        . $qfGroup($lang->browse['sec_qf_quick'],
            $qfChip(['health' => 'seeded'], 'fa-solid fa-heart-pulse', $lang->browse['qf_has_seeders'], $smartStats['active'])
          . $qfChip(['sort' => 'seeders', 'dir' => 'desc'], 'fa-solid fa-arrow-down-wide-short', $lang->browse['qf_most_seeders'])
          . $qfChip(['min_seeders' => '1'], 'fa-solid fa-signal', $lang->browse['qf_active'], $smartStats['active'])
          . $qfChip(['daysprune' => '7'], 'fa-regular fa-clock', $lang->browse['opt_days_7'], $smartStats['last_7d'])
          . $qfChip(['daysprune' => '30'], 'fa-regular fa-calendar', $lang->browse['opt_days_30'], $smartStats['last_30d'])
          . $qfChip(['size_min' => '5368709120'], 'fa-solid fa-database', sprintf($lang->browse['qf_size_plus'], 5), $smartStats['big_size'])
          . $qfChip(['freeleech_only' => '1'], 'fa-solid fa-gift', $lang->browse['flt_freeleech_only'], $smartStats['freeleech']))
        . $qfGroup($lang->browse['sec_qf_popular'],
            $qfChip(['sort' => 'snatched', 'dir' => 'desc'], 'fa-solid fa-fire', $lang->browse['qf_most_downloaded'])
          . $qfChip(['sort' => 'leechers', 'dir' => 'desc'], 'fa-solid fa-arrow-down-wide-short', $lang->browse['qf_most_leeched']))
        . $qfGroup($lang->browse['sec_qf_health'],
            $qfChip(['no_seeders' => '1'], 'fa-solid fa-skull-crossbones', $lang->browse['flt_no_seeders'])
          . $qfChip(['seeders_gt_leechers' => '1'], 'fa-solid fa-scale-balanced', $lang->browse['flt_seeders_gt_leechers']))
        . $qfGroup($lang->browse['sec_qf_fresh'],
            $qfChip(['daysprune' => '1'], 'fa-solid fa-star', $lang->browse['qf_added_today'], $smartStats['new_today'])
          . $qfChip(['daysprune' => '3'], 'fa-regular fa-clock', $lang->browse['qf_last_3_days'])
          . $qfChip(['size_max' => '536870912'], 'fa-solid fa-mobile-screen', sprintf($lang->browse['qf_small'], str_replace('.', $dec, '0.5')))
          . $qfChip(['size_max' => '1073741824'], 'fa-solid fa-mobile-screen', sprintf($lang->browse['qf_small_torrents'], 1))
          . $qfChip(['size_min' => '10737418240'], 'fa-solid fa-database', sprintf($lang->browse['qf_size_plus'], 10))
          . $qfChip(['size_min' => '53687091200'], 'fa-solid fa-database', sprintf($lang->browse['qf_size_plus'], 50))
          . $qfChip(['hide_downloaded' => '1'], 'fa-solid fa-eye-slash', $lang->browse['flt_hide_downloaded']))
        . $qfGroup($lang->browse['sec_qf_authorship'],
            $qfChip(['special_search' => 'mytorrents'], 'fa-solid fa-user', $lang->browse['qf_my_uploads'])
          . $qfChip(['special_search' => 'mybookmarks'], 'fa-solid fa-bookmark', $lang->browse['qf_my_bookmarks'])
          . $qfChip(['special_search' => 'myreseeds'], 'fa-solid fa-rotate', $lang->browse['qf_need_reseed'])
          . $qfChip(['include_dead_torrents' => 'yes'], 'fa-solid fa-ghost', $lang->browse['flt_include_dead']))
        . $qfGroup($lang->browse['sec_qf_rating'],
            $qfChip(['imdb_min' => '7'], 'fa-solid fa-star br-star', sprintf($lang->browse['flt_imdb_min'], 7))
          . $qfChip(['imdb_min' => '8'], 'fa-solid fa-star br-star', sprintf($lang->browse['flt_imdb_min'], 8))
          . $qfChip(['imdb_min' => '9'], 'fa-solid fa-star br-star', sprintf($lang->browse['flt_imdb_min'], 9)))
    . '</div>
</section>';
}


// ── Форма поиска ─────────────────────────────────────────────────────────────
$searchTypeOptions = [
    't_name'        => $lang->browse['t_name'],
    't_description' => $lang->browse['t_description'],
    't_tags'        => $lang->browse['opt_tags'],
    't_both'        => $lang->browse['t_both'],
    't_uploader'    => $lang->browse['t_uploader'],
    't_genre'       => $lang->browse['t_genre'],
];
$searchTypeSelect = '<select class="form-select" id="search_type" name="search_type">';
foreach ($searchTypeOptions as $val => $label) {
    $sel = ($search_type === $val || ($val === 't_both' && $search_type === '')) ? ' selected' : '';
    // ланг-строки уже содержат сущности (&amp;) - не экранируем повторно
    $searchTypeSelect .= '<option value="' . $val . '"' . $sel . '>' . $label . '</option>';
}
$searchTypeSelect .= '</select>';

$SearchTorrent = '
<section class="st-card br-search mb-3">
    <div class="st-card__head">
        <span class="st-ico st-soft-primary"><i class="fa-solid fa-magnifying-glass"></i></span>
        <span>' . $lang->browse['tsearch'] . '</span>
        ' . (!empty($activeFilters) ? '<a href="' . $e($_SERVER['SCRIPT_NAME']) . '" class="ms-auto btn btn-sm btn-outline-secondary st-pill"><i class="fa-solid fa-xmark me-1"></i>' . $lang->browse['btn_reset_filters'] . '</a>' : '') . '
    </div>
    <div class="st-card__body">
    <form method="get" action="' . $BASEURL . '/browse.php" name="searchtorrent" id="searchtorrent">
        <input type="hidden" name="do" value="search" />

        <div class="br-search__main mb-2">
            <div class="position-relative flex-grow-1">
                <div class="input-group br-search__input">
                    <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                    <input type="text" class="form-control" id="torrent-search" name="keywords"
                           placeholder="' . $e($lang->browse['ph_search']) . '" autocomplete="off"
                           value="' . ($keywords ? $e($keywords) : '') . '">
                </div>
                <div id="autocomplete-results" class="dropdown-menu"></div>
            </div>
            <button type="submit" class="btn btn-primary st-pill br-search__btn">
                <i class="fa-solid fa-magnifying-glass me-1"></i>' . $lang->browse['btn_search'] . '
            </button>
        </div>

        <div class="br-search__grid">
            <div>' . $searchTypeSelect . '</div>
            <div>' . $catdropdown . '</div>
            <div>
                <select class="form-select" name="include_dead_torrents">
                    <option value="yes"' . ($include_dead_torrents === 'yes' ? ' selected' : '') . '>' . $lang->browse['incdead1'] . '</option>
                    <option value="no"'  . ($include_dead_torrents === 'no'  ? ' selected' : '') . '>' . $lang->browse['incdead2'] . '</option>
                </select>
            </div>
            <div>' . $size_min_select . '</div>
            <div>' . $size_max_select . '</div>
            <div>' . $seeders_select . '</div>
            <div>' . $daysprune_select . '</div>
            <div class="br-search__dates">
                <input type="text" id="added_from_input" class="form-control" name="added_from" placeholder="' . $e($lang->browse['ph_added_from']) . '" autocomplete="off" value="' . htmlspecialchars($_GET['added_from'] ?? '', ENT_QUOTES) . '">
                <input type="text" id="added_to_input" class="form-control" name="added_to" placeholder="' . $e($lang->browse['ph_added_to']) . '" autocomplete="off" value="' . htmlspecialchars($_GET['added_to'] ?? '', ENT_QUOTES) . '">
            </div>
        </div>
    </form>
    ' . $activeFiltersHtml . '
    </div>
</section>';


// ── Пагинация ────────────────────────────────────────────────────────────────
if (!$torrentsperpage || $torrentsperpage < 1) {
    $torrentsperpage = 20;
}

// Верхний предел: иначе torrentsperpage = 100000 в профиле выгружает весь каталог одним запросом
$perpage = min((int)$torrentsperpage, 100);

if (isset($mybb->input['page']) && (int)$mybb->input['page'] > 0) {
    $page = (int)$mybb->input['page'];
    $start = ($page - 1) * $perpage;
    $pages = ceil($threadcount / $perpage);

    if ($page > $pages || $page <= 0) {
        $start = 0;
        $page = 1;
    }
} else {
    $start = 0;
    $page = 1;
}

// $page_url - только фильтры: к нему render_sort_header() сам дописывает sort/dir.
// Пагинация и return_address модерации получают ещё и текущую сортировку.
$page_url = $BASEURL . '/browse.php?' . (count($Links) > 0 ? implode('&amp;', $Links) : '');
$LinksSorted = $Links;
if ($sortBy !== null) {
    $LinksSorted[] = 'sort=' . $sortBy;
    $LinksSorted[] = 'dir=' . $sortDir;
}
$page_url_sorted = $BASEURL . '/browse.php?' . implode('&amp;', $LinksSorted);
$multipage = multipage($threadcount, $perpage, $page, $page_url_sorted);

// Ссылка-заголовок колонки со стрелкой направления. Первый клик - по
// возрастанию, повторный клик по той же колонке переключает направление.
function render_sort_header(string $label, string $col, string $pageUrl, ?string $currentSort, string $currentDir): string
{
    $isActive = ($currentSort === $col);
    $nextDir  = ($isActive && $currentDir === 'asc') ? 'desc' : 'asc';
    $arrow    = $isActive
        ? ($currentDir === 'asc' ? '<i class="fa-solid fa-caret-up"></i>' : '<i class="fa-solid fa-caret-down"></i>')
        : '<i class="fa-solid fa-sort br-sort__idle"></i>';
    $sep  = str_ends_with($pageUrl, '?') ? '' : '&amp;';
    $href = $pageUrl . $sep . 'sort=' . $col . '&amp;dir=' . $nextDir;

    // раньше неактивная колонка получала text-dark - в тёмной теме заголовки пропадали
    return '<a href="' . $href . '" class="br-sort' . ($isActive ? ' is-active' : '') . '">' . $label . $arrow . '</a>';
}


// Форма модерации оборачивает всю таблицу (открывается до карточки
// результатов, закрывается в $bedit после неё).
$modFormOpen = $is_mod ? '
<form method="post" action="' . $BASEURL . '/admin/index.php?act=manage_torrents" name="manage_torrents" id="manage_torrents">
<input type="hidden" name="do" value="update" />
<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />
<input type="hidden" name="return" value="yes" />
<input type="hidden" name="return_address" value="' . $BASEURL . '/browse.php?page=' . (int)$page . '&amp;' . implode('&amp;', $LinksSorted) . '" />
' : '';


// ── Список торрентов ─────────────────────────────────────────────────────────
$sql = 'SELECT t.*, c.name as catname, u.username, u.usergroup
        FROM torrents t ' . $innerjoin . '
        LEFT JOIN categories c ON (t.category=c.id)
        LEFT JOIN users u ON (t.owner=u.id) '
        . $WHERE . ' ORDER BY ' . $orderby . ' LIMIT ?, ?';

$data_params = [...$params, (int)$start, (int)$perpage];
$Query = $db->sql_query_prepared($sql, $data_params);

$TotalTorrents = [];
if ($Query && $db->num_rows($Query)) {
    while ($t = $db->fetch_array($Query)) {
        $TotalTorrents[] = $t;
    }
}

// «Уже скачивали» (подсветка строки) - одним пакетным запросом на страницу.
$already_snatched_ids = [];
if ($CURUSER['id'] && !empty($TotalTorrents)) {
    $pageTorrentIds = array_map(fn($t) => (int)$t['id'], $TotalTorrents);
    $inPlaceholders = implode(',', array_fill(0, count($pageTorrentIds), '?'));
    $snatchParams   = array_merge([$CURUSER['id']], $pageTorrentIds);

    $snatchQuery = $db->sql_query_prepared(
        "SELECT torrentid FROM snatched WHERE userid = ? AND torrentid IN ({$inPlaceholders}) AND finished = 'yes'",
        $snatchParams
    );
    while ($snatchQuery && ($sRow = $db->fetch_array($snatchQuery))) {
        $already_snatched_ids[(int)$sRow['torrentid']] = true;
    }
}

$ListTorrents = '';
$colCount = $is_mod ? 8 : 7;

if (!empty($TotalTorrents)) {
    $count = 0;
    foreach ($TotalTorrents as $Torrent) {
        $tid = (int)$Torrent['id'];

        // Теги
        $keywords2 = '';
        if (!empty($Torrent['tags'])) {
            foreach (explode(',', $Torrent['tags']) as $tag) {
                $tag = trim($tag);
                if ($tag === '') {
                    continue;
                }
                $keywords2 .= '<a href="' . $BASEURL . '/browse.php?do=search&amp;keywords=' . urlencode($tag) . '&amp;search_type=t_tags" class="br-tag">#' . htmlspecialchars($tag) . '</a>';
            }
        }

        $SEOLink  = get_torrent_link($tid);
        $SEOLinkC = get_category_link($Torrent['category']);
        $categoryIcon = $catIconMap[(int)$Torrent['category']] ?? 'fa-solid fa-question';
        $torrentPeersLink = $SEOLink . (str_contains($SEOLink, '?') ? '&amp;' : '?') . 'tab=peers';
        $dlLink = get_download_link($tid);

        $d_link = '<a href="' . $dlLink . '" class="st-icon-btn br-dl badge-popover download-popover"
           aria-label="' . $e($lang->browse['pop_download_title']) . '"
           data-bs-toggle="popover" data-bs-placement="top"
           data-bs-title="' . $e($lang->browse['pop_download_title']) . '"
           data-bs-content="' . htmlspecialchars('
                <div class="download-popover-content">
                    <div class="torrent-info mb-3">
                        <strong>' . htmlspecialchars($Torrent['name']) . '</strong>
                        <div class="torrent-details mt-2">
                            <div class="detail-item">
                                <i class="fa-solid fa-hard-drive me-2"></i>
                                <span>' . mksize($Torrent['size']) . '</span>
                            </div>
                            <div class="detail-item">
                                <i class="fa-regular fa-file me-2"></i>
                                <span>' . $e(sprintf($lang->browse['pop_files'], ts_nf($Torrent['numfiles']))) . '</span>
                            </div>
                            ' . ($Torrent['seeders'] > 0 ? '
                            <div class="detail-item text-success">
                                <i class="fa-solid fa-circle-arrow-up me-2"></i>
                                <a href="' . $torrentPeersLink . '#seeders" class="text-decoration-none text-success">
                                    <span>' . $e(sprintf($lang->browse['pop_seeders'], ts_nf($Torrent['seeders']))) . '</span>
                                </a>
                            </div>' : '') . '
                            ' . ($Torrent['leechers'] > 0 ? '
                            <div class="detail-item text-warning">
                                <i class="fa-solid fa-circle-arrow-down me-2"></i>
                                <a href="' . $torrentPeersLink . '#leechers" class="text-decoration-none text-warning">
                                    <span>' . $e(sprintf($lang->browse['pop_leechers'], ts_nf($Torrent['leechers']))) . '</span>
                                </a>
                            </div>' : '') . '
                        </div>
                    </div>
                    <div class="download-actions">
                        <a class="btn btn-success btn-sm w-100 rounded-pill" href="' . $dlLink . '">
                            <i class="fa-solid fa-download me-1"></i>' . $e($lang->browse['pop_download_btn']) . '
                        </a>
                        <div class="text-center mt-2">
                            <small class="text-muted">' . $e($lang->browse['pop_download_hint']) . '</small>
                        </div>
                    </div>
                </div>
           ', ENT_QUOTES) . '"
           data-bs-html="true" data-bs-trigger="hover focus">
           <i class="fa-solid fa-download"></i>
        </a>';

        $zax   = cutename($Torrent['name']);
        $flags = GetTorrentTags($Torrent);
        $added = my_datee('relative', $Torrent['added']);
        $s = (int)$Torrent['seeders'];
        $l = (int)$Torrent['leechers'];

        $isAnonHidden = (!$is_mod && $Torrent['owner'] != $CURUSER['id'] && $Torrent['anonymous'] === 'yes');
        $uploader = $isAnonHidden
            ? '<span class="br-anon"><i class="fa-solid fa-user-secret"></i></span>'
            : '<a href="' . get_profile_link($Torrent['owner']) . '">' . format_name($e($Torrent['username']), $Torrent['usergroup']) . '</a>'
              . ($Torrent['anonymous'] === 'yes' ? ' <i class="fa-solid fa-user-secret br-anon" title="anonymous"></i>' : '');

        $moderation = $is_mod ? '
<td class="text-center br-col-mod">
    <div class="form-check form-switch d-inline-block m-0">
        <input class="form-check-input" type="checkbox" role="switch"
            id="torrentid_' . $tid . '" name="torrentid[]" value="' . $tid . '"
            data-title="' . htmlspecialchars($Torrent['name']) . '"
            data-image="' . (!empty($Torrent['t_image']) ? htmlspecialchars($Torrent['t_image']) : '') . '"
            data-size="' . (int)$Torrent['size'] . '"
            data-seeders="' . $s . '"
            data-leechers="' . $l . '"
            data-category="' . (int)$Torrent['category'] . '"
            data-catname="' . htmlspecialchars((string)$Torrent['catname']) . '" />
    </div>
</td>' : '';

        // Постер
        if (!empty($Torrent['t_image'])) {
            $poster_zoom = 'data-zoom="' . $e($Torrent['t_image']) . '"';
            $poster_html = '<img src="' . $e($Torrent['t_image']) . '" alt="' . $e($Torrent['name']) . '" class="torrent-poster" loading="lazy" onerror="this.style.display=\'none\'">';
        } else {
            $poster_zoom = '';
            $poster_html = '<div class="torrent-poster-placeholder"><i class="' . $e($categoryIcon) . '"></i></div>';
        }

        $isAlreadySnatched = isset($already_snatched_ids[$tid]);

        $ListTorrents .= '
<tr class="torrent-row' . ($isAlreadySnatched ? ' torrent-row-snatched' : '') . '"'
    . ($isAlreadySnatched ? ' title="' . $e($lang->browse['tip_already_snatched']) . '"' : '') . '
    data-id="' . $tid . '" data-seeders="' . $s . '" data-leechers="' . $l . '">

    <td class="torrent-poster-cell">
        <a href="' . $SEOLinkC . '" class="category-icon-link" data-tooltip="' . $e($Torrent['catname']) . '">
            <i class="' . $e($categoryIcon) . ' category-icon-small"></i>
        </a>
        <a href="' . $SEOLink . '" class="poster-link" ' . $poster_zoom . '>' . $poster_html . '</a>
    </td>

    <td class="torrent-info-cell">
        <div class="torrent-title">
            <a href="' . $SEOLink . '" class="torrent-name-link" data-tooltip="' . $zax . '">'
                . (!empty($keywords) ? highlight($e($keywords), $zax) : $zax) . '
            </a>
            <div class="torrent-actions-inline">
                ' . $d_link . '
                <span id="bookmark' . $count . '" data-tooltip="' . $e($lang->browse['title_bookmark_torrent']) . '">
                    ' . get_torrent_bookmark_state($CURUSER['id'], $tid) . '
                </span>
            </div>
        </div>
        <div class="torrent-meta">
            <span class="torrent-date"><i class="fa-regular fa-calendar me-1"></i>' . $added . '</span>
            ' . ($flags ? '<span class="torrent-flags">' . $flags . '</span>' : '') . '
        </div>
        ' . ($keywords2 !== '' ? '<div class="torrent-tags">' . $keywords2 . '</div>' : '') . '
    </td>

    <td class="torrent-stat-cell">
        <span class="br-num">' . mksize($Torrent['size']) . '</span>
    </td>

    <td class="torrent-stat-cell">
        <a href="' . $BASEURL . '/viewsnatches.php?id=' . $tid . '" class="br-num br-num--muted" data-tooltip="' . $e($lang->browse['tip_snatched_count']) . '">'
            . ts_nf($Torrent['times_completed']) . '</a>
    </td>

    <td class="torrent-stat-cell">
        <span id="seeders_' . $tid . '">
            <a href="' . $torrentPeersLink . '#seeders" class="br-peer br-peer--seed' . ($s === 0 ? ' is-zero' : '') . '" data-tooltip="' . $e($lang->browse['tip_current_seeders']) . '">
                <i class="fa-solid fa-arrow-up"></i>' . ts_nf($s) . '
            </a>
        </span>
    </td>

    <td class="torrent-stat-cell">
        <span id="leechers_' . $tid . '">
            <a href="' . $torrentPeersLink . '#leechers" class="br-peer br-peer--leech' . ($l === 0 ? ' is-zero' : '') . '" data-tooltip="' . $e($lang->browse['tip_current_leechers']) . '">
                <i class="fa-solid fa-arrow-down"></i>' . ts_nf($l) . '
            </a>
        </span>
    </td>

    <td class="torrent-uploader-cell">' . $uploader . '</td>
    ' . $moderation . '
</tr>';
        $count++;
    }
} else {
    $ListTorrents = '
    <tr class="br-empty-row">
        <td colspan="' . $colCount . '">
            <div class="st-empty">
                <div class="st-ico st-soft-muted"><i class="fa-regular fa-folder-open"></i></div>
                <div class="br-empty__title">' . $lang->browse['empty_title'] . '</div>
                <div class="br-empty__hint">' . sprintf($lang->browse['empty_hint'], '<a href="' . $BASEURL . '/browse.php">' . $lang->browse['empty_reset_link'] . '</a>') . '</div>
            </div>
        </td>
    </tr>';
}


// ── Модерация (только staff) ─────────────────────────────────────────────────
$bedit = '
<div class="st-card st-toolbar br-modbar mt-3">
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <span class="st-badge st-soft-primary" id="totalSelectedBadge">
            <i class="fa-solid fa-circle-check"></i>
            ' . sprintf($lang->browse['mod_selected'], '<span id="selectedCountDisplay" aria-live="polite">0</span>') . '
        </span>
        <span class="st-badge st-soft-muted">
            <i class="fa-solid fa-list"></i>
            ' . sprintf($lang->browse['mod_total'], '<span id="totalTorrentsCount">' . $threadcount . '</span>') . '
        </span>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-sm btn-outline-primary st-pill" onclick="ModerationModal.selectAllFiltered(this)">
            <i class="fa-solid fa-check-double me-1"></i>' . $lang->browse['btn_select_all_filtered'] . '
        </button>
        <button type="button" class="btn btn-sm btn-primary st-pill" data-bs-toggle="modal" data-bs-target="#moderationModal">
            <i class="fa-solid fa-shield-halved me-1"></i>' . $lang->browse['pane_moderation'] . '
        </button>
    </div>
</div>

<!-- Moderation Actions Modal -->
<div class="modal fade" id="moderationModal" tabindex="-1" aria-labelledby="moderationModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
    <div class="modal-content mod-modal-content shadow-lg">

      <div class="modal-header mod-modal-header">
        <h5 class="modal-title" id="moderationModalLabel">
            <i class="fa-solid fa-shield-halved me-2"></i>' . $lang->browse['pane_moderation'] . '
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="' . $e($lang->browse['btn_close']) . '"></button>
      </div>

      <div class="modal-body mod-modal-body">
        <div class="row">
            <div class="col-md-3 mod-poster-column">
                <div class="mod-poster-container" id="modPosterContainer">
                    <div class="mod-poster-placeholder" id="modPosterPlaceholder">
                        <i class="fa-solid fa-images fa-3x text-muted"></i>
                        <p class="text-muted mt-2 small">' . $lang->browse['hint_select_to_preview'] . '</p>
                    </div>
                    <div class="mod-poster-wrapper" id="modPosterWrapper" style="display:none;">
                        <img id="modPosterPreview" src="" alt="' . $e($lang->browse['alt_torrent_poster']) . '" class="mod-poster-img">
                        <div class="mod-poster-count" id="modPosterCount"></div>
                    </div>
                </div>
            </div>

            <div class="col-md-9">
                <div class="mod-selection-info alert alert-info alert-dismissible fade show" role="alert">
                    <i class="fa-solid fa-circle-info me-2"></i>
                    ' . sprintf($lang->browse['mod_torrents_selected'], '<strong id="modalSelectedCount" aria-live="polite">0</strong>') . '
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="' . $e($lang->browse['btn_close']) . '"></button>
                </div>

                <div class="mod-progress-container mb-2" id="modProgressContainer" style="display:none;">
                    <div class="d-flex justify-content-between small">
                        <span>' . sprintf($lang->browse['mod_progress'], '<strong id="selectedCount2">0</strong>', '<span id="totalCount2">0</span>') . '</span>
                        <span id="progressPercentage">0%</span>
                    </div>
                    <div class="progress" style="height:6px;border-radius:4px;">
                        <div id="selectionProgress" class="progress-bar" style="width:0%;"></div>
                    </div>
                </div>

                <div class="mod-restore-info" id="modRestoreInfo" style="display:none;">
                    <i class="fa-solid fa-clock-rotate-left me-1"></i>
                    <span id="modRestoreMessage">' . $lang->browse['mod_restored_default'] . '</span>
                    <button type="button" class="btn-close btn-close-sm float-end" id="modRestoreCloseBtn" aria-label="' . $e($lang->browse['btn_close']) . '"></button>
                </div>

                <div class="mod-summary-stats" id="modSummaryStats" style="display:none;">
                    <div class="mod-summary-stat"><i class="fa-solid fa-hard-drive"></i><span id="modSummarySize">0 B</span></div>
                    <div class="mod-summary-stat"><i class="fa-solid fa-arrow-up text-success"></i><span id="modSummarySeeders">0</span></div>
                    <div class="mod-summary-stat"><i class="fa-solid fa-arrow-down text-danger"></i><span id="modSummaryLeechers">0</span></div>
                    <div class="mod-summary-stat"><i class="fa-solid fa-folder"></i><span id="modSummaryCategories">0</span></div>
                </div>

                <div id="selectedTorrentsList" class="mod-selected-list" style="display:none;"></div>

                <label class="mod-label" for="actiontype">
                    <i class="fa-solid fa-bolt me-1"></i>' . $lang->browse['lbl_choose_action'] . '
                </label>
                <select class="form-select mod-select" name="actiontype" id="actiontype">
                    <option value="0">⚙️ ' . $lang->browse['opt_select_action'] . '</option>
                    <optgroup label="── ' . $e($lang->browse['opt_grp_torrent']) . ' ──">
                        <option value="move">📁 ' . $lang->browse['opt_act_move'] . '</option>
                        <option value="delete">🗑️ ' . $lang->browse['opt_act_delete'] . '</option>
                        <option value="sticky">📌 ' . $lang->browse['opt_act_sticky'] . '</option>
                        <option value="visible">👁️ ' . $lang->browse['opt_act_visible'] . '</option>
                        <option value="banned">🚫 ' . $lang->browse['opt_act_banned'] . '</option>
                        <option value="nuke">☢️ ' . $lang->browse['opt_act_nuke'] . '</option>
                        <option value="openclose">💬 ' . $lang->browse['opt_act_openclose'] . '</option>
                    </optgroup>
                    <optgroup label="── ' . $e($lang->browse['opt_grp_promo']) . ' ──">
                        <option value="free">🎁 ' . $lang->browse['opt_act_free'] . '</option>
                        <option value="silver">🥈 ' . $lang->browse['opt_act_silver'] . '</option>
                        <option value="doubleupload">⏫ ' . $lang->browse['opt_act_doubleupload'] . '</option>
                        <option value="thirtypercent">🟣 ' . $lang->browse['opt_act_thirtypercent'] . '</option>
                    </optgroup>
                    <optgroup label="── ' . $e($lang->browse['opt_grp_other']) . ' ──">
                        <option value="anonymous">🎭 ' . $lang->browse['opt_act_anonymous'] . '</option>
                        <option value="request">📩 ' . $lang->browse['opt_act_request'] . '</option>
                        <option value="resetrating">⭐ ' . $lang->browse['opt_act_resetrating'] . '</option>
                    </optgroup>
                </select>

                <div id="movetorrent" class="mod-move-block" style="display:none;">
                    <div class="mod-move-container">
                        <span class="mod-move-label">
                            <i class="fa-solid fa-folder-open me-1"></i>' . $lang->browse['lbl_move_to'] . '
                        </span>
                        ' . $catdropdownMove . '
                    </div>
                    <div id="modMoveCategoryWarning" class="mod-move-mismatch-warning" style="display:none;">
                        <i class="fa-solid fa-triangle-exclamation me-1"></i>
                        <span id="modMoveCategoryWarningText">' . $lang->browse['mod_mixed_categories'] . '</span>
                    </div>
                </div>

                <div id="actionInfo" class="mod-action-info" style="display:none;">
                    <div class="alert alert-warning mt-3">
                        <i class="fa-solid fa-triangle-exclamation me-2"></i>
                        <span id="actionDescription">' . $lang->browse['mod_action_default'] . '</span>
                    </div>
                </div>

                <div class="mod-hint">
                    <i class="fa-solid fa-circle-info me-1"></i>
                    <span>' . $lang->browse['hint_mod'] . '</span>
                </div>
            </div>
        </div>
      </div>

      <div class="modal-footer mod-modal-footer">
        <button type="button" class="btn btn-outline-danger btn-sm st-pill me-auto" id="clearAllSelectionsBtn">
            <i class="fa-solid fa-trash-can me-1"></i>' . $lang->browse['btn_clear_all'] . '
        </button>
        <button type="button" class="btn btn-mod-cancel" data-bs-dismiss="modal">
            <i class="fa-solid fa-xmark me-1"></i>' . $lang->browse['btn_cancel'] . '
        </button>
        <button type="button" class="btn btn-mod-apply" id="applyActionBtn">
            <i class="fa-solid fa-play me-1"></i> ' . $lang->browse['btn_apply'] . '
        </button>
      </div>

    </div>
  </div>
</div>

<!-- Confirmation modal -->
<div class="modal fade" id="modConfirmModal" tabindex="-1" aria-labelledby="modConfirmModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content mod-modal-content shadow-lg">
      <div class="modal-header mod-modal-header mod-modal-header-danger">
        <h5 class="modal-title" id="modConfirmModalLabel">
            <i class="fa-solid fa-triangle-exclamation me-2"></i>' . $lang->browse['pane_confirm'] . '
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="' . $e($lang->browse['btn_close']) . '"></button>
      </div>
      <div class="modal-body mod-modal-body">
        <p id="modConfirmMessage" class="mb-0"></p>
        <div id="modConfirmTorrentList" class="mod-selected-list mt-3" style="display:none;"></div>
      </div>
      <div class="modal-footer mod-modal-footer">
        <button type="button" class="btn btn-mod-cancel" data-bs-dismiss="modal">
            <i class="fa-solid fa-xmark me-1"></i>' . $lang->browse['btn_cancel'] . '
        </button>
        <button type="button" class="btn btn-mod-danger" id="modConfirmAcceptBtn">
            <i class="fa-solid fa-check me-1"></i>' . $lang->browse['btn_confirm'] . '
        </button>
      </div>
    </div>
  </div>
</div>

</form>

<script>
    window.browseModTotalTorrents = ' . $threadcount . ';
</script>';


// ── Карусель свежих постеров ─────────────────────────────────────────────────
$showimages = 'yes';
$i_torrent_limit = 15;

$carouselHtml = '';
if ($showimages === 'yes') {
    $carouselItems = [];
    $carouselQuery = $db->sql_query_prepared(
        "SELECT id, name, t_image FROM torrents
         WHERE t_image != '' AND visible = 'yes' AND banned = 'no'
         ORDER BY added DESC
         LIMIT ?",
        [$i_torrent_limit]
    );
    while ($carouselQuery && ($row2 = $db->fetch_array($carouselQuery))) {
        $carouselItems[] = $row2;
    }

    if ($carouselItems) {
        $dots = $slides = $thumbs = '';
        foreach ($carouselItems as $i => $row2) {
            $title = htmlspecialchars($row2['name']);
            $image = htmlspecialchars($row2['t_image']);
            $first = ($i === 0);

            $dots .= '<button type="button" data-bs-target="#cachedTorrentCarousel" data-bs-slide-to="' . $i . '"'
                . ($first ? ' class="active" aria-current="true"' : '')
                . ' aria-label="' . $e(sprintf($lang->browse['lbl_slide'], $i + 1)) . '"></button>';

            $slides .= '<div class="carousel-item' . ($first ? ' active' : '') . '">'
                . '<a href="' . get_torrent_link($row2['id']) . '"><img src="' . $image . '" class="d-block w-100 br-carousel__img" alt="' . $title . '" loading="lazy"></a>'
                . '<div class="carousel-caption d-none d-md-block"><h5 class="br-carousel__title">' . $title . '</h5></div>'
                . '</div>';

            // нативный data-bs-slide-to вместо инлайнового onclick
            $thumbs .= '<button type="button" class="br-thumb" data-bs-target="#cachedTorrentCarousel" data-bs-slide-to="' . $i . '"'
                . ' aria-label="' . $e(sprintf($lang->browse['lbl_thumb'], $i + 1)) . '">'
                . '<img src="' . $image . '" alt="" loading="lazy"></button>';
        }

        $carouselHtml = '
<section class="st-card br-carousel mb-3">
    <div id="cachedTorrentCarousel" class="carousel slide" data-bs-ride="carousel" data-bs-interval="4000">
        <div class="carousel-indicators">' . $dots . '</div>
        <div class="carousel-inner">' . $slides . '</div>
        <button class="carousel-control-prev" type="button" data-bs-target="#cachedTorrentCarousel" data-bs-slide="prev">
            <span class="carousel-control-prev-icon" aria-hidden="true"></span>
            <span class="visually-hidden">' . $e($lang->browse['lbl_prev']) . '</span>
        </button>
        <button class="carousel-control-next" type="button" data-bs-target="#cachedTorrentCarousel" data-bs-slide="next">
            <span class="carousel-control-next-icon" aria-hidden="true"></span>
            <span class="visually-hidden">' . $e($lang->browse['lbl_next']) . '</span>
        </button>
    </div>
    <div class="br-thumbs">' . $thumbs . '</div>
</section>';
    }
}


// ── Шапка + KPI ──────────────────────────────────────────────────────────────
$headMeta = '<span><i class="fa-solid fa-filter"></i>' . sprintf($lang->browse['res_found'], '<strong>' . ts_nf($threadcount) . '</strong>') . '</span>'
    . ($category ? '<span><i class="fa-solid fa-folder"></i>' . $e($catName) . '</span>' : '')
    . ($search_type !== '' && $search_type !== 't_both' && $keywords !== '' ? '<span><i class="fa-solid fa-magnifying-glass"></i>' . sprintf($lang->browse['res_by'], $searchTypeLabel) . '</span>' : '');

$header = '
<header class="st-card st-head mb-3">
    <div class="st-head__icon st-soft-primary"><i class="fa-solid fa-compass"></i></div>
    <div class="flex-grow-1 min-w-0">
        <h1 class="st-title">' . $lang->browse['btitle'] . '</h1>
        <div class="st-head__meta">' . $headMeta . '</div>
    </div>
    <div class="br-head__actions">
        <a href="' . $BASEURL . '/getrss.php?' . htmlspecialchars(http_build_query($_GET), ENT_QUOTES) . '" class="btn btn-outline-warning st-pill" title="' . $e(strip_tags($lang->browse['btn_rss'])) . '">
            <i class="fa-solid fa-rss"></i><span class="br-hide-sm ms-1">' . $lang->browse['btn_rss'] . '</span>
        </a>
        <a href="' . $BASEURL . '/upload.php" class="btn btn-primary st-pill">
            <i class="fa-solid fa-plus"></i><span class="br-hide-sm ms-1">' . $lang->browse['newtorrent'] . '</span>
        </a>
    </div>
</header>';

// Плитки по текущей выборке - числа из той же сводки, что и счётчик (один запрос)
$tiles = [
    // ряд 1: состав выборки
    ['fa-layer-group',      'st-soft-primary', $smartStats['total'],     $lang->browse['lbl_kpi_total'] ?? 'Torrents found', null],
    ['fa-heart-pulse',      'st-soft-success', $smartStats['active'],    $lang->browse['qf_active'],                         ['health' => 'seeded']],
    ['fa-skull-crossbones', 'st-soft-danger',  $smartStats['dead'],      $lang->browse['flt_no_seeders'],                    ['no_seeders' => '1']],
    ['fa-gift',             'st-soft-warning', $smartStats['freeleech'], $lang->browse['lbl_kpi_free'] ?? 'Free Leech',      ['freeleech_only' => '1']],
    // ряд 2: свежесть и размер
    ['fa-bolt',             'st-soft-primary', $smartStats['new_today'], $lang->browse['qf_added_today'],                    ['daysprune' => '1']],
    ['fa-clock',            'st-soft-info',    $smartStats['last_7d'],   $lang->browse['opt_days_7'],                        ['daysprune' => '7']],
    ['fa-calendar-days',    'st-soft-success',  $smartStats['last_30d'],  $lang->browse['opt_days_30'],                       ['daysprune' => '30']],
    ['fa-database',         'st-soft-warning', $smartStats['big_size'],  sprintf($lang->browse['qf_size_plus'], 5),          ['size_min' => '5368709120']],
];
$kpis = '<div class="br-kpis mb-3">';
foreach ($tiles as [$icon, $soft, $val, $lbl, $preset]) {
    // плитка = ссылка на пресет; активный пресет подсвечен
    $tag = $preset !== null ? 'a' : 'div';
    $on  = $preset !== null && $smartPresetActive($preset);
    $kpis .= '<' . $tag . ($preset !== null ? ' href="' . $smartPreset($preset) . '"' : '')
        . ' class="st-kpi st-kpi--muted' . ($on ? ' is-active' : '') . '"' . ($on ? ' aria-current="true"' : '') . '>'
        . '<span class="st-ico ' . $soft . '"><i class="fa-solid ' . $icon . '"></i></span>'
        . '<div class="min-w-0"><div class="st-kpi__val">' . ts_nf($val) . '</div><div class="st-kpi__lbl">' . $lbl . '</div></div>'
        . '<i class="fa-solid ' . $icon . ' st-kpi__bg" aria-hidden="true"></i>'
        . '</' . $tag . '>';
}
$kpis .= '</div>';


// ── Таблица результатов ──────────────────────────────────────────────────────
$table = '
<!-- Poster Zoom Overlay (один раз на страницу) -->
<div class="poster-zoom-overlay" id="posterZoomOverlay">
    <img src="" alt="' . $e($lang->browse['alt_poster_preview']) . '" class="poster-zoom-img" id="posterZoomImg">
</div>

' . $modFormOpen . '
<section class="st-card br-results" id="listtorrents">
    <div class="st-toolbar br-results__bar">
        <div class="br-results__count">
            <i class="fa-solid fa-list-ul"></i>' . sprintf($lang->browse['res_found'], '<strong>' . ts_nf($threadcount) . '</strong>') . '
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="st-pager">' . $multipage . '</div>
            <div class="br-view" role="group">
                <button type="button" class="br-view__btn is-active" id="smartViewTable" aria-pressed="true" title="' . $e($lang->browse['btn_view_table'] ?? 'Table') . '">
                    <i class="fa-solid fa-table-list"></i><span class="br-hide-sm">' . $e($lang->browse['btn_view_table'] ?? 'Table') . '</span>
                </button>
                <button type="button" class="br-view__btn" id="smartViewCards" aria-pressed="false" title="' . $e($lang->browse['btn_view_cards'] ?? 'Cards') . '">
                    <i class="fa-solid fa-grip"></i><span class="br-hide-sm">' . $e($lang->browse['btn_view_cards'] ?? 'Cards') . '</span>
                </button>
            </div>
        </div>
    </div>

    <div id="smartTorrentCards" class="br-cards" hidden aria-live="polite"></div>

    <div id="smartTorrentTableWrap" class="table-responsive">
        <table class="table br-table">
            <thead>
                <tr>
                    <th class="br-col-type"><i class="fa-solid fa-tag"></i>' . $lang->browse['type'] . '</th>
                    <th>' . render_sort_header($lang->browse['t_name'], 'name', $page_url, $sortBy, $sortDir) . '</th>
                    <th class="text-center">' . render_sort_header($lang->browse['sortby6'], 'size', $page_url, $sortBy, $sortDir) . '</th>
                    <th class="text-center">' . render_sort_header($lang->browse['sortby7'], 'snatched', $page_url, $sortBy, $sortDir) . '</th>
                    <th class="text-center">' . render_sort_header($lang->browse['sortby4'], 'seeders', $page_url, $sortBy, $sortDir) . '</th>
                    <th class="text-center">' . render_sort_header($lang->browse['sortby5'], 'leechers', $page_url, $sortBy, $sortDir) . '</th>
                    <th>' . $lang->browse['sortby8'] . '</th>
                    ' . ($is_mod ? '
                    <th class="text-center br-col-mod">
                        <div class="form-check form-switch d-inline-block m-0" title="' . $e($lang->browse['tip_select_all_page']) . '">
                            <input class="form-check-input" type="checkbox" id="checkAllSwitchVisible" role="switch"
                                   aria-label="' . $e($lang->browse['tip_select_all_page']) . '" />
                        </div>
                    </th>' : '') . '
                </tr>
            </thead>
            <tbody>
                ' . $ListTorrents . '
            </tbody>
        </table>
    </div>

    ' . ($threadcount > $perpage ? '<div class="st-toolbar st-toolbar--bottom"><div class="st-pager">' . $multipage . '</div></div>' : '') . '
</section>
' . ($is_mod ? $bedit : '');


// ── Вывод ────────────────────────────────────────────────────────────────────
stdhead($lang->browse['btitle']);

$css = static fn(string $file, int $ver): string =>
    '<link rel="stylesheet" href="' . $GLOBALS['BASEURL'] . '/include/templates/default/style/' . $file . '?ver=' . $ver . '">';

echo $css('st-ui.css', 7);
echo $css('browse.css', 3);
echo $css('autocomplete.css', 1);
echo $css('sweetalert2.min.css', 1);
echo '<link rel="stylesheet" href="' . $BASEURL . '/admin/templates/airbnb.css">';
if ($is_mod) {
    echo $css('moderation-modal.css', 2);
    echo $css('browse-moderation.css', 2);
}

echo '<script src="' . $BASEURL . '/scripts/sweetalert2.min.js"></script>';
echo '<script src="' . $BASEURL . '/scripts/swal-notify.js?ver=2"></script>';
echo '<script src="' . $BASEURL . '/scripts/bookmark.js?ver=7"></script>';
echo '<script src="' . $BASEURL . '/scripts/popover.js"></script>';
echo '<script src="' . $BASEURL . '/admin/scripts/flatpickr.js"></script>';

// JS-строки: ключи js_* из ланга -> AGS_LANG без префикса
$agsJsLang = [];
foreach ($lang->browse as $agsKey => $agsVal) {
    if (str_starts_with((string)$agsKey, 'js_')) {
        $agsJsLang[substr((string)$agsKey, 3)] = preg_replace('/%(\d+)\$s/', '{$1}', (string)$agsVal);
    }
}
// Ключи js_bm_* для bookmark.js (лежат в ланге details) -> AGS_LANG без префикса js_
ags_bookmark_lang();
foreach ($lang->details ?? [] as $agsKey => $agsVal) {
    if (str_starts_with((string)$agsKey, 'js_bm_')) {
        $agsJsLang[substr((string)$agsKey, 3)] = preg_replace('/%(\d+)\$s/', '{$1}', (string)$agsVal);
    }
}
echo '<script>const AGS_LANG = ' . json_encode($agsJsLang, $agsJsonFlags) . ';</script>';

// Состояние для browse.js: есть ли активные фильтры (запоминание фильтра)
// и сообщения модерации после редиректа (тосты).
$pageData = ' data-has-filters="' . (!empty($activeFilters) ? '1' : '0') . '"'
    . (isset($_GET['mod_success']) ? ' data-toast-ok="' . htmlspecialchars((string)$_GET['mod_success'], ENT_QUOTES) . '"' : '')
    . (isset($_GET['mod_error'])   ? ' data-toast-err="' . htmlspecialchars((string)$_GET['mod_error'], ENT_QUOTES) . '"' : '');

echo '
<div class="container-md st-page br-page"' . $pageData . '>
    <div id="brRestoreSlot"></div>
    ' . $___notice . '
    ' . $header . '
    ' . $kpis . '
    ' . $carouselHtml . '
    ' . $categories . '
    ' . $smartBrowseHtml . '
    ' . $SearchTorrent . '
    ' . $table . '
</div>';

echo '<script src="' . $BASEURL . '/scripts/browse.js?ver=3"></script>';
if ($is_mod) {
    echo '<script src="' . $BASEURL . '/scripts/browse-moderation.js?ver=2"></script>';
}

stdfoot();
