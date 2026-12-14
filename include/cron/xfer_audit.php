<?php
declare(strict_types=1);

/**
 * xfer_audit.php — перекрёстная сверка трафика (anti-ratio-farm)
 *
 * Запускать по крону каждые ~10–15 минут (кладётся в include/cron/).
 *
 * Идея: за окно между запусками суммарный ПРИРОСТ отдачи по рою торрента
 * должен примерно равняться суммарному ПРИРОСТУ скачивания — байты не берутся
 * из воздуха. Кто заявил прироста отдачи больше, чем весь рой суммарно скачал,
 * рисует себе рейтинг. Избыток накапливается по юзеру; флаг в cheat_attempts
 * ставится только когда накопилось достаточно за несколько окон (без ложных
 * срабатываний на одном шумном интервале).
 *
 * Требует таблиц xfer_audit + xfer_suspect (см. xfer_audit.sql).
 * НИЧЕГО не банит и не режет рейтинг — только помечает для ручного ревью.
 */

if (!defined('IN_CRON')) {
    exit();
}

global $db, $announce_interval;

// ── Пороги (крути под свой трекер) ────────────────────────────
const XA_MIN_SWARM    = 4;                 // торренты с меньшим числом активных пиров пропускаем (шум)
const XA_TOLERANCE    = 0.15;              // допускаем отдачу на 15% выше скачивания (ушедшие пиры, оверхед)
const XA_FLAG_EXCESS  = 5 * 1073741824;    // 5 GiB накопленного необъяснённого upload → флаг
const XA_FLAG_HITS    = 3;                 // и минимум в 3 окнах подряд/вперемешку
const XA_SUSPECT_TTL  = 7 * 86400;         // старше — забываем (распад накопителя)

// Активный пир: анонсил не позже чем deadtime (как в hourly_cleanups.php — по возрасту раздачи)
$deadExpr = peer_deadtime_sql('t.added', max(60, (int)($announce_interval ?? 900)));

// ── 1. Текущий срез активных пиров (накопленные счётчики) ─────
$current = []; // [torrentid][userid] => ['up'=>, 'down'=>]
$q = $db->sql_query_prepared(
    "SELECT p.torrent AS torrentid, p.userid,
            SUM(p.uploaded)   AS up,
            SUM(p.downloaded) AS down
     FROM peers p
     LEFT JOIN torrents t ON t.id = p.torrent
     WHERE p.last_action >= {$deadExpr}
     GROUP BY p.torrent, p.userid"
);
while ($r = $db->fetch_array($q)) {
    $current[(int)$r['torrentid']][(int)$r['userid']] = [
        'up'   => (int)$r['up'],
        'down' => (int)$r['down'],
    ];
}

if (!$current) {
    // Рой пуст — только подчистим старьё и выйдем.
    $db->sql_query_prepared("DELETE FROM xfer_audit   WHERE snaptime  < ?", [TIMENOW - (int)(XA_SUSPECT_TTL)]);
    $db->sql_query_prepared("DELETE FROM xfer_suspect WHERE last_seen < ?", [TIMENOW - (int)(XA_SUSPECT_TTL)]);
    return; // cron.php сам залогирует запуск (logcronaction) после include
}

// ── 2. Прошлый снимок ─────────────────────────────────────────
$prev = []; // [torrentid][userid] => ['up'=>, 'down'=>]
$q = $db->sql_query_prepared("SELECT torrentid, userid, uploaded, downloaded FROM xfer_audit");
while ($r = $db->fetch_array($q)) {
    $prev[(int)$r['torrentid']][(int)$r['userid']] = [
        'up'   => (int)$r['uploaded'],
        'down' => (int)$r['downloaded'],
    ];
}

// ── 3. Приросты за окно + баланс по каждому торренту ──────────
foreach ($current as $tid => $users) {

    if (count($users) < XA_MIN_SWARM) {
        continue; // слишком маленький рой — любое расхождение статистически незначимо
    }

    $sumUp = 0;
    $sumDown = 0;
    $dUp = []; // userid => прирост отдачи за окно

    foreach ($users as $uid => $cur) {
        $p = $prev[$tid][$uid] ?? null;

        // Нет прошлого снимка (пир новый в аудите) ИЛИ счётчик уехал вниз (рестарт/сброс —
        // уже ловится в announce.php как counter_reset) → прирост считаем нулём, базу ставим этим окном.
        if ($p === null || $cur['up'] < $p['up'] || $cur['down'] < $p['down']) {
            $dUp[$uid] = 0;
            continue;
        }

        $up   = $cur['up']   - $p['up'];
        $down = $cur['down'] - $p['down'];
        $dUp[$uid] = $up;
        $sumUp   += $up;
        $sumDown += $down;
    }

    if ($sumUp <= 0) {
        continue; // в этом окне никто ничего не отдал — проверять нечего
    }

    // Сколько отдачи «подтверждено» чужим скачиванием (+ допуск на ушедших пиров/оверхед).
    $allowedUp = (int)($sumDown * (1 + XA_TOLERANCE));
    if ($sumUp <= $allowedUp) {
        continue; // рой сбалансирован — чисто
    }

    // Необъяснённый избыток распределяем пропорционально заявленной отдаче.
    $totalExcess = $sumUp - $allowedUp;

    foreach ($dUp as $uid => $up) {
        if ($up <= 0) {
            continue;
        }
        $share = (int)($totalExcess * ($up / $sumUp));
        if ($share <= 0) {
            continue;
        }

        // Накопить в xfer_suspect (атомарно через REPLACE/ON DUPLICATE).
        $db->sql_query_prepared(
            "INSERT INTO xfer_suspect (userid, torrentid, excess, hits, first_seen, last_seen)
             VALUES (?, ?, ?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE
                excess    = excess + VALUES(excess),
                hits      = hits + 1,
                last_seen = VALUES(last_seen)",
            [$uid, $tid, $share, TIMENOW, TIMENOW]
        );
    }
}

// ── 4. Выписать флаги по накопителю ───────────────────────────
$q = $db->sql_query_prepared(
    "SELECT userid, torrentid, excess, hits, first_seen
     FROM xfer_suspect
     WHERE excess >= ? AND hits >= ?",
    [(int)(XA_FLAG_EXCESS), (int)(XA_FLAG_HITS)]
);
$flags = [];
while ($r = $db->fetch_array($q)) {
    $flags[] = $r;
}

foreach ($flags as $f) {
    $uid    = (int)$f['userid'];
    $tid    = (int)$f['torrentid'];
    $excess = (int)$f['excess'];
    $hits   = (int)$f['hits'];
    $window = TIMENOW - (int)$f['first_seen'];
    $excGiB = round($excess / 1073741824, 2);

    $detail = "Unverified upload on torrent {$tid}: {$excGiB} GiB not matched by swarm downloads over {$hits} windows (~" . (int)floor($window / 60) . " min)";

    // Пишем в cheat_attempts. upthis = необъяснённый избыток, timediff = окно наблюдения.
    // agent/ip оставляем пустыми (сверка не привязана к одному анонсу) — колонки допускают DEFAULT ''.
    $db->sql_query_prepared(
        "INSERT INTO cheat_attempts
            (added, uid, torrentid, agent, transfer_rate, beforeup, upthis, timediff, ip, reason, detail, severity)
         VALUES (?, ?, ?, '', 0, 0, ?, ?, '', 'unverified_upload', ?, 'high')",
        [TIMENOW, $uid, $tid, $excess, $window, substr($detail, 0, 512)]
    );

    if (function_exists('savelog')) {
        savelog("Cheat attempt: unverified upload by user {$uid} on torrent {$tid} ({$excGiB} GiB)", 'security', 2);
    }

    // Сбросить накопитель этого юзера по этому торренту (выписали — начинаем заново).
    $db->sql_query_prepared(
        "DELETE FROM xfer_suspect WHERE userid = ? AND torrentid = ?",
        [$uid, $tid]
    );
}

// ── 5. Сохранить текущий срез как новый снимок ────────────────
foreach ($current as $tid => $users) {
    foreach ($users as $uid => $cur) {
        $db->sql_query_prepared(
            "INSERT INTO xfer_audit (torrentid, userid, uploaded, downloaded, snaptime)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                uploaded   = VALUES(uploaded),
                downloaded = VALUES(downloaded),
                snaptime   = VALUES(snaptime)",
            [$tid, $uid, $cur['up'], $cur['down'], TIMENOW]
        );
    }
}

// ── 6. Уборка старья ──────────────────────────────────────────
// Снимки пиров, которые больше не активны (snaptime не обновился) — удаляем.
$db->sql_query_prepared("DELETE FROM xfer_audit   WHERE snaptime  < ?", [TIMENOW - (int)(XA_SUSPECT_TTL)]);
$db->sql_query_prepared("DELETE FROM xfer_suspect WHERE last_seen < ?", [TIMENOW - (int)(XA_SUSPECT_TTL)]);
// Запуск логирует сам cron.php (logcronaction) после include — здесь не дублируем.
