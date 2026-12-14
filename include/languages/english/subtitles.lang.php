<?php
// English language file for subtitles — ArtCore Gangsta
if (!defined('IN_TRACKER')) {
    die('Hacking attempt!');
}

$language['subtitles'] = array
(
    'title'         => 'Subtitles',
    'th_lang'       => 'Language',
    'th_file'       => 'File',
    'th_size'       => 'Size',
    'th_by'         => 'Uploaded by',
    'th_dl'         => 'Downloads',
    'empty'         => 'No subtitles yet. Be the first to add one!',
    'anonymous'     => 'Anonymous',
    'unknown'       => 'Unknown',
    'delete'        => 'Delete',
    'confirm_delete'=> 'Delete this subtitle?',

    'lbl_lang'      => 'Language',
    'lbl_file'      => 'File',
    'lbl_anon'      => 'Anonymous',
    'btn_upload'    => 'Upload',
    'hint_formats'  => 'Allowed:',

    'th_age'        => 'Age',
    'all_langs'     => 'All languages',
    'none_found'    => 'No subtitles found.',
    'f_search'      => 'Search by torrent name',
    'f_search_ph'   => 'Keyword',
    'f_lang'        => 'Subtitle language',
    'f_uploader'    => 'Uploader',
    'btn_search'    => 'Search',

    'ok_uploaded'   => 'Subtitle uploaded.',
    'ok_deleted'    => 'Subtitle deleted.',

    'err'           => 'Error',
    'err_token'     => 'Invalid security token. Refresh the page and try again.',
    'err_notfound'  => 'Subtitle not found.',
    'err_no_torrent'=> 'No torrent specified.',
    'err_no_file'   => 'No file received (or it is too large).',
    'err_size'      => 'File is empty or exceeds the size limit.',
    'err_ext'       => 'This subtitle format is not allowed.',
    'err_upload'    => 'Upload failed.',
    'err_dir'       => 'Subtitle storage is not writable. Contact the staff.',
    'err_move'      => 'Could not save the file.',

    // Кнопки на странице раздачи
    'btn_add'       => 'Add Subtitle',
    'btn_request'   => 'Request Subtitle',
    'btn_browse'    => 'Browse all',
    'btn_fulfill'   => 'Fulfill',
    'cancel'        => 'Cancel',

    // Страница загрузки (правила)
    'add_title'     => 'Add Subtitle',
    'rules_title'   => 'Upload rules',
    'rule1'         => 'Upload subtitles that match this exact release.',
    'rule2'         => 'Select the correct language.',
    'rule3'         => 'Allowed formats',
    'rule4'         => 'No ads, malware or mislabeled files — staff may remove violations.',
    'fulfilling'    => 'fulfilling a request',

    // Запросы субтитров
    'req_title'       => 'Request Subtitle',
    'req_hint'        => 'Ask the community for subtitles in a language this release is missing.',
    'req_note'        => 'Note (optional)',
    'req_note_ph'     => 'e.g. preferred source, SDH, forced subs…',
    'btn_do_request'  => 'Submit request',
    'open_requests'   => 'Open requests',
    'req_by'          => 'requested by',
    'confirm_cancel_req' => 'Cancel this request?',
    'ok_requested'    => 'Subtitle requested.',
    'ok_req_cancelled'=> 'Request cancelled.',
    'req_dup'         => 'An open request for this language already exists.',
    'req_limit'       => 'You have too many open subtitle requests.',
    'req_notfound'    => 'Request not found.',

    // Список запросов
    'req_list_title'  => 'Subtitle requests',
    'no_requests'     => 'No open requests.',
    'th_torrent'      => 'Torrent',
    'th_req_by'       => 'Requested by',

    // Бонусы за выполнение запроса
    'req_bounty'   => 'Bounty (bonus points)',
    'your_balance' => 'Your balance',
    'bounty_hint'  => 'An optional bounty is held from your points and paid to whoever fulfills the request.',
    'req_nofunds'  => 'Not enough bonus points for this bounty.',
    'earn_label'   => 'You will earn',
    'points'       => 'bonus points',
    'th_bounty'    => 'Bounty',
    'sort_bounty'  => 'Sort by bounty',

    // KPI-плитки
    'kpi_total'     => 'Subtitles',
    'kpi_langs'     => 'Languages',
    'kpi_downloads' => 'Downloads',
    'kpi_requests'  => 'Open requests',
    'kpi_bounty'    => 'Total bounty',
);
