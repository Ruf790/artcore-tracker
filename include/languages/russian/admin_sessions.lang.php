<?php
if(!defined('IN_TRACKER'))
  die('Hacking attempt!');
// Входы в админку (admin/admin_sessions.php)
$language['admin_sessions'] = array (
    'page_title' => 'Входы в админку',
    'sub' => 'Код 2FA нужен снова через {1} мин. без действий и в любом случае через {2} ч. После {3} неверных кодов — пауза {4} мин.',
    'sec_now' => 'Сейчас в админке',
    'sec_fails' => 'Неверные коды за сутки',
    'th_user' => 'Кто',
    'th_browser' => 'Браузер',
    'th_ip' => 'IP',
    'th_created' => 'Вошёл',
    'th_active' => 'Последнее действие',
    'th_fails' => 'Ошибок',
    'th_last' => 'Последняя',
    'th_lock' => 'Пауза',
    'this_one' => 'этот вход',
    'btn_end' => 'Завершить',
    'btn_end_others' => 'Завершить все, кроме этого',
    'btn_unlock' => 'Снять паузу',
    'locked_for' => 'ещё {1} мин.',
    'then_ok' => 'потом вошёл',
    'no_fails' => 'Неверных кодов не было',
    'flash_ended' => 'Вход закрыт: там снова попросят код.',
    'flash_unlocked' => 'Пауза снята.',
    'err_token' => 'Ключ безопасности не подошёл. Обновите страницу и попробуйте ещё раз.',
    'err_no_table' => 'База ещё не обновлена: запустите sql/admin_sessions.sql.',
);
