// Главная страница форума (index2.php): сворачивание категорий.
// Свёрнутые категории хранятся в cookie "collapsed" (cat_1|cat_5), её читает
// functions_forumlist.php и сразу отдаёт такие категории закрытыми.
// Стрелку поворачивает st-ui.css по состоянию тела категории.
(function () {
    'use strict';

    // Имя cookie с префиксом сайта приходит из index2.php
    const cookieName = document.currentScript?.dataset.cookie || 'collapsed';
    const YEAR = 60 * 60 * 24 * 365;

    function saveCollapsed() {
        const closed = [];
        document.querySelectorAll('.st-fcat__body[id^="cat_"]').forEach(body => {
            if (body.style.display === 'none') closed.push(body.id.replace(/_e$/, ''));
        });

        document.cookie = cookieName + '=' + encodeURIComponent(closed.join('|'))
            + '; path=/; max-age=' + (closed.length ? YEAR : 0) + '; SameSite=Lax';
    }

    window.toggleCategory = function (fid) {
        const body = document.getElementById('cat_' + fid + '_e');
        if (!body) return;

        const open = body.style.display === 'none';
        body.style.display = open ? '' : 'none';

        document.querySelector('#cat_' + fid + ' .st-fcat__toggle')
            ?.setAttribute('aria-expanded', String(open));

        saveCollapsed();
    };
})();
