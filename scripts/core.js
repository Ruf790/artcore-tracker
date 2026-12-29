/*
 * ArtCore Gangsta — core script, loaded on every page from header.php.
 */

// Global JS lang object: pages add their own strings (lang.no_new_posts = ..., lang.add_attachment = ...),
// scripts read them (post.js, usercp.js, regvalidator.js).
var lang = window.lang || {};

// Local draft of a forum post (autosave.js): the server confirmed the post, so the copy is not needed any more.
(function () {
    var m = document.cookie.match(/(?:^|; )ags_draft_done=([^;]+)/);
    if (!m) return;
    document.cookie = 'ags_draft_done=; expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/';
    try { localStorage.removeItem('agsDraft:' + decodeURIComponent(m[1])); } catch (e) { /* storage is off */ }
})();

// "Copy" button of [code] and [php] blocks. One listener for the page, so posts added later work too.
(function () {
    function fallback(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        ta.remove();
        return ok ? Promise.resolve() : Promise.reject(new Error('copy failed'));
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.code-copy') : null;
        if (!btn) return;
        e.preventDefault();
        var code = btn.closest('.codeblock').querySelector('code');
        // Every <br> is followed by a real line break; indents are non-breaking spaces
        var text = code.textContent.replace(/\u00a0/g, ' ');
        var write = navigator.clipboard && window.isSecureContext
            ? navigator.clipboard.writeText(text).catch(function () { return fallback(text); })
            : fallback(text);
        write.then(function () {
            if (!btn.dataset.label) btn.dataset.label = btn.textContent;
            btn.textContent = btn.dataset.copied;
            clearTimeout(btn.copyTimer);
            btn.copyTimer = setTimeout(function () { btn.textContent = btn.dataset.label; }, 1500);
        }, function () { /* nothing was copied: the label stays */ });
    });
})();

// Avatar fallback: a broken author avatar is replaced with the "not found" SVG.
(function () {
    function swapToFallback(img) {
        if (!window.AVATAR_NOT_FOUND_URL || img.dataset.avatarFallback === '1') {
            return;
        }
        img.dataset.avatarFallback = '1';
        img.src = window.AVATAR_NOT_FOUND_URL;
        img.classList.remove('rounded');
        img.classList.add('avatar-ring');
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('.author_avatar img').forEach(function (img) {
            img.addEventListener('error', function () { swapToFallback(img); }, { once: true });

            // The image may have failed before this listener was attached (fast 404 / cached error).
            // SVGs are skipped: an SVG without intrinsic size also reports naturalWidth 0.
            if (img.complete && img.naturalWidth === 0 && !/\.svg(\?|#|$)/i.test(img.currentSrc || img.src)) {
                swapToFallback(img);
            }
        });
    });
})();