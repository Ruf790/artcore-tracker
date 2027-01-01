<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Метки тем: одна цветная плашка перед названием («Вопрос», «Баг», «Гайд»…).
   Список меток — таблица thread_labels (админка: act=thread_labels), метка темы — threads.prefix.
   Список лежит в datacache: на страницах форума отдельного запроса нет.
   ============================================================================= */

/** Цвет метки => класс из st-ui.css */
const LABEL_COLORS = [
    'blue'   => 'st-soft-primary',
    'green'  => 'st-soft-success',
    'cyan'   => 'st-soft-info',
    'yellow' => 'st-soft-warning',
    'red'    => 'st-soft-danger',
    'purple' => 'st-soft-purple',
    'gray'   => 'st-soft-gray',
];

/** Перечитать метки из базы (после правки в админке) */
function labels_refresh(): array
{
    global $db, $cache;

    // Последний параметр: до запуска sql/thread_labels.sql таблицы ещё нет — форум работает без меток
    $query = $db->sql_query_prepared("SELECT * FROM thread_labels ORDER BY disporder, lid", [], 1);
    if (!$query) {
        return [];
    }
    $labels = [];
    while ($row = $db->fetch_array($query)) {
        $labels[(int)$row['lid']] = $row;
    }
    $cache->update('thread_labels', $labels);

    return $labels;
}

/** Все метки: [lid => строка таблицы] в порядке показа */
function labels_all(): array
{
    global $cache;
    static $labels = null;

    if ($labels === null) {
        $labels = $cache->read('thread_labels');
        if (!is_array($labels)) {
            $labels = labels_refresh();
        }
    }
    return $labels;
}

/** Название на языке пользователя; пустое на одном языке берётся из другого. Не экранировано. */
function label_name(array $label): string
{
    global $lang;

    $ru = (string)$label['name_ru'];
    $en = (string)$label['name_en'];

    return ($lang->language ?? '') === 'russian' ? ($ru !== '' ? $ru : $en) : ($en !== '' ? $en : $ru);
}

/** Метки раздела; $for_posting — только те, что текущий пользователь может поставить */
function labels_for_forum(int $fid, bool $for_posting = false): array
{
    global $artcore;

    $staff = is_mod($artcore->usergroup);

    return array_filter(labels_all(), static function (array $l) use ($fid, $for_posting, $staff): bool {
        $forums = (string)$l['forums'];
        return ($forums === '' || in_array((string)$fid, explode(',', $forums), true))
            && (!$for_posting || $staff || (int)$l['staff_only'] === 0);
    });
}

/** Плашка метки; '' — метки нет. С $fid плашка ведёт на темы раздела с этой же меткой. */
function label_badge(int $lid, int $fid = 0): string
{
    global $artcore;

    $label = $lid > 0 ? (labels_all()[$lid] ?? null) : null;
    if (!$label) {
        return '';
    }
    $class = 'st-badge ' . (LABEL_COLORS[$label['color']] ?? LABEL_COLORS['gray']);
    $inner = ($label['icon'] !== '' ? '<i class="fa-solid ' . htmlspecialchars_uni($label['icon']) . '"></i>' : '')
           . '<span>' . htmlspecialchars_uni(label_name($label)) . '</span>';

    if ($fid > 0) {
        $url = get_forum_link($fid) . (($artcore->seo_support ?? false) ? '?' : '&amp;') . 'prefix=' . $lid;
        return '<a class="' . $class . ' text-decoration-none" href="' . $url . '">' . $inner . '</a>';
    }
    return '<span class="' . $class . '">' . $inner . '</span>';
}

/**
 * Метки, которые можно выбрать для темы: [lid => метка].
 * Уже стоящая метка остаётся в списке, даже если раздел или права изменились.
 * null — менять нельзя: на теме метка персонала, а правит её не персонал.
 */
function label_choices(int $fid, int $current = 0): ?array
{
    global $artcore;

    $all     = labels_all();
    $choices = labels_for_forum($fid, true);
    if ($current > 0 && isset($all[$current]) && !isset($choices[$current])) {
        if ((int)$all[$current]['staff_only'] === 1 && !is_mod($artcore->usergroup)) {
            return null;
        }
        $choices[$current] = $all[$current];
    }
    return $choices;
}

/** Поле «Метка» для формы темы (нужен functions_compose.php); '' — выбирать не из чего */
function label_field(int $fid, int $selected, int $current = 0): string
{
    global $lang;

    $choices = label_choices($fid, $current);
    if (!$choices) {
        return '';
    }
    $lang->load('newthread');   // форма правки (editpost.php) его не загружает
    $options = '<option value="0">' . $lang->newthread['no_prefix'] . '</option>';
    foreach ($choices as $lid => $label) {
        $options .= '<option value="' . $lid . '"' . ($lid === $selected ? ' selected' : '') . '>' . htmlspecialchars_uni(label_name($label)) . '</option>';
    }
    return compose_input('fa-tag', '<select name="prefix" class="form-select" aria-label="' . $lang->newthread['label'] . '">' . $options . '</select>');
}

/** Поставить метку теме. Чужую для раздела или недоступную пользователю метку не ставит. */
function label_save(int $tid, int $fid, int $lid, int $current = 0): void
{
    global $db;

    $choices = label_choices($fid, $current);
    if ($lid === $current || $choices === null || ($lid !== 0 && !isset($choices[$lid]))) {
        return;
    }
    $db->sql_query_prepared("UPDATE threads SET prefix = ? WHERE tid = ?", [$lid, $tid]);
}
