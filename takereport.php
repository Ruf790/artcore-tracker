<?php
// takereport.php
declare(strict_types=1);


define("IN_ARTCORE", 1);

require_once 'global.php';

require_once INC_PATH.'/datahandler.php';

require_once INC_PATH . '/functions_pm.php';

$lang->load('takereport');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}



// Максимальная длина описания (символы, не байты) — та же, что в report_user.js
const REPORT_DESC_MAX = 2000;

/** Отказ в JSON. error — первая ошибка: формы раздач и форума читают только её, errors и fields — форма профиля. */
function report_refuse(int $code, string|array $errors, array $fields = []): never
{
    $errors = array_values((array)$errors);
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $errors[0], 'errors' => $errors, 'fields' => $fields], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Строка из формы. Массив (reason[]=x) — пустая строка, а не фатальная ошибка. */
function report_input(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim(mb_scrub($value, 'UTF-8')) : '';
}

/**
 * Текст жалобы: строка вида «--- ADMIN NOTES ---» служебная, админка режет по ней описание.
 * Черточки убираем, иначе жалобщик мог подделать заметку персонала.
 */
function report_text(string $text): string
{
    $text = (string)preg_replace('/\R/u', "\n", $text);
    return (string)preg_replace('/^\h*([-=]{3,})\h*(.*?)\h*[-=]{3,}\h*$/mu', '$2', $text);
}

// Проверяем метод запроса
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    report_refuse(405, $lang->takereport['err_method']);
}

// CSRF
if (!verify_post_check(report_input('my_post_key'), true)) {
    report_refuse(403, $lang->takereport['err_csrf']);
}



/**
 * Возвращает безопасный URL для редиректа: только относительный путь
 * или абсолютный URL на том же домене. Никогда не доверяем HTTP_REFERER
 * напрямую — это заголовок, который полностью контролирует клиент.
 */
function safe_redirect_target(?string $url, string $fallback = 'index.php'): string
{
    global $BASEURL;

    if (empty($url)) {
        return $fallback;
    }

    // «/\сайт» браузер читает как «//сайт», управляющие символы в адресе не нужны вовсе
    if (preg_match('#[\\\\\x00-\x20]#', $url)) {
        return $fallback;
    }

    // Относительный путь (не начинается с схемы/двух слэшей) - безопасен как есть
    if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) && !str_starts_with($url, '//')) {
        return $url;
    }

    // Абсолютный URL - разрешаем только если хост совпадает с BASEURL
    $urlHost  = parse_url($url, PHP_URL_HOST);
    $baseHost = parse_url($BASEURL, PHP_URL_HOST);

    if ($urlHost !== null && $baseHost !== null && strcasecmp($urlHost, $baseHost) === 0) {
        return $url;
    }

    return $fallback;
}

// Получаем и валидируем данные с использованием фильтров PHP 8.5
$type        = report_input('type') ?: 'torrent';
$reported_id = (int)filter_input(INPUT_POST, 'reported_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$addedby     = (int)filter_input(INPUT_POST, 'addedby', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$reason      = report_input('reason');
$description = report_text(report_input('description'));
$additional_info = report_text(report_input('additional_info'));
$evidence_links  = report_text(report_input('evidence_links'));
$rule_violation  = report_input('rule_violation');
$reported_user_id = 0;   // автор объекта — только из базы, ниже

// В базе (enum) пост форума называется forumpost
if ($type === 'post') {
    $type = 'forumpost';
}
if (!in_array($type, ['torrent', 'comment', 'user', 'forumpost'], true)) {
    report_refuse(400, $lang->takereport['err_type']);
}

// Проверка обязательных полей.
// $fields — имена полей формы с ошибками: по ним JS подсвечивает поля,
// не разбирая текст ошибки (он теперь переведён).
$errors = [];
$fields = [];
if ($reason === '') {
    $errors[] = $lang->takereport['err_reason_required'];
    $fields[] = 'reason';
}

if ($reported_id <= 0) {
    $errors[] = $lang->takereport['err_item_id'];
}

// Проверка что пользователь авторизован
if (empty($artcore->user['id'])) {
    $errors[] = $lang->takereport['err_login'];
}

// Проверка что addedby совпадает с текущим пользователем
if ($addedby !== (int)($artcore->user['id'] ?? 0)) {
    $errors[] = $lang->takereport['err_user_id'];
}

// Автор жалобы и сам объект — только по данным из базы, а не из формы.
// Раньше reported_user_id брался из скрытого поля: на анонимной раздаче он раскрывал
// владельца в коде страницы, а подменив его, можно было «пожаловаться» на любого пользователя.
$db_forum_id = $db_thread_id = 0;
if ($reported_id > 0) {
    $owner_q = $db->sql_query_prepared(match ($type) {
        'torrent'   => "SELECT owner AS uid FROM torrents WHERE id = ? LIMIT 1",
        'comment'   => "SELECT user AS uid FROM comments WHERE id = ? LIMIT 1",
        'user'      => "SELECT id AS uid FROM users WHERE id = ? LIMIT 1",
        'forumpost' => "SELECT uid, fid, tid FROM posts WHERE pid = ? LIMIT 1",
    }, [$reported_id]);
    $owner_row = $owner_q ? $db->fetch_array($owner_q) : null;
    if (!$owner_row) {
        $errors[] = $lang->takereport['err_item_id'];   // такого объекта нет
    } else {
        $reported_user_id = (int)$owner_row['uid'];
        $db_forum_id      = (int)($owner_row['fid'] ?? 0);
        $db_thread_id     = (int)($owner_row['tid'] ?? 0);
    }
}

// Длина — в символах: strlen() считал байты, и русский текст отсекался вдвое раньше.
// Причина и правило — короткие коды из списков формы.
foreach ([
    'reason'          => [$reason, 50],
    'rule_violation'  => [$rule_violation, 50],
    'description'     => [$description, REPORT_DESC_MAX],
    'additional_info' => [$additional_info, REPORT_DESC_MAX],
    'evidence_links'  => [$evidence_links, REPORT_DESC_MAX],
] as $field => [$value, $max]) {
    if (mb_strlen($value, 'UTF-8') > $max) {
        $errors[] = sprintf($lang->takereport[$field === 'description' ? 'err_desc_long' : 'err_field_long'], $max);
        $fields[] = $field;
    }
}

// Если есть ошибки - возвращаем их
if ($errors) {
    report_refuse(400, $errors, $fields);
}

// Одна жалоба на объект, пока её не рассмотрели. После закрытия персоналом можно пожаловаться снова
$dup_q = $db->sql_query_prepared(
    "SELECT id FROM reports WHERE addedby = ? AND type = ? AND reported_id = ? AND dealtwith = 0 LIMIT 1",
    [$addedby, $type, $reported_id]
);
if ($dup_q && $db->num_rows($dup_q) > 0) {
    report_refuse(409, $lang->takereport['err_duplicate']);
}

// Проверка CAPTCHA (реальная, серверная - см. report_captcha.php)
$captcha_response = report_input('captcha_response');
$session_captcha  = $_SESSION['report_captcha'] ?? null;

// Код одноразовый - удаляем сразу, независимо от результата проверки,
// чтобы его нельзя было подобрать перебором на одном и том же запросе.
unset($_SESSION['report_captcha']);




$captcha_valid = false;
if (!empty($session_captcha['code']) && $captcha_response !== '') {
    $not_expired = (time() - (int)($session_captcha['created'] ?? 0)) < 600; // 10 минут
    if ($not_expired && hash_equals(strtoupper($session_captcha['code']), strtoupper($captcha_response))) {
        $captcha_valid = true;
    }
}

if (!$captcha_valid) {
    report_refuse(400, $lang->takereport['err_captcha'], ['captcha']);
}

// Примечание: жалобы принимаются только от залогиненных пользователей —
// это уже гарантирует проверка выше (err_login).
// Анонимные жалобы через CAPTCHA сейчас не поддерживаются; если это нужно —
// потребуется отдельно генерировать/показывать капчу в самой форме жалобы.

// Проверка частоты отправки (анти-спам) - не применяется к модераторам и выше
$is_mod = is_mod($artcore->usergroup);
if (!$is_mod && !can_submit_report((int)$artcore->user['id'])) {
    report_refuse(429, $lang->takereport['err_rate_limit']);
}

// Подготавливаем данные
$added = time();
$ip = get_ip();


// Объединяем все в одно поле description.
// Разделители пишутся в БД и читаются стаффом в админке — как и логи,
// они остаются на английском, чтобы данные не зависели от языка автора жалобы.
$full_description = $description;
if (!empty($additional_info))
{
    $full_description .= "\n\n--- ADDITIONAL INFORMATION ---\n" . $additional_info;
}
if (!empty($evidence_links))
{
    $full_description .= "\n\n--- EVIDENCE LINKS ---\n" . $evidence_links;
}



// Подготавливаем массив для вставки
$insert_report = [
    "addedby" => (int)$artcore->user['id'],
    "added" => $added,
    "reported_id" => $reported_id,
    "reported_user_id" => $reported_user_id,
    "type" => $type,
    "reason" => $reason,
    "description" => $full_description,
    "ip_address" => $ip
];



// ДОПОЛНИТЕЛЬНЫЕ ПОЛЯ ДЛЯ FORUMPOST
if ($type === 'forumpost')
{
    // Форум и тема — из самого поста в базе, а не из скрытых полей формы
    $forum_id = $db_forum_id;
    $thread_id = $db_thread_id;

    $insert_report['forum_id'] = $forum_id;
    $insert_report['thread_id'] = $thread_id;

    // Опциональные поля из формы
    if ($rule_violation) {
        $insert_report['rule_violation'] = $rule_violation;
    }
}



try {
    // Вставляем отчет в базу
    $columns      = array_keys($insert_report);
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $db->sql_query_prepared(
        "INSERT INTO reports (" . implode(', ', $columns) . ") VALUES ({$placeholders})",
        array_values($insert_report)
    );

    // Получаем ID вставленной записи
    $report_id = $db->insert_id();

    if (!$report_id) {
        throw new RuntimeException("Failed to insert report into database");
    }

    // Логируем успешное создание отчета
    write_log(
        "Report #{$report_id} created successfully by user #{$addedby} for {$type} #{$reported_id}"
    );

    // Отправляем уведомление модераторам
    send_moderator_notification($type, $reported_id, $reason, (int)$report_id);

    // Подготавливаем ответ
    $response = [
        'success' => true,
        'message' => $lang->takereport['msg_success'],
        'report_id' => $report_id,
        'redirect' => get_redirect_url()
    ];

    // Если это AJAX запрос
    if (is_ajax_request()) {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }

    // Для обычных запросов - редирект
    header("Location: " . $response['redirect']);
    exit;

} catch (Throwable $e) {
    // Логируем ошибку
    error_log("Report submission error: {$e->getMessage()} at {$e->getFile()}:{$e->getLine()}");

    // Без поля success: report.js ищет это слово в ответе и показал бы «Жалоба отправлена»
    if (is_ajax_request()) {
        report_refuse(500, $lang->takereport['err_submit_failed']);
    }

    // Для обычных запросов
    header('Location: ' . get_redirect_url(['reporterror' => 1, 'msg' => $lang->takereport['err_submit_failed']]));
    exit;
}


/**
 * Проверяет частоту отправки отчетов
 */
function can_submit_report(int $user_id): bool
{
    global $db;

    $time_limit = time() - 3600; // 1 час
    $query = $db->sql_query_prepared(
        "SELECT COUNT(*) AS cnt FROM reports WHERE addedby = ? AND added > ?",
        [$user_id, $time_limit]
    );
    $row = $query ? $db->fetch_array($query) : null;
    $count = (int)($row['cnt'] ?? 0);

    return $count < 5; // максимум 5 отчетов в час
}

/**
 * Проверяет AJAX запрос
 */
function is_ajax_request(): bool
{
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

/**
 * Страница, с которой пришла жалоба, с новыми параметрами вместо прежних reportsuccess / reporterror
 */
function get_redirect_url(array $params = ['reportsuccess' => 1]): string
{
    $url = strtok(safe_redirect_target($_SERVER['HTTP_REFERER'] ?? null), '#');
    [$path, $query] = explode('?', $url, 2) + [1 => ''];

    parse_str($query, $args);
    unset($args['reportsuccess'], $args['reporterror'], $args['msg']);

    return $path . '?' . http_build_query($args + $params);
}

/**
 * Отправляет уведомление модераторам
 */
function send_moderator_notification(string $type, int $reported_id, string $reason, int $report_id): void
{
    global $BASEURL;

    $moderators = get_moderators();

    if (empty($moderators)) {
        return;
    }

    // Не даём пользователю вставить свой BBCode в ЛС от системы
    $reason = str_replace(['[', ']'], ['(', ')'], $reason);

    $report_url = $BASEURL . '/admin/reports.php?action=view&id=' . $report_id;
    $link       = '[url=' . $report_url . ']' . $report_url . '[/url]';

    foreach ($moderators as $mod) {
       
		$t = get_lang_section('takereport', (string)($mod['language'] ?? ''));

        $type_label = $t['opt_type_' . $type] ?? ucfirst($type);

        $pm = [
            'subject' => sprintf($t['pm_mod_subject'], $report_id),
            'message' => sprintf($t['pm_mod_body'], $report_id, $type_label, $reported_id, $reason, $link),
            'touid'   => (int)$mod['id'],
        ];
        $pm['sender']['uid'] = -1;

        try {
            if (!send_pm($pm, -1, true)) {
                error_log("Report PM to user #{$mod['id']} was not sent (send_pm returned false)");
            }
        } catch (Throwable $e) {
            error_log("Report PM to user #{$mod['id']} failed: {$e->getMessage()}");
        }
    }
}




/**
 * Получает список модераторов
 */
function get_moderators(): array
{
    global $db;

    $result = $db->sql_query_prepared(
        "SELECT id, language FROM users
         WHERE enabled = 'yes' AND usergroup IN (SELECT gid FROM usergroups WHERE issupermod = ?)",
        [1]
    );

    $mods = [];
    while ($result && ($row = $db->fetch_array($result))) {
        $mods[] = $row;
    }
    return $mods;
}
