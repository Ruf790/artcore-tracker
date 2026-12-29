<?php
declare(strict_types=1);

/**
 * Local drafts of forum posts (scripts/autosave.js). The text is kept in the visitor's browser only.
 *
 * $context names the form: "reply:<tid>", "thread:<fid>" or "edit:<pid>".
 * The quick reply and the full reply page share one context, so the text follows the user between them.
 */

/** Script tag for a page with the #message field. Prints nothing for guests. */
function autosave_script(string $context): string
{
    global $lang, $artcore, $BASEURL;

    $uid = (int)($artcore->user['id'] ?? 0);
    if ($uid <= 0) {
        return '';
    }

    $data = ['key' => "{$uid}:{$context}"];
    foreach (['restored', 'found', 'restore', 'delete'] as $k) {
        $data[$k] = (string)($lang->global['js_draft_' . $k] ?? '');
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    return "<script>window.AGS_DRAFT = {$json};</script>\n"
         . '<script src="' . $BASEURL . '/scripts/autosave.js?ver=1"></script>';
}

/** The post is saved on the server: tell the browser to drop its copy (read by core.js on the next page). */
function autosave_done(string $context): void
{
    global $artcore;

    $uid = (int)($artcore->user['id'] ?? 0);
    if ($uid > 0 && !headers_sent()) {
        setcookie('ags_draft_done', "{$uid}:{$context}", ['expires' => TIMENOW + 86400, 'path' => '/', 'samesite' => 'Lax']);
    }
}
