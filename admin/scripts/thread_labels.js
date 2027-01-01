/* Thread labels (admin/thread_labels.php): live preview, forum list, delete confirmation */
(function () {
    'use strict';

    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
        f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirm)) e.preventDefault(); });
    });

    var form = document.getElementById('tlForm');
    if (!form) return;

    var badge = document.getElementById('tlPreview'), icon = document.getElementById('tlIcon');
    var ru = document.getElementById('tlRu'), en = document.getElementById('tlEn');
    var all = document.getElementById('tlAll'), box = document.getElementById('tlForumsBox');

    function show() {
        var color = form.querySelector('input[name="color"]:checked');
        var name = icon.value.match(/\bfa-(?!solid\b|regular\b|brands\b|light\b|thin\b)[a-z0-9-]+/);
        var text = (document.documentElement.lang || '').indexOf('ru') === 0 ? ru.value || en.value : en.value || ru.value;
        badge.className = 'st-badge ' + (color ? color.dataset.class : '');
        badge.textContent = '';
        if (name) {
            var i = document.createElement('i');
            i.className = 'fa-solid ' + name[0];
            badge.appendChild(i);
        }
        badge.appendChild(document.createTextNode(text || '…'));
        box.hidden = all.checked;
    }

    form.addEventListener('click', function (e) {
        var b = e.target.closest('[data-icon]');
        if (b) { icon.value = b.dataset.icon; show(); }
    });
    form.addEventListener('input', show);
    form.addEventListener('change', show);
    show();
})();
