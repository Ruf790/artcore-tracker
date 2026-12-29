<?php
declare(strict_types=1);

define('IN_ARTCORE', 1);
define('THIS_SCRIPT', 'downloadsubs.php');
define('SCRIPTNAME', 'downloadsubs.php');

require './global.php';
require_once INC_PATH . '/functions_subtitles.php';


if (empty($artcore->user['id'])) {
    print_no_permission();
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    stderr('Error', 'Subtitle not found.');
}

$q = $db->sql_query_prepared("SELECT id, filename, origname FROM subs WHERE id = ? LIMIT 1", [$id]);
$sub = $q ? $db->fetch_array($q) : null;
if (!$sub) {
    stderr('Error', 'Subtitle not found.');
}

// Путь строго внутри папки subs (без выхода по ../ через filename)
$path = subs_dir() . '/' . basename((string)$sub['filename']);
$real = realpath($path);
$base = realpath(subs_dir());
if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
    stderr('Error', 'File is missing on disk.');
}

// Счётчик скачиваний (не критично, если упадёт)
$db->sql_query_prepared("UPDATE subs SET downloads = downloads + 1 WHERE id = ?", [$id]);

// Имя для скачивания
$name = (string)($sub['origname'] !== '' ? $sub['origname'] : ('subtitle-' . $id));
$safe = preg_replace('/[\\\\\/"\x00-\x1F]+/', '_', $name);   // безопасно для заголовка
$enc  = rawurlencode($name);

// Отдаём как вложение, никогда не исполняем (как download.php)
if (function_exists('ob_get_level')) {
    while (ob_get_level() > 0) { ob_end_clean(); }
}
header('Content-Description: File Transfer');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . $enc);
header('Content-Transfer-Encoding: binary');
header('Content-Length: ' . filesize($real));
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

readfile($real);
exit;
