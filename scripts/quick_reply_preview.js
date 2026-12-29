/* ============================================================================
   quick_reply_preview.js — «Предпросмотр сообщения» в быстром ответе (showthread.php).
   Раньше кнопка отправляла форму, а thread.js перехватывал отправку и ПУБЛИКОВАЛ
   ответ. Здесь клик перехватывается до отправки: newreply.php собирает предпросмотр
   (тот же build_postbit(), что и у постов), а показываем его в окне. Ничего не сохраняется.
   Если скрипт не загрузился, а AJAX выключен, кнопка откроет предпросмотр на newreply.php.
   ============================================================================ */
(function () {
    const form    = document.getElementById('quick_reply_form');
    const btn     = form && form.querySelector('[name="previewpost"]');
    const modalEl = document.getElementById('quickReplyPreviewModal');
    const box     = document.getElementById('quickReplyPreviewBody');
    const sendBtn = document.getElementById('quickReplyPreviewSend');
    if (!btn || !modalEl || !box || !sendBtn) return;

    const L = (typeof AGS_LANG !== 'undefined' && AGS_LANG) ? AGS_LANG : {};
    const tr = (key, fallback, arg) =>
        String(L[key] || fallback).split('{1}').join(String(arg ?? '')).split('%1$s').join(String(arg ?? ''));

    let ctrl = null;

    function note(text) {
        const n = document.createElement('div');
        n.className = 'alert alert-danger mb-0';
        n.textContent = text;
        box.replaceChildren(n);
    }

    async function load() {
        if (ctrl) ctrl.abort();
        const my = ctrl = new AbortController();
        sendBtn.disabled = true;
        box.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-primary" role="status"></div></div>';

        const fd = new FormData(form);
        fd.set('previewpost', '1');
        fd.set('action', 'newreply');   // не do_newreply: этот запрос ничего не публикует

        try {
            const r = await fetch(form.getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', signal: my.signal });
            const page = new DOMParser().parseFromString(await r.text(), 'text/html');
            if (my !== ctrl) return;

            const post = page.querySelector('.cp-preview .pb-post');
            if (!post) {
                const err = page.querySelector('.error-message-box p');
                note(err ? err.textContent.trim().replace(/\s+/g, ' ') : tr('err_network', 'Server returned an error: {1}', r.status));
                return;
            }

            // В предпросмотре кнопки и номер поста не нужны, а id не должны совпасть с настоящими
            post.querySelectorAll('.pb-foot, .pb-num, script').forEach(n => n.remove());
            [post, ...post.querySelectorAll('[id^="post_"], [id^="pid"], [id^="edited_by_"]')].forEach(n => n.removeAttribute('id'));
            post.querySelectorAll('a[href]:not([data-bs-toggle])').forEach(a => {
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
            });
            // Свои id спойлерам: у постов на странице такие же (mycode-spoiler-1, 2…)
            post.querySelectorAll('[id^="mycode-spoiler-"]').forEach(n => {
                const link = post.querySelector('[href="#' + n.id + '"]');
                n.id = 'qrp-' + n.id;
                if (link) { link.setAttribute('href', '#' + n.id); link.setAttribute('aria-controls', n.id); }
            });
            box.replaceChildren(document.adoptNode(post));
            sendBtn.disabled = false;
        } catch (e) {
            if (e.name === 'AbortError' || my !== ctrl) return;
            note(tr('err_network', 'Server returned an error: {1}', e.message));
        }
    }

    btn.addEventListener('click', e => {
        e.preventDefault();
        e.stopPropagation();
        const field = document.getElementById('message');
        if (!field || field.value.trim() === '') {
            const text = tr('warn_enter_message', 'Please enter a message');
            if (typeof showToast === 'function') showToast(text, 'warning');
            if (field) field.focus();
            return;
        }
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        load();
    });

    // «Отправить ответ» из окна: закрываем его и нажимаем обычную кнопку отправки
    sendBtn.addEventListener('click', () => {
        modalEl.addEventListener('hidden.bs.modal', () => document.getElementById('quick_reply_submit').click(), { once: true });
        bootstrap.Modal.getInstance(modalEl).hide();
    });
    modalEl.addEventListener('hidden.bs.modal', () => {
        if (ctrl) { ctrl.abort(); ctrl = null; }
        box.replaceChildren();
    });
})();
