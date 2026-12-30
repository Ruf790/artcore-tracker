<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Карточка пользователя при наведении на ник (форум, страница раздачи и комментарии).
   user_card_assets() — CSS и JS, выводится страницей один раз.
   user_card_html()   — сама карточка, отдаёт xmlhttp.php?action=user_card.
   Ники в разметке не меняются: scripts/user_card.js ловит ссылки на профиль.
   ============================================================================= */

/** Подключение карточки на странице. Гостям она не нужна: профили им закрыты. */
function user_card_assets(): string
{
    global $artcore, $BASEURL;

    if ((int)($artcore->user['id'] ?? 0) <= 0) {
        return '';
    }
    $base = htmlspecialchars((string)$BASEURL, ENT_QUOTES);

    return '<link rel="stylesheet" href="' . $base . '/include/templates/default/style/usercard.css?ver=1">'
         . '<script src="' . $base . '/scripts/user_card.js?ver=3" defer></script>';
}

/** Рейтинг: [текст, класс цвета] — те же границы, что в профиле */
function user_card_ratio(int $up, int $down): array
{
    if ($down <= 0) {
        return $up > 0 ? ['∞', 'uc-good'] : ['—', ''];
    }
    $ratio = $up / $down;

    return [number_format($ratio, 2), $ratio >= 1.0 ? 'uc-good' : ($ratio >= 0.5 ? 'uc-warn' : 'uc-bad')];
}

/** HTML карточки; '' — пользователя нет */
function user_card_html(int $uid): string
{
    global $db, $artcore, $lang, $cache, $groupscache, $BASEURL, $enablepms, $wolcutoffmins;

    $query = $db->sql_query_prepared(
        "SELECT id, username, usergroup, avatar, avatardimensions, uploaded, downloaded, postnum, added,
                lastactive, lastvisit, invisible, ustatus, receivepms, ignorelist
         FROM users WHERE id = ? LIMIT 1",
        [$uid]
    );
    $user = $query ? $db->fetch_array($query) : null;
    if (!$user) {
        return '';
    }

    $L      = $lang->global;
    $uid    = (int)$user['id'];
    $me     = (int)$artcore->user['id'];
    $is_mod = is_mod($artcore->usergroup);
    $gid    = (int)$user['usergroup'];

    // Скрытый или неактивированный профиль: member.php показывает его только хозяину и персоналу
    $hidden = $uid !== $me && !$is_mod && ((int)$user['invisible'] === 1 || $user['ustatus'] === 'pending');

    // ── Аватар ──
    $av     = format_avatar($user['avatar'], $user['avatardimensions']);
    $avatar = !empty($av['is_html']) || !empty($av['is_placeholder'])
        ? '<span class="uc-ava uc-ava--none"><i class="fa-solid fa-user"></i></span>'
        : '<img class="uc-ava" src="' . $av['image'] . '" alt="">';

    // ── В сети: те же условия, что у точки в посте ──
    $online_cut = TIMENOW - max(1, (int)($wolcutoffmins ?? 15)) * 60;
    $may_see    = (int)$user['invisible'] !== 1 || $uid === $me || (int)($artcore->usergroup['canviewwolinvis'] ?? 0) === 1;
    $online     = $may_see && (int)$user['lastactive'] > $online_cut && (int)$user['lastvisit'] !== (int)$user['lastactive'];

    $state = '';
    if ($online) {
        $state = '<div class="uc-state uc-state--on">' . ($L['card_online'] ?? 'Online now') . '</div>';
    } elseif ($may_see && !$hidden && (int)$user['lastactive'] > 0) {
        $state = '<div class="uc-state">' . ($L['card_last_seen'] ?? 'Last seen') . ': ' . my_datee('relative', (int)$user['lastactive']) . '</div>';
    }

    if (!is_array($groupscache)) {
        $groupscache = $cache->read('usergroups') ?? [];
    }
    $group = htmlspecialchars_uni((string)($groupscache[$gid]['title'] ?? ''));

    // ── Цифры ──
    if ($hidden) {
        $body = '<div class="uc-hidden"><i class="fa-solid fa-user-secret"></i>' . ($L['card_hidden'] ?? 'This profile is hidden') . '</div>';
    } else {
        [$ratio, $ratio_class] = user_card_ratio((int)$user['uploaded'], (int)$user['downloaded']);
        $body = '<div class="uc-stats">'
              . '<div><b class="' . $ratio_class . '">' . $ratio . '</b><span>' . ($L['card_ratio'] ?? 'ratio') . '</span></div>'
              . '<div><b>' . ts_nf((int)$user['postnum']) . '</b><span>' . ($L['card_posts'] ?? 'posts') . '</span></div>'
              . '<div><b>' . ((int)$user['added'] > 0 ? date('m.Y', (int)$user['added']) : '—') . '</b><span>' . ($L['card_joined'] ?? 'joined') . '</span></div>'
              . '</div>';
    }

    // ── Кнопки: ЛС по тем же правилам, что в профиле ──
    $ignores_me = str_contains(',' . $user['ignorelist'] . ',', ',' . $me . ',');
    $can_pm     = $uid !== $me && (int)($enablepms ?? 1) !== 0
        && (((int)$user['receivepms'] !== 0 && !$ignores_me) || (int)($artcore->usergroup['canoverridepm'] ?? 0) === 1);

    $buttons = '';
    if ($can_pm) {
        $buttons .= '<a class="btn btn-sm btn-primary" href="' . $BASEURL . '/private.php?action=send&amp;uid=' . $uid . '">'
                  . '<i class="fa-solid fa-envelope"></i>' . ($L['card_pm'] ?? 'Message') . '</a>';
    }
    if (!$hidden) {
        $buttons .= '<a class="btn btn-sm uc-btn" href="' . $BASEURL . '/' . get_profile_link($uid) . '">'
                  . '<i class="fa-solid fa-user"></i>' . ($L['card_profile'] ?? 'Profile') . '</a>';
    }

    return '<div class="uc-top">'
         . '<div class="uc-avabox">' . $avatar . ($online ? '<span class="uc-dot"></span>' : '') . '</div>'
         . '<div class="uc-who">'
         . '<div class="uc-name">' . format_name(htmlspecialchars_uni($user['username']), $gid) . '</div>'
         . ($group !== '' ? '<span class="uc-group">' . $group . '</span>' : '')
         . $state
         . '</div></div>'
         . $body
         . ($buttons !== '' ? '<div class="uc-buttons">' . $buttons . '</div>' : '');
}
