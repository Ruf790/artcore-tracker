<?php
declare(strict_types=1);

if (!defined('IN_TRACKER')) {
    die('Direct initialization of this file is not allowed.');
}

/* =============================================================================
   Блок «Друзья» в профиле (member.php). Стили — profile.css (.pf-fr*).
   Наведение на друга открывает карточку пользователя (scripts/user_card.js).
   ============================================================================= */

/**
 * Что видят в чужом профиле обычные пользователи:
 *   'mutual' — только общих друзей (по умолчанию);
 *   'all'    — весь список.
 * Сам пользователь и персонал всегда видят всех.
 */
const PF_FRIENDS_VISIBLE = 'mutual';

/** Сколько друзей видно сразу и сколько самое большее загружать */
const PF_FRIENDS_FIRST = 8;
const PF_FRIENDS_MAX   = 200;

/** @return int[] id из списка вида «3,17,42» */
function pf_friend_ids(?string $list): array
{
    return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$list)), static fn(int $id): bool => $id > 0)));
}

/** HTML блока; '' — показывать нечего */
function pf_friends_html(array $profile, bool $is_own, bool $is_staff): string
{
    global $db, $artcore, $lang, $BASEURL, $wolcutoffmins;

    $L     = $lang->global;
    $me    = (int)$artcore->user['id'];
    $mine  = $is_own ? [] : array_fill_keys(pf_friend_ids($artcore->user['buddylist'] ?? ''), true);
    $ids   = pf_friend_ids($profile['buddylist'] ?? '');
    $all   = $is_own || $is_staff || PF_FRIENDS_VISIBLE === 'all';
    if (!$all) {
        $ids = array_values(array_filter($ids, static fn(int $id): bool => isset($mine[$id])));
    }

    $friends = [];
    if ($ids) {
        // Чужие удалённые аккаунты остаются в списке id, поэтому считаем по найденным
        $ph    = implode(',', array_fill(0, count($ids), '?'));
        $query = $db->sql_query_prepared(
            "SELECT id, username, usergroup, avatar, avatardimensions, lastactive, lastvisit, invisible
             FROM users WHERE id IN ({$ph}) AND ustatus = 'confirmed'",
            $ids
        );
        $cut       = TIMENOW - max(1, (int)($wolcutoffmins ?? 15)) * 60;
        $see_invis = (int)($artcore->usergroup['canviewwolinvis'] ?? 0) === 1;
        while ($query && ($u = $db->fetch_array($query))) {
            $id = (int)$u['id'];
            $u['mutual'] = isset($mine[$id]);
            $u['online'] = (int)$u['lastactive'] > $cut && (int)$u['lastvisit'] !== (int)$u['lastactive']
                && ((int)$u['invisible'] !== 1 || $see_invis || $id === $me);
            $friends[] = $u;
        }
    }

    $head = '<section class="st-card mb-3"><div class="st-card__head"><i class="fa-solid fa-user-group"></i>' . ($L['pf_friends'] ?? 'Friends');

    if (!$friends) {
        // Подсказка нужна только хозяину профиля
        return $is_own
            ? $head . '</div><div class="st-card__body"><div class="st-meta">' . ($L['pf_friends_empty'] ?? 'No friends yet. Open someone\'s profile and press "Add to friends".') . '</div></div></section>'
            : '';
    }

    // Общие, затем те, кто в сети, затем остальные по имени
    usort($friends, static fn(array $a, array $b): int =>
        [$b['mutual'], $b['online']] <=> [$a['mutual'], $a['online']] ?: strcasecmp((string)$a['username'], (string)$b['username']));

    $total  = count($friends);
    $mutual = count(array_filter($friends, static fn(array $u): bool => $u['mutual']));
    $tip    = htmlspecialchars((string)($L['pf_friend_mutual'] ?? 'Mutual friend'), ENT_QUOTES);

    $cells = [];
    foreach (array_slice($friends, 0, PF_FRIENDS_MAX) as $u) {
        $av  = format_avatar($u['avatar'], $u['avatardimensions']);
        $img = !empty($av['is_html']) || !empty($av['is_placeholder'])
            ? '<span class="pf-fr__img pf-fr__img--none"><i class="fa-solid fa-user"></i></span>'
            : '<img class="pf-fr__img" src="' . $av['image'] . '" alt="" loading="lazy">';

        // data-user-card: карточка открывается и над аватаром
        $cells[] = '<a class="pf-fr" data-user-card href="' . $BASEURL . '/' . get_profile_link((int)$u['id']) . '">'
            . '<span class="pf-fr__ava">' . $img
            . ($u['online'] ? '<span class="pf-fr__on"></span>' : '')
            . ($u['mutual'] ? '<span class="pf-fr__mutual" title="' . $tip . '"><i class="fa-solid fa-user-group"></i></span>' : '')
            . '</span>'
            . '<span class="pf-fr__name">' . format_name(htmlspecialchars_uni($u['username']), (int)$u['usergroup']) . '</span></a>';
    }

    $rest = array_slice($cells, PF_FRIENDS_FIRST);
    $more = $rest
        ? '<div class="collapse" id="pfFriendsAll"><div class="pf-frs pt-3">' . implode('', $rest) . '</div></div>'
          . '<button type="button" class="btn btn-sm btn-outline-secondary st-pill w-100 mt-3" data-bs-toggle="collapse" data-bs-target="#pfFriendsAll"'
          . ' aria-expanded="false" aria-controls="pfFriendsAll" onclick="this.remove()">' . ($L['pf_friends_all'] ?? 'Show all') . '</button>'
        : '';

    return $head
        . ($all ? '<span class="st-badge st-soft-muted">' . ts_nf($total) . '</span>' : '')
        . ($mutual > 0 ? '<span class="st-badge st-soft-primary ms-auto">' . ($L['pf_friends_mutual'] ?? 'mutual') . ': ' . ts_nf($mutual) . '</span>' : '')
        . '</div><div class="st-card__body"><div class="pf-frs">' . implode('', array_slice($cells, 0, PF_FRIENDS_FIRST)) . '</div>' . $more . '</div></section>';
}
