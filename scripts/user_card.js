/*
 * user_card.js — user card on hover over a nickname (forum pages, torrent page and its comments).
 * Any text link to a profile inside .st-page or a comment (.ct-item) works; the links themselves are not changed.
 * The card comes from xmlhttp.php?action=user_card and is kept for a minute, so a second hover asks nothing.
 * Mouse only: on a phone a tap opens the profile as before.
 */
(function () {
    'use strict';

    if (window.agUserCard || !window.fetch) return;
    window.agUserCard = true;

    var OPEN = 300, CLOSE = 250, KEEP = 60000, GAP = 8;
    var PROFILE = /(?:member\.php\?(?:.*&)?action=profile&(?:.*&)?id=|\/user-)(\d+)(?:\.html)?(?:[#&].*)?$/;

    var cache = {}, card = null, link = null, wait = null, openTimer = 0, closeTimer = 0;

    function profileId(a) {
        // Avatars are links too, but the card is for names (data-user-card: the whole link counts)
        if (!a.closest('.st-page, .ct-item')) return 0;
        if (!a.hasAttribute('data-user-card') && (!a.textContent.trim() || a.querySelector('img'))) return 0;
        var m = PROFILE.exec(a.href);
        return m ? parseInt(m[1], 10) : 0;
    }

    function load(id) {
        var hit = cache[id];
        if (hit && Date.now() - hit.at < KEEP) return hit.html;
        var html = fetch((window.baseurl || '.') + '/xmlhttp.php?action=user_card&uid=' + id, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
            .then(function (d) { return d.html || ''; });
        cache[id] = { at: Date.now(), html: html };
        html.catch(function () { delete cache[id]; });
        return html;
    }

    /** Removes the card; another name may already be waiting for its own */
    function hide() {
        clearTimeout(closeTimer);
        if (card) card.remove();
        card = link = null;
    }

    function close() {
        clearTimeout(openTimer);
        wait = null;
        hide();
    }

    function place(a) {
        // A long name may wrap: take its first line
        var r = a.getClientRects()[0] || a.getBoundingClientRect();
        var w = card.offsetWidth, h = card.offsetHeight, view = document.documentElement;
        var up = r.bottom + GAP + h > view.clientHeight && r.top - GAP - h > 0;
        var left = Math.max(8, Math.min(r.left - 6, view.clientWidth - w - 8));
        card.classList.toggle('uc--up', up);
        card.style.left = left + window.scrollX + 'px';
        card.style.top = (up ? r.top - GAP - h : r.bottom + GAP) + window.scrollY + 'px';
    }

    function open(a, id) {
        load(id).then(function (html) {
            if (wait !== a || !html || !a.isConnected) return;   // the mouse has already left
            if (card) card.remove();
            card = document.createElement('div');
            card.className = 'uc';
            card.innerHTML = html;                               // built and escaped by functions_usercard.php
            document.body.appendChild(card);
            link = a;
            place(a);
        }).catch(function () {});                                // no network or logged out: simply no card
    }

    document.addEventListener('pointerover', function (e) {
        if (e.pointerType !== 'mouse' || !e.target.closest) return;
        if (card && card.contains(e.target)) { clearTimeout(closeTimer); return; }

        var a = e.target.closest('a[href]'), id = a ? profileId(a) : 0;
        if (id && a === link) { clearTimeout(closeTimer); return; }
        if (id && a === wait) return;

        clearTimeout(openTimer);
        wait = null;
        if (card) {
            clearTimeout(closeTimer);
            closeTimer = setTimeout(hide, CLOSE);
        }
        if (id) {
            wait = a;
            openTimer = setTimeout(function () { clearTimeout(closeTimer); open(a, id); }, OPEN);
        }
    });

    // The mouse left the window
    document.documentElement.addEventListener('pointerleave', function () {
        clearTimeout(openTimer);
        wait = null;
        clearTimeout(closeTimer);
        closeTimer = setTimeout(hide, CLOSE);
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    document.addEventListener('pointerdown', function (e) { if (!card || !card.contains(e.target)) close(); });
})();
