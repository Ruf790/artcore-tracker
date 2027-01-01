<?php
if(!defined('IN_TRACKER'))
  die('Hacking attempt!');
// Admin panel sign-ins (admin/admin_sessions.php)
$language['admin_sessions'] = array (
    'page_title' => 'Admin panel sign-ins',
    'sub' => 'The 2FA code is asked again after {1} min of inactivity and after {2} h in any case. {3} wrong codes mean a {4} min pause.',
    'sec_now' => 'In the admin panel now',
    'sec_fails' => 'Wrong codes in the last 24 hours',
    'th_user' => 'User',
    'th_browser' => 'Browser',
    'th_ip' => 'IP',
    'th_created' => 'Signed in',
    'th_active' => 'Last action',
    'th_fails' => 'Wrong codes',
    'th_last' => 'Last one',
    'th_lock' => 'Pause',
    'this_one' => 'this one',
    'btn_end' => 'End',
    'btn_end_others' => 'End all but this one',
    'btn_unlock' => 'Remove pause',
    'locked_for' => '{1} min left',
    'then_ok' => 'then signed in',
    'no_fails' => 'No wrong codes',
    'flash_ended' => 'Closed: the code will be asked there again.',
    'flash_unlocked' => 'The pause is removed.',
    'err_token' => 'The security key did not match. Reload the page and try again.',
    'err_no_table' => 'The database is not updated yet: run sql/admin_sessions.sql.',
);
