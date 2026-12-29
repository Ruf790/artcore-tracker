/* ============================================================================
   upload_preview.js — предпросмотр раздачи до отправки формы (upload.php).
   Описание и MediaInfo собирает сервер (action=preview_upload) тем же парсером,
   что и details.php. Название, теги, постеры и скриншоты берутся прямо из формы:
   файлы для предпросмотра на сервер не отправляются.
   Тексты — через ut() из upload_torrent.js, поэтому подключать после него.
   ============================================================================ */
(function () {
    const btn     = document.getElementById('upPreviewBtn');
    const modalEl = document.getElementById('upPreviewModal');
    const box     = document.getElementById('upPreviewBody');
    const sendBtn = document.getElementById('upPreviewSubmit');
    const form    = document.getElementById('torrent-upload-form');
    if (!btn || !modalEl || !box || !form) return;

    let ctrl     = null;   // текущий запрос
    let blobUrls = [];     // ссылки на выбранные файлы, освобождаем при закрытии

    const val = id => (document.getElementById(id)?.value || '').trim();

    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }

    function icon(cls) {
        const i = el('i', cls);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function badge(cls, iconCls, text) {
        const b = el('span', 'st-badge ' + cls);
        b.append(icon(iconCls), text);
        return b;
    }

    function blobUrl(file) {
        const u = URL.createObjectURL(file);
        blobUrls.push(u);
        return u;
    }

    /** Картинка-ссылка: клик открывает её в новой вкладке, битая просто исчезает. */
    function imageLink(src, cls) {
        const a = el('a', cls);
        a.href   = src;
        a.target = '_blank';
        a.rel    = 'noopener noreferrer';
        const img = el('img');
        img.alt = '';
        img.addEventListener('error', () => a.remove(), { once: true });
        img.src = src;
        a.append(img);
        return a;
    }

    // ── Шапка: название, категория, размер, теги ────────────────────────────
    function buildHead(chips) {
        const cat  = document.querySelector('#categoryPicker .cat-pick-btn.active');
        const head = el('header', 'st-card st-head dt-head');
        const ico  = el('div', 'st-head__icon st-soft-primary');
        ico.append(icon(cat?.querySelector('i')?.className || 'fa-solid fa-layer-group'));

        const main = el('div', 'dt-head__body');
        main.append(el('h2', 'st-title', val('formName') || '—'));

        // Новый .torrent разобран в браузере; при редактировании без нового файла — данные из базы
        const meta    = el('div', 'st-head__meta');
        const metaBox = document.getElementById('torrentMetaInfo');
        const isNew   = metaBox && metaBox.style.display !== 'none';
        const size    = isNew ? document.getElementById('torrentMetaSize').textContent.trim()  : box.dataset.size;
        const files   = isNew ? document.getElementById('torrentMetaFiles').textContent.trim() : box.dataset.files;
        if (cat)   meta.append(badge('st-soft-primary', 'fa-solid fa-tag', cat.dataset.name || ''));
        if (size)  meta.append(badge('dt-soft-purple', 'fa-solid fa-hard-drive', size));
        if (files) meta.append(badge('st-soft-warning', 'fa-solid fa-file', files));
        if (meta.childNodes.length) main.append(meta);

        const tags = val('tags').split(',').map(s => s.trim()).filter(Boolean);
        if (chips.length || tags.length) {
            const row = el('div', 'dt-chips');
            chips.forEach(c => row.append(el('span', 'dt-chip dt-chip--tech', c)));
            tags.forEach(c => row.append(el('span', 'dt-chip', c)));
            main.append(row);
        }

        head.append(ico, main);
        return head;
    }

    // ── Постеры: то, что сейчас показано в форме ────────────────────────────
    function buildPosters() {
        const list = el('div', 'dt-posters');
        [['imagePreview', 'imagesUpload'], ['imagePreview2', 'imagesUpload2']].forEach(([id, fileId]) => {
            const img = document.querySelector('#' + id + ' img');
            if (!img || !img.src) return;
            // Выбранный файл показан в форме как data:, а такую ссылку браузер в новой вкладке не откроет
            const file = document.getElementById(fileId)?.files[0];
            list.append(imageLink(img.src.startsWith('data:') && file ? blobUrl(file) : img.src));
        });
        if (!list.childNodes.length) return null;
        const card = el('section', 'st-card dt-overview');
        card.append(list);
        return card;
    }

    // ── Скриншоты: старые, потом выбранные файлы, потом ссылки — как при сохранении ──
    function buildShots() {
        const src = [];
        document.querySelectorAll('#existingScreenshots .preview-screenshot:not(.is-broken)').forEach(i => src.push(i.src));
        Array.from(document.getElementById('screenshotsUpload')?.files || []).forEach(f => {
            src.push(blobUrl(f));
        });
        document.querySelectorAll('#screenshotUrlInputs input').forEach(i => { if (/^https?:\/\//i.test(i.value)) src.push(i.value); });
        if (!src.length) return null;

        const card  = el('section', 'st-card dt-strip');
        const title = el('span', 'dt-strip__head');
        title.append(icon('fa-solid fa-images'), box.dataset.shots + ' ', el('b', '', String(src.length)));
        const list = el('div', 'dt-strip__list');
        src.forEach(s => list.append(imageLink(s, 'dt-strip__item')));
        card.append(title, list);
        return card;
    }

    function buildDescr(html) {
        const card = el('section', 'st-card');
        const head = el('div', 'st-card__head');
        const ico  = el('span', 'st-ico st-soft-primary');
        ico.append(icon('fa-solid fa-align-left'));
        head.append(ico, box.dataset.descr);
        const body = el('div', 'st-card__body dt-descr');
        body.innerHTML = html;   // уже безопасный HTML парсера, как на details.php
        card.append(head, body);
        return card;
    }

    function note(cls, text) {
        return el('div', 'alert mb-0 ' + cls, text);
    }

    function clean() {
        if (ctrl) { ctrl.abort(); ctrl = null; }
        blobUrls.forEach(u => URL.revokeObjectURL(u));
        blobUrls = [];
        box.replaceChildren();
    }

    async function load() {
        clean();
        const my = ctrl = new AbortController();

        const wait = el('div', 'text-center py-5');
        wait.append(el('div', 'spinner-border text-primary'), el('div', 'st-meta mt-2', ut('loading', 'Loading...')));
        box.append(wait);

        const fd = new FormData();
        fd.append('action', 'preview_upload');
        fd.append('my_post_key', form.querySelector('[name="my_post_key"]').value);
        fd.append('description', val('description'));
        fd.append('mediainfo', val('mediainfo'));

        try {
            const r = await fetch(form.getAttribute('action').split('?')[0], {
                method: 'POST', body: fd, credentials: 'same-origin', signal: my.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const d = await r.json().catch(() => { throw new Error('HTTP ' + r.status); });
            if (my !== ctrl) return;
            if (!d.success) {
                box.replaceChildren(note('alert-danger', d.error || 'HTTP ' + r.status));
                return;
            }

            const parts = [buildHead(d.chips || []), buildPosters(), buildShots()];
            if (d.mediainfo) {
                const t = document.createElement('template');
                t.innerHTML = d.mediainfo;
                parts.push(t.content.firstElementChild);
            }
            if (d.descr) parts.push(buildDescr(d.descr));
            if (!val('description')) parts.push(note('alert-warning', box.dataset.empty));
            box.replaceChildren(...parts.filter(Boolean));

            // Ссылка из описания не должна увести со страницы и потерять заполненную форму
            box.querySelectorAll('a[href]:not([data-bs-toggle])').forEach(a => {
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
            });
        } catch (e) {
            if (e.name === 'AbortError' || my !== ctrl) return;
            box.replaceChildren(note('alert-danger', ut('network_error', 'Network error: {1}', e.message)));
        }
    }

    btn.addEventListener('click', () => {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        load();
    });
    modalEl.addEventListener('hidden.bs.modal', clean);

    // «Загрузить» прямо из окна: сначала закрываем его, потом обычная отправка со всеми проверками
    sendBtn?.addEventListener('click', () => {
        modalEl.addEventListener('hidden.bs.modal', () => form.requestSubmit(), { once: true });
        bootstrap.Modal.getInstance(modalEl).hide();
    });
})();
