<?php
declare(strict_types=1);

define('IN_ARTCORE', 1);
define('THIS_SCRIPT', 'subtitles.php');
define('SCRIPTNAME', 'subtitles.php');

require './global.php';
$lang->load('subtitles');
require_once INC_PATH . '/functions_subtitles.php';
require_once INC_PATH . '/functions_multipage.php';

// Лог бонусов (если система логирования установлена) — не обязателен для работы фичи
if (!function_exists('bonus_log') && is_file(INC_PATH . '/functions_bonuslog.php')) {
    require_once INC_PATH . '/functions_bonuslog.php';
}



if (empty($artcore->user['id'])) {
    print_no_permission();
}

$subsLang = (isset($lang->subtitles) && is_array($lang->subtitles)) ? $lang->subtitles : [];
$L = static fn(string $k, string $d): string => (string)($subsLang[$k] ?? $d);

$is_mod = is_mod($artcore->usergroup);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// Единый вывод страницы в стиле st-page (чтобы грузился st-ui.css и работали .st-card)
$subs_head = static function (string $title) use ($BASEURL): void {
    stdhead($title);
    echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=12">';
    echo '<div class="container-md st-page py-3">';
};
$subs_foot = static function (): void {
    echo '</div>';
    stdfoot();
};

// Куда вернуться (на страницу раздачи)
function subs_back(int $torrentid): string
{
    global $BASEURL;
    if ($torrentid > 0 && function_exists('get_torrent_link')) {
        return $BASEURL . '/' . get_torrent_link($torrentid);
    }
    return $BASEURL . '/browse.php';
}

// ── Удаление ──────────────────────────────────────────────────────────────
if ($action === 'delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check($_POST['my_post_key'] ?? '')) {
        stderr($L('err', 'Error'), $L('err_token', 'Invalid security token. Refresh the page and try again.'));
    }
    $sid = (int)($_POST['id'] ?? 0);
    if ($sid <= 0) {
        stderr($L('err', 'Error'), $L('err_notfound', 'Subtitle not found.'));
    }

    $q = $db->sql_query_prepared("SELECT id, torrentid, userid, filename FROM subs WHERE id = ? LIMIT 1", [$sid]);
    $sub = $q ? $db->fetch_array($q) : null;
    if (!$sub) {
        stderr($L('err', 'Error'), $L('err_notfound', 'Subtitle not found.'));
    }

    // Право: автор саба или стафф
    if (!$is_mod && (int)$sub['userid'] !== (int)$artcore->user['id']) {
        print_no_permission();
    }

    $db->sql_query_prepared("DELETE FROM subs WHERE id = ?", [$sid]);

    // Удаляем файл (строго внутри папки subs — без выхода по ../)
    $path = subs_dir() . '/' . basename((string)$sub['filename']);
    $real = realpath($path);
    $base = realpath(subs_dir());
    if ($real !== false && $base !== false && str_starts_with($real, $base . DIRECTORY_SEPARATOR) && is_file($real)) {
        @unlink($real);
    }

    redirect(subs_back((int)$sub['torrentid']), $L('ok_deleted', 'Subtitle deleted.'));
}

// ── Загрузка ──────────────────────────────────────────────────────────────
if ($action === 'upload') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check($_POST['my_post_key'] ?? '')) {
        stderr($L('err', 'Error'), $L('err_token', 'Invalid security token. Refresh the page and try again.'));
    }

    $torrentid = (int)($_POST['torrentid'] ?? 0);
    if ($torrentid <= 0) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }

    // Раздача существует?
    $q = $db->sql_query_prepared("SELECT id, owner FROM torrents WHERE id = ? LIMIT 1", [$torrentid]);
    $torrent = $q ? $db->fetch_array($q) : null;
    if (!$torrent) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }

    if (!subs_can_upload($torrent, $artcore->user, $is_mod)) {
        print_no_permission();
    }

    // Файл пришёл?
    if (!isset($_FILES['subfile']) || !is_array($_FILES['subfile']) || ($_FILES['subfile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        stderr($L('err', 'Error'), $L('err_no_file', 'No file received (or it is too large).'));
    }
    $file = $_FILES['subfile'];

    // Размер
    if ((int)$file['size'] <= 0 || (int)$file['size'] > subs_max_size()) {
        stderr($L('err', 'Error'), $L('err_size', 'File is empty or exceeds the size limit.'));
    }

    // Расширение по whitelist (имя файла пользователю не доверяем — берём только ext)
    $origname = (string)$file['name'];
    $ext = strtolower(pathinfo($origname, PATHINFO_EXTENSION));
    if (!in_array($ext, subs_allowed_exts(), true)) {
        stderr($L('err', 'Error'), $L('err_ext', 'This subtitle format is not allowed.'));
    }

    // Это действительно загруженный файл?
    if (!is_uploaded_file($file['tmp_name'])) {
        stderr($L('err', 'Error'), $L('err_upload', 'Upload failed.'));
    }

    // Папка хранения + защита от прямого доступа/исполнения
    $dir = subs_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        stderr($L('err', 'Error'), $L('err_dir', 'Subtitle storage is not writable. Contact the staff.'));
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Deny from all\nRequire all denied\n");
    }

    // Имя на диске — случайное, расширение только из whitelist
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    $dest   = $dir . '/' . $stored;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        stderr($L('err', 'Error'), $L('err_move', 'Could not save the file.'));
    }
    @chmod($dest, 0644);

    // Чистое исходное имя для показа/скачивания
    $origclean = preg_replace('/[\\\\\/\x00-\x1F]+/', '', $origname);
    $origclean = mb_substr(trim((string)$origclean), 0, 200);
    if ($origclean === '') {
        $origclean = 'subtitle.' . $ext;
    }

    $lang_val  = subs_normalize_lang((string)($_POST['lang'] ?? 'Other'));
    $anonymous = (($_POST['anonymous'] ?? '') === 'yes') ? 'yes' : 'no';

    // Субтитры, закрытие запроса и награда - одной операцией: всё или ничего
    $req = (int)($_POST['req'] ?? 0); // пришли по кнопке «Выполнить» - закрываем запрос
    $uid = (int)$artcore->user['id'];
    $db->transaction(function () use ($db, $torrentid, $uid, $stored, $origclean, $lang_val, $file, $anonymous, $req): bool {
        $db->sql_query_prepared(
            "INSERT INTO subs (torrentid, userid, filename, origname, lang, size, downloads, added, anonymous)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)",
            [$torrentid, $uid, $stored, $origclean, $lang_val, (int)$file['size'], TIMENOW, $anonymous]
        );
        $newSubId = (int)$db->insert_id();

        if ($req <= 0) {
            return true;
        }

        // FOR UPDATE: награду получает только один, даже если двое выполнили запрос одновременно
        $rq   = $db->sql_query_prepared("SELECT torrentid, status, bounty FROM subs_requests WHERE id = ? FOR UPDATE", [$req]);
        $rrow = $rq ? $db->fetch_array($rq) : null;
        if (!$rrow || (int)$rrow['torrentid'] !== $torrentid || $rrow['status'] !== 'open') {
            return true; // запрос уже закрыт: субтитры остаются, награды нет
        }

        $db->sql_query_prepared(
            "UPDATE subs_requests SET status = 'filled', filled_subid = ?, filled_by = ?, filled_at = ? WHERE id = ?",
            [$newSubId, $uid, TIMENOW, $req]
        );
        $bval = (float)$rrow['bounty'];
        subs_bonus_add($db, $uid, $bval);
        if ($bval > 0 && function_exists('bonus_log')) {
            bonus_log($uid, $bval, 'request', 'Bounty for filling request #' . $req, $req);
        }
        return true;
    });

    if (function_exists('write_log')) {
        write_log('Subtitle (' . $lang_val . ') uploaded for torrent ' . $torrentid . ' by ' . ($artcore->user['username'] ?? ('#' . (int)$artcore->user['id'])));
    }

    redirect(subs_back($torrentid) . '#subtitles', $L('ok_uploaded', 'Subtitle uploaded.'));
}

// ── Страница загрузки с правилами (subtitles.php?action=add&id=<id>) ────────
if ($action === 'add') {
    $tid = (int)($_GET['id'] ?? $_GET['torrentid'] ?? 0);
    $req = (int)($_GET['req'] ?? 0);

    $q = $db->sql_query_prepared("SELECT id, name, owner FROM torrents WHERE id = ? LIMIT 1", [$tid]);
    $t = $q ? $db->fetch_array($q) : null;
    if (!$t) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }
    if (!subs_can_upload($t, $artcore->user, $is_mod)) {
        print_no_permission();
    }

    // Награда за выполнение запроса (если пришли по кнопке «Выполнить»)
    $reqBounty = 0.0;
    if ($req > 0) {
        $bq   = $db->sql_query_prepared("SELECT bounty FROM subs_requests WHERE id = ? AND torrentid = ? AND status = 'open' LIMIT 1", [$req, $tid]);
        $brow = $bq ? $db->fetch_array($bq) : null;
        if ($brow) {
            $reqBounty = (float)$brow['bounty'];
        } else {
            $req = 0; // запрос уже закрыт/не к этой раздаче — не привязываем
        }
    }
    $rewardAlert = ($req > 0 && $reqBounty > 0)
        ? '<div class="alert alert-success py-2 mb-3"><i class="fa-solid fa-coins me-1"></i>'
            . $L('earn_label', 'You will earn') . ' <b>' . subs_fmt_points($reqBounty) . '</b> ' . $L('points', 'bonus points') . '.</div>'
        : '';

    $opts = '';
    foreach (subs_lang_list() as $lg) {
        $opts .= '<option value="' . htmlspecialchars($lg, ENT_QUOTES) . '">' . htmlspecialchars($lg, ENT_QUOTES) . '</option>';
    }
    $accept  = '.' . implode(',.', subs_allowed_exts());
    $maxsize = function_exists('mksize') ? mksize(subs_max_size()) : (subs_max_size() / 1048576) . ' MiB';
    $tname   = htmlspecialchars((string)($t['name'] ?? ('#' . $tid)), ENT_QUOTES, 'UTF-8');
    $tlink   = function_exists('get_torrent_link') ? ($BASEURL . '/' . get_torrent_link($tid)) : ($BASEURL . '/details.php?id=' . $tid);

    $subs_head($L('add_title', 'Add Subtitle'));
    echo '<p class="mb-3"><a href="' . $tlink . '">&laquo; ' . $tname . '</a></p>';

    echo '<div class="st-card mb-3"><div class="st-card__head"><i class="fa-solid fa-circle-info"></i> ' . $L('rules_title', 'Upload rules') . '</div>'
        . '<div class="st-card__body"><ul class="mb-0 small">'
        . '<li>' . $L('rule1', 'Upload subtitles that match this exact release.') . '</li>'
        . '<li>' . $L('rule2', 'Select the correct language.') . '</li>'
        . '<li>' . $L('rule3', 'Allowed formats') . ': ' . htmlspecialchars(implode(', ', subs_allowed_exts()), ENT_QUOTES) . ' · &le; ' . htmlspecialchars((string)$maxsize, ENT_QUOTES) . '</li>'
        . '<li>' . $L('rule4', 'No ads, malware or mislabeled files — staff may remove violations.') . '</li>'
        . '</ul></div></div>';

    echo '<div class="st-card"><div class="st-card__head"><i class="fa-solid fa-upload"></i> ' . $L('add_title', 'Add Subtitle')
        . ($req > 0 ? ' <span class="badge bg-success ms-2">' . $L('fulfilling', 'fulfilling a request') . '</span>' : '') . '</div>'
        . '<div class="st-card__body">'
        . $rewardAlert
        . '<form method="post" action="' . $BASEURL . '/subtitles.php" enctype="multipart/form-data" class="row g-3">'
        . '<input type="hidden" name="action" value="upload">'
        . '<input type="hidden" name="torrentid" value="' . $tid . '">'
        . '<input type="hidden" name="req" value="' . $req . '">'
        . '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($artcore->post_code, ENT_QUOTES) . '">'
        . '<div class="col-md-4"><label class="form-label">' . $L('lbl_lang', 'Language') . '</label>'
            . '<select name="lang" class="form-select">' . $opts . '</select></div>'
        . '<div class="col-md-8"><label class="form-label">' . $L('lbl_file', 'File') . '</label>'
            . '<input type="file" name="subfile" accept="' . $accept . '" class="form-control" required></div>'
        . '<div class="col-12 form-check ms-2"><input type="checkbox" class="form-check-input" id="subanon" name="anonymous" value="yes">'
            . '<label class="form-check-label" for="subanon">' . $L('lbl_anon', 'Anonymous') . '</label></div>'
        . '<div class="col-12"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-upload me-1"></i>' . $L('btn_upload', 'Upload') . '</button> '
            . '<a href="' . $tlink . '" class="btn btn-outline-secondary">' . $L('cancel', 'Cancel') . '</a></div>'
        . '</form></div></div>';
    $subs_foot();
    exit;
}

// ── Страница запроса субтитров (subtitles.php?action=request&id=<id>) ───────
if ($action === 'request') {
    $tid = (int)($_GET['id'] ?? $_GET['torrentid'] ?? 0);
    $q = $db->sql_query_prepared("SELECT id, name FROM torrents WHERE id = ? LIMIT 1", [$tid]);
    $t = $q ? $db->fetch_array($q) : null;
    if (!$t) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }

    $opts = '';
    foreach (subs_lang_list() as $lg) {
        $opts .= '<option value="' . htmlspecialchars($lg, ENT_QUOTES) . '">' . htmlspecialchars($lg, ENT_QUOTES) . '</option>';
    }
    $tname = htmlspecialchars((string)($t['name'] ?? ('#' . $tid)), ENT_QUOTES, 'UTF-8');
    $tlink = function_exists('get_torrent_link') ? ($BASEURL . '/' . get_torrent_link($tid)) : ($BASEURL . '/details.php?id=' . $tid);

    // Поле награды бонусами (эскроу: списывается при создании запроса)
    $bountyField = '';
    if (subs_bonus_enabled()) {
        $bal = subs_user_bonus($db, (int)$artcore->user['id']);
        $bountyField = '<div class="col-md-4"><label class="form-label">' . $L('req_bounty', 'Bounty (bonus points)') . '</label>'
            . '<input type="number" name="bounty" min="0" step="0.1" max="' . subs_bonus_max() . '" value="0" class="form-control">'
            . '<div class="form-text"><i class="fa-solid fa-coins me-1"></i>' . $L('your_balance', 'Your balance') . ': ' . subs_fmt_points($bal) . '</div></div>';
    }

    $subs_head($L('req_title', 'Request Subtitle'));
    echo '<p class="mb-3"><a href="' . $tlink . '">&laquo; ' . $tname . '</a></p>';
    echo '<div class="st-card"><div class="st-card__head"><i class="fa-regular fa-hand"></i> ' . $L('req_title', 'Request Subtitle') . '</div>'
        . '<div class="st-card__body">'
        . '<p class="small text-muted">' . $L('req_hint', 'Ask the community for subtitles in a language this release is missing.')
            . (subs_bonus_enabled() ? ' ' . $L('bounty_hint', 'An optional bounty is held from your points and paid to whoever fulfills the request.') : '') . '</p>'
        . '<form method="post" action="' . $BASEURL . '/subtitles.php" class="row g-3">'
        . '<input type="hidden" name="action" value="dorequest">'
        . '<input type="hidden" name="torrentid" value="' . $tid . '">'
        . '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($artcore->post_code, ENT_QUOTES) . '">'
        . '<div class="col-md-4"><label class="form-label">' . $L('lbl_lang', 'Language') . '</label>'
            . '<select name="lang" class="form-select">' . $opts . '</select></div>'
        . $bountyField
        . '<div class="col-12"><label class="form-label">' . $L('req_note', 'Note (optional)') . '</label>'
            . '<textarea name="note" rows="2" maxlength="500" class="form-control" placeholder="' . $L('req_note_ph', 'e.g. preferred source, SDH, forced subs…') . '"></textarea></div>'
        . '<div class="col-12"><button type="submit" class="btn btn-primary"><i class="fa-regular fa-hand me-1"></i>' . $L('btn_do_request', 'Submit request') . '</button> '
            . '<a href="' . $tlink . '" class="btn btn-outline-secondary">' . $L('cancel', 'Cancel') . '</a></div>'
        . '</form></div></div>';
    $subs_foot();
    exit;
}

// ── Создание запроса (POST) ────────────────────────────────────────────────
if ($action === 'dorequest') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check($_POST['my_post_key'] ?? '')) {
        stderr($L('err', 'Error'), $L('err_token', 'Invalid security token. Refresh the page and try again.'));
    }
    $tid = (int)($_POST['torrentid'] ?? 0);
    $q = $db->sql_query_prepared("SELECT id FROM torrents WHERE id = ? LIMIT 1", [$tid]);
    if (!$q || !$db->fetch_array($q)) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }

    $lang_val = subs_normalize_lang((string)($_POST['lang'] ?? 'Other'));
    $note = (string)($_POST['note'] ?? '');
    $note = preg_replace('/\s+/u', ' ', strip_tags($note));
    $note = mb_substr(trim((string)$note), 0, 500);

    // Награда (эскроу): списываем с заказчика сейчас, держим в запросе
    $bounty = subs_bonus_enabled() ? (float)($_POST['bounty'] ?? 0) : 0.0;
    $bounty = ($bounty < 0) ? 0.0 : round(min($bounty, subs_bonus_max()), 1);

    // Проверки, списание и сам запрос - одной операцией: очки не спишутся без запроса
    $uid    = (int)$artcore->user['id'];
    $result = $db->transaction(function () use ($db, $tid, $uid, $lang_val, $note, $bounty): string {
        // Запросы к одной раздаче - по очереди: двойной клик не создаст два одинаковых
        $db->sql_query_prepared("SELECT id FROM torrents WHERE id = ? FOR UPDATE", [$tid]);

        // Анти-дубль: открытый запрос этого языка уже есть
        $dq = $db->sql_query_prepared("SELECT id FROM subs_requests WHERE torrentid = ? AND lang = ? AND status = 'open' LIMIT 1", [$tid, $lang_val]);
        if ($dq && $db->fetch_array($dq)) {
            return 'dup';
        }
        // Анти-спам: не больше 20 открытых запросов на пользователя
        $cq = $db->sql_query_prepared("SELECT COUNT(*) AS c FROM subs_requests WHERE userid = ? AND status = 'open'", [$uid]);
        if ($cq && (int)$db->fetch_field($cq, 'c') >= 20) {
            return 'limit';
        }
        if ($bounty > 0 && !subs_bonus_take($db, $uid, $bounty)) {
            return 'nofunds';
        }

        $db->sql_query_prepared(
            "INSERT INTO subs_requests (torrentid, userid, lang, note, bounty, status, added) VALUES (?, ?, ?, ?, ?, 'open', ?)",
            [$tid, $uid, $lang_val, $note, $bounty, TIMENOW]
        );
        $newReqId = (int)$db->insert_id();
        if ($bounty > 0 && function_exists('bonus_log')) {
            bonus_log($uid, -$bounty, 'request', 'Bounty for new request #' . $newReqId, $newReqId);
        }
        return 'ok';
    });

    // redirect() и stderr() завершают скрипт, поэтому только после транзакции
    if ($result === 'dup') {
        redirect(subs_back($tid) . '#subtitles', $L('req_dup', 'An open request for this language already exists.'));
    }
    if ($result === 'limit') {
        stderr($L('err', 'Error'), $L('req_limit', 'You have too many open subtitle requests.'));
    }
    if ($result === 'nofunds') {
        stderr($L('err', 'Error'), $L('req_nofunds', 'Not enough bonus points for this bounty.'));
    }

    if (function_exists('write_log')) {
        write_log('Subtitle request (' . $lang_val . ') for torrent ' . $tid . ' by ' . ($artcore->user['username'] ?? ('#' . (int)$artcore->user['id'])));
    }
    redirect(subs_back($tid) . '#subtitles', $L('ok_requested', 'Subtitle requested.'));
}

// ── Отмена/удаление запроса (POST) ─────────────────────────────────────────
if ($action === 'delrequest') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_post_check($_POST['my_post_key'] ?? '')) {
        stderr($L('err', 'Error'), $L('err_token', 'Invalid security token. Refresh the page and try again.'));
    }
    $rid = (int)($_POST['id'] ?? 0);
    $q = $db->sql_query_prepared("SELECT id, torrentid, userid, status, bounty FROM subs_requests WHERE id = ? LIMIT 1", [$rid]);
    $rrow = $q ? $db->fetch_array($q) : null;
    if (!$rrow) {
        stderr($L('err', 'Error'), $L('req_notfound', 'Request not found.'));
    }
    if (!$is_mod && (int)$rrow['userid'] !== (int)$artcore->user['id']) {
        print_no_permission();
    }
    // Удаление и возврат залога - одной операцией. Строка перечитывается с FOR UPDATE:
    // из нескольких быстрых кликов деньги вернёт только первый.
    $cancelled = $db->transaction(function () use ($db, $rid): bool {
        $q   = $db->sql_query_prepared("SELECT userid, status, bounty FROM subs_requests WHERE id = ? FOR UPDATE", [$rid]);
        $row = $q ? $db->fetch_array($q) : null;
        if (!$row) {
            return false;
        }
        $db->sql_query_prepared("DELETE FROM subs_requests WHERE id = ?", [$rid]);

        // Залог возвращается только за открытый запрос (у выполненного награда уже выплачена)
        $bval = (float)$row['bounty'];
        if ($row['status'] === 'open' && $bval > 0) {
            subs_bonus_add($db, (int)$row['userid'], $bval);
            if (function_exists('bonus_log')) {
                bonus_log((int)$row['userid'], $bval, 'request', 'Bounty refund: request #' . $rid . ' deleted', $rid);
            }
        }
        return true;
    });
    if (!$cancelled) {
        stderr($L('err', 'Error'), $L('req_notfound', 'Request not found.'));
    }
    redirect(subs_back((int)$rrow['torrentid']) . '#subtitles', $L('ok_req_cancelled', 'Request cancelled.'));
}

// ── Глобальный список открытых запросов (subtitles.php?action=requests) ─────
if ($action === 'requests') {
    $cq    = $db->sql_query_prepared("SELECT COUNT(*) AS c, COALESCE(SUM(r.bounty),0) AS b, COUNT(DISTINCT r.lang) AS langs FROM subs_requests r JOIN torrents t ON t.id = r.torrentid WHERE r.status = 'open'", []);
    $crow  = $cq ? $db->fetch_array($cq) : null;
    $total     = (int)($crow['c'] ?? 0);
    $sumBounty = (float)($crow['b'] ?? 0);
    $reqLangs  = (int)($crow['langs'] ?? 0);

    $perpage = 50;
    $page    = max(1, (int)($artcore->input['page'] ?? $_GET['page'] ?? 1));
    $pages   = max(1, (int)ceil($total / $perpage));
    if ($page > $pages) { $page = 1; }
    $start   = ($page - 1) * $perpage;

    // Сортировка: по награде (убыв.) или по новизне (по умолчанию)
    $bountyOn = subs_bonus_enabled();
    $sort     = ($bountyOn && (($_GET['sort'] ?? '') === 'bounty')) ? 'bounty' : '';
    $orderBy  = $sort === 'bounty' ? 'r.bounty DESC, r.id DESC' : 'r.id DESC';

    $mpUrl = $BASEURL . '/subtitles.php?action=requests' . ($sort === 'bounty' ? '&sort=bounty' : '');
    $mp    = multipage($total, $perpage, $page, $mpUrl);

    $rows = [];
    $rq = $db->sql_query_prepared(
        "SELECT r.id, r.lang, r.note, r.userid, r.added, r.bounty, t.id AS tid, t.name AS tname, u.username, u.usergroup
         FROM subs_requests r
         JOIN torrents t ON t.id = r.torrentid
         LEFT JOIN users u ON u.id = r.userid
         WHERE r.status = 'open'
         ORDER BY {$orderBy}
         LIMIT ?, ?",
        [(int)$start, (int)$perpage]
    );
    while ($rq && ($r = $db->fetch_array($rq))) {
        $rows[] = $r;
    }

    $tbody = '';
    if ($rows) {
        foreach ($rows as $r) {
            $rid   = (int)$r['id'];
            $tid   = (int)$r['tid'];
            $tlink = function_exists('get_torrent_link') ? ($BASEURL . '/' . get_torrent_link($tid)) : ($BASEURL . '/details.php?id=' . $tid);
            $age   = function_exists('my_datee') ? my_datee('relative', (int)$r['added']) : date('Y-m-d', (int)$r['added']);

            if (!empty($r['username'])) {
                $by = function_exists('format_name') ? format_name(htmlspecialchars_uni((string)$r['username']), (string)($r['usergroup'] ?? '')) : htmlspecialchars((string)$r['username'], ENT_QUOTES, 'UTF-8');
                $by = function_exists('get_profile_link') ? '<a href="' . get_profile_link((int)$r['userid']) . '">' . $by . '</a>' : $by;
            } else {
                $by = '<i class="text-muted">' . $L('unknown', 'Unknown') . '</i>';
            }

            $acts = '<a href="' . $BASEURL . '/subtitles.php?action=add&amp;id=' . $tid . '&amp;req=' . $rid . '" class="btn btn-sm btn-success py-0"><i class="fa-solid fa-check me-1"></i>' . $L('btn_fulfill', 'Fulfill') . '</a>';
            if ($is_mod || (int)$r['userid'] === (int)$artcore->user['id']) {
                $acts .= ' <form method="post" action="' . $BASEURL . '/subtitles.php" class="d-inline" onsubmit="return confirm(\'' . $L('confirm_cancel_req', 'Cancel this request?') . '\');">'
                    . '<input type="hidden" name="action" value="delrequest"><input type="hidden" name="id" value="' . $rid . '">'
                    . '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($artcore->post_code, ENT_QUOTES) . '">'
                    . '<button type="submit" class="btn btn-sm btn-outline-danger py-0"><i class="fa-solid fa-xmark"></i></button></form>';
            }

            $note = trim((string)$r['note']) !== '' ? '<div class="small text-muted">' . htmlspecialchars((string)$r['note'], ENT_QUOTES, 'UTF-8') . '</div>' : '';

            // Отдельная колонка «Награда» (прочерк, если награды нет)
            $bcell = '';
            if ($bountyOn) {
                $bv = (float)($r['bounty'] ?? 0);
                $bcell = '<td>' . ($bv > 0
                    ? '<span class="badge bg-success bg-opacity-10 text-success"><i class="fa-solid fa-coins me-1"></i>' . subs_fmt_points($bv) . '</span>'
                    : '<span class="text-muted">—</span>') . '</td>';
            }

            $tbody .= '<tr>'
                . '<td><a href="' . $tlink . '" class="fw-semibold text-decoration-none"><i class="fa-solid fa-film text-muted me-1"></i>' . htmlspecialchars((string)($r['tname'] ?? ('#' . $tid)), ENT_QUOTES, 'UTF-8') . '</a>' . $note . '</td>'
                . '<td><span class="badge bg-warning bg-opacity-10 text-warning">' . subs_lang_flag((string)$r['lang']) . ' ' . htmlspecialchars((string)$r['lang'], ENT_QUOTES, 'UTF-8') . '</span></td>'
                . $bcell
                . '<td>' . $by . '</td>'
                . '<td class="text-muted small text-nowrap">' . $age . '</td>'
                . '<td class="text-end text-nowrap">' . $acts . '</td>'
                . '</tr>';
        }
    } else {
        $tbody = '<tr><td colspan="' . ($bountyOn ? 6 : 5) . '" class="text-center text-muted py-4"><i class="fa-regular fa-face-smile me-1"></i>' . $L('no_requests', 'No open requests.') . '</td></tr>';
    }

    // KPI-плитки для страницы запросов
    $reqCols = $bountyOn ? 'col-6 col-md-4' : 'col-6 col-md-6';
    $reqKpis = '<div class="row g-2 mb-3">'
        . '<div class="' . $reqCols . '"><div class="st-kpi"><div class="st-ico st-soft-warning"><i class="fa-solid fa-bell"></i></div>'
            . '<div><div class="st-kpi__val">' . $total . '</div><div class="st-kpi__lbl">' . $L('kpi_requests', 'Open requests') . '</div></div></div></div>';
    if ($bountyOn) {
        $reqKpis .= '<div class="' . $reqCols . '"><div class="st-kpi"><div class="st-ico st-soft-success"><i class="fa-solid fa-coins"></i></div>'
            . '<div><div class="st-kpi__val">' . subs_fmt_points($sumBounty) . '</div><div class="st-kpi__lbl">' . $L('kpi_bounty', 'Total bounty') . '</div></div></div></div>';
    }
    $reqKpis .= '<div class="' . $reqCols . '"><div class="st-kpi"><div class="st-ico st-soft-info"><i class="fa-solid fa-language"></i></div>'
            . '<div><div class="st-kpi__val">' . $reqLangs . '</div><div class="st-kpi__lbl">' . $L('kpi_langs', 'Languages') . '</div></div></div></div>'
        . '</div>';

    $subs_head($L('req_list_title', 'Subtitle requests'));
    echo '<div class="st-card mb-3"><div class="st-card__head"><i class="fa-solid fa-bell"></i> ' . $L('req_list_title', 'Subtitle requests')
        . ' <span class="badge bg-secondary ms-2">' . $total . '</span>'
        . '<a href="' . $BASEURL . '/subtitles.php" class="btn btn-sm btn-outline-secondary ms-auto"><i class="fa-solid fa-closed-captioning me-1"></i>' . $L('btn_browse', 'Browse all') . '</a></div>'
        . '<div class="st-card__body">' . $reqKpis . $mp
        . '<div class="table-responsive"><table class="table table-hover table-sm align-middle mb-0"><thead><tr>'
        . '<th>' . $L('th_torrent', 'Torrent') . '</th><th>' . $L('th_lang', 'Language') . '</th>'
        . ($bountyOn
            ? '<th><a href="' . $BASEURL . '/subtitles.php?action=requests&amp;sort=bounty" class="text-decoration-none text-reset" title="' . $L('sort_bounty', 'Sort by bounty') . '">'
                . $L('th_bounty', 'Bounty') . ' <i class="fa-solid fa-sort-down ' . ($sort === 'bounty' ? 'text-warning' : 'text-muted') . '"></i></a></th>'
            : '')
        . '<th>' . $L('th_req_by', 'Requested by') . '</th><th>' . $L('th_age', 'Age') . '</th><th></th>'
        . '</tr></thead><tbody>' . $tbody . '</tbody></table></div>' . $mp . '</div></div>';
    $subs_foot();
    exit;
}

// ── Просмотр субтитров одной раздачи (subtitles.php?id=<id раздачи>) ────────
$viewTid = (int)($_GET['id'] ?? $_GET['torrentid'] ?? 0);
if ($viewTid > 0) {
    $q = $db->sql_query_prepared("SELECT id, name, owner FROM torrents WHERE id = ? LIMIT 1", [$viewTid]);
    $t = $q ? $db->fetch_array($q) : null;
    if (!$t) {
        stderr($L('err', 'Error'), $L('err_no_torrent', 'No torrent specified.'));
    }
    stdhead($L('title', 'Subtitles'));
    echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=12">';
    echo '<div class="container-md st-page py-3">';
    if (function_exists('get_torrent_link')) {
        echo '<p><a href="' . $BASEURL . '/' . get_torrent_link($viewTid) . '">&laquo; '
            . htmlspecialchars((string)($t['name'] ?? ('#' . $viewTid)), ENT_QUOTES, 'UTF-8') . '</a></p>';
    }
    echo render_subtitles_block($db, $viewTid, $t, $artcore->user, $is_mod, $lang, $BASEURL, $artcore->post_code);
    echo '</div>';
    stdfoot();
    exit;
}

// ══════════════════════════════════════════════════════════════════════════
// Глобальный список всех субтитров (как /subtitles на AvistaZ):
// поиск по названию раздачи + фильтр по языку/аплоадеру + пагинация.
// ══════════════════════════════════════════════════════════════════════════

$f_search = trim((string)($_GET['search'] ?? ''));
$f_lang   = (string)($_GET['lang'] ?? '');
$f_up     = trim((string)($_GET['uploader'] ?? ''));

$where  = [];
$params = [];
$links  = []; // база для пагинации (как в browse.php)

if ($f_search !== '') {
    $where[]  = 't.name LIKE ?';
    $params[] = '%' . addcslashes($f_search, '\\%_') . '%';
    $links[]  = 'search=' . urlencode($f_search);
}
if ($f_lang !== '' && in_array($f_lang, subs_lang_list(), true)) {
    $where[]  = 's.lang = ?';
    $params[] = $f_lang;
    $links[]  = 'lang=' . urlencode($f_lang);
}
if ($f_up !== '') {
    $uq   = $db->sql_query_prepared("SELECT id FROM users WHERE username = ? LIMIT 1", [$f_up]);
    $urow = $uq ? $db->fetch_array($uq) : null;
    $where[]  = 's.userid = ?';
    $params[] = $urow ? (int)$urow['id'] : -1; // несуществующий ник -> пустой результат (0 = сабы удалённых юзеров)
    $links[]  = 'uploader=' . urlencode($f_up);
}
$wsql = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

// Счётчик для пагинации
$cq    = $db->sql_query_prepared("SELECT COUNT(*) AS c FROM subs s JOIN torrents t ON t.id = s.torrentid" . $wsql, $params);
$total = $cq ? (int)$db->fetch_field($cq, 'c') : 0;

$perpage = 50;
$page    = max(1, (int)($artcore->input['page'] ?? $_GET['page'] ?? 1));
$pages   = max(1, (int)ceil($total / $perpage));
if ($page > $pages) { $page = 1; }
$start   = ($page - 1) * $perpage;

$base = $BASEURL . '/subtitles.php?' . implode('&amp;', $links);
$mp   = multipage($total, $perpage, $page, $base);

// Строки
$rows = [];
$rq = $db->sql_query_prepared(
    "SELECT s.id, s.origname, s.lang, s.size, s.downloads, s.added, s.anonymous, s.userid,
            t.id AS tid, t.name AS tname, u.username, u.usergroup
     FROM subs s
     JOIN torrents t ON t.id = s.torrentid
     LEFT JOIN users u ON u.id = s.userid
     {$wsql}
     ORDER BY s.id DESC
     LIMIT ?, ?",
    [...$params, (int)$start, (int)$perpage]
);
while ($rq && ($r = $db->fetch_array($rq))) {
    $rows[] = $r;
}

// Выпадашка языков
$langOpts = '<option value=""' . ($f_lang === '' ? ' selected' : '') . '>' . $L('all_langs', 'All languages') . '</option>';
foreach (subs_lang_list() as $lg) {
    $langOpts .= '<option value="' . htmlspecialchars($lg, ENT_QUOTES) . '"' . ($f_lang === $lg ? ' selected' : '') . '>' . htmlspecialchars($lg, ENT_QUOTES) . '</option>';
}

// Таблица
$tbody = '';
if ($rows) {
    foreach ($rows as $r) {
        $sid   = (int)$r['id'];
        $tid   = (int)$r['tid'];
        $tlink = function_exists('get_torrent_link') ? ($BASEURL . '/' . get_torrent_link($tid)) : ($BASEURL . '/details.php?id=' . $tid);
        $dlink = $BASEURL . '/downloadsubs.php?id=' . $sid;
        $sz    = function_exists('mksize') ? mksize((int)$r['size']) : number_format((int)$r['size'] / 1024, 1) . ' KB';
        $age   = function_exists('my_datee') ? my_datee('relative', (int)$r['added']) : date('Y-m-d', (int)$r['added']);

        if (($r['anonymous'] ?? 'no') === 'yes' && !$is_mod) {
            $by = '<i class="text-muted">' . $L('anonymous', 'Anonymous') . '</i>';
        } elseif (!empty($r['username'])) {
            $uname = function_exists('format_name') ? format_name(htmlspecialchars_uni((string)$r['username']), (string)($r['usergroup'] ?? '')) : htmlspecialchars((string)$r['username'], ENT_QUOTES, 'UTF-8');
            $by    = function_exists('get_profile_link') ? '<a href="' . get_profile_link((int)$r['userid']) . '">' . $uname . '</a>' : $uname;
        } else {
            $by = '<i class="text-muted">' . $L('unknown', 'Unknown') . '</i>';
        }

        $tbody .= '<tr>'
            . '<td><a href="' . $tlink . '" class="fw-semibold text-decoration-none"><i class="fa-solid fa-film text-muted me-1"></i>'
                . htmlspecialchars((string)($r['tname'] ?? ('#' . $tid)), ENT_QUOTES, 'UTF-8') . '</a>'
                . '<div class="mt-1"><a href="' . $dlink . '" class="badge rounded-pill bg-primary bg-opacity-10 text-primary text-decoration-none fw-normal">'
                . '<i class="fa-solid fa-download me-1"></i>' . htmlspecialchars((string)$r['origname'], ENT_QUOTES, 'UTF-8') . '</a></div></td>'
            . '<td>' . subs_lang_badge((string)$r['lang']) . '</td>'
            . '<td class="text-center text-muted small">' . htmlspecialchars((string)$sz, ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . $by . '</td>'
            . '<td class="text-center"><span class="badge bg-secondary bg-opacity-10 text-secondary"><i class="fa-solid fa-download me-1"></i>' . (int)$r['downloads'] . '</span></td>'
            . '<td class="text-muted small text-nowrap">' . $age . '</td>'
            . '</tr>';
    }
} else {
    $tbody = '<tr><td colspan="6" class="text-center text-muted py-4"><i class="fa-regular fa-face-frown me-1"></i>' . $L('none_found', 'No subtitles found.') . '</td></tr>';
}

// Счётчик открытых запросов для кнопки в шапке
$orq     = $db->sql_query_prepared("SELECT COUNT(*) AS c FROM subs_requests WHERE status = 'open'", []);
$openReq = $orq ? (int)$db->fetch_field($orq, 'c') : 0;

// Общая статистика для KPI-плиток (без учёта фильтров)
$stq   = $db->sql_query_prepared("SELECT COUNT(*) AS n, COUNT(DISTINCT lang) AS langs, COALESCE(SUM(downloads),0) AS dl FROM subs", []);
$stRow = $stq ? $db->fetch_array($stq) : null;
$stAll   = (int)($stRow['n'] ?? 0);
$stLangs = (int)($stRow['langs'] ?? 0);
$stDl    = (int)($stRow['dl'] ?? 0);

$kpis = '<div class="row g-2 mb-3">'
    . '<div class="col-6 col-md-3"><div class="st-kpi"><div class="st-ico st-soft-primary"><i class="fa-solid fa-closed-captioning"></i></div>'
        . '<div><div class="st-kpi__val">' . number_format($stAll, 0, '.', ' ') . '</div><div class="st-kpi__lbl">' . $L('kpi_total', 'Subtitles') . '</div></div></div></div>'
    . '<div class="col-6 col-md-3"><div class="st-kpi"><div class="st-ico st-soft-info"><i class="fa-solid fa-language"></i></div>'
        . '<div><div class="st-kpi__val">' . $stLangs . '</div><div class="st-kpi__lbl">' . $L('kpi_langs', 'Languages') . '</div></div></div></div>'
    . '<div class="col-6 col-md-3"><div class="st-kpi"><div class="st-ico st-soft-success"><i class="fa-solid fa-download"></i></div>'
        . '<div><div class="st-kpi__val">' . number_format($stDl, 0, '.', ' ') . '</div><div class="st-kpi__lbl">' . $L('kpi_downloads', 'Downloads') . '</div></div></div></div>'
    . '<div class="col-6 col-md-3"><a class="st-kpi" href="' . $BASEURL . '/subtitles.php?action=requests"><div class="st-ico st-soft-warning"><i class="fa-solid fa-bell"></i></div>'
        . '<div><div class="st-kpi__val">' . $openReq . '</div><div class="st-kpi__lbl">' . $L('kpi_requests', 'Open requests') . '</div></div></a></div>'
    . '</div>';

stdhead($L('title', 'Subtitles'));
echo '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=12">';
echo '<div class="container-md st-page py-3">'
    . '<div class="st-card mb-3"><div class="st-card__head"><i class="fa-solid fa-closed-captioning"></i> ' . $L('title', 'Subtitles')
        . ' <span class="badge bg-secondary ms-2">' . $total . '</span>'
        . '<a href="' . $BASEURL . '/subtitles.php?action=requests" class="btn btn-sm btn-outline-warning ms-auto"><i class="fa-solid fa-bell me-1"></i>'
        . $L('req_list_title', 'Subtitle requests') . ' <span class="badge bg-warning text-dark">' . $openReq . '</span></a></div>'
    . '<div class="st-card__body">'
    . $kpis
    // Фильтры
    . '<form method="get" action="' . $BASEURL . '/subtitles.php" class="row g-2 align-items-end mb-3">'
    .   '<div class="col-md-5"><label class="form-label small mb-1">' . $L('f_search', 'Search by torrent name') . '</label>'
    .     '<input type="text" name="search" value="' . htmlspecialchars($f_search, ENT_QUOTES) . '" class="form-control form-control-sm" placeholder="' . $L('f_search_ph', 'Keyword') . '"></div>'
    .   '<div class="col-md-3"><label class="form-label small mb-1">' . $L('f_lang', 'Subtitle language') . '</label>'
    .     '<select name="lang" class="form-select form-select-sm">' . $langOpts . '</select></div>'
    .   '<div class="col-md-2"><label class="form-label small mb-1">' . $L('f_uploader', 'Uploader') . '</label>'
    .     '<input type="text" name="uploader" value="' . htmlspecialchars($f_up, ENT_QUOTES) . '" class="form-control form-control-sm"></div>'
    .   '<div class="col-md-2 d-flex gap-2"><button type="submit" class="btn btn-sm btn-primary w-100"><i class="fa-solid fa-magnifying-glass me-1"></i>' . $L('btn_search', 'Search') . '</button>'
    .     '<a href="' . $BASEURL . '/subtitles.php" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-rotate-left"></i></a></div>'
    . '</form>'
    . $mp
    . '<div class="table-responsive"><table class="table table-hover table-sm align-middle mb-0">'
    .   '<thead><tr>'
    .     '<th>' . $L('th_file', 'File') . '</th><th>' . $L('th_lang', 'Language') . '</th>'
    .     '<th class="text-center">' . $L('th_size', 'Size') . '</th><th>' . $L('th_by', 'Uploaded by') . '</th>'
    .     '<th class="text-center">' . $L('th_dl', 'Downloads') . '</th><th>' . $L('th_age', 'Age') . '</th>'
    .   '</tr></thead><tbody>' . $tbody . '</tbody></table></div>'
    . $mp
    . '</div></div></div>';
stdfoot();
