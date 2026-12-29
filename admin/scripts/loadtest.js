/* Announce load test (admin/loadtest.php) */
(function () {
    'use strict';

    const page = document.getElementById('ltPage');
    if (!page) return;
    const $ = function (id) { return document.getElementById(id); };
    const form = $('ltForm'), startBtn = $('ltStart'), stopBtn = $('ltStop'), cleanBtn = $('ltCleanup');
    const startBlocked = startBtn.disabled;
    const usersForm = $('ltUsers'), usersAdd = $('ltUsersAdd'), usersDel = $('ltUsersDel');
    let timer = null, busy = false, usersBusy = false;

    // Strings from PHP (AGS_LANG); {1} or %1$s placeholders
    function t(key) {
        const args = Array.prototype.slice.call(arguments, 1);
        let s = (typeof AGS_LANG !== 'undefined' && typeof AGS_LANG[key] === 'string') ? AGS_LANG[key] : key;
        args.forEach(function (a, i) {
            s = s.split('{' + (i + 1) + '}').join(String(a)).split('%' + (i + 1) + '$s').join(String(a));
        });
        return s;
    }

    function num(n) { return Number(n).toLocaleString(); }

    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }

    function ask(title, text, btn) {
        if (window.Swal && typeof window.Swal.fire === 'function') {
            return window.Swal.fire({
                title: title, text: text, icon: 'question', showCancelButton: true,
                confirmButtonText: btn, cancelButtonText: t('btn_cancel'), reverseButtons: true
            }).then(function (r) { return r.isConfirmed; });
        }
        return Promise.resolve(window.confirm(title + '\n\n' + text));
    }

    function alertError(text) {
        if (window.Swal && typeof window.Swal.fire === 'function') window.Swal.fire({ icon: 'error', title: t('err_title'), text: text });
        else window.alert(text);
    }

    function call(action, data) {
        const opt = { credentials: 'same-origin', cache: 'no-store' };
        if (data) {
            data.append('my_post_key', page.dataset.key);
            opt.method = 'POST';
            opt.body = data;
        }
        return fetch(page.dataset.url + '&ajax=' + action, opt).then(function (r) {
            return r.text().then(function (body) {
                try { return JSON.parse(body); } catch (e) { throw new Error(t('err_reply', r.status)); }
            });
        });
    }

    function stageName(id) { return t('stage_' + id); }

    function verdict(cls, icon, text) {
        const v = $('ltVerdict');
        v.hidden = !text;
        v.className = 'ltp-note ltp-' + cls;
        v.querySelector('i').className = 'fa-solid ' + icon;
        v.querySelector('span').textContent = text || '';
    }

    function kpi(id, value) { page.querySelector('[data-kpi="' + id + '"]').textContent = value === null ? '—' : value; }

    function render(s) {
        const by = function (type) { return s.events.filter(function (e) { return e.t === type; }); };
        const rows = by('row'), checks = by('check'), fails = by('fail'), sum = by('sum')[0], error = by('error')[0];
        const active = s.state === 'running' || s.state === 'stopping';
        const cleanup = !!(s.launch && s.launch.cleanup);

        $('ltResults').hidden = !rows.length && !s.log;
        $('ltRows').replaceChildren.apply($('ltRows'), rows.map(function (r) {
            const tr = el('tr');
            tr.append(el('td', '', stageName(r.id)));
            [r.c, r.total, r.bad, r.rps, r.p50, r.p95, r.p99, r.max].forEach(function (v, i) {
                tr.append(el('td', 'text-end' + (i === 2 && v > 0 ? ' is-bad' : ''), num(v)));
            });
            return tr;
        }));
        $('ltChecks').replaceChildren.apply($('ltChecks'), checks.length ? checks.map(function (c) {
            const li = el('li', c.ok ? 'is-ok' : 'is-bad');
            li.append(el('i', 'fa-solid ' + (c.ok ? 'fa-circle-check' : 'fa-circle-xmark')), el('span', '', t('check_' + c.id)));
            if (c.detail) li.append(el('b', '', c.detail));
            return li;
        }) : [el('li', 'is-empty', t(active ? 'checks_wait' : 'checks_none'))]);
        $('ltFails').replaceChildren.apply($('ltFails'), fails.length ? fails.map(function (f) {
            const li = el('li', 'is-bad');
            li.append(el('i', 'fa-solid fa-circle-exclamation'), el('span', '', f.msg), el('b', '', num(f.n)));
            return li;
        }) : [el('li', 'is-empty', t(active ? 'checks_wait' : 'fails_none'))]);
        $('ltLog').textContent = s.log;

        const bad = rows.reduce(function (a, r) { return a + r.bad; }, 0);
        const regular = rows.filter(function (r) { return r.id === 'regular'; });
        const best = sum && sum.c ? regular.filter(function (r) { return r.c === sum.c; })[0] : null;
        kpi('rps', sum && sum.rps !== null ? num(sum.rps) : null);
        kpi('p95', best ? num(best.p95) + ' ' + t('ms') : null);
        kpi('errors', rows.length ? num(bad) : null);
        kpi('deadlocks', sum && sum.deadlocks !== null ? num(sum.deadlocks) : null);

        // Status line and progress
        const p = s.progress, bar = $('ltProgress');
        let line = t('st_' + s.state);
        if (active && cleanup) line = t('st_cleanup');
        else if (s.state === 'running' && sum) line = t('st_cleanup');
        else if (s.state === 'running' && p) line = stageName(p.id) + ', ' + t('st_conc', p.c) + ': ' + num(p.done) + ' / ' + num(p.total);
        if (s.launch && !active) line += ' · ' + s.launch.by + ', ' + new Date(s.launch.time * 1000).toLocaleString();
        $('ltStatus').textContent = line;
        bar.hidden = !active;
        bar.classList.toggle('is-wait', !p || cleanup || !!sum);
        bar.firstElementChild.style.width = p && p.total ? (100 * p.done / p.total) + '%' : '0';

        // Verdict
        if (active || s.state === 'idle') verdict('info', '', '');
        else if (s.state === 'crashed') verdict('danger', 'fa-circle-xmark', t('v_crashed'));
        else if (error) verdict('danger', 'fa-circle-xmark', error.msg);
        else if (s.end && s.end.cleanup) verdict('success', 'fa-circle-check', t('v_cleanup'));
        else if (s.end && s.end.stopped) verdict('warning', 'fa-circle-stop', t('v_stopped'));
        else if (sum && !sum.good) verdict('danger', 'fa-circle-xmark', t('v_bad'));
        else if (bad > 0) verdict('warning', 'fa-triangle-exclamation', t('v_errors'));
        else verdict('success', 'fa-circle-check', t('v_ok'));

        startBtn.hidden = active;
        startBtn.disabled = startBlocked || busy;
        cleanBtn.hidden = active;
        cleanBtn.disabled = startBlocked || busy;
        stopBtn.hidden = !active || cleanup || !!sum;
        stopBtn.disabled = s.state === 'stopping';
        Array.from(form.elements).forEach(function (f) { f.disabled = active; });

        usersAdd.disabled = usersDel.disabled = active || usersBusy;
        if (usersBusy) startBtn.disabled = cleanBtn.disabled = true;

        clearTimeout(timer);
        if (active) timer = setTimeout(poll, 1500);
    }

    function poll() {
        call('status').then(render).catch(function () {
            // Under load the site itself may answer with an error: keep trying
            $('ltStatus').textContent = t('st_noreply');
            clearTimeout(timer);
            timer = setTimeout(poll, 4000);
        });
    }

    function act(action, data) {
        busy = true;
        startBtn.disabled = cleanBtn.disabled = stopBtn.disabled = true;
        return call(action, data).then(function (r) {
            busy = false;
            if (!r.ok) { alertError(r.error); poll(); return; }
            render(r);
        }).catch(function (e) {
            busy = false;
            alertError(e.message);
            poll();
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        const data = new FormData(form);
        ask(t('ask_start_title'), t('ask_start_text', num(data.get('users') * Math.min(data.get('per_user'), data.get('torrents')))), t('ask_start_btn'))
            .then(function (yes) { if (yes) act('start', data); });
    });
    stopBtn.addEventListener('click', function () { act('stop', new FormData()); });
    cleanBtn.addEventListener('click', function () {
        ask(t('ask_clean_title'), t('ask_clean_text'), t('ask_clean_btn')).then(function (yes) { if (yes) act('cleanup', new FormData()); });
    });

    // Test accounts: the server does one portion per request, so nothing hits a timeout
    function usersRun(action, total) {
        let done = 0;
        usersBusy = true;
        usersAdd.disabled = usersDel.disabled = startBtn.disabled = cleanBtn.disabled = true;
        function finish(text) {
            usersBusy = false;
            $('ltUsersStatus').textContent = text;
            poll();
        }
        function step() {
            $('ltUsersStatus').textContent = t(action === 'users_add' ? 'users_adding' : 'users_deleting', num(done), num(total));
            const data = new FormData();
            if (action === 'users_add') data.append('count', total - done);
            return call(action, data).then(function (r) {
                if (!r.ok) { finish(''); alertError(r.error); return; }
                done += r.done;
                $('ltUsersHave').textContent = num(r.users);
                $('ltAvailable').textContent = num(r.available);
                if (action === 'users_add' ? done < total : r.users > 0) return step();
                finish(t(action === 'users_add' ? 'users_added' : 'users_deleted', num(done)));
            });
        }
        step().catch(function (e) { finish(''); alertError(e.message); });
    }
    usersForm.addEventListener('submit', function (e) {
        e.preventDefault();
        usersRun('users_add', Number(usersForm.elements.count.value));
    });
    usersDel.addEventListener('click', function () {
        const have = Number($('ltUsersHave').textContent.replace(/\D/g, ''));
        if (!have) { $('ltUsersStatus').textContent = t('users_none'); return; }
        ask(t('ask_users_title'), t('ask_users_text', num(have)), t('ask_users_btn')).then(function (yes) { if (yes) usersRun('users_del', have); });
    });

    const presets = Array.from(form.querySelectorAll('[data-preset]'));
    presets.forEach(function (b) {
        b.addEventListener('click', function () {
            const p = JSON.parse(b.dataset.preset);
            Object.keys(p).forEach(function (k) { form.elements[k].value = p[k]; });
            presets.forEach(function (x) { x.classList.toggle('is-active', x === b); });
        });
    });
    form.addEventListener('input', function (e) {
        if (['users', 'per_user', 'torrents', 'steps', 'event_c'].indexOf(e.target.name) !== -1) {
            presets.forEach(function (x) { x.classList.remove('is-active'); });
        }
    });

    poll();
})();
