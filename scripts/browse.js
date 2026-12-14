(function () {
'use strict';

// ── i18n ────────────────────────────────────────────────────
// AGS_LANG выводит browse.php (ключи js_* из languages/<lang>/browse.lang.php
// без префикса). Fallback - английский текст, {1}, {2}… - аргументы.
function t(key, fallback, ...args) {
  const dict = (typeof AGS_LANG === 'object' && AGS_LANG !== null) ? AGS_LANG : {};
  const str = (typeof dict[key] === 'string') ? dict[key] : fallback;
  return str.replace(/\{(\d+)\}/g, (m, n) => (args[n - 1] === undefined ? m : String(args[n - 1])));
}

function escapeHtml(s) {
  return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function ready(fn) {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', fn);
  } else {
    fn();
  }
}

const page = document.querySelector('.br-page');

function disabledItem(text) {
  const a = document.createElement('a');
  a.className = 'dropdown-item disabled';
  a.textContent = text;
  return a;
}

// ── Autocomplete search ─────────────────────────────────────
ready(function () {
  const input = document.getElementById('torrent-search');
  const results = document.getElementById('autocomplete-results');
  if (!input || !results) return;

  let debounceTimer;

  input.addEventListener('input', function () {
    const query = input.value.trim();

    clearTimeout(debounceTimer);
    if (query.length < 3) {
      results.classList.remove('show');
      results.innerHTML = '';
      return;
    }

    debounceTimer = setTimeout(() => {
      fetch('xmlhttp.php?action=search_torrents&input=' + encodeURIComponent(query))
        .then(response => response.json())
        .then(data => {
          results.innerHTML = '';

          if (!Array.isArray(data) || data.length === 0) {
            results.appendChild(disabledItem(t('no_results', 'No results found')));
            results.classList.add('show');
            return;
          }

          data.forEach(item => {
            if (!item.name || !item.id) return;
            const option = document.createElement('a');
            option.className = 'dropdown-item d-flex align-items-center';
            option.href = 'details.php?id=' + encodeURIComponent(item.id);
            if (item.image_url) {
              const img = document.createElement('img');
              img.src = item.image_url;
              img.alt = '';
              img.style.cssText = 'width:40px;height:auto;margin-right:10px;border-radius:4px;';
              option.appendChild(img);
            }
            const span = document.createElement('span');
            span.textContent = item.name;   // как текст: имя торрента не должно попадать в innerHTML
            option.appendChild(span);
            results.appendChild(option);
          });

          results.classList.add('show');
        })
        .catch(() => {
          results.innerHTML = '';
          results.appendChild(disabledItem(t('search_error', 'Error retrieving results')));
          results.classList.add('show');
        });
    }, 300);
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('#torrent-search, #autocomplete-results')) {
      results.classList.remove('show');
      results.innerHTML = '';
    }
  });
});

// ── Date pickers ───────────────────────────────────────────
ready(function () {
  if (typeof flatpickr === 'undefined') return;
  flatpickr('#added_from_input', { dateFormat: 'Y-m-d', allowInput: true });
  flatpickr('#added_to_input', { dateFormat: 'Y-m-d', allowInput: true });
});

// ── Poster zoom ────────────────────────────────────────────
(function () {
  const overlay = document.getElementById('posterZoomOverlay');
  const img     = document.getElementById('posterZoomImg');
  if (!overlay || !img) return;

  let timer = null;

  document.addEventListener('mouseenter', e => {
    const link = e.target?.closest?.('.poster-link[data-zoom]');
    if (!link) return;
    clearTimeout(timer);
    timer = setTimeout(() => {
      img.src = link.dataset.zoom;
      img.classList.add('visible');
    }, 150);
  }, true);

  document.addEventListener('mouseleave', e => {
    const link = e.target?.closest?.('.poster-link[data-zoom]');
    if (!link) return;
    clearTimeout(timer);
    img.classList.remove('visible');
    setTimeout(() => { img.src = ''; }, 200);
  }, true);

  document.addEventListener('mousemove', e => {
    if (!img.classList.contains('visible')) return;
    const offX = e.clientX > window.innerWidth  / 2 ? -300 : 20;
    const offY = e.clientY > window.innerHeight / 2 ? -420 : 20;
    img.style.cssText = `position:fixed;left:${e.clientX + offX}px;top:${e.clientY + offY}px;transform:none`;
  });
})();

// ── Dead rows ──────────────────────────────────────────────
document.querySelectorAll('.torrent-row').forEach(row => {
  if (+row.dataset.seeders === 0 && +row.dataset.leechers === 0 && row.dataset.external !== 'yes') {
    row.classList.add('is-dead');
  }
});

// ── Category highlight ──────────────────────────────────────
ready(function () {
  let highlightedId = null;
  try { highlightedId = localStorage.getItem('highlightedCategory'); } catch (e) {}

  if (highlightedId) {
    const targetBlock = document.querySelector('.category-container[data-category-id="' + CSS.escape(highlightedId) + '"]');
    if (targetBlock) {
      targetBlock.classList.add('category-highlight');
    }
    try { localStorage.removeItem('highlightedCategory'); } catch (e) {}
  }

  document.querySelectorAll('.category-link').forEach(link => {
    link.addEventListener('click', function () {
      try { localStorage.setItem('highlightedCategory', this.getAttribute('data-cat-id')); } catch (e) {}
    });
  });
});

// ── Carousel: активная миниатюра ───────────────────────────
ready(function () {
  const carousel = document.getElementById('cachedTorrentCarousel');
  if (!carousel) return;
  const thumbs = document.querySelectorAll('.br-thumb');
  const mark = idx => thumbs.forEach((th, i) => th.classList.toggle('active', i === idx));
  mark(0);
  carousel.addEventListener('slide.bs.carousel', e => mark(e.to));
});

// ── Table / Cards view ─────────────────────────────────────
ready(function () {
  const tableWrap = document.getElementById('smartTorrentTableWrap');
  const cards     = document.getElementById('smartTorrentCards');
  const tableBtn  = document.getElementById('smartViewTable');
  const cardsBtn  = document.getElementById('smartViewCards');
  if (!tableWrap || !cards || !tableBtn || !cardsBtn) return;

  const statLabels = [t('card_size', 'Size'), t('card_downloads', 'Downloads'), t('card_seeders', 'Seeders'), t('card_leechers', 'Leechers')];

  tableWrap.querySelectorAll('tbody tr.torrent-row').forEach(row => {
    const cells = row.querySelectorAll(':scope > td');
    if (cells.length < 7) return;

    const card = document.createElement('article');
    card.className = 'st-card br-card';
    if (row.classList.contains('torrent-row-snatched')) card.classList.add('br-card--snatched');

    const poster = cells[0].querySelector('.poster-link');
    if (poster) {
      const posterClone = poster.cloneNode(true);
      posterClone.classList.add('br-card__poster');
      posterClone.removeAttribute('data-zoom');
      card.appendChild(posterClone);
    }

    const body = document.createElement('div');
    body.className = 'br-card__body';

    const title = cells[1].querySelector('.torrent-name-link');
    if (title) {
      const heading = document.createElement('div');
      heading.className = 'br-card__title';
      const titleClone = title.cloneNode(true);
      titleClone.removeAttribute('data-tooltip');
      heading.appendChild(titleClone);
      body.appendChild(heading);
    }

    const meta = document.createElement('div');
    meta.className = 'br-card__meta';
    meta.textContent = cells[1].querySelector('.torrent-meta')?.innerText.trim() || '';
    body.appendChild(meta);

    const stats = document.createElement('div');
    stats.className = 'br-card__stats';
    [2, 3, 4, 5].forEach((i, index) => {
      const item = document.createElement('span');
      if (i < 4) {
        // размер / скачивания - серый бейдж с иконкой; сиды/личи уже цветные пилюли
        item.className = 'st-badge st-soft-muted';
        const ic = document.createElement('i');
        ic.className = 'fa-solid ' + (i === 2 ? 'fa-hard-drive' : 'fa-download');
        item.appendChild(ic);
      }
      // клон узлов, а не innerHTML-копия: id ячеек сидов/личей не дублируются
      cells[i].childNodes.forEach(n => item.appendChild(n.cloneNode(true)));
      item.querySelectorAll('[id]').forEach(n => n.removeAttribute('id'));
      item.setAttribute('aria-label', statLabels[index]);
      item.title = statLabels[index];
      stats.appendChild(item);
    });
    body.appendChild(stats);

    if (row.classList.contains('torrent-row-snatched')) {
      const badge = document.createElement('span');
      badge.className = 'st-badge st-soft-primary align-self-start';
      badge.textContent = t('card_already', 'Already downloaded');
      body.appendChild(badge);
    }

    card.appendChild(body);
    cards.appendChild(card);
  });

  function setView(view) {
    const showCards = view === 'cards' && cards.children.length > 0;
    tableWrap.hidden = showCards;
    cards.hidden = !showCards;
    tableBtn.classList.toggle('is-active', !showCards);
    cardsBtn.classList.toggle('is-active', showCards);
    tableBtn.setAttribute('aria-pressed', String(!showCards));
    cardsBtn.setAttribute('aria-pressed', String(showCards));
  }
  function choose(view) {
    setView(view);
    try { localStorage.setItem('browseSmartView', view); } catch (e) {}
  }
  tableBtn.addEventListener('click', () => choose('table'));
  cardsBtn.addEventListener('click', () => choose('cards'));

  let preferred = 'table';
  try { preferred = localStorage.getItem('browseSmartView') || 'table'; } catch (e) {}
  setView(preferred === 'cards' ? 'cards' : 'table');
});

// ── Moderation toasts (после редиректа из admin/manage_torrents) ──
ready(function () {
  if (!page || typeof window.showToast !== 'function') return;
  const ok  = page.dataset.toastOk;
  const err = page.dataset.toastErr;
  if (!ok && !err) return;

  // showToast принимает HTML - текст из URL экранируем
  if (ok)  window.showToast(escapeHtml(ok), 'success');
  if (err) window.showToast(escapeHtml(err), 'error');

  // Убираем mod_success/mod_error из URL, чтобы F5 не повторял уведомление
  if (window.history && window.history.replaceState) {
    const url = new URL(window.location.href);
    url.searchParams.delete('mod_success');
    url.searchParams.delete('mod_error');
    window.history.replaceState({}, document.title, url.toString());
  }
});

// ── Запоминание последнего фильтра (localStorage) ──────────
// Фильтры живут только в URL - при уходе обычной ссылкой они терялись.
// С активными фильтрами - сохраняем query string; на «пустом» browse.php
// предлагаем восстановить.
ready(function () {
  if (!page) return;
  const KEY = 'browse_last_filters';

  if (page.dataset.hasFilters === '1') {
    try { localStorage.setItem(KEY, window.location.search); } catch (e) {}
    return;
  }

  let saved = null;
  try { saved = localStorage.getItem(KEY); } catch (e) {}
  if (!saved || saved === '?' || saved.charAt(0) !== '?') return;

  const slot = document.getElementById('brRestoreSlot');
  if (!slot) return;

  const box = document.createElement('div');
  box.className = 'st-card br-restore mb-3';

  const msg = document.createElement('div');
  msg.className = 'br-restore__msg';
  const ico = document.createElement('span');
  ico.className = 'st-ico st-soft-info';
  ico.innerHTML = '<i class="fa-solid fa-clock-rotate-left"></i>';
  const text = document.createElement('span');
  text.textContent = t('restore_filters_msg', 'You had filters applied last time you browsed.');
  msg.append(ico, text);

  const actions = document.createElement('div');
  actions.className = 'd-flex gap-2';
  const restore = document.createElement('a');
  restore.href = window.location.pathname + saved;
  restore.className = 'btn btn-sm btn-primary st-pill';
  restore.textContent = t('restore_filters_btn', 'Restore filters');
  const dismiss = document.createElement('button');
  dismiss.type = 'button';
  dismiss.className = 'btn btn-sm btn-outline-secondary st-pill';
  dismiss.textContent = t('restore_filters_dismiss', 'Dismiss');
  dismiss.addEventListener('click', () => {
    try { localStorage.removeItem(KEY); } catch (e) {}
    box.remove();
  });
  actions.append(restore, dismiss);

  box.append(msg, actions);
  slot.appendChild(box);
});

})();
