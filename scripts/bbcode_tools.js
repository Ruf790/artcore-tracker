// === BBCode Tools Bundle ===

/* i18n: agsEdT(key, fallback, ...args) — window.AGS_EDITOR_LANG is printed by
   insert_bbcode_editor() (include/editor.php) from the bbeditor lang (js_* keys
   without the prefix). Substitutes {1} and %1$s. The result is plain text:
   insert it with textContent, or escape it before any HTML. A separate object
   (not AGS_LANG), because the page that hosts the editor has its own AGS_LANG. */
function agsEdT(key, fallback, ...args) {
  const L = window.AGS_EDITOR_LANG;
  let s = (L && typeof L === 'object' && typeof L[key] === 'string') ? L[key] : fallback;
  args.forEach((a, i) => {
    const n = i + 1;
    s = s.split('{' + n + '}').join(String(a)).split('%' + n + '$s').join(String(a));
  });
  return s;
}

/* Non-blocking notice in the corner (SweetAlert2 toast); alert() if Swal is missing.
   The message goes in as text, never as HTML. */
function agsEdToast(message, icon) {
  if (window.Swal) {
    Swal.fire({
      toast: true,
      position: 'top-end',
      icon: icon || 'error',
      text: String(message ?? ''),
      showConfirmButton: false,
      timer: 4500,
      timerProgressBar: true
    });
  } else {
    alert(String(message ?? ''));
  }
}

/* Counter "0 / 500". The limit is the field's own maxlength; without it only the length is
   shown. Counters in another format belong to the page's own script and are left alone. */
function charCountInit(textareaId, counterId) {
  const textarea = document.getElementById(textareaId);
  // Inside the same form: on details.php the report window has its own #charCount
  const counter = textarea && (textarea.form || document).querySelector('#' + counterId);
  if (!counter || !/^\s*\d+\s*\/\s*\d+\s*$/.test(counter.textContent)) return;

  const update = () => {
    const length = textarea.value.length;
    counter.textContent = textarea.maxLength > 0 ? `${length} / ${textarea.maxLength}` : String(length);
  };
  textarea.addEventListener("input", update);
  update();
}

/* Which textarea the modals (image, video) insert into.
   Each editor field is tracked when it gets focus or when a toolbar button with
   data-textarea is used; before that the old list is used, so existing pages
   behave as before. Any id works, not only the five built-in ones. */
const AGS_ED_SUFFIX_FIELD = { '': 'commentText', '2': 'description', '3': 'message', '4': 'newsMessage', '5': 'staffMessage', '6': 'chatText' };
const AGS_ED_LEGACY_FIELDS = ['description', 'message', 'commentText', 'newsMessage'];
window.agsEdTarget = window.agsEdTarget || null;

document.addEventListener('focusin', function (e) {
  const t = e.target;
  if (t && t.tagName === 'TEXTAREA' && t.id && Object.values(AGS_ED_SUFFIX_FIELD).includes(t.id)) {
    window.agsEdTarget = t.id;
  }
});
document.addEventListener('click', function (e) {
  const b = e.target.closest && e.target.closest('[data-textarea]');
  if (b && document.getElementById(b.getAttribute('data-textarea'))) {
    window.agsEdTarget = b.getAttribute('data-textarea');
  }
}, true);

/** Insert into the tracked editor field, or into the old list when none is tracked yet. */
function agsEdInsert(bbcode) {
  const id = window.agsEdTarget;
  if (id && document.getElementById(id)) {
    insertBBCode(bbcode, '', id);
    return;
  }
  AGS_ED_LEGACY_FIELDS.forEach(function (f) { insertBBCode(bbcode, '', f); });
}

/** The field to focus after a modal closes. */
function agsEdFocusField() {
  const id = window.agsEdTarget;
  return (id && document.getElementById(id))
      || document.getElementById('commentText')
      || document.getElementById('description')
      || document.getElementById('message')
      || document.getElementById('newsMessage');
}

/* ── Pictures: one upload for the window, Ctrl+V and drag & drop ──────────────────────── */

const AGS_ED_IMAGES = { 'image/jpeg': 'jpg', 'image/jpg': 'jpg', 'image/png': 'png', 'image/gif': 'gif', 'image/bmp': 'bmp', 'image/webp': 'webp' };
let agsEdUploading = 0;

/** Sends one picture to upload_image.php and returns its address. The id goes to the form (file_ids[]). */
async function agsEdUploadImage(file, field) {
  if (!AGS_ED_IMAGES[file.type]) {
    throw new Error(agsEdT('err_image_formats', 'Allowed formats: JPG, PNG, GIF, BMP, WEBP.'));
  }
  const form = field && field.form;
  const formData = new FormData();
  // The server checks the extension, and a picture from the clipboard may come without one
  const name = /\.(jpe?g|png|gif|bmp|webp)$/i.test(file.name || '') ? file.name : 'image.' + AGS_ED_IMAGES[file.type];
  formData.append('image', file, name);
  formData.append('upload_type', 'editor_image');
  const key = (form && form.querySelector('input[name="my_post_key"]')) || document.querySelector('input[name="my_post_key"]');
  if (key) formData.append('my_post_key', key.value);

  const response = await fetch(`${baseurl}/upload_image.php`, { method: 'POST', body: formData });
  const result = await response.json();
  if (!result.success || result.type !== 'editor_image') {
    throw new Error(result.error || agsEdT('err_upload_generic', 'Upload failed.'));
  }

  // Only the pages that bind files to a text have the container (chat, news, PM don't)
  const box = (form && form.querySelector('#fileIdsContainer')) || document.getElementById('fileIdsContainer');
  if (box) {
    const hidden = document.createElement('input');
    hidden.type = 'hidden';
    hidden.name = 'file_ids[]';
    hidden.value = result.file_id;
    box.appendChild(hidden);
  }
  return result.url;
}

/** Pictures from the clipboard or dropped on the field: uploaded one by one, inserted at the cursor. */
async function agsEdTakeImages(files, field) {
  const note = document.createElement('div');
  note.className = 'small text-body-secondary mt-1';
  note.setAttribute('role', 'status');
  field.insertAdjacentElement('afterend', note);
  agsEdUploading++;
  try {
    for (let i = 0; i < files.length; i++) {
      note.textContent = agsEdT('uploading', 'Uploading the picture…') + (files.length > 1 ? ' ' + (i + 1) + ' / ' + files.length : '');
      try {
        const url = await agsEdUploadImage(files[i], field);
        insertBBCode('[img]' + url + '[/img]' + (files.length > 1 ? '\n' : ''), '', field.id);
      } catch (error) {
        agsEdToast(agsEdT('err_upload', 'Upload error: {1}', error.message), 'error');
      }
    }
  } finally {
    agsEdUploading--;
    note.remove();
  }
}

function agsEdIsField(el) {
  return el && el.tagName === 'TEXTAREA' && Object.values(AGS_ED_SUFFIX_FIELD).includes(el.id);
}

document.addEventListener('paste', function (e) {
  if (!agsEdIsField(e.target) || !e.clipboardData) return;
  const images = Array.from(e.clipboardData.files || []).filter(f => f.type.startsWith('image/'));
  // Word and Excel put a picture next to the text: then the text is what is wanted
  if (!images.length || e.clipboardData.getData('text/plain')) return;
  e.preventDefault();
  agsEdTakeImages(images, e.target);
});

['dragover', 'dragleave', 'drop'].forEach(function (type) {
  document.addEventListener(type, function (e) {
    if (!agsEdIsField(e.target) || !e.dataTransfer || !Array.from(e.dataTransfer.types || []).includes('Files')) return;
    e.preventDefault();   // without this the browser opens the file instead of the page
    e.target.style.outline = type === 'dragover' ? '2px dashed var(--bs-primary)' : '';
    if (type !== 'drop') return;
    const files = Array.from(e.dataTransfer.files);
    if (files.length) agsEdTakeImages(files, e.target);
  });
});

// Sending while a picture is still on its way would lose it
['click', 'submit'].forEach(function (type) {
  document.addEventListener(type, function (e) {
    if (!agsEdUploading) return;
    const button = type === 'click' && e.target.closest ? e.target.closest('button[type="submit"], input[type="submit"]') : null;
    const form = type === 'submit' ? e.target : button && button.form;
    if (!form || !Array.from(form.elements).some(agsEdIsField)) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    agsEdToast(agsEdT('err_wait_upload', 'Please wait, the picture is still being uploaded.'), 'warning');
  }, true);
});

// After a quick reply the form is cleared: ids of its pictures must not go with the next one
document.addEventListener('reset', function (e) {
  const box = e.target.querySelector && e.target.querySelector('#fileIdsContainer');
  if (box) box.textContent = '';
});

function insertBBCode(openTag, closeTag, textareaId) {
  const textarea = document.getElementById(textareaId);
  if (!textarea) return;
  const start = textarea.selectionStart;
  const end = textarea.selectionEnd;
  const text = textarea.value;
  const selectedText = text.substring(start, end);
  const scroll = textarea.scrollTop;
  textarea.value = text.substring(0, start) + openTag + selectedText + closeTag + text.substring(end);
  const newCursor = selectedText.length === 0
    ? start + openTag.length
    : end + openTag.length + closeTag.length;
  textarea.setSelectionRange(newCursor, newCursor);
  textarea.focus();
  textarea.scrollTop = scroll;
  // Changing .value from a script fires no event: counters and drafts would miss it
  textarea.dispatchEvent(new Event('input', { bubbles: true }));
}

function initColorPalette() {
  const colors = [
    '#000000','#444444','#666666','#999999','#cccccc','#ffffff',
    '#ff0000','#ff9900','#ffff00','#00ff00','#00ffff','#0000ff',
    '#9900ff','#ff00ff','#ff66cc','#996600','#ff6600','#cc3333',
    '#ffcc00','#0099cc','#66ccff','#99cc00','#669900','#339966',
    '#33cccc','#3366ff','#6633cc','#993366','#ffcccc','#ccffcc'
  ];
  document.querySelectorAll('.bbcode-color-btn').forEach(btn => {
    const palette = btn.nextElementSibling;
    if (!palette) return;
    Object.assign(palette.style, {
      display: 'none',
      position: 'absolute',
      background: '#fff',
      border: '1px solid #ccc',
      padding: '4px',
      zIndex: 999,
      gridTemplateColumns: 'repeat(8, 1fr)',
      gridGap: '4px'
    });
    palette.classList.remove('d-none');
    if (palette.childElementCount === 0) {
      colors.forEach(hex => {
        const box = document.createElement('div');
        Object.assign(box.style, {
          backgroundColor: hex,
          width: '20px',
          height: '20px',
          cursor: 'pointer',
          display: 'inline-block',
          border: '1px solid #ccc',
          margin: '2px'
        });
        box.title = hex;
        box.onclick = () => {
          const textareaId = btn.getAttribute('data-textarea');
          insertBBCode(`[color=${hex}]`, `[/color]`, textareaId);
          palette.style.display = 'none';
        };
        palette.appendChild(box);
      });
    }
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      document.querySelectorAll('.color-palette').forEach(p => {
        if (p !== palette) p.style.display = 'none';
      });
      palette.style.display = palette.style.display === 'grid' ? 'none' : 'grid';
    });
  });
  // Capture phase: the font, size and colour buttons stop the click on its way up
  document.addEventListener("click", (e) => {
    document.querySelectorAll('.color-palette').forEach(palette => {
      if (!palette.parentNode.contains(e.target)) palette.style.display = 'none';
    });
  }, true);
}


/** Text -> HTML. Quotes too: the result is also used inside attributes. */
function escapeHtmlPreview(str) {
  return String(str ?? '').replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
}

/** Address for href by the same rules as safe_url() in class_parser.php; '' if not allowed. */
function agsEdSafeUrl(url) {
  url = url.replace(/[\x00-\x1F\x7F]/g, '').trim();
  if (!url || url === '#') return '';
  const m = url.match(/^([a-z][a-z0-9+.\-]*):(?!\d{1,5}(?:[\/?#]|$))/i);
  if (m) return ['http', 'https', 'ftp', 'mailto', 'magnet'].includes(m[1].toLowerCase()) ? url : '';
  if (url.startsWith('//')) return 'https:' + url;
  return url[0] === '/' ? url : 'http://' + url;
}

/** Player or link for a video address, like video() in class_parser.php. */
function agsEdVideoHtml(url) {
  const id = getYouTubeId(url);
  if (id) {
    return '<iframe width="300" height="200" src="https://www.youtube-nocookie.com/embed/' + id + '" frameborder="0" allowfullscreen></iframe>';
  }
  const safe = escapeHtmlPreview(url);
  return /^[^?#]+\.(mp4|webm|ogg)([?#]|$)/i.test(url)
    ? '<video src="' + safe + '" controls style="max-width:300px;"></video>'
    : '<a href="' + safe + '" target="_blank" rel="noopener">' + safe + '</a>';
}

/* BBCode -> HTML for the preview. Everything the user typed is escaped. Finished pieces
   (code, images, links, smilies) are kept aside as \x01N\x02, so that later steps
   do not touch them: ":/" inside "https://" is not a smiley. */
function agsEdRenderBBCode(source) {
  const kept = [];
  const keep = html => '\x01' + (kept.push(html) - 1) + '\x02';
  const esc = escapeHtmlPreview;
  const link = url => '<a href="' + esc(url) + '" target="_blank" rel="noopener">';

  let s = String(source ?? '').replace(/[\x01\x02]/g, '').replace(/\r\n?/g, '\n');

  // 1. Tags with literal content
  const PRE = {
    code: '<pre>',
    php: '<pre class="bbcode-php bg-light border rounded p-2" style="font-family:Consolas,\'Courier New\',monospace;">',
    nfo: '<pre class="bbcode-nfo bg-dark text-light border rounded p-2" style="font-family:\'Lucida Console\',Consolas,monospace; white-space:pre; overflow-x:auto;">'
  };
  s = s
    .replace(/\[(code|php|nfo)\]\n?([\s\S]*?)\[\/\1\]\n?/gi, (m, tag, body) => keep(PRE[tag.toLowerCase()] + esc(body.trimEnd()) + '</pre>'))
    .replace(/\[img(?:=(?:([1-9]\d{0,3})x([1-9]\d{0,3}))?(?:\s*align=(?:left|right))?| align=(?:left|right))?\]\s*(https?:\/\/[^<>"'\[\n]+?)\s*\[\/img\]/gi,
      (m, w, h, src) => keep('<img src="' + esc(src) + '" class="rounded" style="max-width:100%;' + (w ? 'width:' + w + 'px;height:' + h + 'px;' : 'max-height:300px;') + '">'))
    .replace(/\[video(?:=[^\]\n]*)?\]\s*(https?:\/\/[^\s<>"'\[]+)\s*\[\/video\]/gi, (m, url) => keep(agsEdVideoHtml(url)))
    // Old posts: only the YouTube ID inside the tag
    .replace(/\[video=youtube\]\s*([\w-]{11})(?:[?&#][^\s<>"'\[]*)?\s*\[\/video\]/gi, (m, id) => keep(agsEdVideoHtml('https://www.youtube.com/watch?v=' + id)))
    .replace(/\[torrent=(\d{1,10})\]/gi, (m, id) => keep(
      '<div class="bbcode-torrent-embed border rounded p-2 my-2" data-torrent-id="' + id + '"><div class="text-muted small"><i class="fa-solid fa-spinner fa-spin me-1"></i>'
      + esc(agsEdT('loading_torrent', 'Loading torrent preview…')) + '</div></div>'))

    // 2. Links
    .replace(/\[url\]([^\[\n]*)\[\/url\]/gi, (m, url) => {
      const safe = agsEdSafeUrl(url);
      return keep(safe ? link(safe) + esc(url.trim()) + '</a>' : esc(url));
    })
    .replace(/\[url=(["']?)([^\]\n]+?)\1\]([\s\S]*?)\[\/url\]/gi, (m, q, url, text) => {
      const safe = agsEdSafeUrl(url);
      // An address in the caption must not become a second link
      text = text.replace(/(?:https?|ftp):\/\/[^\s<>"\[\]\x01]+/gi, a => keep(esc(a)));
      return safe ? keep(link(safe)) + text + keep('</a>') : text;
    })
    .replace(/\[email\]\s*([\w.+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+)\s*\[\/email\]/gi, (m, mail) => keep('<a href="mailto:' + esc(mail) + '">' + esc(mail) + '</a>'))
    .replace(/\[email=(["']?)([\w.+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+)\1\]([\s\S]*?)\[\/email\]/gi, (m, q, mail, text) => keep('<a href="mailto:' + esc(mail) + '">') + text + keep('</a>'))
    .replace(/(^|[^\w\/@.=&])((?:https?|ftp):\/\/[^\s<>"\[\]\x01]*[^\s<>"\[\]\x01.,;:!?'*)])/gi, (m, before, url) => before + keep(link(url) + esc(url) + '</a>'));

  // 3. Smilies, long codes first
  if (typeof smilies === 'object' && smilies) {
    const codes = Object.keys(smilies).filter(Boolean).sort((a, b) => b.length - a.length);
    if (codes.length) {
      const re = new RegExp(codes.map(c => c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|'), 'g');
      s = s.replace(re, code => keep('<img src="/pic/smilies/' + esc(smilies[code]) + '" alt="' + esc(code) + '" style="vertical-align:middle; max-height:20px;">'));
    }
  }

  s = esc(s);

  // 4. Paired tags, from the innermost out, so that nested ones work
  const pair = (tag, value, fn) => {
    const re = new RegExp('\\[' + tag + value + '\\]((?:(?!\\[' + tag + '[=\\]])[\\s\\S])*?)\\[\\/' + tag + '\\]', 'gi');
    for (let i = 0, before; i < 20 && before !== s; i++) {
      before = s;
      s = s.replace(re, fn);
    }
  };
  const block = html => html + '\x03';   // one line break after a block is not shown

  pair('b', '', '<strong>$1</strong>');
  pair('i', '', '<em>$1</em>');
  pair('u', '', '<u>$1</u>');
  pair('s', '', '<s>$1</s>');
  pair('color', '=([a-z]{3,25}|#?[0-9a-f]{3}|#?[0-9a-f]{6})', (m, color, text) =>
    '<span style="color:' + (/^([0-9a-f]{3}|[0-9a-f]{6})$/i.test(color) && !/^(red|tan)$/i.test(color) ? '#' : '') + color + '">' + text + '</span>');
  pair('size', '=((?:xx?-)?(?:small|large)|medium|[+-]?\\d{1,4})', (m, size, text) =>
    '<span style="font-size:' + (/\d/.test(size) ? Math.max(1, Math.min(50, parseInt(size, 10))) + 'pt' : size) + '">' + text + '</span>');
  pair('font', '=([a-z0-9 ,_-]{1,100})', '<span style="font-family:$1">$2</span>');

  pair('center', '', (m, text) => block('<div style="text-align:center;">' + text.trim() + '</div>'));
  pair('left', '', (m, text) => block('<div style="text-align:left;">' + text.trim() + '</div>'));
  pair('right', '', (m, text) => block('<div style="text-align:right;">' + text.trim() + '</div>'));
  pair('align', '=(left|center|right|justify)', (m, side, text) => block('<div style="text-align:' + side + ';">' + text.trim() + '</div>'));

  pair('list', '(?:=([1aAiI]))?', (m, type, text) => {
    const items = text.split('[*]');
    const head = items.shift().trim();
    const li = (head ? '<li>' + head + '</li>' : '') + items.map(x => '<li>' + x.trim() + '</li>').join('');
    return block(type ? '<ol type="' + type + '">' + li + '</ol>' : '<ul>' + li + '</ul>');
  });
  pair('td', '', (m, text) => '<td>' + text.trim() + '</td>');
  pair('tr', '', (m, text) => '<tr>' + text.trim().replace(/>\s+</g, '><') + '</tr>');
  pair('table', '', (m, text) => block('<table class="table table-bordered">' + text.trim().replace(/<\/tr>\s+/g, '</tr>') + '</table>'));

  pair('quote', '(?:=([^\\]\\n]*))?', (m, who, text) => {
    // [quote='Name' pid='1' dateline='2']: only the name is shown
    const name = (who || '').replace(/\s+(?:pid|dateline)=.*$/i, '').replace(/^(?:&#3[49];)+|(?:&#3[49];)+$/g, '').trim();
    return block('<blockquote class="mycode_quote">' + (name ? '<strong>' + name + ':</strong><br>' : '') + text.trim() + '</blockquote>');
  });
  pair('spoiler', '', (m, text) => block('<details class="bbcode-spoiler border rounded p-2 my-2"><summary style="cursor:pointer;font-weight:bold;">'
    + esc(agsEdT('spoiler', 'Spoiler')) + '</summary><div class="mt-2">' + text.trim() + '</div></details>'));

  return s
    .replace(/\[hr\]\n?/gi, '<hr>')
    .replace(/\x03\n?/g, '')
    .replace(/\x01(\d+)\x02/g, (m, n) => kept[n]);
}

// Достаёт превью торрент-карточек внутри уже вставленного в DOM previewDiv.
// Работает так же, как предпросмотр в модалке "Embed Torrent".
function loadTorrentPreviewsIn(container) {
  if (!container) return;
  const nodes = container.querySelectorAll('.bbcode-torrent-embed[data-torrent-id]');
  nodes.forEach(function (node) {
    const id = node.getAttribute('data-torrent-id');
    if (!id) return;
    const base = (typeof baseurl !== 'undefined' && baseurl) ? baseurl : '';
    fetch(base + '/ajax_torrent_preview.php?id=' + id)
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.error) {
          node.innerHTML = '<div class="text-danger small"><i class="fa-solid fa-triangle-exclamation me-1"></i>' + escapeHtmlPreview(data.error) + '</div>';
          return;
        }
        const img = data.image
          ? '<img src="' + escapeHtmlPreview(data.image) + '" class="card-img-top" style="height:100px;object-fit:cover;">'
          : '';
        node.innerHTML =
          '<div class="card">' + img +
          '<div class="card-body py-2 px-3">' +
          '<div class="fw-bold text-truncate small"><i class="fa-solid fa-magnet me-1"></i>' + escapeHtmlPreview(data.name) + '</div>' +
          '<div class="text-muted small">' + escapeHtmlPreview(data.catname) + ' &middot; ' + escapeHtmlPreview(data.size) +
          ' &middot; <span class="text-success">' + escapeHtmlPreview(agsEdT('seeders', '{1} seeders', data.seeders)) + '</span>' +
          ' &middot; <span class="text-danger">' + escapeHtmlPreview(agsEdT('leechers', '{1} leechers', data.leechers)) + '</span>' +
          '</div></div></div>';
      })
      .catch(function () {
        node.innerHTML = '<div class="text-danger small">' + escapeHtmlPreview(agsEdT('preview_failed', 'Failed to load preview.')) + '</div>';
      });
  });
}

function initViewSource(textareaId, btnId) {
  const textarea = document.getElementById(textareaId);
  const toggleBtn = document.getElementById(btnId);
  if (!textarea || !toggleBtn) return;
  
  let previewMode = false;
  
  toggleBtn.addEventListener("click", function () {
    if (!previewMode) {
      // Создаем контейнер для превью
      const previewDiv = document.createElement("div");
      previewDiv.id = textareaId + "_preview";
      previewDiv.className = "form-control mt-2";
      previewDiv.style.minHeight = textarea.offsetHeight + "px";
      previewDiv.style.whiteSpace = "pre-wrap";
      previewDiv.style.overflowY = "auto";
      
      previewDiv.innerHTML = agsEdRenderBBCode(textarea.value);
      textarea.style.display = "none";
      textarea.insertAdjacentElement("afterend", previewDiv);

      // Подгружаем карточки торрентов асинхронно (т.к. это отдельный запрос к серверу)
      loadTorrentPreviewsIn(previewDiv);

      toggleBtn.textContent = agsEdT('edit_bbcode', 'Edit BBCode');
      toggleBtn.classList.add("btn-dark");
      previewMode = true;
    } else {
      // Возвращаемся к редактированию
      const previewDiv = document.getElementById(textareaId + "_preview");
      if (previewDiv) previewDiv.remove();
      textarea.style.display = "";
      toggleBtn.textContent = agsEdT('preview', 'Preview');
      toggleBtn.classList.remove("btn-dark");
      previewMode = false;
    }
  });
}

function initSmileyPanel(btnId, panelId, textareaId) {
  const btn = document.getElementById(btnId);
  const panel = document.getElementById(panelId);
  const textarea = document.getElementById(textareaId);
  if (!btn || !panel || !textarea || typeof smilies === "undefined") return;
  for (const code in smilies) {
    const img = document.createElement("img");
    img.src = "/pic/smilies/" + smilies[code];
    img.alt = code;
    img.title = code;
    img.style.cursor = "pointer";
    img.style.margin = "4px";
    img.style.verticalAlign = "middle";
    img.addEventListener("click", (e) => {
      e.preventDefault();
      insertBBCode(` ${code} `, '', textareaId);
    });
    panel.appendChild(img);
  }
  btn.addEventListener("click", (e) => {
    e.preventDefault();
    panel.classList.toggle("d-none");
  });
  document.addEventListener("click", (e) => {
    if (!panel.contains(e.target) && !btn.contains(e.target)) {
      panel.classList.add("d-none");
    }
  }, true);
}

// === Font Picker Initialization ===
function initFontPicker() {
  const fonts = [
    'Arial', 'Verdana', 'Helvetica', 'Tahoma', 'Georgia', 
    'Times New Roman', 'Courier New', 'Comic Sans MS', 
    'Lucida Console', 'Impact', 'Trebuchet MS', 'Consolas',
    'Palatino', 'Bookman', 'Arial Black', 'Lucida Sans', 
    'Century Gothic', 'Futura', 'Garamond', 'Frank Ruhl', 'Zapfino',
    'Roboto', 'Open Sans', 'Lato', 'Montserrat', 'Oswald', 'Raleway', 
    'Poppins', 'Ubuntu', 'Quicksand', 'Merriweather', 'Playfair Display', 
    'Source Sans Pro', 'Noto Sans', 'Droid Sans', 'PT Sans', 'Lora', 
    'Bitter', 'Indie Flower', 'Bungee', 'Tangerine', 'Shadows Into Light'
  ];

  document.querySelectorAll('.font-picker-btn').forEach(btn => {
    const textareaId = btn.getAttribute('data-textarea');
    const menu = btn.nextElementSibling;

    // Заполняем меню только один раз
    if (menu && menu.children.length === 0) {
      fonts.forEach(font => {
        const item = document.createElement('button');
        item.type = 'button';
        item.className = 'dropdown-item text-start';
        item.style.fontFamily = font;
        item.textContent = font;
        
        item.addEventListener('click', (e) => {
          e.preventDefault();
          insertBBCode(`[font=${font}]`, `[/font]`, textareaId);
          menu.classList.remove('show');
        });
        
        menu.appendChild(item);
      });
    }

    // Обработчик клика по кнопке
    btn.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      
      // Закрываем все другие меню
      document.querySelectorAll('.font-menu').forEach(m => {
        if (m !== menu) m.classList.remove('show');
      });
      
      // Переключаем текущее меню
      menu.classList.toggle('show');
      
      // Позиционируем меню
      if (menu.classList.contains('show')) {
        menu.style.left = 'auto';
        menu.style.right = '0';
        menu.style.top = '100%';
        menu.style.bottom = 'auto';
      }
    });
  });

  // Закрытие при клике вне меню
  document.addEventListener('click', function(e) {
    if (!e.target.closest('.font-menu') && !e.target.closest('.font-picker-btn')) {
      document.querySelectorAll('.font-menu').forEach(menu => {
        menu.classList.remove('show');
      });
    }
  }, true);
}

// === Size Picker Initialization ===
function initSizePicker() {
  const sizes = [
    {name: agsEdT('size_xxs', 'XX-Small'), value: 'xx-small', size: '0.6em'},
    {name: agsEdT('size_xs',  'X-Small'),  value: 'x-small',  size: '0.75em'},
    {name: agsEdT('size_s',   'Small'),    value: 'small',    size: '0.9em'},
    {name: agsEdT('size_m',   'Medium'),   value: 'medium',   size: '1em'},
    {name: agsEdT('size_l',   'Large'),    value: 'large',    size: '1.2em'},
    {name: agsEdT('size_xl',  'X-Large'),  value: 'x-large',  size: '1.5em'},
    {name: agsEdT('size_xxl', 'XX-Large'), value: 'xx-large', size: '2em'}
  ];

  document.querySelectorAll('.size-picker-btn').forEach(btn => {
    const textareaId = btn.getAttribute('data-textarea');
    const menu = btn.nextElementSibling;

    // Заполняем меню только один раз
    if (menu && menu.children.length === 0) {
      sizes.forEach(size => {
        const item = document.createElement('button');
        item.type = 'button';
        item.className = 'dropdown-item';
        item.style.cssText = `
          font-size: ${size.size};
          padding: 0.25rem 1rem;
          text-align: left;
        `;
        item.textContent = size.name;
        
        item.addEventListener('click', (e) => {
          e.preventDefault();
          insertBBCode(`[size=${size.value}]`, `[/size]`, textareaId);
          menu.classList.remove('show');
        });
        
        menu.appendChild(item);
      });
    }

    // Обработчик клика по кнопке
    btn.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      
      // Закрываем все другие меню
      document.querySelectorAll('.size-menu').forEach(m => {
        if (m !== menu) m.classList.remove('show');
      });
      
      // Переключаем текущее меню
      menu.classList.toggle('show');
      
      // Позиционируем меню
      if (menu.classList.contains('show')) {
        menu.style.left = 'auto';
        menu.style.right = '0';
        menu.style.top = '100%';
      }
    });
  });

  // Закрытие при клике вне меню
  document.addEventListener('click', function(e) {
    if (!e.target.closest('.size-menu') && !e.target.closest('.size-picker-btn')) {
      document.querySelectorAll('.size-menu').forEach(menu => {
        menu.classList.remove('show');
      });
    }
  }, true);
}

document.addEventListener("DOMContentLoaded", function () {
  // Инициализация выбора размера и шрифта
  initSizePicker();
  initFontPicker();

  // Счётчики символов
  charCountInit("commentText", "charCount");
  charCountInit("description", "charCount2");
  charCountInit("message", "charCount3");
  charCountInit("message", "charCount");      // details.php
  charCountInit("newsMessage", "charCount4");
  charCountInit("staffMessage", "charCount5");

  // Цветовые палитры
  initColorPalette();

  // Смайлики и превью: каждый редактор на странице, по суффиксу id кнопки
  // (или data-textarea), а не по фиксированному списку полей
  document.querySelectorAll('[id^="smileyBtn"]').forEach(function (btn) {
    const suffix = btn.id.slice('smileyBtn'.length);
    const field = btn.getAttribute('data-textarea') || AGS_ED_SUFFIX_FIELD[suffix];
    if (field) initSmileyPanel(btn.id, 'smileyPanel' + suffix, field);
  });
  document.querySelectorAll('[id^="togglePreviewBtn"]').forEach(function (btn) {
    const suffix = btn.id.slice('togglePreviewBtn'.length);
    const field = btn.getAttribute('data-textarea') || AGS_ED_SUFFIX_FIELD[suffix];
    if (field) initViewSource(field, btn.id);
  });
  
  // ========== Начало кода для загрузки изображений ==========
  const insertImageBtn = document.getElementById('insertImageBtn');
  const imageUpload = document.getElementById('imageUpload');
  const progressBar = document.querySelector('#uploadProgress .progress-bar');
  const progressContainer = document.getElementById('uploadProgress');

  /**
   * Вставляет изображение по URL в редактор BB-кода
   */
  function insertImageFromModal() {
    const urlInput = document.getElementById('imageUrl5');
    const widthInput = document.getElementById('imageWidth');
    const heightInput = document.getElementById('imageHeight');
    
    if (!urlInput || !widthInput || !heightInput) {
      console.error('Элементы формы не найдены');
      return;
    }

    const url = urlInput.value.trim();
    const width = widthInput.value.trim();
    const height = heightInput.value.trim();

    // Валидация URL
    // Сервер показывает картинки только по полному адресу
    if (!/^https?:\/\/[^\s<>"'\[]+$/i.test(url)) {
      agsEdToast(agsEdT('err_image_url', 'Please enter the image URL.'), 'warning');
      urlInput.focus();
      return;
    }

    // Формирование BB-кода
    let bbCode;
    if (width || height) {
      // Парсер понимает только [img=ШИРИНАxВЫСОТА], с одним размером тег остаётся текстом
      if (!/^[1-9]\d{0,3}$/.test(width) || !/^[1-9]\d{0,3}$/.test(height)) {
        agsEdToast(agsEdT('err_dimensions', 'Width and height must be numbers.'), 'warning');
        return;
      }
      bbCode = `[img=${width}x${height}]${url}[/img]`;
    } else {
      bbCode = `[img]${url}[/img]`;
    }

    // Вставка в редактор, из которого открыли модалку
    agsEdInsert(bbCode);

    // Закрытие модального окна
    const modalEl = document.getElementById('imageUploadModal');
    const modal = bootstrap.Modal.getInstance(modalEl);
    if (modal) {
      modalEl.addEventListener('hidden.bs.modal', function () {
        const textarea = agsEdFocusField();
        if (textarea) textarea.focus();
      }, { once: true }); // once: true — сработает только один раз
      modal.hide();
    }

    // Очистка полей
    urlInput.value = '';
    widthInput.value = '';
    heightInput.value = '';
  }

  /**
   * Загружает изображение на сервер и вставляет BB-код
   */
  async function uploadAndInsertImage() {
    if (!imageUpload.files || imageUpload.files.length === 0) {
      agsEdToast(agsEdT('err_select_image', 'Please choose an image.'), 'warning');
      return;
    }

    const file = imageUpload.files[0];
    if (!AGS_ED_IMAGES[file.type]) {
      agsEdToast(agsEdT('err_image_formats', 'Allowed formats: JPG, PNG, GIF, BMP, WEBP.'), 'warning');
      return;
    }

    // Показываем индикатор загрузки
    insertImageBtn.disabled = true;
    progressContainer.classList.remove('d-none');
    progressBar.style.width = '0%';
    progressBar.textContent = '0%';

    try {
      agsEdInsert(`[img]${await agsEdUploadImage(file, agsEdFocusField())}[/img]`);

      // Закрываем и очищаем форму
      bootstrap.Modal.getInstance(document.getElementById('imageUploadModal'))?.hide();
      imageUpload.value = '';
      const uploaded = document.getElementById('uploadPreview');
      if (uploaded) uploaded.innerHTML = '';
      
    } catch (error) {
      console.error('Ошибка загрузки:', error);
      agsEdToast(agsEdT('err_upload', 'Upload error: {1}', error.message), 'error');
    } finally {
      progressContainer.classList.add('d-none');
      insertImageBtn.disabled = false;
    }
  }

  // Инициализация обработчиков событий
  if (insertImageBtn) {
    insertImageBtn.addEventListener('click', function() {
      const activeTab = document.querySelector('#imageUploadModal .tab-pane.active');
      
      if (!activeTab) return;
      if (activeTab.id === 'tab-url') {
        insertImageFromModal();
      } else if (activeTab.id === 'tab-upload') {
        uploadAndInsertImage();
      }
    });
  }

  if (imageUpload) {
    imageUpload.addEventListener('change', function(e) {
      if (e.target.files.length) {
        const file = e.target.files[0];
        const reader = new FileReader();
        
        reader.onload = function(event) {
          const preview = document.getElementById('uploadPreview');
          if (preview) {
            preview.textContent = '';
            const img = document.createElement('img');
            img.src = event.target.result;
            img.className = 'img-thumbnail';
            img.style.maxHeight = '150px';
            const info = document.createElement('div');
            info.className = 'mt-2 small';
            info.textContent = file.name + ' (' + agsEdT('size_kb', '{1} KB', (file.size / 1024).toFixed(1)) + ')';
            preview.appendChild(img);
            preview.appendChild(info);
          }
        };
        reader.readAsDataURL(file);
      }
    });
  }
  // ========== Конец кода для загрузки изображений ==========
  
  
  // Убираем фокус перед скрытием модалки (fix aria-hidden warning)
  const imageUploadModal = document.getElementById('imageUploadModal');
  if (imageUploadModal) {
      imageUploadModal.addEventListener('hide.bs.modal', function () {
          if (document.activeElement && this.contains(document.activeElement)) {
              document.activeElement.blur();
          }
      });
  }
});

// ===== VIDEO TOOL =====

/** Video ID from any YouTube address (watch, youtu.be, shorts, live, embed), or null.
    Same rules as video() in class_parser.php. */
function getYouTubeId(url) {
  let u;
  try { u = new URL(url); } catch (e) { return null; }
  const host = u.hostname.toLowerCase().replace(/^(www|m|music)\./, '');
  let id = '';
  if (host === 'youtu.be') {
    id = u.pathname.slice(1);
  } else if (host === 'youtube.com' || host === 'youtube-nocookie.com') {
    id = u.searchParams.get('v') || (u.pathname.match(/^\/(?:embed|shorts|live|v)\/([^/]+)/) || [])[1] || '';
  }
  return /^[\w-]{6,20}$/.test(id) ? id : null;
}

function detectVideoType(url) {
  if (url.includes("youtube.com") || url.includes("youtu.be")) return "youtube";
  if (url.match(/\.(mp4|webm|ogg)(\?|$)/i)) return "mp4";
  return "auto";
}

function renderVideoPreview(url, type) {
  const preview = document.getElementById("videoPreview");
  if (!preview) return;

  const ok = /^https?:\/\/[^\s<>"'\[]+$/i.test(url) && (type === "mp4" || (type === "youtube" && getYouTubeId(url)));
  preview.innerHTML = ok ? agsEdVideoHtml(url) : "";
}

document.addEventListener("DOMContentLoaded", function () {

  const urlInput = document.getElementById("videoUrl");
  const typeSelect = document.getElementById("videoType");
  const insertBtn = document.getElementById("insertVideoBtn");

  function updatePreview() {
    let url = urlInput ? urlInput.value.trim() : '';
    let type = typeSelect ? typeSelect.value : 'auto';

    if (type === "auto") {
      type = detectVideoType(url);
    }

    renderVideoPreview(url, type);
  }

  if (urlInput) urlInput.addEventListener("input", updatePreview);
  if (typeSelect) typeSelect.addEventListener("change", updatePreview);

  if (insertBtn) {
    insertBtn.addEventListener("click", function (e) {
      e.preventDefault();      // Останавливаем сабмит формы
      e.stopPropagation();     // Останавливаем всплытие
      
      let url = urlInput ? urlInput.value.trim() : '';
      let type = typeSelect ? typeSelect.value : 'auto';

      // Сервер принимает только полный адрес, без пробелов и скобок
      if (!/^https?:\/\/[^\s<>"'\[]+$/i.test(url)) {
        agsEdToast(agsEdT('err_video_url', 'Please enter the video URL.'), 'warning');
        return;
      }

      if (type === "auto") {
        type = detectVideoType(url);
      }

      if (type === "youtube" && !getYouTubeId(url)) {
        agsEdToast(agsEdT('err_youtube', 'Invalid YouTube link.'), 'warning');
        return;
      }

      // Адрес целиком: на один ID сервер не отвечает плеером, тег остаётся текстом
      agsEdInsert(type === "youtube" ? `[video=youtube]${url}[/video]` : `[video]${url}[/video]`);

      // Закрываем модалку
      const modal = bootstrap.Modal.getInstance(document.getElementById('videoModal'));
      if (modal) modal.hide();

      // Очищаем поля
      if (urlInput) urlInput.value = "";
      const preview = document.getElementById("videoPreview");
      if (preview) preview.innerHTML = "";
    });
  }

});