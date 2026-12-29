/* ============================================================================
   compose_preview.js — предпросмотр сообщения в окне на страницах редактора.
   Подключён на editpost.php, newreply.php и newthread.php. Годится для любой страницы с формой .cp-form
   и кнопкой name="previewpost": сервер сам собирает предпросмотр (build_postbit()),
   скрипт отправляет форму в фоне и показывает готовый пост. Ничего не сохраняется.
   Без скрипта кнопка работает по-старому: страница перезагружается с предпросмотром.
   Подключать после формы: <script src="…/compose_preview.js" data-close="Закрыть"></script>
   ============================================================================ */
(function () {
    const closeText = document.currentScript?.dataset.close || 'Close';
    const form = document.querySelector('form.cp-form');
    const btn  = form && form.querySelector('[name="previewpost"]');
    const save = form && form.querySelector('.st-submitbar .btn-primary[type="submit"]');
    if (!btn || !save) return;

    // Окно: подписи берём с кнопок формы, стили .pb-modal — из postbit.css
    const modalEl = document.createElement('div');
    modalEl.className = 'modal fade pb-modal';
    modalEl.id = 'composePreviewModal';
    modalEl.tabIndex = -1;
    modalEl.setAttribute('aria-labelledby', 'composePreviewLabel');
    modalEl.setAttribute('aria-hidden', 'true');
    modalEl.innerHTML =
        '<div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">'
        + '<div class="modal-header"><span class="st-ico st-soft-primary"><i class="fa-solid fa-eye"></i></span>'
        + '<h5 class="modal-title" id="composePreviewLabel"></h5>'
        + '<button type="button" class="btn-close ms-auto" data-bs-dismiss="modal"></button></div>'
        + '<div class="modal-body"></div>'
        + '<div class="modal-footer"><button type="button" class="btn btn-outline-secondary rounded-pill px-3" data-bs-dismiss="modal"></button>'
        + '<button type="button" class="btn btn-primary rounded-pill px-3"></button></div>'
        + '</div></div>';
    const box     = modalEl.querySelector('.modal-body');
    const sendBtn = modalEl.querySelector('.modal-footer .btn-primary');
    modalEl.querySelector('.modal-title').textContent = btn.textContent.trim();
    modalEl.querySelector('.btn-close').setAttribute('aria-label', closeText);
    modalEl.querySelector('.modal-footer [data-bs-dismiss]').textContent = closeText;
    sendBtn.innerHTML = save.innerHTML;
    form.parentNode.append(modalEl);

    let ctrl = null;

    function note(items) {
        const n = document.createElement('div');
        n.className = 'alert alert-danger mb-0';
        items.forEach(text => {
            const p = document.createElement('div');
            p.textContent = text;
            n.append(p);
        });
        box.replaceChildren(n);
    }

    async function load() {
        if (ctrl) ctrl.abort();
        const my = ctrl = new AbortController();
        sendBtn.disabled = true;
        box.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-primary" role="status"></div></div>';

        const fd = new FormData(form);
        fd.set('previewpost', '1');
        // Выбранные, но ещё не загруженные файлы не отправляем: сервер прикрепил бы их к посту при каждом просмотре
        fd.delete('attachments[]');
        fd.delete('attachments');

        try {
            const r = await fetch(form.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', signal: my.signal });
            const page = new DOMParser().parseFromString(await r.text(), 'text/html');
            if (my !== ctrl) return;

            const post = page.querySelector('.cp-preview .pb-post');
            if (!post) {
                const errs = Array.from(page.querySelectorAll('.error-message-box p'), n => n.textContent.trim()).filter(Boolean);
                note(errs.length ? errs : ['HTTP ' + r.status]);
                return;
            }

            post.querySelectorAll('.pb-foot, .pb-num, script').forEach(n => n.remove());
            [post, ...post.querySelectorAll('[id^="post_"], [id^="pid"], [id^="edited_by_"]')].forEach(n => n.removeAttribute('id'));
            // Свои id спойлерам, чтобы не совпали с другими на странице
            post.querySelectorAll('[id^="mycode-spoiler-"]').forEach(n => {
                const link = post.querySelector('[href="#' + n.id + '"]');
                n.id = 'cpp-' + n.id;
                if (link) { link.setAttribute('href', '#' + n.id); link.setAttribute('aria-controls', n.id); }
            });
            // Ссылка из сообщения не должна увести со страницы и потерять текст
            post.querySelectorAll('a[href]:not([data-bs-toggle])').forEach(a => {
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
            });
            post.querySelectorAll('.pb-date').forEach(n => { n.style.whiteSpace = 'normal'; });   // длинная дата на телефоне
            box.replaceChildren(document.adoptNode(post));
            sendBtn.disabled = false;
        } catch (e) {
            if (e.name === 'AbortError' || my !== ctrl) return;
            note([e.message]);
        }
    }

    btn.addEventListener('click', e => {
        e.preventDefault();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        load();
    });
    // Кнопка сохранения в окне: закрываем его и нажимаем обычную кнопку формы
    sendBtn.addEventListener('click', () => {
        modalEl.addEventListener('hidden.bs.modal', () => save.click(), { once: true });
        bootstrap.Modal.getInstance(modalEl).hide();
    });
    modalEl.addEventListener('hidden.bs.modal', () => {
        if (ctrl) { ctrl.abort(); ctrl = null; }
        box.replaceChildren();
    });
})();
