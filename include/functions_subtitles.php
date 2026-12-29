<?php
if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

// ── Настройки субтитров ───────────────────────────────────────────────────

/** Разрешённые форматы субтитров (без точки, нижний регистр). */
function subs_allowed_exts(): array
{
    return ['srt', 'ass', 'ssa', 'sub', 'vtt', 'smi', 'zip'];
}

/** Максимальный размер файла субтитров, байты. */
function subs_max_size(): int
{
    return 5 * 1024 * 1024; // 5 MiB
}

/** Папка хранения. Отдаём ТОЛЬКО через downloadsubs.php — прямой веб-доступ закрыт .htaccess. */
function subs_dir(): string
{
    return TSDIR . '/uploads/subs';
}

/**
 * Кто может заливать субтитры.
 * false — любой авторизованный пользователь (общий пул сабов);
 * true  — только владелец раздачи и стафф.
 */
function subs_owner_staff_only(): bool
{
    return false;
}

// ── Бонусы за выполнение запроса ──────────────────────────────────────────

/** Награда бонусами за выполнение запроса включена? */
function subs_bonus_enabled(): bool
{
    return true;
}

/**
 * Колонка тратибельных бонусов в таблице users.
 * ВАЖНО: это та валюта, что тратится в бонус-магазине.
 * Если у тебя тратится seed_points — поменяй здесь на 'seed_points'.
 * Значение из белого списка (НЕ пользовательский ввод) — безопасно для SQL.
 */
function subs_bonus_column(): string
{
    return 'seedbonus';
}

/** Максимальная награда за один запрос. */
function subs_bonus_max(): float
{
    return 100000.0;
}

/** Текущий баланс бонусов пользователя. */
function subs_user_bonus($db, int $uid): float
{
    $col = subs_bonus_column();
    $q = $db->sql_query_prepared("SELECT `$col` AS b FROM users WHERE id = ? LIMIT 1", [$uid]);
    $r = $q ? $db->fetch_array($q) : null;
    return $r ? (float)$r['b'] : 0.0;
}

/** Начислить бонусы (не критично, если не выполнится). */
function subs_bonus_add($db, int $uid, float $amount): void
{
    if (!subs_bonus_enabled() || $amount <= 0 || $uid <= 0) {
        return;
    }
    $col = subs_bonus_column();
    $db->sql_query_prepared("UPDATE users SET `$col` = `$col` + ? WHERE id = ?", [$amount, $uid]);
}

/** Списать бонусы атомарно (WHERE col >= amount). true — списано. */
function subs_bonus_take($db, int $uid, float $amount): bool
{
    if (!subs_bonus_enabled() || $amount <= 0) {
        return true; // нечего списывать — не ошибка
    }
    if ($uid <= 0) {
        return false;
    }
    $col = subs_bonus_column();
    $db->sql_query_prepared("UPDATE users SET `$col` = `$col` - ? WHERE id = ? AND `$col` >= ?", [$amount, $uid, $amount]);
    return $db->affected_rows() > 0;
}

/** Формат очков без лишних нулей (1250.0 → «1 250», 12.5 → «12.5»). */
function subs_fmt_points(float $p): string
{
    $s = number_format($p, 1, '.', ' ');
    return (substr($s, -2) === '.0') ? substr($s, 0, -2) : $s;
}

/** Бейдж награды (монеты). Пустая строка, если бонусы выключены или 0. */
function subs_bounty_badge(float $bounty): string
{
    if (!subs_bonus_enabled() || $bounty <= 0) {
        return '';
    }
    return '<span class="badge bg-success bg-opacity-10 text-success ms-1" title="Bounty">'
        . '<i class="fa-solid fa-coins me-1"></i>' . subs_fmt_points($bounty) . '</span>';
}

/** Языки для выпадающего списка (Болгария/рус-сегмент — первыми). */
function subs_lang_list(): array
{
    return [
        'Bulgarian', 'Russian', 'English', 'Ukrainian', 'German', 'French',
        'Spanish', 'Italian', 'Turkish', 'Greek', 'Romanian', 'Serbian',
        'Polish', 'Czech', 'Portuguese', 'Arabic', 'Chinese', 'Japanese', 'Other',
    ];
}

/** Нормализует и валидирует язык из формы. */
function subs_normalize_lang(string $lang): string
{
    $lang = trim($lang);
    return in_array($lang, subs_lang_list(), true) ? $lang : 'Other';
}

/**
 * Папка с SVG-флагами (self-hosted, без внешних CDN).
 * Если захочешь перенести — меняй путь ТОЛЬКО здесь.
 */
function subs_flags_base(): string
{
    global $BASEURL;
    return (isset($BASEURL) ? $BASEURL : '') . '/include/templates/default/images/flags/';
}

/** Язык → ISO-код страны (имя файла флага). */
function subs_lang_cc(string $lang): string
{
    static $map = [
        'Bulgarian' => 'bg', 'Russian' => 'ru', 'English' => 'gb', 'Ukrainian' => 'ua',
        'German' => 'de', 'French' => 'fr', 'Spanish' => 'es', 'Italian' => 'it',
        'Turkish' => 'tr', 'Greek' => 'gr', 'Romanian' => 'ro', 'Serbian' => 'rs',
        'Polish' => 'pl', 'Czech' => 'cz', 'Portuguese' => 'pt', 'Arabic' => 'sa',
        'Chinese' => 'cn', 'Japanese' => 'jp',
    ];
    return $map[$lang] ?? '';
}

/** HTML-флаг языка: self-hosted SVG, для «Other» — глобус. */
function subs_lang_flag(string $lang): string
{
    $cc = subs_lang_cc($lang);
    if ($cc === '') {
        return '<i class="fa-solid fa-globe text-muted"></i>';
    }
    return '<img src="' . subs_flags_base() . $cc . '.svg" alt="' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '" '
        . 'loading="lazy" style="width:1.33em;height:1em;border-radius:2px;vertical-align:-0.12em;object-fit:cover;box-shadow:0 0 0 1px rgba(0,0,0,.12)">';
}

/** HTML-бейдж языка с флагом. */
function subs_lang_badge(string $lang): string
{
    return '<span class="badge bg-info bg-opacity-10 text-info">'
        . subs_lang_flag($lang) . ' '
        . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Может ли текущий пользователь заливать субтитры к этой раздаче. */
function subs_can_upload(array $torrent, ?array $curuser, bool $is_mod): bool
{
    if (empty($curuser['id'])) {
        return false;
    }
    if (!subs_owner_staff_only()) {
        return true;
    }
    return $is_mod || (int)($torrent['owner'] ?? 0) === (int)$curuser['id'];
}

/**
 * HTML-блок субтитров для details.php (карточка в стиле st-card).
 * Вызов: echo render_subtitles_block($db, (int)$id, $row, $artcore->user, is_mod($artcore->usergroup), $lang, $BASEURL, $artcore->post_code);
 */
function render_subtitles_block($db, int $torrentid, array $torrent, ?array $curuser, bool $is_mod, $lang, string $BASEURL, string $post_code): string
{
    // Ланг с запасным англ. текстом — блок работает даже без subtitles.lang.php
    $subsLang = (isset($lang->subtitles) && is_array($lang->subtitles)) ? $lang->subtitles : [];
    $L = static function (string $k, string $d) use ($subsLang): string {
        return htmlspecialchars((string)($subsLang[$k] ?? $d), ENT_QUOTES, 'UTF-8');
    };

    $uid       = (int)($curuser['id'] ?? 0);
    $canUpload = subs_can_upload($torrent, $curuser, $is_mod);

    // Список субтитров раздачи
    $rows = [];
    $q = $db->sql_query_prepared(
        "SELECT s.id, s.origname, s.lang, s.size, s.downloads, s.added, s.anonymous, s.userid,
                u.username, u.usergroup
         FROM subs s LEFT JOIN users u ON u.id = s.userid
         WHERE s.torrentid = ? ORDER BY s.lang ASC, s.id DESC",
        [$torrentid]
    );
    while ($q && ($r = $db->fetch_array($q))) {
        $rows[] = $r;
    }

    // ── Строки таблицы ────────────────────────────────────────────────────
    $list = '';
    if ($rows) {
        $list = '<div class="table-responsive"><table class="table table-sm align-middle mb-0">'
            . '<thead><tr>'
            . '<th>' . $L('th_lang', 'Language') . '</th>'
            . '<th>' . $L('th_file', 'File') . '</th>'
            . '<th class="text-center">' . $L('th_size', 'Size') . '</th>'
            . '<th>' . $L('th_by', 'Uploaded by') . '</th>'
            . '<th class="text-center">' . $L('th_dl', 'Downloads') . '</th>'
            . ($canUpload || $is_mod ? '<th></th>' : '')
            . '</tr></thead><tbody>';

        foreach ($rows as $r) {
            $sid   = (int)$r['id'];
            $flink = $BASEURL . '/downloadsubs.php?id=' . $sid;
            $sz    = function_exists('mksize') ? mksize((int)$r['size']) : number_format((int)$r['size'] / 1024, 1) . ' KB';

            // Аплоадер (с учётом анонимности)
            if (($r['anonymous'] ?? 'no') === 'yes' && !$is_mod && ($uid <= 0 || (int)$r['userid'] !== $uid)) {
                $by = '<i class="text-muted">' . $L('anonymous', 'Anonymous') . '</i>';
            } elseif (!empty($r['username'])) {
                $uname = function_exists('format_name')
                    ? format_name($r['username'], (string)($r['usergroup'] ?? ''))
                    : htmlspecialchars((string)$r['username'], ENT_QUOTES, 'UTF-8');
                $by = function_exists('get_profile_link')
                    ? '<a href="' . get_profile_link((int)$r['userid']) . '">' . $uname . '</a>'
                    : $uname;
            } else {
                $by = '<i class="text-muted">' . $L('unknown', 'Unknown') . '</i>';
            }

            // Кнопка удаления: автор саба или стафф
            $del = '';
            if ($is_mod || ($uid > 0 && (int)$r['userid'] === $uid)) {
                $del = '<form method="post" action="' . $BASEURL . '/subtitles.php" class="d-inline" '
                    . 'onsubmit="return confirm(\'' . $L('confirm_delete', 'Delete this subtitle?') . '\');">'
                    . '<input type="hidden" name="action" value="delete">'
                    . '<input type="hidden" name="id" value="' . $sid . '">'
                    . '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($post_code, ENT_QUOTES) . '">'
                    . '<button type="submit" class="btn btn-sm btn-outline-danger py-0" title="' . $L('delete', 'Delete') . '">'
                    . '<i class="fa-solid fa-trash"></i></button></form>';
            }

            $list .= '<tr>'
                . '<td>' . subs_lang_badge((string)$r['lang']) . '</td>'
                . '<td><a href="' . $flink . '"><i class="fa-solid fa-download me-1"></i>'
                    . htmlspecialchars((string)$r['origname'], ENT_QUOTES, 'UTF-8') . '</a></td>'
                . '<td class="text-center text-muted small">' . htmlspecialchars((string)$sz, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . $by . '</td>'
                . '<td class="text-center text-muted small">' . (int)$r['downloads'] . '</td>'
                . ($canUpload || $is_mod ? '<td class="text-end">' . $del . '</td>' : '')
                . '</tr>';
        }
        $list .= '</tbody></table></div>';
    } else {
        $list = '<div class="text-muted small py-2"><i class="fa-regular fa-face-frown me-1"></i>'
            . $L('empty', 'No subtitles yet.') . '</div>';
    }

    // ── Открытые запросы субтитров к этой раздаче ─────────────────────────
    $reqHtml = '';
    $rq = $db->sql_query_prepared(
        "SELECT r.id, r.lang, r.note, r.userid, r.added, r.bounty, u.username, u.usergroup
         FROM subs_requests r LEFT JOIN users u ON u.id = r.userid
         WHERE r.torrentid = ? AND r.status = 'open' ORDER BY r.id DESC",
        [$torrentid]
    );
    $reqRows = [];
    while ($rq && ($rr = $db->fetch_array($rq))) {
        $reqRows[] = $rr;
    }
    if ($reqRows) {
        $ri = '';
        foreach ($reqRows as $rr) {
            $rid = (int)$rr['id'];

            if (!empty($rr['username'])) {
                $ruser = function_exists('format_name')
                    ? format_name($rr['username'], (string)($rr['usergroup'] ?? ''))
                    : htmlspecialchars((string)$rr['username'], ENT_QUOTES, 'UTF-8');
                $ruser = function_exists('get_profile_link')
                    ? '<a href="' . get_profile_link((int)$rr['userid']) . '">' . $ruser . '</a>'
                    : $ruser;
            } else {
                $ruser = '<i class="text-muted">' . $L('unknown', 'Unknown') . '</i>';
            }

            $acts = '';
            if ($canUpload) {
                $acts .= '<a href="' . $BASEURL . '/subtitles.php?action=add&amp;id=' . $torrentid . '&amp;req=' . $rid
                    . '" class="btn btn-sm btn-success py-0"><i class="fa-solid fa-check me-1"></i>' . $L('btn_fulfill', 'Fulfill') . '</a> ';
            }
            if ($is_mod || ($uid > 0 && (int)$rr['userid'] === $uid)) {
                $acts .= '<form method="post" action="' . $BASEURL . '/subtitles.php" class="d-inline" '
                    . 'onsubmit="return confirm(\'' . $L('confirm_cancel_req', 'Cancel this request?') . '\');">'
                    . '<input type="hidden" name="action" value="delrequest">'
                    . '<input type="hidden" name="id" value="' . $rid . '">'
                    . '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($post_code, ENT_QUOTES) . '">'
                    . '<button type="submit" class="btn btn-sm btn-outline-danger py-0" title="' . $L('cancel', 'Cancel') . '">'
                    . '<i class="fa-solid fa-xmark"></i></button></form>';
            }

            $note = trim((string)$rr['note']) !== ''
                ? '<div class="small text-muted">' . htmlspecialchars((string)$rr['note'], ENT_QUOTES, 'UTF-8') . '</div>'
                : '';

            $ri .= '<div class="d-flex justify-content-between align-items-start py-1 border-bottom">'
                . '<div><span class="badge bg-warning bg-opacity-10 text-warning"><i class="fa-solid fa-hand me-1"></i>'
                    . subs_lang_flag((string)$rr['lang']) . ' ' . htmlspecialchars((string)$rr['lang'], ENT_QUOTES, 'UTF-8') . '</span>'
                . subs_bounty_badge((float)($rr['bounty'] ?? 0)) . ' '
                . '<span class="small text-muted">' . $L('req_by', 'requested by') . '</span> ' . $ruser . $note . '</div>'
                . '<div class="text-nowrap">' . $acts . '</div></div>';
        }
        $reqHtml = '<div class="mt-3 pt-2 border-top"><div class="small text-uppercase text-muted mb-1">'
            . '<i class="fa-solid fa-bell me-1"></i>' . $L('open_requests', 'Open requests')
            . ' <span class="badge bg-secondary">' . count($reqRows) . '</span></div>' . $ri . '</div>';
    }

    // ── Кнопки действий (как на AvistaZ: ведут на отдельные страницы) ──────
    $buttons = '<div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top">';
    if ($canUpload) {
        $buttons .= '<a href="' . $BASEURL . '/subtitles.php?action=add&amp;id=' . $torrentid
            . '" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus me-1"></i>' . $L('btn_add', 'Add Subtitle') . '</a>';
    }
    if ($uid > 0) {
        $buttons .= '<a href="' . $BASEURL . '/subtitles.php?action=request&amp;id=' . $torrentid
            . '" class="btn btn-sm btn-outline-secondary"><i class="fa-regular fa-hand me-1"></i>' . $L('btn_request', 'Request Subtitle') . '</a>';
    }
    $buttons .= '<a href="' . $BASEURL . '/subtitles.php" class="btn btn-sm btn-outline-secondary ms-auto">'
        . '<i class="fa-solid fa-closed-captioning me-1"></i>' . $L('btn_browse', 'Browse all') . '</a>';
    $buttons .= '</div>';

    return '<section class="st-card mb-3" id="subtitles">'
        . '<div class="st-card__head"><i class="fa-solid fa-closed-captioning"></i> ' . $L('title', 'Subtitles')
            . ' <span class="badge bg-secondary ms-2">' . count($rows) . '</span></div>'
        . '<div class="st-card__body">' . $list . $reqHtml . $buttons . '</div>'
        . '</section>';
}
