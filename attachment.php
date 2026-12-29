<?php
declare(strict_types=1);

define('IN_ARTCORE',    1);
define('THIS_SCRIPT','attachment.php');
define('SCRIPTNAME', 'attachment.php');
define('IN_FORUM',   true);

require_once 'global.php';

$lang->load('messages');

/** Вложения нет или его нельзя показать. */
function attachment_missing(string $key = 'error_invalidattachment'): never
{
    global $lang;
    stderr($lang->messages[$key] ?? 'Invalid attachment.', '', 404, '404');
    exit;
}

// ── AID / PID ─────────────────────────────────────────────────────────────────
// ?aid=5 — файл, ?thumbnail=5 — миниатюра вложения 5, ?aid=5&action=download — всегда скачать
$isThumbnail = isset($artcore->input['thumbnail']);
$aid         = $artcore->get_input($isThumbnail ? 'thumbnail' : 'aid', ArtCore::INPUT_INT);
$pid         = $artcore->get_input('pid', ArtCore::INPUT_INT);

if ($aid <= 0 && $pid <= 0) {
    attachment_missing();
}

// ── Загрузка вложения ─────────────────────────────────────────────────────────
$query      = $aid > 0
    ? $db->sql_query_prepared("SELECT * FROM attachments WHERE aid = ?", [$aid])
    : $db->sql_query_prepared("SELECT * FROM attachments WHERE pid = ? ORDER BY aid LIMIT 1", [$pid]);
$attachment = $query ? $db->fetch_array($query) : null;

if (!$attachment || ($isThumbnail && $attachment['thumbnail'] === '')) {
    attachment_missing();
}

// ── Тип файла ─────────────────────────────────────────────────────────────────
$attachtypes = (array)$cache->read('attachtypes');
$ext         = get_extension($attachment['filename']);

if (empty($attachtypes[$ext])) {
    attachment_missing();
}

$attachtype = $attachtypes[$ext];
$pid        = (int)$attachment['pid'];
$isSmall    = $attachment['thumbnail'] === 'SMALL';   // картинка и так маленькая, отдельной миниатюры нет

// ── Проверка доступа ──────────────────────────────────────────────────────────
// Только для вошедших (у гостя тоже есть $artcore->user, но с id 0)
$viewer_uid = (int)($artcore->user['id'] ?? 0);
if ($viewer_uid <= 0) {
    print_no_permission();
}

$is_mod = is_mod($artcore->usergroup);
$is_own = (int)$attachment['uid'] === $viewer_uid;

if ($pid > 0 || !$is_own) {
    $post = $pid > 0 ? get_post($pid) : false;
    if (!$post) {
        attachment_missing('error_invalidpost');
    }

    $thread = get_thread($post['tid']);
    if (!$thread) {
        attachment_missing('error_invalidthread');
    }

    // Те же правила, что у самой темы (showthread.php): права на раздел, «только свои темы», пароль форума
    $fid        = (int)$thread['fid'];
    $forum      = get_forum($fid);
    $forumperms = forum_permissions($fid);
    if (!$forum || empty($forumperms['canview']) || empty($forumperms['canviewthreads'])
        || (!empty($forumperms['canonlyviewownthreads']) && (int)$thread['uid'] !== $viewer_uid)
        || !forum_password_validated($forum, true, true)
    ) {
        print_no_permission();
    }

    // Право «Может скачивать вложения». Миниатюры и маленькие картинки видны и без него: они часть поста
    if (empty($forumperms['candlattachments']) && !$isThumbnail && !$isSmall) {
        print_no_permission();
    }

    // Неодобренные и удалённые темы, посты и вложения — только staff и автор
    $is_own = $is_own || (int)$post['uid'] === $viewer_uid;
    if (!$is_mod && !$is_own
        && ((int)$thread['visible'] !== 1 || (int)$post['visible'] !== 1 || (int)$attachment['visible'] !== 1)
    ) {
        print_no_permission();
    }
}

// ── Файл на диске ─────────────────────────────────────────────────────────────
$sendThumb = $isThumbnail && !$isSmall;
$filePath  = TSDIR . '/uploads/' . ($sendThumb ? $attachment['thumbnail'] : $attachment['attachname']);
$handle    = is_file($filePath) ? @fopen($filePath, 'rb') : false;

if (!$handle) {
    attachment_missing();
}

// ── Счётчик скачиваний ────────────────────────────────────────────────────────
if (!$isThumbnail) {
    $db->sql_query_prepared("UPDATE attachments SET downloads = downloads + 1 WHERE aid = ?", [(int)$attachment['aid']]);
}

// ── Тип и способ показа ───────────────────────────────────────────────────────
if ($sendThumb) {
    $filetype = match (get_extension($attachment['thumbnail'])) {
        'gif'                => 'image/gif',
        'bmp'                => 'image/bmp',
        'png'                => 'image/png',
        'jpg', 'jpeg', 'jpe' => 'image/jpeg',
        'webp'               => 'image/webp',
        default              => 'application/octet-stream',
    };
} else {
    $filetype = $attachment['filetype'] ?: 'application/octet-stream';
}

$inlineTypes = [
    'application/pdf', 'image/bmp', 'image/gif',
    'image/jpeg', 'image/pjpeg', 'image/png',
    'image/webp', 'text/plain',
];
$inline = $isThumbnail
    || (in_array($filetype, $inlineTypes, true)
        && empty($attachtype['forcedownload'])
        && $artcore->get_input('action') !== 'download');

// Имя: простая копия латиницей для старых программ и настоящее в UTF-8 (RFC 6266), кавычки и кириллица целы
$filename = trim((string)preg_replace('~[\x00-\x1F\x7F/\\\\]+~u', '_', (string)$attachment['filename']));
$ascii    = (string)preg_replace('~[^\x20-\x7E]|["%]~u', '_', $filename);

// ── Отдача файла ──────────────────────────────────────────────────────────────
// Буферы закрываем: иначе весь файл копится в памяти, а сжатие портит Content-Length
while (ob_get_level() > 0) {
    ob_end_clean();
}
header_remove('Content-Encoding');

// Браузер не должен угадывать тип сам, даже если он не совпал с содержимым
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $filetype);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Length: ' . (int)(fstat($handle)['size'] ?? 0));

fpassthru($handle);
fclose($handle);
