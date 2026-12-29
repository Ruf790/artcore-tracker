/*
 * mentions.js — list of users after "@" in the #message field of the forum.
 * First the people of this page (names and avatars are already in the posts), then the search on the server:
 * xmlhttp.php?action=get_users, from two letters. Names with spaces are skipped: @ does not work for them.
 */
(function () {
    'use strict';

    var area = document.getElementById('message');
    if (!area || !window.fetch) return;

    var BEFORE = /(^|[^\p{L}\p{N}_\/@])@([\p{L}\p{N}_.\-]{0,32})$/u;
    var NAME = /^[\p{L}\p{N}_.\-]{2,32}$/u;
    var LIMIT = 8;

    var me = document.querySelector('.th-reply__who > span');
    me = me ? me.textContent.trim() : '';

    var box = document.createElement('div');
    box.className = 'ag-mention list-group shadow d-none';
    box.setAttribute('role', 'listbox');
    document.body.appendChild(box);

    var items = [], active = 0, start = -1, timer = null, request = null, cache = {};

    /** People of the page: the last ones who wrote come first */
    function here() {
        var list = [], seen = {};
        Array.prototype.slice.call(document.querySelectorAll('.pb-post')).reverse().forEach(function (post) {
            var link = post.querySelector('.pb-author a[href]:not(.pb-dot)');
            var name = link ? link.textContent.trim() : '';
            if (!NAME.test(name) || name === me || seen[name]) return;
            seen[name] = true;
            var img = post.querySelector('.pb-side .pb-avatar img');
            list.push({ name: name, avatar: img ? img.src : '' });
        });
        return list;
    }

    function close() {
        box.classList.add('d-none');
        items = [];
        start = -1;
        clearTimeout(timer);
        if (request) request.abort();
    }

    /** Where the character number `at` is on the screen: a hidden copy of the field with the same text */
    function caret(at) {
        var st = getComputedStyle(area), copy = document.createElement('div'), mark = document.createElement('span');
        ['boxSizing', 'width', 'fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'letterSpacing', 'lineHeight', 'textTransform', 'tabSize',
            'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth'
        ].forEach(function (p) { copy.style[p] = st[p]; });
        copy.style.cssText += ';position:absolute;top:0;left:-9999px;visibility:hidden;white-space:pre-wrap;overflow-wrap:break-word;border-style:solid';
        copy.textContent = area.value.slice(0, at);
        mark.textContent = '@';
        copy.appendChild(mark);
        document.body.appendChild(copy);
        var r = area.getBoundingClientRect();
        var pos = { x: r.left + mark.offsetLeft, y: r.top + mark.offsetTop - area.scrollTop, h: mark.offsetHeight };
        copy.remove();
        return pos;
    }

    function place() {
        var pos = caret(start), w = box.offsetWidth, h = box.offsetHeight;
        var top = pos.y + pos.h + 4;
        if (top + h > window.innerHeight && pos.y - h - 4 > 0) top = pos.y - h - 4;   // no room below: above the line
        box.style.left = Math.max(8, Math.min(pos.x, document.documentElement.clientWidth - w - 8)) + 'px';
        box.style.top = top + 'px';
    }

    function choose(i) {
        var item = items[i];
        if (!item) return;
        var end = area.selectionStart, text = '@' + item.name + ' ';
        var rest = area.value.slice(end);
        if (rest.charAt(0) === ' ') rest = rest.slice(1);
        area.value = area.value.slice(0, start) + text + rest;
        var pos = start + text.length;
        close();
        area.focus();
        area.setSelectionRange(pos, pos);
        area.dispatchEvent(new Event('input', { bubbles: true }));   // counters and drafts
    }

    function draw(list) {
        items = list.slice(0, LIMIT);
        active = 0;
        box.textContent = '';
        if (!items.length) { box.classList.add('d-none'); return; }
        items.forEach(function (item, i) {
            var b = document.createElement('button'), name = document.createElement('span');
            b.type = 'button';
            b.tabIndex = -1;
            b.className = 'list-group-item list-group-item-action' + (i === 0 ? ' active' : '');
            b.setAttribute('role', 'option');
            var img = document.createElement(item.avatar ? 'img' : 'i');
            if (item.avatar) { img.src = item.avatar; img.alt = ''; } else { img.className = 'fa-solid fa-user'; }
            name.textContent = item.name;
            b.appendChild(img);
            b.appendChild(name);
            // mousedown: the field must not lose the focus before the name is inserted
            b.addEventListener('mousedown', function (e) { e.preventDefault(); });
            b.addEventListener('click', function () { choose(i); });
            box.appendChild(b);
        });
        box.classList.remove('d-none');
        place();
    }

    function move(step) {
        var rows = box.children;
        rows[active].classList.remove('active');
        active = (active + step + rows.length) % rows.length;
        rows[active].classList.add('active');
        rows[active].scrollIntoView({ block: 'nearest' });
    }

    function look() {
        var end = area.selectionStart;
        var m = end === area.selectionEnd ? BEFORE.exec(area.value.slice(0, end)) : null;
        if (!m) { if (start !== -1) close(); return; }
        var part = m[2], low = part.toLowerCase();
        start = end - part.length - 1;
        clearTimeout(timer);
        if (request) request.abort();

        var near = here().filter(function (p) { return p.name.toLowerCase().indexOf(low) === 0; });
        if (near.length === 1 && near[0].name === part) near = [];
        draw(near);
        if (part.length < 2) return;

        function add(found) {
            var have = {};
            near.forEach(function (p) { have[p.name] = true; });
            var all = near.concat(found.filter(function (p) { return !have[p.name] && p.name !== me; }));
            if (all.length === 1 && all[0].name === part) all = [];   // typed in full already
            draw(all);
        }
        if (cache[low]) { add(cache[low]); return; }
        timer = setTimeout(function () {
            var ctrl = request = new AbortController();
            fetch('xmlhttp.php?action=get_users&query=' + encodeURIComponent(part), { credentials: 'same-origin', signal: ctrl.signal })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    cache[low] = (Array.isArray(d) ? d : []).filter(function (u) { return NAME.test(u.text); })
                        .map(function (u) { return { name: u.text, avatar: u.avatar || '' }; });
                    if (!ctrl.signal.aborted && start !== -1) add(cache[low]);
                })
                .catch(function () { /* a hint only: the name can be typed by hand */ });
        }, 200);
    }

    area.addEventListener('input', look);
    area.addEventListener('click', look);
    area.addEventListener('keyup', function (e) {
        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') look();
    });
    area.addEventListener('keydown', function (e) {
        if (!items.length || e.isComposing) return;
        if (e.key === 'ArrowDown') move(1);
        else if (e.key === 'ArrowUp') move(-1);
        else if ((e.key === 'Enter' && !e.ctrlKey && !e.shiftKey) || e.key === 'Tab') choose(active);
        else if (e.key === 'Escape') close();
        else return;
        e.preventDefault();
        e.stopPropagation();
    });
    area.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== area) close(); }, 150); });
    area.addEventListener('scroll', function () { if (items.length) place(); });
    window.addEventListener('scroll', function () { if (items.length) place(); }, { passive: true });
    window.addEventListener('resize', close);
})();
