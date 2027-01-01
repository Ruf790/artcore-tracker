<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Предпросмотр темы: начало первого поста при наведении на название в списке тем.
   Отдаёт xmlhttp.php?action=thread_preview, показывает scripts/thread_preview.js.
   ============================================================================= */

/** Подключение на странице со списком тем */
function thread_preview_assets(): string
{
    global $BASEURL;
    $base = htmlspecialchars((string)$BASEURL, ENT_QUOTES);

    return '<link rel="stylesheet" href="' . $base . '/include/templates/default/style/thread_preview.css?ver=1">'
         . '<script src="' . $base . '/scripts/thread_preview.js?ver=1" defer></script>';
}

/** Начало сообщения простым текстом: без BB-кодов, цитат и содержимого спойлеров */
function thread_preview_text(string $message, int $length = 280): string
{
    $message = mb_substr($message, 0, 20000);
    // Изнутри наружу: вложенные спойлеры и цитаты убираются целиком, незакрытые — до конца
    foreach (['spoiler' => ' […] ', 'quote' => ' '] as $tag => $to) {
        do {
            $message = preg_replace('~\[' . $tag . '(?:=[^\]]*)?\](?:(?!\[' . $tag . '[\]=]).)*?\[/' . $tag . '\]~isu', $to, $message, -1, $count) ?? '';
        } while ($count > 0);
        $message = preg_replace('~\[' . $tag . '[\]=].*~isu', $to, $message) ?? '';
    }
    $message = preg_replace('~\[(img|video)\b[^\]]*\].*?\[/\1\]|\[(?:torrent|hr|attachment)\b[^\]]*\]~isu', ' ', $message) ?? '';
    // Теги разметки; обычные слова в скобках остаются
    $message = preg_replace('~\[/?(?:b|i|u|s|color|size|font|align|left|center|right|list|table|tr|td|url|email|code|php|nfo)(?:=[^\]]*)?\]|\[\*\]~iu', '', $message) ?? '';
    $message = trim(preg_replace('~\s+~u', ' ', $message) ?? '');

    return mb_strlen($message) > $length ? rtrim(mb_substr($message, 0, $length)) . '…' : $message;
}

/** HTML карточки; '' — темы нет или пользователь не может её читать */
function thread_preview_html(int $tid): string
{
    global $db, $artcore, $lang;

    $query = $db->sql_query_prepared(
        "SELECT t.tid, t.fid, t.uid, t.visible, t.replies, t.attachmentcount, p.message, p.dateline,
                p.username, p.visible AS postvisible, u.username AS userusername, u.usergroup, u.avatar, u.avatardimensions
         FROM threads t
         INNER JOIN posts p ON (p.pid = t.firstpost)
         LEFT JOIN users u ON (u.id = p.uid)
         WHERE t.tid = ? AND t.closed NOT LIKE 'moved|%'",
        [$tid]
    );
    $t = $query ? $db->fetch_array($query) : null;

    // Те же условия, что в showthread.php; черновики (visible = -2) не показываются никому
    $me  = (int)$artcore->user['id'];
    $min = is_mod($artcore->usergroup) ? 0 : 1;
    if (!$t || (int)$t['visible'] < $min || (int)$t['postvisible'] < $min) {
        return '';
    }
    if (in_array((string)$t['fid'], explode(',', get_unviewable_forums(true)), true)) {   // права и пароль раздела
        return '';
    }
    $perms = forum_permissions((int)$t['fid']);
    if (!empty($perms['canonlyviewownthreads']) && (int)$t['uid'] !== $me) {
        return '';
    }
    // Автор в списке игнорируемых: в теме его пост свёрнут
    if (str_contains(',' . ($artcore->user['ignorelist'] ?? '') . ',', ',' . (int)$t['uid'] . ',')) {
        return '';
    }

    $L    = $lang->forumdisplay;
    $text = htmlspecialchars_uni(thread_preview_text((string)$t['message']));
    if ($text === '') {
        $text = '<i>' . $L['preview_no_text'] . '</i>';   // только картинки или спойлер
    }

    $name = htmlspecialchars_uni((string)($t['userusername'] ?: $t['username']));
    $who  = $t['userusername'] ? format_name($name, (int)$t['usergroup']) : $name;

    $av     = format_avatar((string)$t['avatar'], (string)$t['avatardimensions']);
    $avatar = !empty($av['is_html']) || !empty($av['is_placeholder'])
        ? '<span class="tp-ava tp-ava--none"><i class="fa-solid fa-user"></i></span>'
        : '<img class="tp-ava" src="' . $av['image'] . '" alt="">';

    return '<div class="tp-top">' . $avatar . '<div class="tp-who"><div class="tp-name">' . $who . '</div>'
         . '<div class="tp-date">' . my_datee('relative', (int)$t['dateline']) . '</div></div></div>'
         . '<div class="tp-text">' . $text . '</div>'
         . '<div class="tp-foot"><span><i class="fa-solid fa-comments"></i>' . $L['lbl_replies'] . ': ' . ts_nf((int)$t['replies']) . '</span>'
         . ((int)$t['attachmentcount'] > 0
             ? '<span><i class="fa-solid fa-paperclip"></i>' . $L['preview_attachments'] . ': ' . (int)$t['attachmentcount'] . '</span>' : '')
         . '</div>';
}
