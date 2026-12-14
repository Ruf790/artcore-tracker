<?php
declare(strict_types=1);

define('SKIP_LOCATION_SAVE', true);
define('DEBUGMODE', false);

require 'global.php';
gzip();

function show_msg(string $message = '', bool $error = false): void
{
    global $shoutboxcharset, $charset;
    header('Expires: Sat, 1 Jan 2000 01:00:00 GMT');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
    header('Cache-Control: no-cache, must-revalidate');
    header('Pragma: no-cache');
    // $shoutboxcharset может быть не задан - тогда заголовок уходил с пустым charset=
    header('Content-type: text/html; charset=' . ($shoutboxcharset ?: ($charset ?? 'UTF-8')));
    if ($error) {
        exit('<error>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</error>');
    }
    exit($message);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$CURUSER || !is_mod($usergroups)) {
    http_response_code(403);
    exit();
}

if (!isset($_POST['tid']) || !is_valid_id($_POST['tid'])) {
    show_msg($lang->global['notorrentid'], true);
}

$id = (int)$_POST['tid'];

$query  = $db->sql_query_prepared('SELECT t_link FROM torrents WHERE id = ?', [$id]);
if ($db->num_rows($query) == 0) {
    show_msg($lang->global['notorrentid'], true);
}

$result    = $db->fetch_array($query);
$oldt_link = $result['t_link'] ?? '';

if (!$oldt_link) {
    show_msg($lang->global['notorrentid'], true);
}

// Ссылку на IMDb берём из сохранённой карточки. Ищем именно imdb.com/title/tt… (любые кавычки/регистр),
// а не первый попавшийся <a href='…'>: в карточке есть и другие ссылки (официальный сайт, трейлер).
if (!preg_match('~href\s*=\s*["\'](https?://(?:www\.|m\.)?imdb\.com/title/tt\d+[^"\']*)["\']~i', $oldt_link, $imdblink)) {
    // раньше здесь скрипт молча завершался - кнопка «Обновить» просто ничего не делала
    show_msg('IMDb link not found in the saved data', true);
}

$t_link = html_entity_decode($imdblink[1], ENT_QUOTES, 'UTF-8');

include_once INC_PATH . '/imdb_parser.php';   // перезаписывает $t_link готовым HTML карточки

// TMDB не ответил или не нашёл фильм: старую карточку НЕ затираем сообщением об ошибке.
// Раньше в БД записывался блок «Error fetching IMDb data», в нём нет ссылки на IMDb,
// и обновить карточку этой раздачи кнопкой было уже невозможно.
if (!empty($imdb_error)) {
    show_msg('IMDb update failed: ' . $imdb_error, true);
}

$db->sql_query_prepared('UPDATE torrents SET t_link = ? WHERE id = ?', [$t_link, $id]);
include_once INC_PATH . '/functions_imdb_card.php';
$lang->load('details');
show_msg((string)imdb_card_html($t_link));
