<?php


declare(strict_types=1);



function allowcomments(int $torrentid = 0): bool
{
    global $is_mod, $db;
    
    $query = $db->sql_query_prepared("SELECT allowcomments FROM torrents WHERE id = ?", [$torrentid]);
    $result = $query ? $db->fetch_array($query) : null;
    
    return ($result['allowcomments'] ?? '') === 'yes' || $is_mod;
}

define("SCRIPTNAME", "comment.php");
define("IN_ARTCORE", 1);
define('C_VERSION', '1.8.8');
define("IN_ARCHIVE", true);

require_once 'global.php';
require_once 'cache/smilies.php';

require_once INC_PATH . '/functions_comment_edits.php';

require_once INC_PATH.'/class_parser.php';
require_once INC_PATH . '/datahandlers/comment.php';

$parser = new postParser();

$parser_options = [
    "allow_html" => 0,
    "allow_mycode" => 1,
    "allow_smilies" => 1,
    "allow_imgcode" => 1,
    "allow_videocode" => 1,
];

gzip();
maxsysop();





if (empty($artcore->user['id'])) {
    print_no_permission();
    exit;
}

$lang->load('comment');


$query = $db->sql_query_prepared("SELECT cancomment FROM users WHERE id = ?", [$artcore->user['id']]);
$commentperm = $query ? $db->fetch_array($query) : null;
if ((int)($commentperm['cancomment'] ?? 1) === 0) {
    stderr(
        $lang->comment['no_comment_permission'] ?? 'You do not have permission to post comments. Contact staff if you believe this is a mistake.',
        '',
        403,
        '403'
    );
}




require INC_PATH . '/commenttable.php';
require_once INC_PATH . '/functions_comment_attachments.php';

$is_mod = is_mod($artcore->usergroup);
$action = $_GET['action'] ?? '';

$useravatar = format_avatar($artcore->user['avatar'], $artcore->user['avatardimensions']);
$avatar = '<img src="'.$useravatar['image'].'" alt="" '.$useravatar['width_height'].' />';

// Action handlers
match ($action) {
    'close' => handleCloseAction(),
    'open' => handleOpenAction(),
    'add' => handleAddAction(),
    'edit' => handleEditAction(),
    'edit2' => handleEdit2Action(),
    'delete' => handleDeleteAction(),
    'massdelete' => handleMassDeleteAction(),
    'merge' => handleMergeAction(),
    'pin' => handlePinAction(),
    default => stderr($lang->global['error'], $lang->global['invalidaction'])
};

exit;

/** Текст комментария: форма на раздаче присылает message, формы этой страницы — msgtext. */
function comment_text(): string
{
    $raw = $_POST['msgtext'] ?? $_POST['message'] ?? '';
    return is_string($raw) ? trim($raw) : '';
}

/** Отправку сделал скрипт (comment_form.js): ему нужен JSON, обычной форме — переход на страницу. */
function comment_is_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
}

/** Вложения и картинки из формы для CommentDataHandler */
function comment_files_input(): array
{
    return [
        'posthash' => is_string($_POST['posthash'] ?? null) ? $_POST['posthash'] : '',
        'file_ids' => (array)($_POST['file_ids'] ?? []),
    ];
}

/** Комментарий не принят: скрипту причина в JSON, обычной форме — возврат к раздаче с cerror. */
function comment_refuse(string $message, string $returnto, int $cerror): never
{
    if (comment_is_ajax()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => true, 'message' => trim(html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8'))]);
    } else {
        header('Location: ' . $returnto . '&tab=comments&cerror=' . $cerror . '#startquickcomment');
    }
    exit;
}

// Action handler functions
/** Закрепить / открепить комментарий: на раздаче один закреплённый (torrents.pinned_comment) */
function handlePinAction(): void
{
    global $db, $lang, $artcore;

    if (!is_mod($artcore->usergroup)) {
        print_no_permission();
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        stderr($lang->global['error'] ?? 'Error', 'Invalid security token. Please refresh the page and try again.', 403, '403');
    }

    int_check($_GET['cid'] ?? 0);
    $commentid = (int)$_GET['cid'];

    $query = $db->sql_query_prepared(
        'SELECT c.torrent, t.pinned_comment FROM comments c INNER JOIN torrents t ON t.id = c.torrent WHERE c.id = ?',
        [$commentid]
    );
    $row = $query ? $db->fetch_array($query) : null;
    if (!$row) {
        stderr($lang->global['error'] ?? 'Error', $lang->global['invalidaction'] ?? 'Invalid action');
    }

    $torrentid = (int)$row['torrent'];
    $pinned    = (int)$row['pinned_comment'] === $commentid ? 0 : $commentid;

    $db->sql_query_prepared('UPDATE torrents SET pinned_comment = ? WHERE id = ?', [$pinned, $torrentid]);
    write_log('Comment #' . $commentid . ' on torrent #' . $torrentid . ' ' . ($pinned ? 'pinned' : 'unpinned') . ' by ' . $artcore->user['username']);

    $url = get_comment_link($commentid, $torrentid) . "#pid{$commentid}";
	
	redirect($url);
    exit;
}

function handleCloseAction(): void
{
    global $db, $artcore, $lang;

    if (!is_mod($artcore->usergroup)) {
        print_no_permission();
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        stderr($lang->global['error'] ?? 'Error', 'Invalid security token. Please refresh the page and try again.', 403, '403');
    }

    int_check($_GET['tid'] ?? 0);
    $torrentid = (int)$_GET['tid'];

    $db->sql_query_prepared('UPDATE torrents SET allowcomments = \'no\' WHERE id = ?', [$torrentid]);
    redirect('details.php?id=' . $torrentid . '&tab=comments');
    exit;
}

function handleOpenAction(): void
{
    global $db, $artcore, $lang;

    if (!is_mod($artcore->usergroup)) {
        print_no_permission();
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        stderr($lang->global['error'] ?? 'Error', 'Invalid security token. Please refresh the page and try again.', 403, '403');
    }

    int_check($_GET['tid'] ?? 0);
    $torrentid = (int)$_GET['tid'];

    $db->sql_query_prepared('UPDATE torrents SET allowcomments = \'yes\' WHERE id = ?', [$torrentid]);
    redirect('details.php?id=' . $torrentid . '&tab=comments');
    exit;
}

function handleAddAction(): void
{
    global $lang;

    int_check($_GET['tid'] ?? 0);
    $torrentid = (int)$_GET['tid'];

    // Раньше проверки: комментарии закрыты - скрипту нужен ответ в JSON, а не страница
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit'])) {
        processAddComment($torrentid);
    }

    if (!allowcomments($torrentid)) {
        stderr($lang->comment['closed']);
    }

    displayAddCommentForm($torrentid);
}

function processAddComment(int $torrentid): void
{
    global $artcore, $BASEURL, $lang;

    if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        if (comment_is_ajax()) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['error' => true, 'message' => 'Invalid security token. Please refresh the page and try again.']); // comment_form.js показывает message
            exit;
        }
        stderr($lang->global['error'] ?? 'Error', 'Invalid security token. Please refresh the page and try again.', 403, '403');
    }

    $rpage = '';
    if (isset($_POST['page']) && is_valid_id($_POST['page'])) {
        $rpage = '&page=' . (int)$_POST['page'];
    }

    $returnto = $BASEURL . '/details.php?id=' . $torrentid . $rpage;

    $handler = new CommentDataHandler('insert');
    $handler->set_data([
        'tid'     => $torrentid,
        'uid'     => (int)$artcore->user['id'],
        'message' => comment_text(),
    ] + comment_files_input());

    $saved = $handler->validate_comment() ? $handler->insert_comment() : false;
    if ($saved === false) {
        // Номер ошибки для details.php?cerror=
        $cerror = match ((string)array_key_first($handler->get_errors())) {
            'invalid_torrent'  => 1,
            'missing_message'  => 2,
            'flooding'         => 3,
            'message_too_long' => 4,
            'closed'           => 5,
            default            => 0,
        };
        comment_refuse(implode(' ', $handler->get_friendly_errors()), $returnto, $cerror);
    }

    $url = get_comment_link($saved['cid'], $torrentid) . "#pid{$saved['cid']}";

    // Скрипту — адрес в JSON, обычной форме — сразу переход
    if (comment_is_ajax()) {
        header('Content-Type: application/json');
        echo json_encode(['redirect' => $url]);
    } else {
        header('Location: ' . htmlspecialchars_decode($url));
    }
    exit;
}








function displayAddCommentForm(int $torrentid): void
{
    global $db, $BASEURL, $lang, $smilies, $artcore;

    $res = $db->sql_query_prepared("SELECT name, owner FROM torrents WHERE id = ?", [$torrentid]);
    $arr = $res ? $db->fetch_array($res) : null;

    if (!$arr) {
        stderr($lang->global['notorrentid']);
    }

    stdhead(sprintf($lang->comment['addcomment'], $arr['name']), true, 'supernote');

    echo '
    <link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/comment_attachments.css">
    <link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/comment_form.css">
    <script defer src="' . $BASEURL . '/scripts/comment_form.js?ver=3"></script>
    ';

    require_once INC_PATH . '/editor.php';

    $editor   = insert_bbcode_editor($smilies, $BASEURL, 'commentText');
    $posthash = bin2hex(random_bytes(16));
    $uploader = render_attachment_uploader($posthash, (int)$artcore->user['id']);
    $titlez   = sprintf($lang->comment['addcomment'], htmlspecialchars_uni($arr['name']));

    $prefill = '';
    if (!empty($_GET['quote']) && is_string($_GET['quote'])) {
        // PHP уже раскодировал адрес; второй urldecode() портил в цитате «+» и «%»
        $prefill = htmlspecialchars($_GET['quote'], ENT_QUOTES);
    }

    $myPostKey  = htmlspecialchars($artcore->post_code ?? '', ENT_QUOTES);
    $scriptName = htmlspecialchars($_SERVER['SCRIPT_NAME'], ENT_QUOTES);
    $maxLength  = CommentDataHandler::max_length();   // 0 - стафф, без лимита
    $maxAttr    = $maxLength > 0 ? 'maxlength="' . $maxLength . '"' : '';

    echo <<<HTML
    <div class="container mt-3">
        <div class="comment-form-wrapper">

            <div class="comment-form-title">
                <i class="fa-regular fa-pen-to-square"></i>
                {$titlez}
            </div>

            {$editor['toolbar']}

            <form id="commentForm" method="post" name="compose"
                  action="{$scriptName}?action=add&tid={$torrentid}" novalidate>

                <div class="mb-3">
                    <label for="commentText" class="comment-form-label">
                        <i class="fa-regular fa-message me-1"></i> {$lang->comment['insertcomment']}
                    </label>
                    <textarea class="form-control comment-textarea"
                              id="commentText"
                              name="msgtext"
                              rows="6"
                              placeholder="Write your comment using BBCode..."
                              {$maxAttr}
                              aria-describedby="charCount"
                              required>{$prefill}</textarea>
                    <div id="charCount" class="comment-char-count">0 / {$maxLength}</div>
                </div>

                {$uploader}

                <input type="hidden" name="ctype" value="quickcomment">
                <input type="hidden" name="submit" value="1">
                <input type="hidden" name="my_post_key" value="{$myPostKey}">
                <div id="fileIdsContainer"></div>

                <div class="d-flex flex-wrap gap-3 mt-3 justify-content-end">
                    <button type="submit" class="btn btn-primary comment-submit-btn">
                        <i class="fa-regular fa-paper-plane"></i> Save Comment
                    </button>
                    <button type="reset" class="btn btn-outline-secondary comment-submit-btn">
                        <i class="fa-regular fa-rotate-right"></i> Clear
                    </button>
                </div>

                <div id="commentText_preview" class="comment-preview-box"></div>

            </form>

            {$editor['modal']}
        </div>
    </div>

    <div id="modalOverlay" class="custom-modal-overlay">
        <div class="custom-modal-box">
            <span id="modalIcon" class="modal-icon info">ℹ️</span>
            <div id="modalMessage" class="modal-message">Loading...</div>
            <button id="modalCloseBtn" class="modal-close-btn">Got it!</button>
        </div>
    </div>
HTML;

    displayRecentComments($torrentid);
    stdfoot();
    exit;
}







function displayRecentComments(int $torrentid): void
{
    global $db, $lang;

    $sql = "SELECT c.id, c.torrent AS torrentid, c.text, c.dateline, c.editreason, c.editedby, c.editedat,
                   u.id AS user, u.username, u.usergroup, u.usertitle, u.signature,
                   u.lastactive, u.lastvisit, u.invisible, u.postnum, u.threadnum, u.added, u.comms,
                   u.avatar AS useravatar, u.avatardimensions,
                   g.title AS grouptitle, g.namestyle,
                   uu.username AS editedbyuname, gg.namestyle AS editbynamestyle
            FROM comments c
            LEFT JOIN users u ON u.id = c.user
            LEFT JOIN usergroups g ON g.gid = u.usergroup
            LEFT JOIN users uu ON uu.id = c.editedby
            LEFT JOIN usergroups gg ON gg.gid = uu.usergroup
            WHERE c.torrent = ?
            ORDER BY c.id DESC
            LIMIT 0,5";

    $res = $db->sql_query_prepared($sql, [$torrentid]);
    $allrows = [];

    if ($res && $db->num_rows($res) > 0) {
        while ($row = $db->fetch_array($res)) {
            $allrows[] = $row;
        }
    }

    if (count($allrows) > 0) {
        echo <<<HTML
        <div class="container-md">
            <div class="card border-0 mb-4">
                <div class="card-header rounded-bottom text-19 fw-bold">
                    {$lang->comment['order']}
                </div>
            </div>
        </div>
HTML;
        echo '<div class="container-md">';
        commenttable($allrows);
        echo '</div>';
    }
}

function handleEditAction(): void
{
    global $db, $artcore, $is_mod, $BASEURL, $lang;

    int_check($_GET['pid'] ?? 0);
    $commentid = (int)$_GET['pid'];

    $res = $db->sql_query_prepared('SELECT c.*, t.name, t.id as torrentid FROM comments AS c JOIN torrents AS t ON c.torrent = t.id WHERE c.id = ?', [$commentid]);
    $arr = $res ? $db->fetch_array($res) : null;
    
    if (!$arr) {
        stderr($lang->global['notorrentid']);
    }

    if ($arr['user'] != $artcore->user['id'] && !$is_mod) {
        print_no_permission(true);
    }

    if (!allowcomments((int)$arr['torrentid'])) {
        stderr($lang->comment['closed']);
    }

    if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit'])) {
        processEditComment($commentid, $arr);
    }

    displayEditCommentForm($commentid, $arr);
}

function processEditComment(int $commentid, array $commentData): void
{
    global $lang;

    if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        stderr($lang->global['error'] ?? 'Error', 'Invalid security token. Please refresh the page and try again.', 403, '403');
    }

    $reason  = $_POST['editreason'] ?? '';
    $handler = new CommentDataHandler('update');
    $handler->set_data([
        'cid'     => $commentid,
        'message' => comment_text(),
        'reason'  => is_string($reason) ? $reason : '',
    ] + comment_files_input());
    if (!$handler->validate_comment()) {
        stderr($lang->global['error'], implode(' ', $handler->get_friendly_errors()));
    }
    $handler->update_comment();

    $returnto = htmlspecialchars_decode(get_comment_link($commentid, $commentData['torrentid'])) . "#pid{$commentid}";
    
    header('Location: ' . $returnto);
    exit;
}

function displayEditCommentForm(int $commentid, array $commentData): void
{
    global $BASEURL, $lang, $smilies, $artcore;

    $page      = (int)($_GET['page'] ?? 0);
    $actionUrl = htmlspecialchars($_SERVER['SCRIPT_NAME'], ENT_QUOTES) . '?action=edit&amp;pid=' . $commentid . ($page ? '&amp;page=' . $page : '');
    $returnto  = get_comment_link($commentid, $commentData['torrentid']) . "#pid{$commentid}";
    $myPostKey = htmlspecialchars($artcore->post_code ?? '', ENT_QUOTES);

    // Название и текст из БД — экранируем: иначе </textarea><script> в комментарии выполнится у редактора
    $safeName = htmlspecialchars_uni((string)$commentData['name']);
    $safeText = htmlspecialchars_uni((string)$commentData['text']);

    stdhead(sprintf($lang->comment['adit'], $commentData['name']));
    echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/comment_attachments.css">';
    require_once INC_PATH . '/editor.php';
    
    $editor = insert_bbcode_editor($smilies, $BASEURL, 'commentText');
    // Комментарий уже длиннее лимита: укоротить можно, дописать нельзя (как в CommentDataHandler)
    $maxLength = CommentDataHandler::max_length();   // 0 - стафф, без лимита
    $maxLength = $maxLength > 0 ? max($maxLength, mb_strlen(str_replace("\r\n", "\n", (string)$commentData['text']))) : 0;
    $maxAttr   = $maxLength > 0 ? 'maxlength="' . $maxLength . '"' : '';
    $lblReason = htmlspecialchars((string)($lang->global['postbit_editreason'] ?? 'Edit Reason'), ENT_QUOTES);

    // Load existing attachments for this comment
    $existing_atts = get_comment_attachments($commentid);
    $posthash = bin2hex(random_bytes(16));
    $uploader = render_attachment_uploader($posthash, (int)$artcore->user['id'], $existing_atts, $commentid);

    echo <<<HTML
<div class="container my-4">
    <h2>Edit Comment for: <strong>{$safeName}</strong></h2>
    {$editor['toolbar']}
    
    <form method="post" name="compose" action="{$actionUrl}">
        <input type="hidden" name="returnto" value="{$returnto}">
        <input type="hidden" name="my_post_key" value="{$myPostKey}">
        <div class="mb-3">
            <label for="commentText" class="form-label">Comment Text</label>
            <textarea class="form-control" id="commentText" name="msgtext" rows="8" {$maxAttr}>{$safeText}</textarea>
            <div id="charCount" class="form-text text-end">0 / {$maxLength}</div>
        </div>
        <div class="mb-3">
            <label for="editReason" class="form-label">{$lblReason}</label>
            <input type="text" class="form-control" id="editReason" name="editreason" maxlength="150" autocomplete="off">
        </div>
        {$uploader}
        <div id="fileIdsContainer"></div>
        <button type="submit" name="submit" class="btn btn-primary">Save Changes</button>
    </form>
    
    {$editor['modal']}
    <hr>
</div>
HTML;

    stdfoot();
    exit;
}

function handleEdit2Action(): void
{
    global $db, $artcore, $is_mod, $lang;

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    if (!verify_post_check((string)($input['my_post_key'] ?? ''), true)) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page and try again.']);
        exit;
    }

    $msgtext = trim((string)($input['text'] ?? ''));

    // JSON-обработчик: int_check() отдал бы HTML-страницу, поэтому проверяем сами и отвечаем JSON
    if (!is_valid_id($input['pid'] ?? null) || !is_valid_id($input['tid'] ?? null) || $msgtext === '') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Missing or invalid data.']);
        exit;
    }

    $commentid = (int)$input['pid'];
    $torrentid = (int)$input['tid'];

    $res = $db->sql_query_prepared('SELECT c.*, t.name, t.id AS torrentid FROM comments AS c JOIN torrents AS t ON c.torrent = t.id WHERE c.id = ? LIMIT 1', [$commentid]);
    $arr = $res ? $db->fetch_array($res) : null;

    if (!$arr) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $lang->global['notorrentid']]);
        exit;
    }

    if ($arr['user'] != $artcore->user['id'] && !$is_mod) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'You don\'t have permission to edit this comment.']);
        exit;
    }

    if (!allowcomments((int)$arr['torrentid'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $lang->comment['closed']]);
        exit;
    }

    $reason  = $input['reason'] ?? '';
    $handler = new CommentDataHandler('update');
    $handler->set_data(['cid' => $commentid, 'message' => $msgtext, 'reason' => is_string($reason) ? $reason : '']);
    if (!$handler->validate_comment()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => implode(' ', $handler->get_friendly_errors())]);
        exit;
    }
    $handler->update_comment();

    // Return updated comment HTML
    $sql = "SELECT c.id, c.torrent AS torrentid, c.text, c.dateline, c.editreason, c.editedby, c.editedat,
                   u.id AS user, u.username, u.usergroup, u.usertitle, u.signature,
                   u.lastactive, u.lastvisit, u.invisible, u.avatar AS useravatar, u.avatardimensions,
                   g.title AS grouptitle, g.namestyle,
                   uu.username AS editedbyuname, gg.namestyle AS editbynamestyle,
                   t.name AS torrent_name
            FROM comments c
            LEFT JOIN users u ON u.id = c.user
            LEFT JOIN usergroups g ON g.gid = u.usergroup
            LEFT JOIN users uu ON uu.id = c.editedby
            LEFT JOIN usergroups gg ON gg.gid = uu.usergroup
            LEFT JOIN torrents t ON t.id = c.torrent
            WHERE c.id = ?
            LIMIT 1";

    $q = $db->sql_query_prepared($sql, [$commentid]);
    $row = $q ? $db->fetch_array($q) : null;

    if (!$row) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Updated row not found']);
        exit;
    }

    global $torrent, $postcounter;
    $torrent = ['name' => $row['torrent_name'] ?? $arr['name']];
    // Номер комментария: сколько комментариев у раздачи до него; единицу прибавит commenttable()
    $num_res     = $db->sql_query_prepared("SELECT COUNT(id) AS num FROM comments WHERE torrent = ? AND id < ?", [(int)($row['torrentid'] ?? 0), $commentid]);
    $num_row     = $num_res ? $db->fetch_array($num_res) : null;
    $postcounter = (int)($num_row['num'] ?? 0);
    // Вложения этого комментария, иначе они пропадут с экрана до обновления страницы
    $GLOBALS['all_attachments'] = [$commentid => get_comment_attachments($commentid)];

    require_once INC_PATH . '/commenttable.php';

    $level = ob_get_level();
    ob_start();
    $html = commenttable([$row], '', '', false, false, true);
    
    while (ob_get_level() > $level) { 
        ob_end_clean(); 
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'pid' => $commentid, 'html' => $html]);
    exit;
}

function handleDeleteAction(): void
{
    global $db, $artcore, $is_mod, $BASEURL;

    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    if (!verify_post_check((string)($input['my_post_key'] ?? ''), true)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page and try again.']);
        exit;
    }

    // JSON-обработчик: int_check() отдал бы HTML-страницу, поэтому проверяем сами и отвечаем JSON
    if (!is_valid_id($input['pid'] ?? null) || !is_valid_id($input['tid'] ?? null)) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
        exit;
    }

    $commentid = (int)$input['pid'];
    $torrentid = (int)$input['tid'];

    $res = $db->sql_query_prepared('SELECT torrent, user FROM comments WHERE id = ?', [$commentid]);
    $arr = $res ? $db->fetch_array($res) : null;

    if (!$arr) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Comment not found']);
        exit;
    }

    // Владелец комментария или модератор
    if ($arr['user'] != $artcore->user['id'] && !$is_mod) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    $torrentid  = (int)$arr['torrent'];

    $deleted = (new CommentDataHandler('delete'))->delete_comments([$commentid]);

    if (!$deleted) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Comment not found']);
        exit;
    }

    $torrent_link = $BASEURL . '/' . get_torrent_link($torrentid);
    $log_message = sprintf(
        'User %s (UID %d) deleted a comment (CID %d) from <a href="%s">Torrent #%d</a>',
        $artcore->user['username'],
        (int)$artcore->user['id'],
        $commentid,
        $torrent_link,
        $torrentid
    );

    write_log($log_message);

    header('Content-Type: application/json');
    echo json_encode(['success' => true]);
    exit;
}

function handleMassDeleteAction(): void
{
    global $artcore, $BASEURL;

    $is_mod = is_mod($artcore->usergroup);

    if (!$is_mod) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page and try again.']);
        exit;
    }

    $comment_ids = is_string($_POST['comment_ids'] ?? null) ? array_filter(array_map('intval', explode(',', $_POST['comment_ids']))) : [];
    if (!$comment_ids) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
        exit;
    }

    // Одной операцией; уже удалённые другим модератором пропускаются
    $deleted       = (new CommentDataHandler('delete'))->delete_comments($comment_ids);
    $deleted_count = count($deleted);
    $deleted_from  = [];   // ссылки на раздачи, с которых что-то удалено, для лога
    foreach ($deleted as $row) {
        $deleted_from[$row['torrent']] = '<a href="' . $BASEURL . '/' . get_torrent_link($row['torrent']) . '">Torrent #' . $row['torrent'] . '</a>';
    }

    if ($deleted_count > 0) {
        $log_message = sprintf(
            'Mass Comment Delete: User %s (UID %d) deleted %d comment%s from %s',
            $artcore->user['username'],
            (int)$artcore->user['id'],
            $deleted_count,
            $deleted_count > 1 ? 's' : '',
            implode(', ', $deleted_from)
        );
        write_log($log_message);
    }

    header('Content-Type: application/json');
    echo json_encode($deleted_count > 0
        ? ['success' => true, 'deleted' => $deleted_count]
        : ['success' => false, 'error' => 'Comment not found']);
    exit;
}

function handleMergeAction(): void
{
    global $db, $artcore, $BASEURL;

    $is_mod = is_mod($artcore->usergroup);
    if (!$is_mod) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied']);
        exit;
    }

    if (!verify_post_check((string)($_POST['my_post_key'] ?? ''), true)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid security token. Please refresh the page and try again.']);
        exit;
    }

    $comment_ids = is_string($_POST['comment_ids'] ?? null) ? explode(',', $_POST['comment_ids']) : [];
    $handler     = new CommentDataHandler('update');
    $merged      = $handler->merge_comments($comment_ids);
    if ($merged === false) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => implode(' ', $handler->get_friendly_errors())]);
        exit;
    }
    ['cid' => $masterid, 'tid' => $torrentid, 'removed' => $mergedIds] = $merged;
    $removed = count($mergedIds);

    $torrent_link = $BASEURL . '/' . get_torrent_link($torrentid);
    $log_message = sprintf(
        'Comment Merge: User %s (UID %d) merged %d comment(s) into comment #%d on <a href="%s">Torrent #%d</a>',
        $artcore->user['username'],
        (int)$artcore->user['id'],
        $removed,
        $masterid,
        $torrent_link,
        $torrentid
    );
    write_log($log_message);

    // Возвращаем обновлённый HTML мастер-комментария (та же схема, что и в handleEdit2Action)
    $sql = "SELECT c.id, c.torrent AS torrentid, c.text, c.dateline, c.editreason, c.editedby, c.editedat,
                   u.id AS user, u.username, u.usergroup, u.usertitle, u.signature,
                   u.lastactive, u.lastvisit, u.invisible, u.avatar AS useravatar, u.avatardimensions,
                   g.title AS grouptitle, g.namestyle,
                   uu.username AS editedbyuname, gg.namestyle AS editbynamestyle,
                   t.name AS torrent_name
            FROM comments c
            LEFT JOIN users u ON u.id = c.user
            LEFT JOIN usergroups g ON g.gid = u.usergroup
            LEFT JOIN users uu ON uu.id = c.editedby
            LEFT JOIN usergroups gg ON gg.gid = uu.usergroup
            LEFT JOIN torrents t ON t.id = c.torrent
            WHERE c.id = ?
            LIMIT 1";

    $q   = $db->sql_query_prepared($sql, [$masterid]);
    $row = $q ? $db->fetch_array($q) : null;

    global $torrent, $postcounter;
    $torrent     = ['name' => $row['torrent_name'] ?? ''];
    // Номер комментария: сколько комментариев у раздачи до него; единицу прибавит commenttable()
    $num_res     = $db->sql_query_prepared("SELECT COUNT(id) AS num FROM comments WHERE torrent = ? AND id < ?", [(int)($row['torrentid'] ?? 0), $masterid]);
    $num_row     = $num_res ? $db->fetch_array($num_res) : null;
    $postcounter = (int)($num_row['num'] ?? 0);
    // Вложения этого комментария, иначе они пропадут с экрана до обновления страницы
    $GLOBALS['all_attachments'] = [$masterid => get_comment_attachments($masterid)];

    require_once INC_PATH . '/commenttable.php';

    $level = ob_get_level();
    ob_start();
    $html = commenttable([$row], '', '', false, false, true);
    while (ob_get_level() > $level) {
        ob_end_clean();
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success'     => true,
        'master_id'   => $masterid,
        'removed_ids' => $mergedIds,
        'html'        => $html,
    ]);
    exit;
}