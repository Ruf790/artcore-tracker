/*
 * new_replies.js — "New replies: 2, show" while a thread is open or a reply is being written.
 * Asks showthread.php?action=newposts every 30 seconds: only in a visible tab and only while the visitor is active.
 *
 * data-tid, data-text ("New replies: {1}"), data-show, data-last-url (the last post of the thread)
 * data-page-url  address of this page of the thread: new posts are added here, the text being written stays.
 *                Without it (the full reply page) the button opens the thread in a new tab.
 * data-after     id of the last post known to the page, when the posts themselves are not on it
 */
(function () {
    'use strict';

    var cfg = document.currentScript ? document.currentScript.dataset : null;
    if (!cfg || !window.fetch) return;

    var EVERY = 30000, IDLE = 30 * 60000;
    var bar = null, busy = false, fails = 0, asked = Date.now(), seen = Date.now();

    function lastPid() {
        var max = parseInt(cfg.after || '0', 10);
        document.querySelectorAll('#posts .pb-post').forEach(function (p) {
            max = Math.max(max, parseInt(p.id.slice(5), 10) || 0);
        });
        return max;
    }

    function hide() {
        if (bar) bar.remove();
        bar = null;
    }

    function show(count) {
        if (!count) { hide(); return; }
        if (!bar) {
            bar = document.createElement(cfg.pageUrl ? 'button' : 'a');
            bar.className = 'ag-newreplies btn btn-primary rounded-pill shadow';
            bar.setAttribute('role', 'status');
            if (cfg.pageUrl) {
                bar.type = 'button';
                bar.addEventListener('click', load);
            } else {
                bar.href = cfg.lastUrl;
                bar.target = '_blank';
            }
            document.body.appendChild(bar);
        }
        bar.textContent = '';
        var icon = document.createElement('i'), act = document.createElement('u');
        icon.className = 'fa-solid fa-comments me-2';
        act.className = 'ms-2';
        act.textContent = cfg.show;
        bar.appendChild(icon);
        bar.appendChild(document.createTextNode(cfg.text.replace(/\{1\}|%1\$s/, String(count))));
        bar.appendChild(act);
    }

    function ask() {
        if (busy || document.hidden || fails > 2 || Date.now() - seen > IDLE) return;
        var after = lastPid();
        if (!after) return;
        busy = true;
        asked = Date.now();
        fetch('showthread.php?action=newposts&tid=' + cfg.tid + '&after=' + after, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                fails = 0;
                if (after === lastPid()) show(parseInt(d.count, 10) || 0);   // own reply was added meanwhile: ask again later
            })
            .catch(function () { fails++; })   // logged out, thread deleted, no network: three times and stop
            .finally(function () { busy = false; });
    }

    /** Takes this page once more and adds the posts that are not here yet */
    function load() {
        if (busy) return;
        busy = true;
        bar.disabled = true;
        fetch(cfg.pageUrl, { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.text(); })
            .then(function (html) {
                var fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('posts');
                var here = document.getElementById('posts'), last = lastPid(), pids = [], take = false;
                Array.prototype.slice.call(fresh ? fresh.children : []).forEach(function (node) {
                    var m = /^(?:ignored_post_|pid)(\d+)$/.exec(node.id);   // each post begins with one of these
                    if (m) take = parseInt(m[1], 10) > last && !document.getElementById('post_' + m[1]);
                    if (!take || /^(SCRIPT|LINK|STYLE)$/.test(node.tagName)) return;
                    here.appendChild(document.adoptNode(node));
                    if (/^post_\d+$/.test(node.id)) pids.push(node.id.slice(5));
                });
                if (!pids.length) {            // this page is full: the new posts are on the next one
                    window.location.href = cfg.lastUrl;
                    return;
                }
                hide();
                pids.forEach(function (pid) { if (window.Thread && Thread.postAdded) Thread.postAdded(pid); });
                window.location.hash = 'pid' + pids[0];
            })
            .catch(function () { window.location.href = cfg.lastUrl; })
            .finally(function () {
                busy = false;
                if (bar) bar.disabled = false;
            });
    }

    setInterval(ask, EVERY);
    ['mousemove', 'keydown', 'scroll', 'touchstart'].forEach(function (name) {
        window.addEventListener(name, function () { seen = Date.now(); }, { passive: true });
    });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) return;
        seen = Date.now();
        if (Date.now() - asked > 10000) ask();
    });
})();
