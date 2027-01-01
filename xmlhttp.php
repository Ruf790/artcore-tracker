<?php
declare(strict_types=1);



/**
 * XML HTTP Requests handler with stripped down core for faster response times.
 */
define("IN_ARTCORE", 1);
define("NO_ONLINE", 1);
define("SCRIPTNAME", "xmlhttp.php");


define ('IN_TRACKER', true);
define ('APP_INITIALIZED', true);
define ('TIMENOW', time ());

/** Two comments in a row by the same user are merged only within this time (seconds) */
define('COMMENT_MERGE_SECONDS', 15 * 60);

  
define ('TSDIR', dirname (__FILE__));
define ('INC_PATH', TSDIR . '/include');

require_once INC_PATH . '/error_handler.php';
require_once INC_PATH.'/init.php';

$shutdown_queries = $shutdown_functions = array();

// Load some of the stock caches we'll be using.
$groupscache = $cache->read("usergroups");

if(!is_array($groupscache))
{
	$cache->update_usergroups();
	$groupscache = $cache->read("usergroups");
}

// Send no cache headers
header("Expires: Sat, 1 Jan 2000 01:00:00 GMT");
header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
header("Cache-Control: no-cache, must-revalidate");
header("Pragma: no-cache");

// Create the session
require_once INC_PATH."/class_session.php";
$session = new session;
$session->init();
enforce_account_status();


require_once INC_PATH . '/flood_check.php';


global $artcore;


define('FORUM_ACTIVE', true);
define('FORUM_SECURE', true);
require_once INC_PATH . '/functions_forum.php';


require_once INC_PATH . '/datahandler.php';



if (function_exists('mb_internal_encoding') && !empty($charset)) {
    @mb_internal_encoding($charset);
}

$charset = $charset ?: "UTF-8";

if (!function_exists('ags_fmt')) {
    /**
     * Substitute {1}, {2}... placeholders in a language string.
     * Order of words differs between languages, so we avoid sprintf's positional "%s".
     */
    function ags_fmt(string $str, string|int|float ...$args): string
    {
        $map = [];
        foreach ($args as $i => $arg) {
            $map['{' . ($i + 1) . '}'] = (string)$arg;
        }
        return strtr($str, $map);
    }
}

$lang->load("xmlhttp");

$closed_bypass = ["refresh_captcha", "validate_captcha"];
$artcore->input['action'] = $artcore->get_input('action');

$is_mod = is_mod($artcore->usergroup);





// Main action router
handleXmlHttpAction();


/**
 * Main XML HTTP action router
 */
function handleXmlHttpAction(): void
{
    global $artcore;

    match ($artcore->input['action']) {
        'get_users' => handleGetUsers(),
        'user_card' => handleUserCard(),
        'thread_preview' => handleThreadPreview(),
        'post_bookmark' => handlePostBookmark(),
        'get_multiquoted' => handleGetMultiquoted(),
        'edit_post' => handleEditPost(),
        'edit_subject' => handleEditSubject(),
        'complex_password' => handleComplexPassword(),
        'username_availability' => handleUsernameAvailability(),
        'email_availability' => handleEmailAvailability(),
        'search_torrents' => handleSearchTorrents(),
        'get_torrents_by_ids' => handleGetTorrentsByIds(),
        'select_all_filtered' => handleSelectAllFiltered(),
        'quick_comment' => handleQuickComment(),
        'rate_torrent' => handleRateTorrent(),
        'rate_thread' => handleRateThread(),
        'similar_threads' => handleSimilarThreads(),
        'get_thread_info' => handleGetThreadInfo(),

        // AJAX chat: handlers live in include/functions_chat.php, loaded only for these actions
        'chat_fetch', 'chat_send', 'chat_edit', 'chat_delete', 'chat_ban', 'chat_unban', 'chat_bans',
        'chat_history', 'chat_online', 'chat_pin',
        'chat_dm_list', 'chat_dm_user', 'chat_dm_prefs', 'chat_dm_block', 'chat_report', 'chat_react' => handleChat($artcore->input['action']),

        // Smilie reactions on torrent comments (include/functions_reactions.php); the chat uses chat_react
        'react' => handleReact(),

        default => handleUnknownAction()
    };
}



function get_torrent(int $tid, bool $recache = false): array|false
{
    global $db;
    static $thread_cache = [];

    if (isset($thread_cache[$tid]) && !$recache) {
        return $thread_cache[$tid];
    }

    $query = $db->sql_query_prepared("SELECT * FROM torrents WHERE id = ?", [$tid]);
    $thread = $query ? $db->fetch_array($query) : null;

    if ($thread) {
        $thread_cache[$tid] = $thread;
        return $thread;
    }

    $thread_cache[$tid] = false;
    return false;
}




/**
 * Show message helper function
 */
function show_msg(string $message = '', bool $error = true, string $color = 'red', bool $strong = true, string $extra = '', string $extra2 = ''): void
{
    global $shoutboxcharset;
    
    header('Expires: Sat, 1 Jan 2000 01:00:00 GMT');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . 'GMT');
    header('Cache-Control: no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Content-type: text/html; charset=' . $shoutboxcharset);
    
    if ($error) {
        exit('<error>' . $message . '</error>');
    }

    exit($extra . (!empty($color) ? '<font color="' . $color . '">' : '') . ($strong ? '<strong>' : '') . $message . ($strong ? '</strong>' : '') . (!empty($color) ? '</font>' : '') . $extra2);
}

/**
 * Check if comments are allowed for torrent
 */
function allowcomments(int $torrentid = 0): bool
{
    global $is_mod, $db;

    $sql = "SELECT allowcomments FROM torrents WHERE id = ?";
    $params = [$torrentid];

    $query = $db->sql_query_prepared($sql, $params);

    if (!$db->num_rows($query)) {
        return false;
    }

    $result = $db->fetch_array($query);
    $allowcomments = $result['allowcomments'];

    return !($allowcomments != "yes" && !$is_mod);
}





function handleRateTorrent(): void
{
    global $db, $artcore, $charset, $kpsrate;

    header("Content-Type: application/json; charset={$charset}");

    if ((int)($artcore->user['id'] ?? 0) <= 0) {
        echo json_encode(['success' => false]);
        exit;
    }

    global $lang;
    if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        echo json_encode(['success' => false, 'error' => $lang->xmlhttp['err_invalid_post_code']]);
        exit;
    }

    $torrent_id = (int)($_POST['torrent_id'] ?? 0);
    $rating     = max(1, min(10, (int)($_POST['rating'] ?? 0)));

    if (!$torrent_id || !$rating) {
        echo json_encode(['success' => false]);
        exit;
    }

    // The torrent must exist (otherwise a rating row could be created for any id); owner/name for the bell
    $tq = $db->sql_query_prepared("SELECT owner, name FROM torrents WHERE id = ?", [$torrent_id]);
    $torrent = $tq ? $db->fetch_array($tq) : null;
    if (!$torrent) {
        echo json_encode(['success' => false]);
        exit;
    }

    // Оценка и бонус - одной операцией. Строка пользователя держится до конца:
    // из нескольких быстрых кликов бонус получит только первый.
    $isNew = $db->transaction(function () use ($db, $artcore, $torrent_id, $rating, $kpsrate): int {
        $uid = (int)$artcore->user['id'];
        $db->sql_query_prepared("SELECT id FROM users WHERE id = ? FOR UPDATE", [$uid]);

        $eq    = $db->sql_query_prepared("SELECT 1 FROM torrent_ratings WHERE torrent_id = ? AND user_id = ? LIMIT 1", [$torrent_id, $uid]);
        $isNew = !($eq && $db->num_rows($eq));

        $db->sql_query_prepared(
            "INSERT INTO torrent_ratings (torrent_id, user_id, rating, added) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE rating = ?, added = ?",
            [$torrent_id, $uid, $rating, TIMENOW, $rating, TIMENOW]
        );
        // Bonus only for a new rating, not for changing it
        if ($isNew) {
            kps('+', $kpsrate, $uid, "Rated torrent #{$torrent_id} ({$rating}/10)", $torrent_id);
        }
        return $isNew ? 1 : 0; // не false: false означает откат
    });

    if ($isNew) {
        // Bell for the torrent's owner (grouped per torrent: "X and 3 more rated…"; skips rating your own).
        // The rating is already saved: a notify error must not break the JSON answer
        try {
            require_once INC_PATH . '/functions_notify.php';
            notify((int)$torrent['owner'], 'rating', (int)$artcore->user['id'], $torrent_id,
                [(string)$torrent['name'], $rating . '/10'], get_torrent_link($torrent_id));
        } catch (\Throwable $e) {
            error_log('notify (rating): ' . $e->getMessage());
        }
    }

    $q = $db->sql_query_prepared("SELECT ROUND(AVG(rating),1) AS avg, COUNT(id) AS cnt FROM torrent_ratings WHERE torrent_id = ?", [$torrent_id]);
    $row = $q ? $db->fetch_array($q) : null;

    echo json_encode([
        'success' => true,
        'avg'     => (float)($row['avg'] ?? 0),
        'count'   => (int)($row['cnt'] ?? 0),
    ]);
    exit;
}




/** "New thread": threads with a similar subject, while it is being typed (scripts/similar_threads.js) */
function handleSimilarThreads(): void
{
    global $artcore, $lang, $charset;

    xmlhttp_require_login();
    require_once INC_PATH . '/functions_similar.php';
    $lang->load('showthread');

    $threads = [];
    foreach (similar_threads(my_substr($artcore->get_input('subject'), 0, 120), 0, 5, 0.6) as $t) {
        $threads[] = [
            'url'     => htmlspecialchars_decode(get_thread_link((int)$t['tid'])),
            'subject' => (string)$t['subject'],
            'info'    => get_forum((int)$t['fid'])['name'] . ' · ' . $lang->showthread['replies'] . ': ' . (int)$t['replies'],
        ];
    }
    header("Content-type: application/json; charset={$charset}");
    echo json_encode(['threads' => $threads], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function handleRateThread(): void
{
    global $db, $artcore, $charset, $kpsrate, $lang;

    header("Content-Type: application/json; charset={$charset}");

    if ((int)($artcore->user['id'] ?? 0) <= 0) {
        echo json_encode(['success' => false, 'error' => $lang->xmlhttp['err_not_logged_in']]);
        exit;
    }

    if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        echo json_encode(['success' => false, 'error' => $lang->xmlhttp['err_invalid_post_code']]);
        exit;
    }

    $tid    = (int)($_POST['tid'] ?? 0);
    $rating = max(1, min(10, (int)($_POST['rating'] ?? 0)));

    if (!$tid || !$rating) {
        echo json_encode(['success' => false, 'error' => $lang->xmlhttp['err_invalid_parameters']]);
        exit;
    }

    // The thread must exist (otherwise a rating row could be created for any tid)
    $tq = $db->sql_query_prepared("SELECT tid FROM threads WHERE tid = ? AND visible = 1", [$tid]);
    if (!$tq || !$db->num_rows($tq)) {
        echo json_encode(['success' => false, 'error' => $lang->xmlhttp['err_invalid_parameters']]);
        exit;
    }

    // Оценка, бонус и средний балл темы - одной операцией
    [$avg, $count] = $db->transaction(function () use ($db, $artcore, $tid, $rating, $kpsrate): array {
        $uid = (int)$artcore->user['id'];
        // Тема: два голоса сразу не посчитают средний балл друг без друга.
        // Пользователь: из нескольких быстрых кликов бонус получит только первый.
        $db->sql_query_prepared("SELECT tid FROM threads WHERE tid = ? FOR UPDATE", [$tid]);
        $db->sql_query_prepared("SELECT id FROM users WHERE id = ? FOR UPDATE", [$uid]);

        $eq    = $db->sql_query_prepared("SELECT 1 FROM threadratings WHERE tid = ? AND user_id = ? LIMIT 1", [$tid, $uid]);
        $isNew = !($eq && $db->num_rows($eq));

        // Insert or update user's rating
        $db->sql_query_prepared(
            "INSERT INTO threadratings (tid, user_id, rating, added) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE rating = ?, added = ?",
            [$tid, $uid, $rating, TIMENOW, $rating, TIMENOW]
        );
        // Bonus only for a new rating, not for changing it
        if ($isNew) {
            kps('+', $kpsrate, $uid, "Rated forum thread #{$tid} ({$rating}/10)", $tid);
        }

        // Recalculate avg and count
        $q = $db->sql_query_prepared(
            "SELECT ROUND(AVG(rating), 1) AS avg, COUNT(id) AS cnt FROM threadratings WHERE tid = ?",
            [$tid]
        );
        $row   = $q ? $db->fetch_array($q) : null;
        $avg   = (float)($row['avg'] ?? 0);
        $count = (int)($row['cnt'] ?? 0);

        // Update threads table cache
        $db->sql_query_prepared(
            "UPDATE threads SET numratings = ?, totalratings = ? WHERE tid = ?",
            [$count, (int)round($avg * $count), $tid]
        );
        return [$avg, $count];
    });

    echo json_encode([
        'success' => true,
        'avg'     => $avg,
        'count'   => $count,
    ]);
    exit;
}




/**
 * Handle get_thread_info action - реальные данные о треде-назначении
 * для превью на странице Move Posts (заменяет старую JS-заглушку
 * с моковыми/случайными данными - simulateThreadInfoFetch()).
 */
function handleGetThreadInfo(): void
{
    global $artcore, $db, $charset, $lang;

    header("Content-Type: application/json; charset={$charset}");

    $tid = $artcore->get_input('tid', ArtCore::INPUT_INT);

    if (!$tid || !is_valid_id($tid)) {
        echo json_encode(['success' => false, 'errors' => [$lang->xmlhttp['err_invalid_thread_id']]]);
        exit;
    }

    $query = $db->sql_query_prepared("
        SELECT t.tid, t.subject, t.username, t.replies, t.lastpost, t.fid, t.visible,
               f.name AS forum_name
        FROM threads t
        LEFT JOIN forums f ON (f.fid = t.fid)
        WHERE t.tid = ?
    ", [$tid]);

    $thread = $query ? $db->fetch_array($query) : null;

    if (!$thread || (int)$thread['visible'] !== 1) {
        echo json_encode(['success' => false, 'errors' => [$lang->xmlhttp['err_thread_not_found']]]);
        exit;
    }

    $forum_perms = forum_permissions($thread['fid']);
    if (empty($forum_perms['canview'])) {
        echo json_encode(['success' => false, 'errors' => [$lang->xmlhttp['err_thread_no_view_permission']]]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'title'    => htmlspecialchars_uni($thread['subject']),
        'author'   => $thread['username'] !== '' ? htmlspecialchars_uni($thread['username']) : $lang->xmlhttp['lbl_guest'],
        'posts'    => (int)$thread['replies'] + 1,
        'lastpost' => $thread['lastpost'] ? my_datee('relative', (int)$thread['lastpost']) : '-',
        'forum'    => htmlspecialchars_uni($thread['forum_name'] ?? $lang->xmlhttp['lbl_unknown']),
    ]);
    exit;
}










/**
 * Handle get_users action
 */
function handleGetUsers(): void
{
    global $artcore, $db, $charset;

    // Guests don't need the user list (PM / mention autocomplete) — it would let them collect every username
    xmlhttp_require_login();

    $artcore->input['query'] = ltrim($artcore->get_input('query'));
    $search_type = $artcore->get_input('search_type', ArtCore::INPUT_INT);

    if (my_strlen($artcore->input['query']) < 2) {
        exit;
    }

    $limit = $artcore->get_input('getone', ArtCore::INPUT_INT) == 1 ? 1 : 15;
    header("Content-type: application/json; charset={$charset}");

    $likestring = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $artcore->input['query']);
    $likestring = match ($search_type) {
        1 => '%'.$likestring,
        2 => '%'.$likestring.'%',
        default => $likestring.'%'
    };

    $query = $db->sql_query_prepared(
        "SELECT id, username, avatar, avatardimensions FROM users WHERE username LIKE ? ORDER BY username ASC LIMIT ?,?",
        [$likestring, 0, $limit]
    );
    
    if ($limit == 1) {
        $user = $query ? $db->fetch_array($query) : null;
        // Никого не нашли — пустой ответ, а не обращение к null
        $data = $user ? ['uid' => $user['id'], 'id' => $user['username'], 'text' => $user['username']] : [];
    } else {
        $data = [];
        while ($query && ($user = $db->fetch_array($query))) {
            $av     = format_avatar($user['avatar'], $user['avatardimensions']);
            $data[] = ['uid' => $user['id'], 'id' => $user['username'], 'text' => $user['username'],
                       'avatar' => empty($av['is_html']) && empty($av['is_placeholder']) ? htmlspecialchars_decode((string)$av['image']) : ''];
        }
    }

    echo json_encode($data);
    exit;
}

/**
 * User card on hover over a nickname (include/functions_usercard.php, scripts/user_card.js)
 */
function handleUserCard(): void
{
    global $artcore, $charset;

    // Guests cannot open profiles, so they get no cards either
    xmlhttp_require_login();

    require_once INC_PATH . '/functions_usercard.php';
    header("Content-type: application/json; charset={$charset}");
    echo json_encode(['html' => user_card_html($artcore->get_input('uid', ArtCore::INPUT_INT))]);
    exit;
}

/**
 * The beginning of a thread on hover over its title (include/functions_thread_preview.php, scripts/thread_preview.js)
 */
function handleThreadPreview(): void
{
    global $artcore, $lang, $charset;

    xmlhttp_require_login();

    require_once INC_PATH . '/functions_thread_preview.php';
    $lang->load('forumdisplay');
    header("Content-type: application/json; charset={$charset}");
    echo json_encode(['html' => thread_preview_html($artcore->get_input('tid', ArtCore::INPUT_INT))], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Save or remove a post bookmark (include/functions_post_bookmarks.php, scripts/post_bookmarks.js)
 */
function handlePostBookmark(): void
{
    xmlhttp_require_login();
    require_once INC_PATH . '/functions_post_bookmarks.php';
    pbm_ajax();
}

/**
 * Handle get_multiquoted action
 */
function handleGetMultiquoted(): void
{
    global $artcore, $db, $charset;

    // ВСЕГДА устанавливаем JSON заголовок в начале
    header("Content-type: application/json; charset={$charset}");

    if ((int)($artcore->user['id'] ?? 0) <= 0) {
        echo json_encode(["message" => ""]);
        exit;
    }
    
    // Проверяем куки multiquote
    if (!isset($artcore->cookies['multiquote']) || empty(trim($artcore->cookies['multiquote']))) {
        echo json_encode(["message" => ""]);
        exit;
    }

    $multiquoted = explode("|", $artcore->cookies['multiquote']);

    // Фильтруем и валидируем ID постов
    $quoted_posts = [];
    foreach ($multiquoted as $post) {
        $post = trim($post);
        if (!empty($post) && is_numeric($post)) {
            $post_id = (int)$post;
            if ($post_id > 0) {
                $quoted_posts[] = $post_id;
            }
        }
    }

    // Если нет валидных постов
    if (empty($quoted_posts)) {
        echo json_encode(["message" => ""]);
        exit;
    }

    $quoted_placeholders = implode(',', array_fill(0, count($quoted_posts), '?'));
    $message = '';

    // Строим условие WHERE
    $from_tid = "";
    $from_tid_params = [];
    if (empty($artcore->input['load_all'])) {
        $current_tid = $artcore->get_input('tid', ArtCore::INPUT_INT);
        if ($current_tid > 0) {
            $from_tid = "p.tid != ? AND ";
            $from_tid_params[] = $current_tid;
        }
    }

    require_once INC_PATH."/class_parser.php";
    $parser = new postParser;
    require_once INC_PATH."/functions_posting.php";

    try {
        // Выполняем запрос с обработкой ошибок
        $query = $db->sql_query_prepared("
            SELECT p.subject, p.message, p.pid, p.tid, p.username, p.dateline, t.fid, t.uid AS thread_uid, p.visible, u.username AS userusername
            FROM posts p
            LEFT JOIN threads t ON (t.tid=p.tid)
            LEFT JOIN users u ON (u.id=p.uid)
            WHERE {$from_tid}p.pid IN ({$quoted_placeholders}) AND p.visible = 1
            ORDER BY p.dateline, p.pid
        ", [...$from_tid_params, ...$quoted_posts]);
        
        if (!$query) {
            throw new Exception("Database query failed");
        }
        
        $found_posts = 0;
        while ($quoted_post = $db->fetch_array($query)) {
            // Пропускаем невидимые посты и посты из разделов, которые пользователю не видны
            if ($quoted_post['visible'] != 1 || !xmlhttp_can_view_forum((int)$quoted_post['fid'])) {
                continue;
            }
            
            $parsed_message = parse_quoted_message($quoted_post, false);
            if ($parsed_message) {
                $message .= $parsed_message;
                $found_posts++;
            }
        }
        
        // Если посты не найдены, возвращаем пустое сообщение
        if ($found_posts === 0) {
            echo json_encode(["message" => ""]);
            exit;
        }
        
        $maxquotedepth = "5";
        if ($maxquotedepth != '0') {
            $message = remove_message_quotes($message);
        }

        echo json_encode(["message" => $message]);
        exit;
        
    } catch (Exception $e) {
        // В случае любой ошибки возвращаем пустое сообщение в JSON
        error_log("Multiquote error: " . $e->getMessage());
        echo json_encode(["message" => ""]);
        exit;
    }
}

/**
 * Logged-in user only (a guest has $artcore->user too — with id 0, so `!$artcore->user` never stops one).
 */
function xmlhttp_require_login(): void
{
    global $artcore, $lang;
    if ((int)($artcore->user['id'] ?? 0) <= 0) {
        xmlhttp_error($lang->xmlhttp['err_not_logged_in']);
    }
}

/**
 * May the current user see posts of this forum at all.
 */
function xmlhttp_can_view_forum(int $fid): bool
{
    $perms = forum_permissions($fid);
    return !empty($perms['canview']) && !empty($perms['canviewthreads']);
}

/**
 * Same rule as the Edit button under a post (functions_post.php): staff, or the author
 * with caneditposts in a forum that is open and a thread that is not closed.
 */
function xmlhttp_can_edit_post(array $post, array $thread, array $forum): bool
{
    global $artcore;

    $uid = (int)($artcore->user['id'] ?? 0);
    if ($uid <= 0 || !xmlhttp_can_view_forum((int)$forum['fid'])) {
        return false;
    }
    if (is_mod($artcore->usergroup)) {
        return true;
    }
    $perms = forum_permissions((int)$forum['fid']);
    return (int)($perms['caneditposts'] ?? 0) === 1
        && (int)$post['uid'] === $uid
        && (int)$thread['closed'] !== 1
        && (int)($forum['open'] ?? 1) !== 0
        && (int)$post['visible'] !== -1;
}

/**
 * Handle edit_post action
 */
function handleEditPost(): void
{
    global $artcore, $db, $charset, $lang, $enableattachments;

    xmlhttp_require_login();

    $post = get_post($artcore->get_input('pid', ArtCore::INPUT_INT));

    if (!$post || $post['visible'] == -1) {
        xmlhttp_error($lang->xmlhttp['post_doesnt_exist']);
    }

    $thread = get_thread($post['tid']);
    $forum = get_forum($thread['fid']);

    if (!$thread || !$forum || $forum['type'] != "f") {
        xmlhttp_error($lang->xmlhttp['thread_doesnt_exist']);
    }

    // Both reading the raw text (for the edit box) and saving need the right to edit this post
    if (!xmlhttp_can_edit_post($post, $thread, $forum)) {
        xmlhttp_error($lang->xmlhttp['no_permission_edit_post']);
    }

    if ($artcore->get_input('do') == "get_post") {
        header("Content-type: application/json; charset={$charset}");
        echo json_encode($post['message']);
        exit;
    } elseif ($artcore->get_input('do') == "update_post") {
        if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
            xmlhttp_error($lang->xmlhttp['err_invalid_post_code']);
        }
        $message = $artcore->get_input('value');
        $editreason = $artcore->get_input('editreason');
        
        if (my_strtolower($charset) != "utf-8") {
            if (function_exists("iconv")) {
                $message = iconv($charset, "UTF-8//IGNORE", $message);
                $editreason = iconv($charset, "UTF-8//IGNORE", $editreason);
            } elseif (function_exists("mb_convert_encoding")) {
                $message = @mb_convert_encoding($message, $charset, "UTF-8");
                $editreason = @mb_convert_encoding($editreason, $charset, "UTF-8");
            } elseif (my_strtolower($charset) == "iso-8859-1") {
                $message = utf8_decode($message);
                $editreason = utf8_decode($editreason);
            }
        }

        
		require_once INC_PATH."/datahandlers/post.php";
        $posthandler = new PostDataHandler("update");
        $posthandler->action = "post";

        $updatepost = [
            "pid" => $post['pid'],
            "message" => $message,
            "editreason" => $editreason,
            "edit_uid" => $artcore->user['id']
        ];

        //if ($post['pid'] == $thread['firstpost']) {
            //$updatepost['prefix'] = $thread['prefix'];
        //}

        $posthandler->set_data($updatepost);

        if (!$posthandler->validate_post()) {
            $post_errors = $posthandler->get_friendly_errors();
            xmlhttp_error($post_errors);
        } else {
            $postinfo = $posthandler->update_post();
            $visible = $postinfo['visible'];
            
            if ($visible == 0 && !is_mod($artcore->usergroup)) {
                if ($thread['firstpost'] == $post['pid']) {
                    echo json_encode(["moderation_thread" => $lang->xmlhttp['thread_moderation'], 'url' => $artcore->settings['bburl'].'/'.get_forum_link($thread['fid']), "message" => $post['message']]);
                    exit;
                } else {
                    echo json_encode(["moderation_post" => $lang->xmlhttp['post_moderation'], 'url' => $artcore->settings['bburl'].'/'.get_thread_link($thread['tid']), "message" => $post['message']]);
                    exit;
                }
            }
        }

        require_once INC_PATH."/class_parser.php";
        $parser = new postParser;

        $parser_options = [
            "allow_html" => 0,
            "allow_mycode" => 1,
            "allow_smilies" => 1,
            "allow_imgcode" => 1,
            "allow_videocode" => 1,
            "me_username" => $post['username'],
        ];

        $post['username'] = htmlspecialchars_uni($post['username']);
        $post['message'] = $parser->parse_message($message, $parser_options);

        
        if ($enableattachments != 0) {
            $query = $db->sql_query_prepared("SELECT * FROM attachments WHERE pid = ?", [$post['pid']]);
            while ($query && ($attachment = $db->fetch_array($query))) {
                $attachcache[$attachment['pid']][$attachment['aid']] = $attachment;
            }

            require_once INC_PATH."/functions_post.php";
            get_post_attachments($post['pid'], $post);
        }

        $showeditedby = "1";
        $editedmsg = '';
        
        if ($showeditedby != 0) {
            $post['editdate'] = my_datee('relative', TIMENOW);
            $post['editnote'] = ags_fmt(htmlspecialchars_uni($lang->xmlhttp['postbit_edited']), (string)$post['editdate']);
            $post['editedprofilelink'] = build_profile_link(htmlspecialchars_uni($artcore->user['username']), $artcore->user['id']);
            $post['editreason'] = trim($editreason);
            $editreason = "";
            
            if ($post['editreason'] != "") {
                $post['editreason'] = htmlspecialchars_uni($post['editreason']);
                $editreason = ' ' . htmlspecialchars_uni($lang->xmlhttp['postbit_editreason']) . ': ' . $post['editreason'];
            }
            
            $editedmsg = '<div class="mt-3"><span class="small">'.$post['editnote'].' '.$post['editedprofilelink'].''.$editreason.'</span></div>';
        }

        // Staff see the link to the edit history at once, without reloading
        require_once INC_PATH . '/functions_post.php';
        $lang->load('showthread');
        $editedmsg .= post_history_link((int)$post['pid'], post_edit_counts([(int)$post['pid']])[(int)$post['pid']] ?? 0);

        header("Content-type: application/json; charset={$charset}");

        $editedmsg_response = null;
        if (!empty($editedmsg)) {
            $editedmsg_response = str_replace(["\r", "\n"], "", $editedmsg);
        }

        echo json_encode(["message" => $post['message']."\n", "editedmsg" => $editedmsg_response]);
        exit;
    }
}

/**
 * Handle edit_subject action
 */
function handleEditSubject(): void
{
    global $artcore, $db, $charset, $lang;

    if ($artcore->request_method != "post") {
        exit;
    }

    xmlhttp_require_login();

    if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
        xmlhttp_error($lang->xmlhttp['err_invalid_post_code']);
    }

    if ($artcore->get_input('tid', ArtCore::INPUT_INT)) {
        $thread = get_thread($artcore->get_input('tid', ArtCore::INPUT_INT));
        if (!$thread) {
            xmlhttp_error($lang->xmlhttp['thread_doesnt_exist']);
        }

        $query = $db->sql_query_prepared("SELECT pid,uid,dateline,visible FROM posts WHERE tid = ? ORDER BY dateline, pid", [$thread['tid']]);
        $post = $query ? $db->fetch_array($query) : null;
    } else {
        exit;
    }

    $forum = get_forum($thread['fid']);
    if (!$forum || $forum['type'] != "f") {
        xmlhttp_error($lang->xmlhttp['thread_doesnt_exist']);
    }

    // The subject belongs to the thread's first post: its author (with the right to edit) or staff
    if (!$post || !xmlhttp_can_edit_post(array_merge($post, ['visible' => 1]), $thread, $forum)) {
        xmlhttp_error($lang->xmlhttp['no_permission_edit_subject']);
    }

    $subject = $artcore->get_input('value');
    if (my_strtolower($charset) != "utf-8") {
        if (function_exists("iconv")) {
            $subject = iconv($charset, "UTF-8//IGNORE", $subject);
        } elseif (function_exists("mb_convert_encoding")) {
            $subject = @mb_convert_encoding($subject, $charset, "UTF-8");
        } elseif (my_strtolower($charset) == "iso-8859-1") {
            $subject = utf8_decode($subject);
        }
    }

    if ($thread['subject'] != $subject) {
        require_once INC_PATH."/datahandlers/post.php";
        $posthandler = new PostDataHandler("update");
        $posthandler->action = "post";

        $updatepost = [
            "pid" => $post['pid'],
            "tid" => $thread['tid'],
            "fid" => $forum['fid'],
            "subject" => $subject,
            "edit_uid" => $artcore->user['id']
        ];
        
        $posthandler->set_data($updatepost);

        if (!$posthandler->validate_post()) {
            $post_errors = $posthandler->get_friendly_errors();
            xmlhttp_error($post_errors);
        } else {
            $posthandler->update_post();
            if (is_mod($artcore->usergroup) && (int)$post['uid'] !== (int)$artcore->user['id']) {
                $modlogdata = [
                    "tid" => $thread['tid'],
                    "fid" => $forum['fid']
                ];
                log_moderator_action($modlogdata, 'Edited Post');
            }
        }
    }

    require_once INC_PATH."/class_parser.php";
    $parser = new postParser;

    header("Content-type: application/json; charset={$charset}");

    $artcore->input['value'] = $artcore->get_input('value');
    $subject = substr($artcore->input['value'], 0, 120);
    echo json_encode(["subject" => '<a href="'.get_thread_link($thread['tid']).'">'.htmlspecialchars_uni($subject).'</a>']);
    exit;
}

/**
 * Handle complex_password action
 */
function handleComplexPassword(): void
{
    global $artcore, $charset, $lang;
    
    $password = trim($artcore->get_input('password'));
    $password = str_replace([unichr(160), unichr(173), unichr(0xCA), dec_to_utf8(8238), dec_to_utf8(8237), dec_to_utf8(8203)], [" ", "-", "", "", "", ""], $password);

    $minpasswordlength = '6';
    header("Content-type: application/json; charset={$charset}");

    if (!preg_match("/^.*(?=.{".$minpasswordlength.",})(?=.*\d)(?=.*[a-z])(?=.*[A-Z]).*$/", $password)) {
        echo json_encode($lang->xmlhttp['complex_password_fails']);
    } else {
        echo json_encode("true");
    }

    exit;
}

/**
 * Handle username_availability action
 */
function handleUsernameAvailability(): void
{
    global $artcore, $db, $charset, $lang;
    
    if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
        xmlhttp_error($lang->xmlhttp['err_invalid_post_code']);
    }

    require_once INC_PATH."/functions_user.php";
    $username = $artcore->get_input('username');
    $username = trim_blank_chrs($username);
    $username = str_replace([unichr(160), unichr(173), unichr(0xCA), dec_to_utf8(8238), dec_to_utf8(8237), dec_to_utf8(8203)], [" ", "-", "", "", "", ""], $username);
    $username = preg_replace("#\s{2,}#", " ", $username);

    header("Content-type: application/json; charset={$charset}");

    if (empty($username)) {
        echo json_encode($lang->xmlhttp['banned_characters_username']);
        exit;
    }

    $banned_username = is_banned_username($username, true);
    if ($banned_username) {
        echo json_encode($lang->xmlhttp['banned_username']);
        exit;
    }

    if (strpos($username, "<") !== false || strpos($username, ">") !== false || strpos($username, "&") !== false || my_strpos($username, "\\") !== false || strpos($username, ";") !== false || strpos($username, ",") !== false || !validate_utf8_string($username, false, false)) {
        echo json_encode($lang->xmlhttp['banned_characters_username']);
        exit;
    }

    $user = get_user_by_username($username);

    if ($user) {
        $username_taken = ags_fmt($lang->xmlhttp['username_taken'], htmlspecialchars_uni($username));
        echo json_encode($username_taken);
        exit;
    } else {
        echo json_encode("true");
        exit;
    }
}

/**
 * Handle email_availability action
 */
function handleEmailAvailability(): void
{
    global $artcore, $charset, $lang;
    
    if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
        xmlhttp_error($lang->xmlhttp['err_invalid_post_code']);
    }

    require_once INC_PATH."/datahandlers/user.php";
    $userhandler = new UserDataHandler("insert");

    $email = $artcore->get_input('email');
    header("Content-type: application/json; charset={$charset}");

    $user = ['email' => $email];
    $userhandler->set_data($user);
    $errors = [];

    if (!$userhandler->verify_email()) {
        $errors = $userhandler->get_friendly_errors();
    }

    if (!empty($errors)) {
        echo json_encode($errors[0]);
        exit;
    } else {
        echo json_encode("true");
        exit;
    }
}

/**
 * Handle search_torrents action
 */
function handleSearchTorrents(): void
{
    global $db, $charset, $BASEURL, $artcore;

    xmlhttp_require_login();

    $input = $_GET['input'] ?? '';
    $input = trim($input);

    if (empty($input)) {
        header("Content-Type: application/json; charset={$charset}");
        echo json_encode([]);
        exit;
    }

    // % and _ typed by the user are plain characters, not wildcards
    $like_input = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($input, 0, 100)) . '%';
    // Banned torrents: staff only (browse.php hides them, the search box showed them to everyone)
    $bannedSql = is_mod($artcore->usergroup) ? '' : " AND banned = 'no'";
    $sql = "
        SELECT id, name, descr, t_image
        FROM torrents
        WHERE (name LIKE ? OR descr LIKE ?){$bannedSql}
        ORDER BY name
        LIMIT 10
    ";

    $params = [$like_input, $like_input];
    $result = $db->sql_query_prepared($sql, $params);

    $torrents = [];
    while ($row = $db->fetch_array($result)) {
        $image_url = !empty($row['t_image'])
            ? (strpos($row['t_image'], 'http') === 0 ? $row['t_image'] : $BASEURL . '/' . ltrim($row['t_image'], '/'))
            : $BASEURL . '/pic/nopreview.gif';

        $torrents[] = [
            'id' => $row['id'],
            'name' => mb_strimwidth($row['name'], 0, 100, '...'),
            'descr' => $row['descr'],
            'image_url' => $image_url
        ];
    }

    header("Content-Type: application/json; charset={$charset}");
    echo json_encode($torrents);
    exit;
}

/**
 * Handle get_torrents_by_ids action - возвращает name/image_url для
 * конкретного списка ID. Используется для отображения кросс-страничного
 * выбора в модалке модерации (details не видны в DOM для торрентов
 * с других страниц, только их ID из sessionStorage).
 */
function handleGetTorrentsByIds(): void
{
    global $db, $charset, $BASEURL, $artcore;

    if (!is_mod($artcore->usergroup)) {
        http_response_code(403);
        header("Content-Type: application/json; charset={$charset}");
        echo json_encode([]);
        exit;
    }

    $raw = $_GET['ids'] ?? '';
    $ids = array_filter(array_map('intval', explode(',', $raw)), fn($id) => $id > 0);
    $ids = array_slice(array_unique($ids), 0, 100); // safety cap

    if (empty($ids)) {
        header("Content-Type: application/json; charset={$charset}");
        echo json_encode([]);
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sql = "SELECT id, name, descr, t_image FROM torrents WHERE id IN ({$placeholders})";
    $result = $db->sql_query_prepared($sql, $ids);

    $torrents = [];
    while ($row = $db->fetch_array($result)) {
        $image_url = !empty($row['t_image'])
            ? (strpos($row['t_image'], 'http') === 0 ? $row['t_image'] : $BASEURL . '/' . ltrim($row['t_image'], '/'))
            : $BASEURL . '/pic/nopreview.gif';

        $torrents[] = [
            'id' => $row['id'],
            'name' => mb_strimwidth($row['name'], 0, 100, '...'),
            'descr' => $row['descr'],
            'image_url' => $image_url
        ];
    }

    header("Content-Type: application/json; charset={$charset}");
    echo json_encode($torrents);
    exit;
}

/**
 * Handle select_all_filtered action - возвращает ID ВСЕХ торрентов,
 * подходящих под текущие фильтры browse.php (категория, поиск, размер,
 * include_dead_torrents), не только видимых на текущей странице.
 * Логика построения WHERE намеренно продублирована из browse.php 1:1 -
 * это должно давать точно те же результаты, что видны на экране.
 * Доступно только модераторам - массовый выбор по всем страницам имеет
 * смысл именно для модерации.
 */
function handleSelectAllFiltered(): void
{
    global $db, $charset, $artcore, $lang;

    $is_mod = is_mod($artcore->usergroup);
    if (!$is_mod) {
        http_response_code(403);
        header("Content-Type: application/json; charset={$charset}");
        echo json_encode(['error' => $lang->xmlhttp['err_forbidden']]);
        exit;
    }

    // Массивы в параметрах (?sort[]=x) отбрасываем, как в browse.php
    foreach ($_GET as $agsKey => $agsVal) {
        if (!is_string($agsVal)) unset($_GET[$agsKey]);
    }

    $category = (int)($_GET['category'] ?? 0);
    $keywords = $_GET['keywords'] ?? '';
    $search_type = trim($_GET['search_type'] ?? '');
    if ($keywords !== '' && !in_array($search_type, ['t_name', 't_description', 't_tags', 't_both', 't_uploader', 't_genre'], true)) {
        $search_type = 't_both';
    }
    $special_search = trim($_GET['special_search'] ?? '');
    $include_dead_torrents = trim($_GET['include_dead_torrents'] ?? '');
    $size_min = $_GET['size_min'] ?? '';
    $size_max = $_GET['size_max'] ?? '';

    $WHERE = " WHERE" . ($include_dead_torrents === 'yes' ? '' : " t.visible = 'yes' AND") . " t.banned = 'no'";
    $innerjoin = '';
    $params = [];

    if ($special_search === 'myreseeds') {
        $WHERE .= ' AND t.seeders = 0 AND t.leechers > 0 AND t.owner = ?';
        $params[] = $artcore->user['id'];
    } elseif ($special_search === 'mybookmarks') {
        $innerjoin = ' INNER JOIN bookmarks b ON (b.torrentid = t.id)';
        $WHERE .= ' AND b.userid = ?';
        $params[] = $artcore->user['id'];
    } elseif ($special_search === 'mytorrents') {
        $WHERE .= ' AND t.owner = ?';
        $params[] = $artcore->user['id'];
    } elseif ($special_search === 'weaktorrents') {
        $WHERE .= " AND (t.visible = 'no' OR (t.leechers > 0 AND t.seeders = 0) OR (t.leechers = 0 AND t.seeders = 0))";
    }

    $extraquery = [];
    $extra_params = [];

    if ($keywords && $search_type) {
        $OrjKeywords = $keywords;

        if ($keywords) {
            // % и _ из запроса ищутся буквально, как в browse.php
            $likeKw = '%' . addcslashes($keywords, '\\%_') . '%';
            switch ($search_type) {
                case 't_name':
                    $extraquery[] = "(t.name LIKE ?)";
                    $extra_params[] = $likeKw;
                    break;
                case 't_description':
                    $extraquery[] = "(t.descr LIKE ?)";
                    $extra_params[] = $likeKw;
                    break;
                case 't_tags':
                    $extraquery[] = "(t.tags LIKE ?)";
                    $extra_params[] = $likeKw;
                    break;
                case 't_both':
                    $extraquery[] = "(t.name LIKE ? OR t.descr LIKE ?)";
                    $extra_params[] = $likeKw;
                    $extra_params[] = $likeKw;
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
                        // Пользователь не найден — пустой результат, как в browse.php
                        $extraquery[] = '1 = 0';
                    }
                    break;
                case 't_genre':
                    // Только строка «Genres» карточки IMDb, как в browse.php: иначе выбор захватывал бы лишние раздачи
                    $extraquery[] = "(t.t_link REGEXP ?)";
                    $extra_params[] = 'Genres:</strong>[^<]*' . preg_quote(htmlspecialchars($keywords, ENT_QUOTES, 'UTF-8'));
                    break;
            }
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
            $extraquery[] = 't.category IN (' . $category . ', ' . implode(', ', $squerycats) . ')';
        } else {
            $extraquery[] = "t.category = ?";
            $extra_params[] = $category;
        }
    }

    $size_min_val = ($size_min !== '') ? (int)$size_min : null;
    $size_max_val = ($size_max !== '') ? (int)$size_max : null;

    if ($size_min_val !== null && $size_min_val > 0) {
        $extraquery[] = 't.size >= ?';
        $extra_params[] = $size_min_val;
    }
    if ($size_max_val !== null && $size_max_val > 0) {
        $extraquery[] = 't.size <= ?';
        $extra_params[] = $size_max_val;
    }

    // Остальные фильтры browse.php. Раньше их здесь не было: при фильтре «за 7 дней»
    // или «без сидов» кнопка «выбрать все» отмечала весь каталог.
    if (($_GET['health'] ?? '') === 'seeded') {
        $extraquery[] = 't.seeders > 0';
    }
    if (($_GET['freeleech_only'] ?? '') === '1') {
        $extraquery[] = "t.free = 'yes'";
    }
    if (($_GET['no_seeders'] ?? '') === '1') {
        $extraquery[] = 't.seeders = 0';
    }
    if (($_GET['seeders_gt_leechers'] ?? '') === '1') {
        $extraquery[] = 't.seeders > t.leechers';
    }
    if (($_GET['hide_downloaded'] ?? '') === '1') {
        $extraquery[] = "t.id NOT IN (SELECT torrentid FROM snatched WHERE userid = ? AND finished = 'yes')";
        $extra_params[] = $artcore->user['id'];
    }
    $min_seeders_val = (int)($_GET['min_seeders'] ?? 0);
    if ($min_seeders_val > 0) {
        $extraquery[] = 't.seeders >= ?';
        $extra_params[] = $min_seeders_val;
    }
    if (in_array($_GET['imdb_min'] ?? '', ['7', '8', '9'], true)) {
        $imdbAlternatives = array_map(static fn($d) => $d . '\\.[0-9]', range((int)$_GET['imdb_min'], 9));
        $imdbAlternatives[] = '10\\.0';
        $extraquery[] = 't.t_link REGEXP ?';
        $extra_params[] = "IMDb Rating:</strong>\\s*<span[^>]*>(" . implode('|', $imdbAlternatives) . ")/10";
    }
    $daysprune = (int)($_GET['daysprune'] ?? 0);
    if ($daysprune > 0) {
        $extraquery[] = 't.added >= ?';
        $extra_params[] = TIMENOW - ($daysprune * 86400);
    }
    foreach (['added_from' => [' 00:00:00', '>='], 'added_to' => [' 23:59:59', '<=']] as $dateKey => [$dateTime, $dateOp]) {
        $dateVal = $_GET[$dateKey] ?? '';
        $dateTs  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateVal) ? (int)strtotime($dateVal . $dateTime) : 0;
        if ($dateTs) {
            $extraquery[] = "t.added {$dateOp} ?";
            $extra_params[] = $dateTs;
        }
    }

    if (count($extraquery) > 0) {
        $WHERE .= ' AND ' . implode(' AND ', $extraquery);
        $params = array_merge($params, $extra_params);
    }

    // Safety cap - защита от случайного выбора вообще всего трекера разом
    $MAX_SELECT = 2000;
    $sql = "SELECT t.id FROM torrents t{$innerjoin}{$WHERE} LIMIT ?";
    $params[] = $MAX_SELECT;

    $result = $db->sql_query_prepared($sql, $params);
    $ids = [];
    while ($row = $db->fetch_array($result)) {
        $ids[] = (int)$row['id'];
    }

    header("Content-Type: application/json; charset={$charset}");
    echo json_encode(['ids' => $ids, 'count' => count($ids), 'capped' => count($ids) >= $MAX_SELECT]);
    exit;
}

/**
 * Handle quick_comment action
 */
function handleQuickComment(): void
{
    global $db, $artcore, $lang, $shoutboxcharset, $is_mod, $BASEURL, $ts_perpage, $kpscomment;

	// Guests have $artcore->user with id 0 — they must not post comments
	if ((int)($artcore->user['id'] ?? 0) <= 0) {
        show_msg($lang->xmlhttp['err_not_logged_in']);
    }

	// true = return false instead of printing HTML error page (the JS expects <error>…</error>)
	if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        show_msg($lang->xmlhttp['err_invalid_post_code']);
    }

	
	$query = $db->sql_query_prepared("SELECT cancomment FROM users WHERE id = ?", [$artcore->user['id']]);
    $commentperm = $query ? $db->fetch_array($query) : null;
    if ((int)($commentperm['cancomment'] ?? 1) === 0) 
    {
       show_msg($lang->xmlhttp['err_comment_not_allowed']);
    }
	


    $torrentid = (int)($_POST['id'] ?? 0);
    $lang->load('comment');
    
    if (!allowcomments($torrentid)) {
        show_msg($lang->comment['closed']);
    }

    $text = urldecode((string)($_POST['text'] ?? ''));
    
    if (strtolower($shoutboxcharset) != 'utf-8') {
        if (function_exists('iconv')) {
            $text = iconv('UTF-8', $shoutboxcharset, $text);
        } elseif (function_exists('mb_convert_encoding')) {
            $text = mb_convert_encoding($text, $shoutboxcharset, 'UTF-8');
        } elseif (strtolower($shoutboxcharset) == 'iso-8859-1') {
            $text = utf8_decode($text);
        }
    }

    $res = $db->sql_query_prepared("SELECT name, owner FROM torrents WHERE id = ?", [$torrentid]);
    $arr = $res ? $db->fetch_array($res) : null;

    if (!$arr) {
        show_msg($lang->global['notorrentid']);
    } elseif (trim($text) === '' || empty($torrentid) || !is_valid_id($torrentid)) {
        show_msg($lang->global['dontleavefieldsblank']);
    }

    $uid      = (int)$artcore->user['id'];
    $posthash = trim((string)($_POST['posthash'] ?? ''));
    $file_ids = array_values(array_filter(array_map('intval', (array)($_POST['file_ids'] ?? []))));
    if ($posthash) {
        require_once INC_PATH . '/functions_comment_attachments.php';
    }

    // Комментарий, файлы, счётчики и бонус - одной операцией. Строка пользователя держится до конца,
    // поэтому второй быстрый клик ждёт, видит первый комментарий и получает обычный отказ «слишком часто».
    // Возвращает текст отказа или [id комментария, новый ли он, повторный ли клик].
    $saved = $db->transaction(function () use ($db, $lang, $uid, $torrentid, $text, $is_mod, $posthash, $file_ids, $kpscomment, $arr): string|array {
        $db->sql_query_prepared("SELECT id FROM users WHERE id = ? FOR UPDATE", [$uid]);

        $query = $db->sql_query_prepared("SELECT dateline FROM comments WHERE user = ? ORDER BY dateline DESC LIMIT 1", [$uid]);
        $last  = $query ? $db->fetch_array($query) : null;
        $floodmsg = flood_check($lang->comment['floodcomment'], $last ? (string)$last['dateline'] : null, true);
        if (!empty($floodmsg)) {
            return $floodmsg;
        }

        $cid = 0;
        if (!$is_mod) {
            $query = $db->sql_query_prepared(
                "SELECT id, user, text, dateline FROM comments WHERE torrent = ? ORDER BY dateline DESC LIMIT 1",
                [$torrentid]
            );
            $prev = $query ? $db->fetch_array($query) : null;

            // Merge only into your own last comment, and only if it is fresh
            if ($prev && (int)$prev['user'] === $uid && TIMENOW - (int)$prev['dateline'] <= COMMENT_MERGE_SECONDS) {
                // Этот же текст там уже последний: повторный клик, второй раз не дописываем
                if (str_ends_with("\n[hr]\n" . $prev['text'], "\n[hr]\n" . $text)) {
                    return [(int)$prev['id'], false, true];
                }
                $db->sql_query_prepared(
                    "UPDATE comments SET text = CONCAT(text, ?), editedat = ?, editedby = ? WHERE id = ?",
                    ["\n[hr]\n" . $text, TIMENOW, $uid, (int)$prev['id']]
                );
                if ($db->affected_rows() > 0) {
                    $cid = (int)$prev['id'];
                }
            }
        }

        $isNew = $cid === 0;
        if ($isNew) {
            $db->sql_query_prepared(
                "INSERT INTO comments (`user`,`torrent`,`dateline`,`text`) VALUES (?,?,?,?)",
                [$uid, $torrentid, TIMENOW, $text]
            );
            $cid = (int)$db->insert_id();
        }

        // Файлы. AND user_id = ? - без этого юзер мог подставить чужой
        // (угаданный) file_id и присвоить себе чужую загрузку.
        if ($file_ids) {
            $ph = implode(',', array_fill(0, count($file_ids), '?'));
            $db->sql_query_prepared(
                "UPDATE comment_files SET comment_id = ? WHERE id IN ({$ph}) AND user_id = ?",
                [$cid, ...$file_ids, $uid]
            );
        }
        // Вложения из attachments через posthash
        if ($posthash) {
            attach_to_comment($posthash, $cid, $uid);
        }

        if ($isNew) {
            $db->sql_query_prepared("UPDATE torrents SET comments = comments+1 WHERE id = ?", [$torrentid]);
            $db->sql_query_prepared("UPDATE users SET comms = comms+1 WHERE id = ?", [$uid]);
            kps('+', $kpscomment, $uid,
                'Comment on ' . mb_strimwidth((string)$arr['name'], 0, 100, '…')
                . ' (#' . $torrentid . ', comment #' . $cid . ')',
                $torrentid);
        }
        return [$cid, $isNew, false];
    });

    if (is_string($saved)) {
        show_msg(str_replace(['<font color="#9f040b" size="2">', '</font>', '<b>', '</b>'], '', $saved));
    }
    [$cid, $isNew, $isRepeat] = $saved;

    // Bell: torrent owner, quoted authors, @mentions (each person once); only the new text is scanned.
    // Комментарий уже сохранён: сбой уведомления не должен показать ошибку, иначе его отправят ещё раз
    try {
        if (!$isRepeat) {
            require_once INC_PATH . '/functions_notify.php';
            notify_comment_event($uid, $torrentid, (int)$arr['owner'], (string)$arr['name'],
                $text, get_comment_link($cid, $torrentid) . "#pid{$cid}");
        }
    } catch (\Throwable $e) {
        error_log('notify (comment): ' . $e->getMessage());
    }

    if ($isNew) {
        $sql = "SELECT commentpm, language FROM users WHERE id = ?";
        $params = [(int)$arr['owner']];
        $ras = $db->sql_query_prepared($sql, $params);
        $arg = $ras ? $db->fetch_array($ras) : null;
		
		

        if ((int)($arg['commentpm'] ?? 0) === 1 && $artcore->user['id'] != $arr['owner']) {
            require_once INC_PATH . '/functions_pm.php';
            $url2 = get_comment_link($cid, $torrentid)."#pid{$cid}";

            // Brackets in the name break [url=...]...[/url]
            $torrent_name = str_replace(['[', ']'], ['(', ')'], (string)$arr['name']);

			send_pm([
               'subject'       => ['newcommentsub'],
               'message'       => [
                'newcommenttxt',
                '[url=' . $BASEURL . '/' . $url2 . ']' . $torrent_name . '[/url]',
                ],
                'touid'         => (int)$arr['owner'],
                'language'      => (string)($arg['language'] ?? ''),
                'language_file' => 'comment',
                'sender'        => ['uid' => -1],
            ], -1, true);
			
			
			
			
			
        }
    }

    require_once INC_PATH . '/commenttable.php';
    
    $subres = $db->sql_query_prepared("
    SELECT 
        c.id, c.torrent AS torrentid, c.text, c.user, c.editreason, c.dateline, c.editedby, c.editedat, 
        uu.username AS editedbyuname, gg.namestyle AS editbynamestyle, 
        u.added AS registered, u.enabled, u.lastactive, u.lastvisit, u.invisible, u.warned, u.leechwarn, u.username, u.usertitle, 
        u.usergroup, u.postnum, u.threadnum, u.added, u.comms, u.donor, u.uploaded, u.downloaded, 
        u.avatar AS useravatar, u.avatardimensions, u.signature, 
        g.title AS grouptitle, g.namestyle 
    FROM comments c
    LEFT JOIN users uu ON (c.editedby = uu.id)
    LEFT JOIN usergroups gg ON (uu.usergroup = gg.gid)
    LEFT JOIN users u ON (c.user = u.id)
    LEFT JOIN usergroups g ON (u.usergroup = g.gid)
    WHERE c.id = ?", [$cid]);

    $allrows = [];
    while ($subrow = $db->fetch_array($subres)) {
        $allrows[] = $subrow;
    }
    
    $lcid = (int)($_POST["lcid"] ?? 0);
    define("LCID", $lcid);
    
   
    
	// Считаем страницу для нового комментария
$count_query = $db->sql_query_prepared("SELECT COUNT(id) as total FROM comments WHERE torrent = ?", [$torrentid]);
$count_row   = $count_query ? $db->fetch_array($count_query) : null;
$total       = (int)($count_row['total'] ?? 0);
$perpage     = (int)($ts_perpage ?? 20);
if ($perpage <= 0) $perpage = 20;
$lastpage    = max(1, (int)ceil($total / $perpage));
$currentpage = (int)($_POST['page'] ?? 1);
if ($currentpage <= 0) $currentpage = 1;



if ($lastpage > 1 && $currentpage < $lastpage) {
    $url = get_comment_link($cid, $torrentid, $lastpage) . "#pid{$cid}";
    show_msg('<redirect>' . $url . '</redirect>', false, '', false);
}

// Номер нового комментария (#12): сколько комментариев у раздачи до него; единицу прибавит commenttable()
$num_res = $db->sql_query_prepared("SELECT COUNT(id) AS num FROM comments WHERE torrent = ? AND id < ?", [$torrentid, $cid]);
$num_row = $num_res ? $db->fetch_array($num_res) : null;
$GLOBALS['postcounter'] = (int)($num_row['num'] ?? 0);

// Вложения этого комментария, иначе они появятся только после обновления страницы
require_once INC_PATH . '/functions_comment_attachments.php';
$GLOBALS['all_attachments'] = [$cid => get_comment_attachments($cid)];

$showcommenttable = commenttable($allrows, "", "", false, true, true);
show_msg($showcommenttable, false, "", false);
	
	
}



/**
 * AJAX chat (chat.php / chat_render_box())
 */
function handleChat(string $action): void
{
    global $lang;
    $lang->load('chat');
    require_once INC_PATH . '/functions_chat.php';
    chat_ajax($action);
}

/**
 * Reactions (torrent comments)
 */
function handleReact(): void
{
    global $lang;
    $lang->load('details');
    require_once INC_PATH . '/functions_reactions.php';
    react_ajax();
}

/**
 * Handle unknown action
 */
function handleUnknownAction(): void
{
    // No action specified or unknown action
    exit;
}

/**
 * Spits an XML Http based error message back to the browser
 */
function xmlhttp_error(string|array $message): void
{
    global $charset;

    header("Content-type: application/json; charset={$charset}");

    if (is_array($message)) {
        $response = [];
        foreach ($message as $error) {
            $response[] = $error;
        }

        echo json_encode(["errors" => [$response]]);
        exit;
    }

    echo json_encode(["errors" => [$message]]);
    exit;
}
?>