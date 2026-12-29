<?php

declare(strict_types=1);

if (!defined('IN_CRON')) {
    exit();
}

// hourly_cleanups.php в этом же запуске мог уже объявить константы и подключить файл
defined('FORUM_ACTIVE') || define('FORUM_ACTIVE', true);
defined('FORUM_SECURE') || define('FORUM_SECURE', true);
require_once INC_PATH . '/functions_forum.php';
require_once INC_PATH . '/class_moderation.php';

$moderation = new Moderation();

/** Делит темы на [включено, выключено] по колонке closed, sticky или visible. */
$split_threads = static function (array $tids, string $column) use ($db): array {
    $on = $off = [];
    $ph = implode(',', array_fill(0, count($tids), '?'));
    $q  = $db->sql_query_prepared("SELECT tid, {$column} AS state FROM threads WHERE tid IN ({$ph})", $tids);
    while ($q && ($thread = $db->fetch_array($q))) {
        if ((int)$thread['state'] === 1) {
            $on[] = (int)$thread['tid'];
        } else {
            $off[] = (int)$thread['tid'];
        }
    }
    return [$on, $off];
};

$query = $db->sql_query_prepared("SELECT * FROM delayedmoderation WHERE delaydateline <= ? ORDER BY delaydateline, did", [TIMENOW]);
$done  = 0;

while ($query && ($delayed = $db->fetch_array($query))) {
    // Сначала забираем задание. Если cron запустился дважды сразу, второй его не повторит:
    // «открыть/закрыть» и «закрепить/открепить» от повтора вернулись бы обратно
    $db->sql_query_prepared("DELETE FROM delayedmoderation WHERE did = ?", [(int)$delayed['did']]);
    if ((int)$db->affected_rows() !== 1) {
        continue;
    }

    $tids  = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$delayed['tids'])))));
    $input = my_unserialize($delayed['inputs']);
    $input = is_array($input) ? $input : [];
    if (!$tids) {
        continue;
    }

    // Ошибка в одном задании не должна останавливать остальные и весь cron
    try {
        switch ($delayed['type']) {
            case 'openclosethread':
                [$closed, $open] = $split_threads($tids, 'closed');
                $moderation->open_threads($closed);
                $moderation->close_threads($open);
                break;

            case 'stick':
                [$sticky, $normal] = $split_threads($tids, 'sticky');
                $moderation->unstick_threads($sticky);
                $moderation->stick_threads($normal);
                break;

            case 'approveunapprovethread':
                [$approved, $unapproved] = $split_threads($tids, 'visible');
                $moderation->unapprove_threads($approved);
                $moderation->approve_threads($unapproved);
                break;

            case 'deletethread':
                foreach ($tids as $tid) {
                    $moderation->delete_thread($tid);
                }
                break;

            case 'move':
                // Форум могли удалить или превратить в ссылку, пока задание ждало
                $newfid   = (int)($input['new_forum'] ?? 0);
                $newforum = get_forum($newfid);
                if (!$newforum || $newforum['type'] !== 'f' || $newforum['linkto'] !== '') {
                    throw new RuntimeException("forum #{$newfid} is not available");
                }
                $method = in_array($input['method'] ?? '', ['move', 'redirect', 'copy'], true) ? $input['method'] : 'move';
                $days   = (int)($input['redirect_expire'] ?? 0);
                $expire = $days > 0 ? TIMENOW + $days * DAY_IN_SECONDS : 0;   // дни считаются с момента переноса
                foreach ($tids as $tid) {
                    $moderation->move_thread($tid, $newfid, $method, $expire);
                }
                break;

            case 'merge':
                // Объединение выбирают только для одной темы
                $thread   = get_thread($tids[0], true);
                $mergetid = Moderation::thread_id_from_url((string)($input['threadurl'] ?? ''));
                $subject  = mb_substr(trim((string)($input['subject'] ?? '')), 0, 120) ?: (string)($thread['subject'] ?? '');
                if (!$moderation->merge_threads($mergetid, $tids[0], $subject)) {
                    throw new RuntimeException("thread #{$tids[0]} cannot be merged with #{$mergetid}");
                }
                break;

            case 'removeredirects':
                foreach ($tids as $tid) {
                    $moderation->remove_redirects($tid);
                }
                break;

            case 'removesubscriptions':
                $moderation->remove_thread_subscriptions($tids, true);
                break;
        }
        ++$done;
    } catch (Throwable $e) {
        error_log("delayedmoderation #{$delayed['did']} ({$delayed['type']}): " . $e->getMessage());
        savelog("Delayed moderation failed: {$delayed['type']}, threads {$delayed['tids']}: " . $e->getMessage());
    }
}

// Только если было что выполнять
if ($done > 0) {
    savelog("Delayed moderation: {$done} action(s) done.");
    ++$CQueryCount;
}
