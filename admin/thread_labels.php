<?php
declare(strict_types=1);

/* Метки тем: список, добавление, правка, удаление (таблица thread_labels, вывод — include/functions_labels.php) */

if (!defined('STAFF_PANEL')) {
    exit('<div class="alert alert-danger">Error! Direct initialization of this file is not allowed.</div>');
}

global $artcore, $db, $lang, $BASEURL;

$lang->load('thread_labels');
require_once INC_PATH . '/functions_labels.php';

if (!is_mod($artcore->usergroup)) {
    print_no_permission();
}

const TL_URL = 'index.php?act=thread_labels';

function tl_e(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function tl_assets(): string
{
    global $BASEURL;
    return '<link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/st-ui.css?ver=63">'
         . '<link rel="stylesheet" href="' . $BASEURL . '/admin/templates/attachment_types.css">'
         . '<link rel="stylesheet" href="' . $BASEURL . '/admin/templates/thread_labels.css?ver=1">'
         . '<script src="' . $BASEURL . '/admin/scripts/thread_labels.js?ver=1" defer></script>';
}

/** Шапка страницы; $button — ссылка справа */
function tl_head(string $icon, string $title, string $sub, string $button): string
{
    return '<div class="at-card mb-3"><div class="at-head"><span class="at-head-icon"><i class="fa-solid ' . $icon . '"></i></span>'
         . '<div><h1 class="at-title">' . $title . '</h1><div class="at-sub">' . $sub . '</div></div>' . $button . '</div></div>';
}

/** Только POST со своим ключом: удаление и сохранение */
function tl_require_key(): void
{
    global $artcore, $lang;
    if ($artcore->request_method !== 'post') {
        admin_redirect(TL_URL);
    }
    if (!verify_post_check($artcore->get_input('my_post_key'), true)) {
        flash_message($lang->thread_labels['err_token'], 'error');
        admin_redirect(TL_URL);
    }
}

$action = $artcore->get_input('action');
$lid    = $artcore->get_input('lid', ArtCore::INPUT_INT);
$labels = labels_refresh();   // прямо из базы, заодно обновляет кэш
$L      = array_map('tl_e', $lang->thread_labels);

// Обновление ещё не запущено (таблицы или колонки нет)
if (!$db->sql_query_prepared("SELECT 1 FROM thread_labels, threads WHERE threads.prefix = 0 LIMIT 1", [], 1)) {
    stdhead($lang->thread_labels['page_title']);
    echo tl_assets() . '<div class="container mt-3 mb-4 at">' . tl_head('fa-tags', $L['page_title'], $L['sub_list'], '')
       . '<div class="alert alert-warning"><i class="fa-solid fa-database me-2"></i>' . $L['err_no_table'] . '</div></div>';
    stdfoot();
    return;
}

// ── Удаление: у тем метка снимается ───────────────────────────────────────────
if ($action === 'delete') {
    tl_require_key();
    if (isset($labels[$lid])) {
        $db->sql_query_prepared("UPDATE threads SET prefix = 0 WHERE prefix = ?", [$lid]);
        $db->sql_query_prepared("DELETE FROM thread_labels WHERE lid = ?", [$lid]);
        labels_refresh();
        flash_message($lang->thread_labels['flash_deleted'], 'success');
    }
    admin_redirect(TL_URL);
}

// ── Сохранение ────────────────────────────────────────────────────────────────
$data = $labels[$lid] ?? ['lid' => 0, 'name_ru' => '', 'name_en' => '', 'color' => 'cyan', 'icon' => 'fa-tag', 'forums' => '', 'staff_only' => 0,
                          'disporder' => $labels ? max(array_map('intval', array_column($labels, 'disporder'))) + 1 : 1];
$errors = [];

if ($action === 'save') {
    tl_require_key();
    if ($lid > 0 && !isset($labels[$lid])) {   // метку успели удалить
        admin_redirect(TL_URL);
    }
    $forums = $artcore->get_input('all_forums', ArtCore::INPUT_INT) === 1 ? [] : array_filter(array_map('intval', $artcore->get_input('forums', ArtCore::INPUT_ARRAY)));
    $icon   = trim($artcore->get_input('icon'));
    // Можно вставить и весь код иконки с сайта Font Awesome: берётся её имя
    if (preg_match('~\bfa-(?!solid\b|regular\b|brands\b|light\b|thin\b)[a-z0-9-]+~', $icon, $m)) {
        $icon = $m[0];
    } elseif ($icon !== '') {
        $errors[] = $lang->thread_labels['err_icon'];
    }
    $color = $artcore->get_input('color');
    $data  = [
        'lid'        => $lid,
        'name_ru'    => mb_substr(trim($artcore->get_input('name_ru')), 0, 40),
        'name_en'    => mb_substr(trim($artcore->get_input('name_en')), 0, 40),
        'color'      => isset(LABEL_COLORS[$color]) ? $color : 'gray',
        'icon'       => mb_substr($icon, 0, 40),
        'forums'     => implode(',', array_unique($forums)),
        'staff_only' => $artcore->get_input('staff_only', ArtCore::INPUT_INT) === 1 ? 1 : 0,
        'disporder'  => min(65535, max(0, $artcore->get_input('disporder', ArtCore::INPUT_INT))),
    ];
    if ($data['name_ru'] === '' && $data['name_en'] === '') {
        $errors[] = $lang->thread_labels['err_name'];
    }
    if (!$forums && $artcore->get_input('all_forums', ArtCore::INPUT_INT) !== 1) {
        $errors[] = $lang->thread_labels['err_forums'];
    }

    if (!$errors) {
        $values = array_slice(array_values($data), 1);
        if ($lid > 0) {
            $db->sql_query_prepared("UPDATE thread_labels SET name_ru = ?, name_en = ?, color = ?, icon = ?, forums = ?, staff_only = ?, disporder = ? WHERE lid = ?", [...$values, $lid]);
        } else {
            $db->sql_query_prepared("INSERT INTO thread_labels (name_ru, name_en, color, icon, forums, staff_only, disporder) VALUES (?, ?, ?, ?, ?, ?, ?)", $values);
        }
        labels_refresh();
        flash_message($lang->thread_labels['flash_saved'], 'success');
        admin_redirect(TL_URL);
    }
}

$key = tl_e($artcore->post_code);

// ── Форма ─────────────────────────────────────────────────────────────────────
if (in_array($action, ['add', 'edit', 'save'], true) && ($action !== 'edit' || isset($labels[$lid]))) {
    $title = $lid > 0 ? 'head_edit' : 'head_add';
    stdhead($lang->thread_labels[$title]);

    $colors = '';
    foreach (LABEL_COLORS as $name => $class) {
        $colors .= '<label class="tl-color"><input type="radio" name="color" value="' . $name . '" data-class="' . $class . '"' . ($data['color'] === $name ? ' checked' : '') . '>'
                 . '<span class="st-badge ' . $class . '">' . $L['color_' . $name] . '</span></label>';
    }
    $icons = '';
    foreach (['fa-tag', 'fa-circle-question', 'fa-bug', 'fa-book-open', 'fa-lightbulb', 'fa-bullhorn', 'fa-mug-hot', 'fa-star', 'fa-fire', 'fa-wrench',
              'fa-film', 'fa-music', 'fa-gamepad', 'fa-code', 'fa-magnet', 'fa-shield-halved', 'fa-gift', 'fa-flag-checkered'] as $ic) {
        $icons .= '<button type="button" class="at-preset" data-icon="' . $ic . '" title="' . $ic . '" aria-label="' . $ic . '"><i class="fa-solid ' . $ic . '"></i></button>';
    }
    $all    = $data['forums'] === '' && !in_array($lang->thread_labels['err_forums'], $errors, true);
    $forums = generate_forum_select('forums[]', $data['forums'] === '' ? [] : explode(',', (string)$data['forums']), ['id' => 'tlForums', 'multiple' => true, 'size' => 8, 'class' => 'form-select mt-2']);

    echo tl_assets() . '<div class="container mt-3 mb-4 at st-page tl">'
       . tl_head($lid > 0 ? 'fa-pen-to-square' : 'fa-circle-plus', $L[$title], $L['sub_form'],
             '<a href="' . TL_URL . '" class="btn btn-sm btn-outline-secondary rounded-pill px-3 ms-auto"><i class="fa-solid fa-arrow-left me-1"></i>' . $L['btn_back'] . '</a>');
    if ($errors) {
        output_inline_error($errors);
    }
    echo '<form action="' . TL_URL . '&amp;action=save" method="post" id="tlForm">
<input type="hidden" name="my_post_key" value="' . $key . '"><input type="hidden" name="lid" value="' . $lid . '">
<div class="at-card">
    <div class="at-sec">
        <div class="tl-preview"><span class="at-help">' . $L['lbl_preview'] . '</span><span class="st-badge" id="tlPreview"></span></div>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="tlRu">' . $L['lbl_name_ru'] . '</label><input class="form-control" id="tlRu" name="name_ru" maxlength="40" value="' . tl_e($data['name_ru']) . '"></div>
            <div class="col-md-6"><label class="form-label" for="tlEn">' . $L['lbl_name_en'] . '</label><input class="form-control" id="tlEn" name="name_en" maxlength="40" value="' . tl_e($data['name_en']) . '"></div>
        </div>
        <span class="at-help mt-1">' . $L['hint_name'] . '</span>
    </div>
    <div class="at-sec">
        <div class="form-label">' . $L['lbl_color'] . '</div>
        <div class="d-flex flex-wrap gap-2">' . $colors . '</div>
    </div>
    <div class="at-sec">
        <label class="form-label" for="tlIcon">' . $L['lbl_icon'] . '</label>
        <input class="form-control font-monospace tl-short" id="tlIcon" name="icon" autocomplete="off" value="' . tl_e($data['icon']) . '">
        <span class="at-help mt-1">' . $L['hint_icon'] . '</span>
        <div class="d-flex flex-wrap gap-2 mt-2">' . $icons . '</div>
    </div>
    <div class="at-sec">
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="tlAll" name="all_forums" value="1"' . ($all ? ' checked' : '') . '><label class="form-check-label fw-semibold" for="tlAll">' . $L['lbl_all_forums'] . '</label></div>
        <div id="tlForumsBox">' . $forums . '<span class="at-help mt-1">' . $L['hint_forums'] . '</span></div>
    </div>
    <div class="at-sec">
        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="tlStaff" name="staff_only" value="1"' . ((int)$data['staff_only'] === 1 ? ' checked' : '') . '><label class="form-check-label fw-semibold" for="tlStaff">' . $L['lbl_staff_only'] . '</label></div>
        <span class="at-help mb-3">' . $L['hint_staff_only'] . '</span>
        <label class="form-label" for="tlOrder">' . $L['lbl_order'] . '</label>
        <input class="form-control tl-short" type="number" min="0" max="65535" id="tlOrder" name="disporder" value="' . (int)$data['disporder'] . '">
    </div>
</div>
<div class="d-flex justify-content-end gap-2 mt-3">
    <a href="' . TL_URL . '" class="btn btn-outline-secondary rounded-pill px-3">' . $L['btn_cancel'] . '</a>
    <button type="submit" class="btn btn-primary rounded-pill px-4"><i class="fa-solid fa-floppy-disk me-1"></i>' . $L['btn_save'] . '</button>
</div>
</form></div>';
    stdfoot();
    return;
}

// ── Список ────────────────────────────────────────────────────────────────────
$used  = [];
$query = $db->sql_query_prepared("SELECT prefix, COUNT(*) AS n FROM threads WHERE prefix > 0 GROUP BY prefix");
while ($query && ($row = $db->fetch_array($query))) {
    $used[(int)$row['prefix']] = (int)$row['n'];
}

$rows = '';
foreach ($labels as $id => $label) {
    $names = [];
    foreach ($label['forums'] === '' ? [] : explode(',', $label['forums']) as $fid) {
        $forum   = get_forum((int)$fid);
        $names[] = $forum ? tl_e(strip_tags(htmlspecialchars_decode((string)$forum['name']))) : '#' . (int)$fid;
    }
    $rows .= '<tr><td>' . label_badge($id) . '</td>'
           . '<td>' . tl_e($label['name_ru']) . '<span class="at-help">' . tl_e($label['name_en']) . '</span></td>'
           . '<td>' . ($names ? implode(', ', $names) : '<span class="at-help">' . $L['lbl_all_forums'] . '</span>') . '</td>'
           . '<td>' . ((int)$label['staff_only'] === 1 ? '<span class="at-pill p-size"><i class="fa-solid fa-user-shield"></i>' . $L['who_staff'] . '</span>' : '<span class="at-help">' . $L['who_all'] . '</span>') . '</td>'
           . '<td class="text-center">' . ts_nf($used[$id] ?? 0) . '</td>'
           . '<td class="text-end text-nowrap"><a class="at-act" href="' . TL_URL . '&amp;action=edit&amp;lid=' . $id . '" title="' . $L['btn_edit'] . '"><i class="fa-solid fa-pen"></i></a>'
           . '<form method="post" action="' . TL_URL . '&amp;action=delete" class="d-inline" data-confirm="' . tl_e(ags_fmt($lang->thread_labels['confirm_delete'], label_name($label), $used[$id] ?? 0)) . '">'
           . '<input type="hidden" name="my_post_key" value="' . $key . '"><input type="hidden" name="lid" value="' . $id . '">'
           . '<button type="submit" class="at-act danger" title="' . $L['btn_delete'] . '"><i class="fa-solid fa-trash"></i></button></form></td></tr>';
}

stdhead($lang->thread_labels['page_title']);
echo tl_assets() . '<div class="container mt-3 mb-4 at st-page tl">'
   . tl_head('fa-tags', $L['page_title'], $L['sub_list'],
         '<a href="' . TL_URL . '&amp;action=add" class="btn btn-primary rounded-pill px-3 ms-auto"><i class="fa-solid fa-plus me-1"></i>' . $L['btn_add'] . '</a>')
   . '<div class="at-card overflow-hidden"><div class="table-responsive"><table class="table at-table"><thead><tr>'
   . '<th>' . $L['th_label'] . '</th><th>' . $L['th_name'] . '</th><th>' . $L['th_forums'] . '</th><th>' . $L['th_who'] . '</th><th class="text-center">' . $L['th_threads'] . '</th><th></th>'
   . '</tr></thead><tbody>'
   . ($rows !== '' ? $rows : '<tr><td colspan="6"><div class="at-empty"><i class="fa-solid fa-tags"></i>' . $L['empty'] . '</div></td></tr>')
   . '</tbody></table></div></div></div>';
stdfoot();
