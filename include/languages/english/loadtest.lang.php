<?php
if(!defined('IN_TRACKER')) die('Hacking attempt!');

$language['loadtest'] = array (
	// ── Page ──
	'page_title'                => 'Announce load test',
	'warn_live'                => 'This test loads the server for real. While it runs, the site may be slow, and on Windows it can briefly lose the database connection when network ports run out. On a live tracker, run it when few people are online, start with Quick and wait 2–3 minutes between tests.',
	'log_lang'                 => 'en',
	'sec_title'                 => 'Announce load test',
	'sec_subtitle'              => 'Sends announces from users in the database to temporary torrents, measures the speed and checks that traffic was counted correctly. Everything it creates is removed afterwards.',

	// ── KPI tiles ──
	'kpi_rps'                   => 'Best, requests per second',
	'kpi_p95'                   => '95% of replies at that step',
	'kpi_errors'                => 'Failed announces',
	'kpi_deadlocks'             => 'MySQL deadlocks',

	// ── Settings ──
	'sec_settings'              => 'Load',
	'lbl_preset'                => 'Preset',
	'opt_quick'                 => 'Quick',
	'opt_normal'                => 'Normal',
	'opt_heavy'                 => 'Heavy',
	'lbl_users'                 => 'Users',
	'lbl_per_user'              => 'Torrents per user',
	'lbl_torrents'              => 'Temporary torrents',
	'lbl_seeders'               => 'Seeders, %',
	'lbl_event_c'               => 'Parallel for started, stopped',
	'lbl_steps'                 => 'Steps, parallel requests',
	'lbl_route'                 => 'Send announces to',
	'lbl_port'                  => 'Port',
	'ph_port'                   => 'default',
	'lbl_fresh'                 => 'New connection for every request, as real clients do',
	'lbl_available'            => 'available',
	'hint_who'                 => 'Test accounts are taken first, then ordinary users. Those who are seeding or downloading now are skipped, and everyone gets their traffic back after the test.',
	'hint_settings'             => 'The port applies to 127.0.0.1 only: for example, set the Apache port to test it without Nginx. If http answers with a redirect, choose https.',

	// ── Results ──
	'sec_results'               => 'Results',
	'col_stage'                 => 'Stage',
	'col_conc'                  => 'Parallel',
	'col_total'                 => 'Requests',
	'col_bad'                   => 'Errors',
	'col_rps'                   => 'Per second',
	'col_p50'                   => '50%, ms',
	'col_p95'                   => '95%, ms',
	'col_p99'                   => '99%, ms',
	'col_max'                   => 'Max, ms',
	'sec_checks'                => 'Database check',
	'sec_fails'                 => 'Error replies',
	'sec_log'                   => 'Full log',

	// ── Buttons ──
	'btn_start'                 => 'Start test',
	'btn_stop'                  => 'Stop',
	'btn_cleanup'               => 'Remove leftovers',
	'tip_cleanup'               => 'Needed only if the test process was killed',

	// ── Errors ──
	'err_csrf'                  => 'The security token has expired. Reload the page and try again.',
	'err_busy'                  => 'A test is already running.',
	'err_php'                   => 'php.exe was not found. Set its full path in LT_PHP_BIN at the top of admin/loadtest.php.',
	'err_cli'                   => 'announce_loadtest.php is missing from the site root or is an old version. Upload the new one next to announce.php.',
	'err_cache'                 => 'The cache folder is not writable.',
	'err_launch'                => 'The process could not be started. Check that popen is not in disable_functions in php.ini.',
	'err_range'                 => 'A number is outside the allowed range.',
	'err_steps'                 => 'Steps: up to 8 numbers from 1 to 500, separated by commas.',
	'err_port'                  => 'The port must be between 1 and 65535.',
	'err_baseurl'               => 'The site address in the settings (BASEURL) could not be read.',

	// ── JS: stages ──
	'js_stage_probe'            => 'Trial announce',
	'js_stage_started'          => 'started',
	'js_stage_regular'          => 'Regular announce',
	'js_stage_dup'              => 'Triple duplicates',
	'js_stage_completed'        => 'completed',
	'js_stage_stopped'          => 'stopped',

	// ── JS: checks ──
	'js_check_counters'         => 'Seeder and leecher counters',
	'js_check_dup_peers'        => 'No duplicate rows in peers',
	'js_check_dup_snatched'     => 'No duplicate rows in snatched',
	'js_check_completed'        => 'Completions counted',
	'js_check_gone'             => 'Peers removed by accepted stopped',
	'js_check_counters_end'     => 'Counters after stopped',
	'js_check_traffic_snatched' => 'Traffic in snatched, users matched',
	'js_check_traffic_users'    => 'Traffic in users, users matched',
	'js_checks_wait'            => 'Will appear at the end of the test',
	'js_checks_none'            => 'No data',
	'js_fails_none'             => 'None',

	// ── JS: status ──
	'js_st_idle'                => 'Ready',
	'js_st_running'             => 'Starting…',
	'js_st_stopping'            => 'Stopping and cleaning up…',
	'js_st_cleanup'             => 'Cleaning up…',
	'js_st_done'                => 'Finished',
	'js_st_crashed'             => 'The process ended unexpectedly',
	'js_st_noreply'             => 'The site is not answering, probably because of the load. Trying again…',
	'js_st_conc'                => 'parallel {1}',
	'js_ms'                     => 'ms',

	// ── JS: verdict ──
	'js_v_ok'                   => 'No errors, and all traffic was counted correctly.',
	'js_v_errors'               => 'Traffic was counted correctly, but some announces got an error. Look for the reason in the PHP error log by “announce.php:”.',
	'js_v_bad'                  => 'The database does not match what the clients sent. See the failed checks below.',
	'js_v_stopped'              => 'The test was stopped, so the results are incomplete. Test data has been removed.',
	'js_v_cleanup'              => 'Leftovers of the test have been removed.',
	'js_v_crashed'              => 'The process did not start or was killed. Open the full log, then click “Remove leftovers”.',

	// ── JS: dialogs ──
	'js_ask_start_title'        => 'Start the test?',
	'js_ask_start_text'         => 'It will create {1} test peers. The site may be slow during the test, and the temporary torrents may show up in the list.',
	'js_ask_start_btn'          => 'Start',
	'js_ask_clean_title'        => 'Remove leftovers?',
	'js_ask_clean_text'         => 'Temporary torrents will be deleted and test users will get back the traffic they had before the test.',
	'js_ask_clean_btn'          => 'Remove',
	'js_btn_cancel'             => 'Cancel',
	'js_err_title'              => 'Could not do it',
	'js_err_reply'              => 'The site returned an unexpected reply (HTTP {1}). Reload the page.',

	// ── Test accounts ──
	'sec_users'                 => 'Test accounts',
	'lbl_users_have'            => 'Created here:',
	'lbl_users_add'             => 'How many to add',
	'btn_users_add'             => 'Add',
	'btn_users_del'             => 'Delete all created here',
	'hint_users'                => 'Names are random, the group is User, and nobody can log in to these accounts. The e-mail ends in @loadtest.invalid, which is how the test and the delete button recognise them. They are optional: the test works with any users. The delete button does not touch testuser_* or real users.',
	'err_users_max'             => 'Enter a number from 1. There can be at most 20,000 such accounts in total.',
	'err_users_db'              => 'The database refused the request. See the SQL error log.',
	'js_users_adding'           => 'Adding: {1} of {2}',
	'js_users_deleting'         => 'Deleting: {1} of {2}',
	'js_users_added'            => 'Added: {1}',
	'js_users_deleted'          => 'Deleted: {1}',
	'js_users_none'             => 'There is nothing to delete.',
	'js_ask_users_title'        => 'Delete test accounts?',
	'js_ask_users_text'         => '{1} accounts with @loadtest.invalid will be deleted for good, with everything linked to them.',
	'js_ask_users_btn'          => 'Delete',
);
