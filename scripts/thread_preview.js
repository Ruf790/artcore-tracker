/*
 * thread_preview.js — the beginning of the first post on hover over a thread title (forumdisplay.php).
 * The card comes from xmlhttp.php?action=thread_preview and is kept for a minute.
 * Mouse only; the card does not catch the mouse, so the rows under it stay reachable.
 */
(function () {
    'use strict';

    if (window.agThreadPreview || !window.fetch) return;
    window.agThreadPreview = true;

    var OPEN = 500, KEEP = 60000, GAP = 8;
    var cache = {}, card = null, link = null, hint = null, timer = 0;

    function threadId(a) {
        var title = a.querySelector('[id^="tid_"]');
        return title ? parseInt(title.id.slice(4), 10) || 0 : 0;
    }

    function load(id) {
        var hit = cache[id];
        if (hit && Date.now() - hit.at < KEEP) return hit.html;
        var html = fetch((window.baseurl || '.') + '/xmlhttp.php?action=thread_preview&tid=' + id, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
            .then(function (d) { return d.html || ''; });
        cache[id] = { at: Date.now(), html: html };
        html.catch(function () { delete cache[id]; });
        return html;
    }

    function close() {
        clearTimeout(timer);
        if (card) card.remove();
        if (hint) hint.el.title = hint.text;
        card = link = hint = null;
    }

    function place(a) {
        var r = a.getBoundingClientRect(), view = document.documentElement;
        var w = card.offsetWidth, h = card.offsetHeight;
        var up = r.bottom + GAP + h > view.clientHeight && r.top - GAP - h > 0;
        card.style.left = Math.max(8, Math.min(r.left, view.clientWidth - w - 8)) + window.scrollX + 'px';
        card.style.top = (up ? r.top - GAP - h : r.bottom + GAP) + window.scrollY + 'px';
    }

    function open(a, id) {
        load(id).then(function (html) {
            if (link !== a || !html || !a.isConnected) return;   // the mouse has already left
            if (card) card.remove();
            card = document.createElement('div');
            card.className = 'tp';
            card.innerHTML = html;                               // built and escaped by functions_thread_preview.php
            document.body.appendChild(card);
            place(a);
        }).catch(function () {});                                // no network or logged out: simply no card
    }

    document.addEventListener('pointerover', function (e) {
        if (e.pointerType !== 'mouse' || !e.target.closest) return;
        var a = e.target.closest('a.fd-item__title');
        if (a === link) return;
        close();
        var id = a && !a.querySelector('input') ? threadId(a) : 0;   // no card while the title is being edited
        if (!id) return;
        link = a;
        var el = a.querySelector('[title]');                     // the browser tooltip would cover the card
        if (el) { hint = { el: el, text: el.title }; el.title = ''; }
        timer = setTimeout(function () { open(a, id); }, OPEN);
    });
    document.documentElement.addEventListener('pointerleave', close);
    document.addEventListener('pointerdown', close);                 // a click or hold-to-edit
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
