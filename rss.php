<?php


declare(strict_types=1);



function rfc822(int $date, string $timezone): string
{
    // Время сдвигаем на пояс и пишем его как +0100: раньше было время UTC и просто «1», программы такую дату не понимают
    $offset = (int)round((float)$timezone * 60);
    return gmdate('D, d M Y H:i:s', $date + $offset * 60)
        . sprintf(' %s%02d%02d', $offset < 0 ? '-' : '+', intdiv(abs($offset), 60), abs($offset) % 60);
}

function geturl(): string
{
    // Адрес сайта из настроек: раньше брался заголовок Host, который присылает клиент
    global $BASEURL;
    return rtrim((string)$BASEURL, '/');
}

/** Текст для XML: управляющие символы из описаний делали всю ленту нечитаемой */
function rss_x(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
}

function printrss(string $timezone, int $showrows, string $feedtype, array $filters): void
{
    global $SITENAME, $BASEURL, $SITEEMAIL, $charset, $lang;
    
    $dreamerURL = geturl();
    $L = $lang->getrss;
    $locale = $L['rss_lang'];
    $desc = sprintf($L['rss_desc'], $SITENAME);
    $title = sprintf($L['rss_title'], $SITENAME);
    $copyright = 'Copyright © ' . date('Y') . ' ' . $SITENAME;
    $webmaster = $SITEEMAIL;
    $ttl = 20;
    
    $allowed_timezones = [
        '-12', '-11', '-10', '-9', '-8', '-7', '-6', '-5', '-4', '-3.5', '-3', 
        '-2', '-1', '0', '1', '2', '3', '3.5', '4', '4.5', '5', '5.5', '6', 
        '7', '8', '9', '9.5', '10', '11', '12'
    ];
    
    if (!in_array($timezone, $allowed_timezones, true)) {
        $timezone = '1';
    }

    header('Content-Type: text/xml; charset=' . $charset);
    header('X-Content-Type-Options: nosniff');
    
    echo '<?xml version="1.0" encoding="' . $charset . '"?>' . "\n";
    echo '<rss version="2.0">' . "\n";
    echo '  <channel>' . "\n";
    echo '    <title>' . htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, $charset) . '</title>' . "\n";
    echo '    <link>' . htmlspecialchars($dreamerURL, ENT_XML1 | ENT_QUOTES, $charset) . '</link>' . "\n";
    echo '    <description>' . rss_x($desc) . '</description>' . "\n";
    echo '    <language>' . htmlspecialchars($locale, ENT_XML1 | ENT_QUOTES, $charset) . '</language>' . "\n";
    
    // Image element
    $imageUrl = '/pic/rss_logo.png';
    echo '    <image>' . "\n";
    echo '      <title>' . htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, $charset) . '</title>' . "\n";
    echo '      <url>' . htmlspecialchars($dreamerURL . $imageUrl, ENT_XML1 | ENT_QUOTES, $charset) . '</url>' . "\n";
    echo '      <link>' . htmlspecialchars($dreamerURL, ENT_XML1 | ENT_QUOTES, $charset) . '</link>' . "\n";
    echo '      <width>100</width>' . "\n";
    echo '      <height>30</height>' . "\n";
    echo '      <description>' . htmlspecialchars($title, ENT_XML1 | ENT_QUOTES, $charset) . '</description>' . "\n";
    echo '    </image>' . "\n";
    
    echo '    <copyright>' . htmlspecialchars($copyright, ENT_XML1 | ENT_QUOTES, $charset) . '</copyright>' . "\n";
    echo '    <webMaster>' . htmlspecialchars($webmaster, ENT_XML1 | ENT_QUOTES, $charset) . '</webMaster>' . "\n";
    echo '    <lastBuildDate>' . htmlspecialchars(rfc822(TIMENOW, $timezone), ENT_XML1 | ENT_QUOTES, $charset) . '</lastBuildDate>' . "\n";
    echo '    <ttl>' . (int)$ttl . '</ttl>' . "\n";
    echo '    <generator>' . rss_x($SITENAME . ' RSS') . '</generator>' . "\n";
    
    printitems($timezone, $showrows, $feedtype, $filters);
    
    echo '  </channel>' . "\n";
    echo '</rss>';
}

function printitems(string $timezone, int $showrows, string $feedtype, array $filters): void
{
    global $SITENAME, $BASEURL, $SITEEMAIL, $secret_key, $db, $parser_options, $parser, $lang;

    $L = $lang->getrss;
    
    $rowCount = 0;
    
    [$whereClause, $whereParams] = rss_where($filters);

    $sql = "SELECT 
                torrents.seeders, 
                torrents.leechers, 
                torrents.filename, 
                torrents.name, 
                torrents.owner, 
                torrents.descr, 
                torrents.size, 
                torrents.added, 
                torrents.times_completed, 
                torrents.id, 
                torrents.anonymous, 
                categories.name AS cat_name 
            FROM torrents 
            LEFT JOIN categories ON torrents.category = categories.id 
            WHERE $whereClause 
            ORDER BY torrents.added DESC 
            LIMIT ?";

    $getarticles = $db->sql_query_prepared($sql, [...$whereParams, $showrows]);
    
    if ($getarticles && $db->num_rows($getarticles) > 0) {
        while (($article = $db->fetch_array($getarticles)) && $rowCount < $showrows) {
            $name = rss_x(strip_tags($article['name'] ?? ''));
            $parsedDescription = $parser->parse_message($article['descr'] ?? '', $parser_options);
            
            $category = rss_x($article['cat_name'] ?? $L['rss_nocat']);

            $content = $L['rss_name'] . ': ' . $name . 
                      ' / ' . $L['rss_cat'] . ': ' . $category . 
                      ' / ' . $L['rss_seed'] . ': ' . (int)($article['seeders'] ?? 0) . 
                      ' / ' . $L['rss_leech'] . ': ' . (int)($article['leechers'] ?? 0) . 
                      ' / ' . $L['rss_size'] . ': ' . mksize($article['size'] ?? 0) . 
                      ' / ' . $L['rss_snatched'] . ': ' . (int)($article['times_completed'] ?? 0) . 
                      '<br /><br />' . $parsedDescription;

            // Здесь обычный «&»: экранируется один раз ниже, при выводе. С «&amp;» здесь ссылка в ленте была нерабочей
            $page = $BASEURL . '/details.php?id=' . (int)($article['id'] ?? 0);
            if ($feedtype === 'details') {
                $link = $page;
            } else {
                $link = $BASEURL . '/download.php?type=rss&secret_key=' . $secret_key . '&id=' . (int)($article['id'] ?? 0);
            }

            // Handle anonymous owners
            if (($article['anonymous'] ?? '') === 'yes') {
                $owner = $L['rss_anon'];
            } else {
                $owner = $BASEURL . '/member.php?action=profile&id=' . (int)($article['owner'] ?? 0);
            }

            $added = rfc822((int)($article['added'] ?? TIMENOW), $timezone);

            echo '    <item>' . "\n";
            echo '      <title>' . $name . '</title>' . "\n";
            echo '      <description>' . rss_x($content) . '</description>' . "\n";
            echo '      <link>' . rss_x($link) . '</link>' . "\n";
            if ($feedtype === 'download') {
                // По enclosure торрент-клиенты берут .torrent и размер раздачи
                echo '      <enclosure url="' . rss_x($link) . '" length="' . (int)($article['size'] ?? 0) . '" type="application/x-bittorrent" />' . "\n";
            }
            echo '      <author>' . rss_x($owner) . '</author>' . "\n";
            echo '      <category>' . $category . '</category>' . "\n";
            echo '      <pubDate>' . $added . '</pubDate>' . "\n";
            // Метка раздачи без passkey: иначе после его смены клиент считал бы всю ленту новой
            echo '      <guid isPermaLink="true">' . rss_x($page) . '</guid>' . "\n";
            echo '    </item>' . "\n";
            
            $rowCount++;
        }
    }
}

// Main execution
require_once 'global.php';
require_once INC_PATH . '/class_parser.php';
require_once INC_PATH . '/functions_rss.php';

$parser = new postParser();

$parser_options = [
    "allow_html" => 1,
    "allow_mycode" => 1,
    "allow_smilies" => 1,
    "allow_imgcode" => 1,
    "allow_videocode" => 1,
];

define('R_VERSION', 'v1.8');

// Validate secret key
$secret_key = rss_param($_GET, 'secret_key');
if (empty($secret_key) || strlen($secret_key) !== 32 || !ctype_xdigit($secret_key)) {
    http_response_code(401);
    exit('Invalid RSS key');
}

// Validate user
$query = $db->sql_query_prepared('SELECT ustatus, enabled, usergroup FROM users WHERE passkey = ?', [$secret_key]);
if (!$query || $db->num_rows($query) === 0) {
    http_response_code(403);
    exit('Access denied');
}

$user_account = $db->fetch_array($query);
$user_group = usergroup_permissions((int)($user_account['usergroup'] ?? 0));
if (($user_account['enabled'] ?? '') !== 'yes' || ($user_account['ustatus'] ?? '') !== 'confirmed' || (int)($user_group['isbannedgroup'] ?? 0) === 1) {
    http_response_code(403);
    exit('Account not active');
}

// Get and validate parameters
$filters  = rss_filters($_GET);

// Язык подписей из ссылки; в старых ссылках его нет — тогда язык сайта по умолчанию
$feed_lang = rss_param($_GET, 'lang');
if ($feed_lang !== '' && $lang->language_exists($feed_lang)) {
    $lang->set_language($feed_lang);
}
$lang->load('getrss');

$feedtype = in_array($_GET['feedtype'] ?? '', ['details', 'download'], true) 
    ? $_GET['feedtype'] 
    : 'details';
    
$timezone = rss_param($_GET, 'timezone', '1');
$allowed_showrows = ['5', '10', '20', '30', '40', '50'];
$showrows = in_array($_GET['showrows'] ?? '', $allowed_showrows, true) 
    ? (int)$_GET['showrows'] 
    : 10;

// Generate RSS
printrss($timezone, $showrows, $feedtype, $filters);
?>
