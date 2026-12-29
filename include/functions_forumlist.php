<?php


// ─── Инициализация состояния коллапса категорий ───────────────────────────────
$collapsed = [];

if (!empty($artcore->cookies['collapsed'])) {
    foreach (explode('|', $artcore->cookies['collapsed']) as $val) {
        $collapsed[$val] = true;
    }
}

// ─────────────────────────────────────────────────────────────────────────────

function subforums_count(array $array = []): int
{
    $count = 0;
    foreach ($array as $array2) {
        $count += count($array2);
    }
    return $count;
}

// ─────────────────────────────────────────────────────────────────────────────

// Строит список форумов в стиле st-ui: категории / строки форумов / чипы подфорумов
// (классы st-fcat / st-frow / st-fchip, стили в st-ui.css).
// Используют index2.php (depth 1) и forumdisplay.php (подфорумы, depth 2).
function build_forumbits(int $pid = 0, int $depth = 1): ?array
{
    global $db, $fcache, $forumpermissions, $artcore, $collapsed, $lang, $showdepth, $forum_viewers;
    static $private_forums;

    if (empty($fcache[$pid]) || !is_array($fcache[$pid])) {
        return null;
    }

    $parent_counters = [
        'threads'          => 0,
        'posts'            => 0,
        'unapprovedposts'  => 0,
        'unapprovedthreads'=> 0,
        'viewers'          => 0,
    ];

    $forum_list = '';
    $donecount  = 0;

    foreach ($fcache[$pid] as $parent) {
        foreach ($parent as $forum) {
            $forum['viewers'] = 0;
            $sub_forums       = '';
            $lastpost_data    = ['lastpost' => 0, 'lastposter' => ''];

            $permissions = $forumpermissions[$forum['fid']];

            if ($permissions['canview'] != 1) {
                continue;
            }

            $forum_url = get_forum_link($forum['fid']);

            $hideinfo     = isset($permissions['canviewthreads']) && $permissions['canviewthreads'] != 1;
            $hidecounters = false;
            $showlockicon = 0;

            if (isset($permissions['canonlyviewownthreads']) && $permissions['canonlyviewownthreads'] == 1) {
                $hidecounters = true;

                if (!is_array($private_forums)) {
                    $private_forums = $fids = [];

                    foreach ($fcache as $fcache_p) {
                        foreach ($fcache_p as $parent_p) {
                            foreach ($parent_p as $forum_p) {
                                if ($forumpermissions[$forum_p['fid']]['canonlyviewownthreads']) {
                                    $fids[] = $forum_p['fid'];
                                }
                            }
                        }
                    }

                    if (!empty($fids)) {
                        $fids  = array_map('intval', $fids);
                        $ph    = implode(',', array_fill(0, count($fids), '?'));
                        $query = $db->sql_query_prepared(
                            "SELECT tid, fid, subject, lastpost, lastposter, lastposteruid
                             FROM threads
                             WHERE uid = ? AND fid IN ({$ph}) AND visible = 1
                             ORDER BY lastpost DESC",
                            [(int)($artcore->user['id'] ?? 0), ...$fids]
                        );
                        while ($query && ($thread = $db->fetch_array($query))) {
                            if (!isset($private_forums[$thread['fid']])) {
                                $private_forums[$thread['fid']] = $thread;
                            }
                        }
                    }
                }

                if (!empty($private_forums[$forum['fid']]['lastpost'])) {
                    $pf = $private_forums[$forum['fid']];
                    if (!$pf['lastposteruid'] && !$pf['lastposter']) {
                        $pf['lastposter'] = $lang->global['guest'];
                    }
                    $forum['lastpost'] = $pf['lastpost'];
                    $lastpost_data = [
                        'lastpost'        => $pf['lastpost'],
                        'lastpostsubject' => $pf['subject'],
                        'lastposter'      => $pf['lastposter'],
                        'lastposttid'     => $pf['tid'],
                        'lastposteruid'   => $pf['lastposteruid'],
                    ];
                }
            } else {
                if (!$forum['lastposteruid'] && !$forum['lastposter']) {
                    $forum['lastposter'] = $lang->global['guest'];
                }
                $lastpost_data = [
                    'lastpost'        => $forum['lastpost'],
                    'lastpostsubject' => $forum['lastpostsubject'],
                    'lastposter'      => $forum['lastposter'],
                    'lastposttid'     => $forum['lastposttid'],
                    'lastposteruid'   => $forum['lastposteruid'],
                ];
            }

            if (!forum_password_validated($forum, true)) {
                $hideinfo     = true;
                $showlockicon = 1;
            }

            if (is_array($forum_viewers) && !empty($forum_viewers[$forum['fid']])) {
                $forum['viewers'] = $forum_viewers[$forum['fid']];
            }

            // Подфорумы
            if (isset($fcache[$forum['fid']])) {
                $forum_info = build_forumbits($forum['fid'], $depth + 1);

                $forum['threads']           += $forum_info['counters']['threads'];
                $forum['posts']             += $forum_info['counters']['posts'];
                $forum['unapprovedthreads'] += $forum_info['counters']['unapprovedthreads'];
                $forum['unapprovedposts']   += $forum_info['counters']['unapprovedposts'];

                if (!empty($forum_info['counters']['viewers'])) {
                    $forum['viewers'] += $forum_info['counters']['viewers'];
                }

                if (isset($forum_info['lastpost']['lastpost'])
                    && $forum_info['lastpost']['lastpost'] > $lastpost_data['lastpost']
                ) {
                    $lastpost_data = $forum_info['lastpost'];
                }

                $sub_forums = $forum_info['forum_list'];
            }

            if ($hideinfo) {
                $lastpost_data = ['lastpost' => 0, 'lastposter' => ''];
            }

            if ((!isset($parent_lastpost) || $lastpost_data['lastpost'] > $parent_lastpost['lastpost'])
                && !$hideinfo
            ) {
                $parent_lastpost = $lastpost_data;
            }

            if (!$hideinfo && !$hidecounters) {
                $parent_counters['threads']           += $forum['threads'];
                $parent_counters['posts']             += $forum['posts'];
                $parent_counters['unapprovedposts']   += $forum['unapprovedposts'];
                $parent_counters['unapprovedthreads'] += $forum['unapprovedthreads'];
                if (!empty($forum['viewers'])) {
                    $parent_counters['viewers'] += $forum['viewers'];
                }
            }

            if ($depth > $showdepth) {
                continue;
            }

            $lightbulb = get_forum_lightbulb($forum, $lastpost_data, $showlockicon);
            $unapproved = $hideinfo
                ? ['unapproved_posts' => '', 'unapproved_threads' => '']
                : get_forum_unapproved($forum);

            // Санитизация
            foreach (['name', 'description'] as $field) {
                $forum[$field] = preg_replace('#&(?!\#[0-9]+;)#si', '&amp;', $forum[$field]);
                $forum[$field] = preg_replace('#&([^\#])(?![a-z1-4]{1,10};)#i', '&#038;$1', $forum[$field]);
            }


            // Глубина 3 — чипы подфорумов, показываем первые два
            if ($depth == 3) {
                $subforumsindex = 2;

                if ($donecount < $subforumsindex) {
                    $forum_list .= '<a href="' . $forum_url . '" class="st-fchip' . ($lightbulb['folder'] === 'on' ? ' st-fchip--new' : '') . '"'
                        . ' title="' . htmlspecialchars_uni(strip_tags((string)$lightbulb['altonoff'])) . '">'
                        . '<i class="fa-solid fa-folder"></i>' . $forum['name'] . '</a>';
                }

                ++$donecount;
                if ($donecount == $subforumsindex && subforums_count($fcache[$pid]) > $donecount) {
                    $forum_list .= '<span class="st-fchip st-fchip--more">' . sprintf(
                        $lang->global['more_subforums'],
                        subforums_count($fcache[$pid]) - $donecount
                    ) . '</span>';
                }
                continue;
            }

            // Ссылка / нет прав / защита паролем — счётчики скрываем
            $hidden  = $forum['linkto'] != '' || $hideinfo;
            $posts   = $hidden ? '-' : ts_nf($forum['posts']);
            $threads = $hidden ? '-' : ts_nf($forum['threads']);

            $forum_list .= _forumbit_render_st($depth, $forum, $forum_url, $lightbulb, $unapproved, $sub_forums,
                $lastpost_data, $hidden, $threads, $posts, (string)$forum['description'],
                isset($collapsed['cat_' . $forum['fid']]));
        }
    }

    if (!isset($parent_lastpost)) { $parent_lastpost = 0; }
    if (!isset($lightbulb))       { $lightbulb = ''; }

    return [
        'forum_list' => $forum_list,
        'counters'   => $parent_counters,
        'lastpost'   => $parent_lastpost,
        'lightbulb'  => $lightbulb,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// Рендер (index2.php, подфорумы forumdisplay.php). Классы - в st-ui.css.
//   depth 1: категория-карточка (или одиночный форум верхнего уровня)
//   depth 2: строка форума
//   depth 3: чипы подфорумов - собираются выше, в build_forumbits()
// ─────────────────────────────────────────────────────────────────────────────

// Строка ланга: index -> forumdisplay -> global -> fallback.
function _forumbit_l(string $key, string $fallback): string
{
    global $lang;
    return (string)($lang->index[$key] ?? $lang->forumdisplay[$key] ?? $lang->global[$key] ?? $fallback);
}

function _forumbit_render_st(
    int    $depth,
    array  $forum,
    string $forum_url,
    array  $lightbulb,
    array  $unapproved,
    string $sub_forums,
    array  $lastpost_data,
    bool   $hidden,
    string $threads,
    string $posts,
    string $description,
    bool   $collapsed
): string {
    $fid = (int)$forum['fid'];

    // ── depth 1, категория: карточка с шапкой и строками форумов ──────────
    // id cat_N_e / cat_N_icon и toggleCategory(N) - как раньше (scripts/forum.js).
    // Раньше было style="display:display: none;;" - свёрнутое состояние
    // из куки на сервере никогда не применялось.
    if ($depth === 1 && $forum['type'] === 'c') {
        return '<section class="st-card st-fcat" id="cat_' . $fid . '">'
            . '<div class="st-card__head st-fcat__head">'
            .   '<span class="st-ico st-soft-primary"><i class="fa-solid fa-folder-tree"></i></span>'
            .   '<div class="st-fcat__titles">'
            .     '<a href="' . $forum_url . '" class="st-fcat__title">' . $forum['name'] . '</a>'
            .     ($description !== '' ? '<div class="st-fcat__desc">' . $description . '</div>' : '')
            .   '</div>'
            .   '<button type="button" class="st-icon-btn st-fcat__toggle" onclick="toggleCategory(' . $fid . ')"'
            .     ' aria-controls="cat_' . $fid . '_e" aria-expanded="' . ($collapsed ? 'false' : 'true') . '"'
            .     ' title="' . htmlspecialchars_uni(_forumbit_l('expcol_collapse', 'Collapse / expand')) . '">'
            .     '<i class="fa-solid fa-chevron-down" id="cat_' . $fid . '_icon"></i>'
            .   '</button>'
            . '</div>'
            . '<div class="st-fcat__body" id="cat_' . $fid . '_e"' . ($collapsed ? ' style="display: none;"' : '') . '>'
            .   ($sub_forums !== ''
                    ? $sub_forums
                    : '<div class="st-empty"><div class="st-ico st-soft-muted"><i class="fa-regular fa-folder-open"></i></div>'
                      . _forumbit_l('lbl_cat_empty', 'No forums in this category') . '</div>')
            . '</div>'
            . '</section>';
    }

    [$icon, $soft] = match ($lightbulb['folder']) {
        'on'       => ['fa-comments', 'st-soft-primary'],
        'offclose' => ['fa-lock', 'st-soft-muted'],
        'offlink'  => ['fa-arrow-up-right-from-square', 'st-soft-info'],
        default    => ['fa-comments', 'st-soft-muted'],
    };
    $is_new = $lightbulb['folder'] === 'on';

    // ── последнее сообщение ───────────────────────────────────────────────
    if ($forum['linkto'] != '') {
        $last = '<div class="st-frow__last st-frow__last--muted"><span class="st-ico st-soft-info"><i class="fa-solid fa-link"></i></span>'
              . '<div class="st-frow__last-text">' . _forumbit_l('forum_redirect', 'Redirect forum') . '</div></div>';
    } elseif ($hidden) {
        $last = '<div class="st-frow__last st-frow__last--muted"><span class="st-ico st-soft-warning"><i class="fa-solid fa-lock"></i></span>'
              . '<div class="st-frow__last-text">' . _forumbit_l('lastvisit_hidden', 'Hidden') . '</div></div>';
    } elseif (empty($lastpost_data['lastpost'])) {
        $last = '<div class="st-frow__last st-frow__last--muted"><span class="st-ico st-soft-muted"><i class="fa-regular fa-calendar-xmark"></i></span>'
              . '<div class="st-frow__last-text">' . _forumbit_l('lbl_never', 'No posts yet') . '</div></div>';
    } else {
        $subject_full = htmlspecialchars_uni((string)$lastpost_data['lastpostsubject']);
        $poster       = htmlspecialchars_uni((string)$lastpost_data['lastposter']);
        $poster_link  = (int)$lastpost_data['lastposteruid'] ? build_profile_link($poster, (int)$lastpost_data['lastposteruid']) : $poster;
        $last = '<div class="st-frow__last">'
              . '<div class="st-frow__last-text">'
              .   '<a href="' . get_thread_link((int)$lastpost_data['lastposttid'], 0, 'lastpost') . '" class="st-frow__last-subj" title="' . $subject_full . '">' . $subject_full . '</a>'
              .   '<div class="st-frow__last-date">' . $poster_link . ' · ' . my_datee('relative', $lastpost_data['lastpost']) . '</div>'
              . '</div></div>';
    }

    // ── бейджи: смотрят сейчас / неодобренные ─────────────────────────────
    // Раньше: текст 'viewing_one' / sprintf('viewing_multiple') без $lang,
    // а бейдж неодобренных проверялся через (int) от HTML-строки (всегда 0).
    $badges = '';
    if (!empty($forum['viewers']) && $forum['linkto'] == '') {
        $v_label = (int)$forum['viewers'] === 1
            ? _forumbit_l('viewing_one', '1 viewing')
            : sprintf(_forumbit_l('viewing_multiple', '%s viewing'), (int)$forum['viewers']);
        $badges .= '<span class="st-badge st-soft-success" title="' . htmlspecialchars_uni(strip_tags($v_label)) . '"><i class="fa-solid fa-eye"></i>' . (int)$forum['viewers'] . '</span>';
    }
    $unapp = trim($unapproved['unapproved_threads'] . ' ' . $unapproved['unapproved_posts']);
    if ($unapp !== '') {
        $badges .= '<span class="st-badge st-soft-danger st-frow__unapp"><i class="fa-solid fa-hourglass-half"></i>' . $unapp . '</span>';
    }

    $row = '<div class="st-frow' . ($is_new ? ' st-frow--new' : '') . '">'
        . '<span class="st-ico ' . $soft . ' st-frow__ico" title="' . htmlspecialchars_uni(strip_tags((string)$lightbulb['altonoff'])) . '"><i class="fa-solid ' . $icon . '"></i></span>'
        . '<div class="st-frow__body">'
        .   '<div class="st-frow__top"><a href="' . $forum_url . '" class="st-frow__title">' . $forum['name'] . '</a>' . $badges . '</div>'
        .   ($description !== '' ? '<div class="st-frow__desc">' . $description . '</div>' : '')
        .   ($sub_forums !== '' ? '<div class="st-fchips">' . $sub_forums . '</div>' : '')
        .   '<div class="st-frow__inline"><span><i class="fa-solid fa-comments"></i>' . $threads . '</span><span><i class="fa-solid fa-comment-dots"></i>' . $posts . '</span></div>'
        . '</div>'
        . '<div class="st-frow__stats">'
        .   '<div class="st-fstat"><span class="st-fstat__val">' . $threads . '</span><span class="st-fstat__lbl">' . _forumbit_l('lbl_threads', 'Threads') . '</span></div>'
        .   '<div class="st-fstat"><span class="st-fstat__val">' . $posts . '</span><span class="st-fstat__lbl">' . _forumbit_l('lbl_posts', 'Posts') . '</span></div>'
        . '</div>'
        . $last
        . '</div>';

    // depth 1, но не категория (форум верхнего уровня без категории) -
    // старый рендер такие форумы не выводил вовсе (возвращал '').
    if ($depth === 1) {
        return '<section class="st-card st-fcat st-fcat--single">' . $row . '</section>';
    }
    return $row;
}

// ─────────────────────────────────────────────────────────────────────────────

function get_forum_lightbulb(array $forum, array $lastpost, int $locked = 0): array
{
    global $artcore, $lang, $db, $unread_forums, $threadreadcut;

    if (!empty($forum['linkto'])) {
        return ['folder' => 'offlink', 'altonoff' => $lang->global['forum_redirect']];
    }

    if ($forum['open'] == 0 || $locked) {
        return ['folder' => 'offclose', 'altonoff' => $lang->global['forum_closed']];
    }

    $forum_read = 0;

    if (!empty($forum['lastread'])) {
        $forum_read = $forum['lastread'];
    } elseif (!empty($artcore->cookies['artcore']['readallforums'])) {
        $forum_read = $artcore->cookies['artcore']['lastvisit'];
    } else {
        $threadcut = TIMENOW - 60 * 60 * 24 * $threadreadcut;

        if (!$artcore->user['id'] && isset($artcore->cookies['artcore']['forumread'])) {
            $forum_read = my_get_array_cookie('forumread', $forum['fid']);
        } elseif ($artcore->user['id'] && $threadreadcut > 0 && $threadcut > $lastpost['lastpost']) {
            $forum_read = $lastpost['lastpost'] + 1;
        }
    }

    if (!$forum_read) {
        $forum_read = $artcore->user['lastvisit'];
    }

    if ($lastpost['lastpost'] > $forum_read && $lastpost['lastpost'] != 0) {
        $unread_forums++;
        return ['folder' => 'on', 'altonoff' => $lang->global['new_posts']];
    }

    return ['folder' => 'off', 'altonoff' => $lang->global['no_new_posts']];
}

// ─────────────────────────────────────────────────────────────────────────────

function get_forum_unapproved(array $forum): array
{
    global $lang, $artcore;

    $unapproved_posts   = '';
    $unapproved_threads = '';

    if (!is_mod($artcore->usergroup)) {
        return ['unapproved_posts' => '', 'unapproved_threads' => ''];
    }

    if ($forum['unapprovedposts']) {
        $label = ($forum['unapprovedposts'] > 1)
            ? sprintf(($lang->index['forum_unapproved_posts_count'] ?? '%s unapproved posts'),  $forum['unapprovedposts'])
            : sprintf(($lang->index['forum_unapproved_post_count'] ?? '%s unapproved post'), 1);
        $unapproved_posts = '<span title="' . $label . '">(' . ts_nf($forum['unapprovedposts']) . ')</span>';
    }

    if ($forum['unapprovedthreads']) {
        $label = ($forum['unapprovedthreads'] > 1)
            ? sprintf(($lang->index['forum_unapproved_threads_count'] ?? '%s unapproved threads'), $forum['unapprovedthreads'])
            : sprintf(($lang->index['forum_unapproved_thread_count'] ?? '%s unapproved thread'), 1);
        $unapproved_threads = '<span title="' . $label . '">(' . ts_nf($forum['unapprovedthreads']) . ')</span>';
    }

    return [
        'unapproved_posts'   => $unapproved_posts,
        'unapproved_threads' => $unapproved_threads,
    ];
}