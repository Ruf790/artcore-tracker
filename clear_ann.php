<?php
declare(strict_types=1);

/**
 * Отметить объявление трекера как прочитанное (кнопка «Прочитано» в окне объявления, header.php).
 * Только AJAX: POST id + my_post_key, ответ JSON {"success": bool}. Страница не перезагружается.
 */

require_once 'global.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$answer = static function (int $status, bool $success): never {
    http_response_code($status);
    echo json_encode(['success' => $success]);
    exit;
};

if ($artcore->request_method !== 'post') {
    header('Allow: POST');
    $answer(405, false);
}

if (empty($artcore->user['id']) || !verify_post_check($artcore->get_input('my_post_key'), true)) {
    $answer(403, false);
}

// Уже прочитано (второй клик, другая вкладка) — просмотр второй раз не считаем
if ($artcore->user['announce_read'] === 'no') {
    $db->sql_query_prepared("UPDATE users SET announce_read = 'yes' WHERE id = ?", [(int)$artcore->user['id']]);

    $announcement_id = $artcore->get_input('id', ArtCore::INPUT_INT);
    if ($announcement_id > 0) {
        $db->sql_query_prepared("UPDATE announcements SET views = views + 1 WHERE id = ?", [$announcement_id]);
    }
}

$answer(200, true);
