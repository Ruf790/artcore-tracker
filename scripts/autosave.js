/*
 * autosave.js — keeps the text of a forum post in this browser until it is sent.
 * window.AGS_DRAFT is printed by include/functions_autosave.php. After a successful post the server sets
 * the ags_draft_done cookie and core.js removes the copy, so a failed request never loses the text.
 */
(function () {
    'use strict';

    var cfg = window.AGS_DRAFT;
    var area = document.getElementById('message');
    if (!cfg || !area || !area.form) return;

    var PREFIX = 'agsDraft:', KEEP = 7 * 86400000;
    var key = PREFIX + cfg.key;
    var subject = area.form.querySelector('input[type="text"][name="subject"]');
    var initial = area.value, last = null, bar = null;

    function read(k) {
        try { return JSON.parse(localStorage.getItem(k)); } catch (e) { return null; }
    }
    function drop() {
        try { localStorage.removeItem(key); } catch (e) { /* storage is off */ }
    }

    // Forget old copies of every form
    try {
        Object.keys(localStorage).forEach(function (k) {
            if (k.indexOf(PREFIX) !== 0) return;
            var d = read(k);
            if (!d || !d.time || Date.now() - d.time > KEEP) localStorage.removeItem(k);
        });
    } catch (e) { /* storage is off */ }

    function save() {
        var text = area.value, title = subject ? subject.value : '';
        var state = title + '\n' + text;
        if (state === last) return;
        last = state;
        // Untouched text (a quote or the post being edited) is not a draft
        if (text.trim() === '' || text === initial) {
            if (!bar) drop();
            return;
        }
        try {
            localStorage.setItem(key, JSON.stringify({ text: text, subject: title, time: Date.now() }));
        } catch (e) { /* full or off */ }
    }

    function closeBar() {
        if (bar) bar.remove();
        bar = null;
    }

    function button(label, cls, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm rounded-pill ' + cls;
        b.textContent = label;
        b.addEventListener('click', onClick);
        return b;
    }

    function put(draft) {
        area.value = draft.text;
        if (subject && draft.subject) subject.value = draft.subject;
        area.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function showBar(draft, restored) {
        var time = new Date(draft.time).toLocaleString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        var text = document.createElement('span');
        text.className = 'me-auto';
        text.textContent = (restored ? cfg.restored : cfg.found).replace(/\{1\}|%1\$s/, time);

        bar = document.createElement('div');
        bar.className = 'alert alert-info d-flex flex-wrap align-items-center gap-2 py-2 px-3 mb-2 small';
        bar.setAttribute('role', 'status');
        bar.appendChild(text);
        if (!restored) {
            bar.appendChild(button(cfg.restore, 'btn-primary', function () {
                closeBar();
                put(draft);
                area.focus();
            }));
        }
        bar.appendChild(button(cfg['delete'], 'btn-outline-secondary', function () {
            closeBar();
            if (restored) {
                area.value = initial;
                area.dispatchEvent(new Event('input', { bubbles: true }));
            }
            last = null;
            drop();
            save();
        }));
        area.parentNode.insertBefore(bar, area);
    }

    var draft = read(key);
    if (draft && draft.text && draft.text !== area.value) {
        if (area.value.trim() === '') {
            put(draft);
            showBar(draft, true);
        } else {
            showBar(draft, false);   // a quote, a preview or the post itself is already here: ask first
        }
    }
    last = (subject ? subject.value : '') + '\n' + area.value;

    // The timer also catches text inserted by buttons (BBCode, smilies, multi-quote): they fire no input event
    setInterval(save, 2000);
    area.form.addEventListener('submit', save);
    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', function () { if (document.hidden) save(); });

    // Quick reply clears its form only after the post is really added
    area.form.addEventListener('reset', function () {
        closeBar();
        initial = '';
        last = null;
        drop();
        // Done here already: on the next page the mark would remove a newer draft
        document.cookie = 'ags_draft_done=; expires=Thu, 01 Jan 1970 00:00:01 GMT; path=/';
    });
})();
