<?php


declare(strict_types=1);

if(!defined('IN_TRACKER')) die('Hacking attempt!');

global $cache;



$QueryForm   = '';
$debug_block = '';

// Панель отладки: только для тех, кому доступны настройки
$show_debug = (int)($usergroups['cansettingspanel'] ?? 0) === 1 && !defined('SKIP_SHOW_QUERIES');

// Page generation time
$totaltime = format_time_duration($maintimer->stop());

// Total time calculation
if (isset($GLOBALS['ts_start_time'])) {
    $GLOBALS['totaltime'] = round(microtime(true) - $GLOBALS['ts_start_time'], 4);
}


// SQL Analysis Form (Admin only)
if ($show_debug) {
    // CSRF protection
    $csrfField = '';
    if (isset($mybb->post_code) && !empty($mybb->post_code)) {
        $csrfField = '<input type="hidden" name="my_post_key" value="' . htmlspecialchars($mybb->post_code, ENT_QUOTES) . '">';
    } elseif (function_exists('csrf_field')) {
        $csrfField = csrf_field();
    }

    // Collect SQL queries for analysis
    $queriesInputs = '';
    if (isset($GLOBALS['queries']) && is_array($GLOBALS['queries'])) {
        foreach ($GLOBALS['queries'] as $q) {
            if (is_array($q)) {
                $sql = $q['query'] ?? $q[1] ?? '';
                $time = (float)($q['query_time'] ?? $q[0] ?? 0);
            } else {
                $sql = (string)$q;
                $time = 0.0;
            }
            
            $payload = base64_encode(
                substr(sprintf('%.4F', $time), 0, 8) . ',' . 
                base64_encode($sql)
            );
            
            $queriesInputs .= '<input type="hidden" name="queries[]" value="' . 
                htmlspecialchars($payload, ENT_QUOTES, 'UTF-8') . '">';
        }
    }

    $totalTimeInput = '';
    if (isset($GLOBALS['totaltime']) && $GLOBALS['totaltime']) {
        $totalTimeInput = '<input type="hidden" name="totaltime" value="' . $GLOBALS['totaltime'] . '" />';
    }

    // Collect cache calls for the same "Advanced Details" screen - тем же
    // паттерном, что SQL-запросы выше. Данные копятся всегда в
    // timedHandlerCall(), независимо от debug_mode, поэтому доступны на
    // каждой странице для стаффа.
    $cacheCallsInputs = '';
    if (isset($cache->calllist) && is_array($cache->calllist)) {
        foreach ($cache->calllist as $c) {
            $payload = base64_encode(
                sprintf('%.4F', $c['time'] ?? 0.0) . ',' .
                (!empty($c['hit']) ? '1' : '0') . ',' .
                base64_encode((string)($c['verb'] ?? '')) . ',' .
                base64_encode((string)($c['key'] ?? ''))
            );

            $cacheCallsInputs .= '<input type="hidden" name="cache_calls[]" value="' .
                htmlspecialchars($payload, ENT_QUOTES, 'UTF-8') . '">';
        }
    }

    $QueryForm = '
<form method="post" action="' . $BASEURL . '/admin/query_explain.php" name="ts_queries" id="ts_queries">
  ' . $totalTimeInput . '
  ' . $csrfField . '
  ' . $queriesInputs . '
  ' . $cacheCallsInputs . '
</form>';
}

// Debug panel (Admin only)
if ($show_debug) {
    $h = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    // Time distribution percentages
    $total_sec  = (float)$maintimer->totaltime;
    $query_time = (float)$db->query_time;
    $percentsql = $total_sec > 0 ? min(100.0, max(0.0, $query_time / $total_sec * 100)) : 0.0;
    $percentphp = $total_sec > 0 ? 100.0 - $percentsql : 0.0;

    // Server information
    $database_server = ($db->short_title == 'MySQLi') ? 'MySQL' : $db->short_title;
    $memory_usage    = get_memory_usage();
    $serverload      = get_server_load();

    $queries_count = $db->query_count
        ?? ((isset($GLOBALS['queries']) && is_array($GLOBALS['queries'])) ? count($GLOBALS['queries']) : 0);

    // Языковые строки те же; значение внутри строки выделяется <b>
    $generated_in = sprintf($lang->global['debug_generated_in'] ?? 'Generated in %s', '<b>' . $h($totaltime) . '</b>');

    $chip = static fn(string $icon, string $text, mixed $value): string =>
        '<span class="ft-chip"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i><span>'
        . sprintf($text, '<b>' . $h($value) . '</b>') . '</span></span>';

    $chips = $chip('fa-database', $lang->global['debug_sql_queries'] ?? 'SQL Queries: %s', $queries_count);

    // На Windows get_server_load() всегда возвращает 'unknown' - пустую плашку не показываем
    if ($serverload !== '' && $serverload !== 'unknown') {
        $chips .= $chip('fa-server', $lang->global['debug_server_load'] ?? 'Server Load: %s', $serverload);
    }
    if ($memory_usage) {
        $chips .= $chip('fa-memory', $lang->global['debug_memory_usage'] ?? 'Memory Usage: %s', mksize($memory_usage));
    }

    // ?v=<mtime>: браузер перечитает CSS сразу после изменения файла
    $css_ver = (int)@filemtime(INC_PATH . '/templates/default/style/footer.css');

    // Кнопки отправляют форму #ts_queries через атрибут form, JavaScript не нужен
    $debug_block = '
    <link rel="stylesheet" href="' . $BASEURL . '/include/templates/default/style/footer.css?v=' . $css_ver . '">
    <div class="container-md ft-panel">
        <div id="debug" class="ft-card">
            <div class="ft-main">
                <span class="ft-ico"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i></span>
                <div class="ft-time">
                    <div class="ft-time__title">' . $generated_in . '</div>
                    <div class="ft-bar" aria-hidden="true">
                        <span class="is-php" style="width:' . number_format($percentphp, 2, '.', '') . '%"></span>
                        <span class="is-sql" style="width:' . number_format($percentsql, 2, '.', '') . '%"></span>
                    </div>
                    <div class="ft-legend">
                        <span class="is-php">PHP ' . number_format($percentphp, 2) . '%</span>
                        <span class="is-sql">' . $h($database_server) . ' ' . number_format($percentsql, 2) . '%</span>
                    </div>
                </div>
            </div>
            <div class="ft-actions">
                <button type="submit" form="ts_queries" name="deep" value="0" class="ft-btn"><i class="fa-solid fa-list-ul" aria-hidden="true"></i>' . $h($lang->global['debug_advanced_details'] ?? 'Advanced Details') . '</button>
                <button type="submit" form="ts_queries" name="deep" value="1" class="ft-btn ft-btn--ghost"><i class="fa-solid fa-microscope" aria-hidden="true"></i>Deep (ANALYZE)</button>
            </div>
            <div class="ft-chips">' . $chips . '</div>
        </div>
    </div>';
}

$cron_code = '';
if (!defined('SKIP_CRON_JOBS') && isset($GLOBALS['cron_image'])) {
    $cron_code = '
<!-- Auto Cronjobs code -->
    <img src="' . $BASEURL . '/cron.php?rand=' . TIMENOW . '" alt="" width="1" height="1" border="0">
<!-- Auto Cronjobs code -->';
}

// Final output
echo '
    <br />
    </div>
    </div>
    ' . $debug_block . '
    </div>
    ' . $cron_code . '
    ' . $QueryForm . '
</body>
</html>';