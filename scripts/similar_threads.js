/*
 * similar_threads.js — "New thread": while the subject is typed, shows threads that already have a similar one.
 * Data: xmlhttp.php?action=similar_threads. The heading comes from data-title of this script's tag.
 */
(function () {
    'use strict';

    var title = document.currentScript ? document.currentScript.dataset.title : '';
    var input = document.querySelector('.cp-form input[name="subject"]');
    if (!input || !window.fetch) return;

    var box = document.createElement('div');
    box.className = 'alert alert-warning py-2 px-3 mb-3 small d-none';
    box.setAttribute('role', 'status');
    input.closest('.input-group').insertAdjacentElement('afterend', box);

    var timer = null, request = null, asked = '';

    function show(list) {
        box.textContent = '';
        box.classList.toggle('d-none', !list.length);
        if (!list.length) return;
        var head = document.createElement('div');
        head.className = 'fw-semibold mb-1';
        head.textContent = title;
        box.appendChild(head);
        list.forEach(function (t) {
            var row = document.createElement('div'), a = document.createElement('a'), info = document.createElement('span');
            a.href = t.url;
            a.target = '_blank';        // the new thread stays open
            a.rel = 'noopener';
            a.className = 'alert-link';
            a.textContent = t.subject;
            info.className = 'opacity-75';
            info.textContent = ' · ' + t.info;
            row.appendChild(a);
            row.appendChild(info);
            box.appendChild(row);
        });
    }

    function ask() {
        var text = input.value.trim();
        if (text === asked) return;
        asked = text;
        if (request) request.abort();
        if (text.length < 4) { show([]); return; }
        request = new AbortController();
        fetch('xmlhttp.php?action=similar_threads&subject=' + encodeURIComponent(text), { credentials: 'same-origin', signal: request.signal })
            .then(function (r) { return r.json(); })
            .then(function (d) { show(d && Array.isArray(d.threads) ? d.threads : []); })
            .catch(function () { /* a hint only: the form works without it */ });
    }

    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(ask, 500);
    });
    ask();   // the subject may be there already: a draft or a preview
})();
