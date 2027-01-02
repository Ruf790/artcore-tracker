/*
 * post_bookmarks.js — bookmarks with a private note: forum posts (data-pid) and torrents (data-tid).
 * .pbm-btn (under a post and in the User CP list): the first click saves the bookmark, then a small window
 * opens for the note. .pbm-del removes a row of the list. Server: include/functions_post_bookmarks.php.
 * Torrents: the star on details.php and the note line of a card in the User CP. Server: bookmark.php.
 */
(function () {
    'use strict';

    var cfg = window.AGS_PBM;
    if (!cfg || window.agPostBookmarks) return;
    window.agPostBookmarks = true;

    var T = cfg.lang, pop = null, owner = null, anchor = null, input = null;

    // note is left out on the first click: the server keeps the one it has
    function send(btn, act, note) {
        var tid = btn.dataset.tid, data = tid ? { action: act, id: tid } : { do: act, pid: btn.dataset.pid };
        if (note !== undefined) data.note = note;
        data.my_post_key = cfg.key;
        return fetch(tid ? cfg.torrent : cfg.endpoint + '?action=post_bookmark', {
            method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: new URLSearchParams(data)
        })
            .then(function (r) { return r.json(); })
            .catch(function () { throw new Error(T.err_network); })
            .then(function (d) {
                if (!d.ok) throw new Error(d.error || (d.errors && d.errors[0]) || T.err_network);
                return d;
            });
    }

    function fail(e) {
        if (typeof showToast === 'function') showToast(e.message, 'error'); else alert(e.message);
    }

    // State of the button under a post, or of the row in the list
    function mark(btn, on, note) {
        var row = btn.closest('.pbm-row');
        btn.dataset.note = note;
        if (btn.dataset.tid) return markTorrent(btn, on, note);
        if (row) {
            if (!on) return dropRow(row);
            var title = row.querySelector('.pbm-title'), thread = row.querySelector('.pbm-thread');
            title.textContent = note || title.dataset.subject;
            if (thread) thread.hidden = !note;
            return;
        }
        btn.classList.toggle('is-on', on);
        btn.title = note;
        btn.querySelector('i').className = 'fa-' + (on ? 'solid' : 'regular') + ' fa-bookmark';
        btn.querySelector('span').textContent = on ? T.btn_on : T.btn_add;
    }

    function markTorrent(btn, on, note) {
        if (!btn.classList.contains('bookmark-toggle')) {   // card in the User CP
            if (!on) return location.reload();
            btn.querySelector('span').textContent = note || T.btn_note;
            return;
        }
        btn.classList.toggle('is-on', on);
        btn.title = note || (on ? T.btn_on : T.btn_add);
        btn.setAttribute('aria-label', btn.title);
        // A new icon, not new classes: the sticky bar copies the star when its content changes (details.js)
        var star = el('i', 'fa-' + (on ? 'solid' : 'regular') + ' fa-star fa-lg');
        star.style.color = '#ffc107';
        btn.replaceChildren(star);
    }

    function dropRow(row) {
        var count = document.getElementById('pbmCount'), list = row.parentElement;
        row.remove();
        if (count) count.textContent = Math.max(0, parseInt(count.textContent, 10) - 1);
        if (!list.querySelector('.pbm-row')) location.reload();   // next page, or the "empty" text
    }

    function close() {
        if (pop) pop.remove();
        pop = owner = anchor = input = null;
    }

    function saveNote() {
        if (!pop) return;
        var btn = owner, note = input.value.trim();
        close();
        if (note === btn.dataset.note) return;
        send(btn, 'save', note).then(function (d) { mark(btn, true, d.note); }).catch(fail);
    }

    function remove(btn) {
        close();
        send(btn, 'remove').then(function () { mark(btn, false, ''); }).catch(fail);
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        n.className = cls;
        if (text) n.textContent = text;
        return n;
    }

    function open(btn, fresh) {
        close();
        owner = btn;
        pop = el('div', 'pbm-pop');
        pop.setAttribute('role', 'dialog');

        var title = el('div', 'pbm-pop__title');
        title.append(el('i', 'fa-solid fa-bookmark'), fresh ? T.pop_saved : T.pop_note);
        input = el('input', 'form-control');
        input.type = 'text';
        input.maxLength = cfg.max;
        input.placeholder = T.note_ph;
        input.value = btn.dataset.note;
        input.setAttribute('aria-label', T.pop_note);

        var foot = el('div', 'pbm-pop__foot');
        var done = el('button', 'btn btn-sm btn-primary rounded-pill px-3', T.btn_done);
        var del = el('button', 'btn btn-sm btn-outline-danger rounded-pill px-3', T.btn_remove);
        done.type = del.type = 'button';
        done.addEventListener('click', saveNote);
        del.addEventListener('click', function () { remove(btn); });
        foot.append(done, del);
        pop.append(title, input, el('div', 'form-text', T.note_hint), foot);
        document.body.appendChild(pop);

        var view = document.documentElement, h = pop.offsetHeight, r = btn.getBoundingClientRect();
        anchor = btn;
        var alt = btn.dataset.anchor && document.getElementById(btn.dataset.anchor);
        if (alt && getComputedStyle(alt).visibility === 'visible') {   // sticky bar is shown, the button is under it
            anchor = alt;
            r = alt.getBoundingClientRect();
        }
        var up = r.bottom + 8 + h > view.clientHeight && r.top - 8 - h > 0;
        pop.style.left = Math.max(8, Math.min(r.left, view.clientWidth - pop.offsetWidth - 8)) + window.scrollX + 'px';
        pop.style.top = (up ? r.top - 8 - h : r.bottom + 8) + window.scrollY + 'px';
        input.focus({ preventScroll: true });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.pbm-btn'), del = e.target.closest('.pbm-del');
        if (del) {
            if (confirm(T.confirm_remove)) {
                send(del, 'remove').then(function () { dropRow(del.closest('.pbm-row')); }).catch(fail);
            }
            return;
        }
        if (!btn) return;
        e.preventDefault();
        if (btn === owner) return saveNote();
        if (btn.classList.contains('is-on')) return open(btn, false);
        if (btn.disabled) return;
        btn.disabled = true;
        (btn.dataset.tid ? send(btn, 'save') : send(btn, 'save', ''))
            .then(function (d) { mark(btn, true, d.note); open(btn, true); })
            .catch(fail)
            .then(function () { btn.disabled = false; });
    });

    // A click elsewhere keeps what was typed, Escape drops it
    document.addEventListener('pointerdown', function (e) {
        if (pop && !pop.contains(e.target) && !owner.contains(e.target) && !anchor.contains(e.target)) saveNote();
    });
    document.addEventListener('keydown', function (e) {
        if (!pop) return;
        if (e.key === 'Escape') { var b = owner; close(); b.focus(); }
        if (e.key === 'Enter' && e.target === input && !e.isComposing) { e.preventDefault(); saveNote(); }
    });
})();
