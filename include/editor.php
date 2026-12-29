<?php
function insert_bbcode_editor($smilies = [], $BASEURL = '', $textarea_id = 'commentText') 
{
    // ── Lang: bbeditor (escaped for HTML; js_* go to window.AGS_EDITOR_LANG) ──
    global $lang;
    $lang->load('bbeditor');
    $E = array_map(static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), (array)$lang->bbeditor);
    $edJs = [];
    foreach ((array)$lang->bbeditor as $k => $v) {
        if (str_starts_with((string)$k, 'js_')) {
            $edJs[substr((string)$k, 3)] = (string)$v;
        }
    }
    // SweetAlert2 for editor toasts — output once per page
    $loadSwal = !defined('AGS_SWAL_LOADED');
    if ($loadSwal) {
        define('AGS_SWAL_LOADED', true);
    }

    // Generate ID suffixes based on textarea_id
    $suffix = match ($textarea_id) {
        'description'  => '2',
        'message'      => '3',
        'newsMessage'  => '4',
        'staffMessage' => '5',
        'chatText'     => '6',
        default        => '', // for commentText
    };

    // Toolbar content (inside or before <form>)
    ob_start();
?>
    
    <script>
        window.smilies = <?php echo json_encode($smilies, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        window.AGS_EDITOR_LANG = <?php echo json_encode($edJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <link rel="stylesheet" href="<?php echo $BASEURL; ?>/include/templates/default/style/bbcode.css" type="text/css">
<?php if ($loadSwal): ?>
    <link rel="stylesheet" href="<?php echo $BASEURL; ?>/include/templates/default/style/sweetalert2.min.css">
    <script src="<?php echo $BASEURL; ?>/scripts/sweetalert2.min.js"></script>
<?php endif; ?>
    <script src="<?php echo $BASEURL; ?>/scripts/bbcode_tools.js?ver=8"></script>

    <!-- BBCode Toolbar -->
    <div class="mb-2 d-flex flex-wrap gap-1">
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[b]', '[/b]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_bold'] ?>"><strong>B</strong></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[i]', '[/i]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_italic'] ?>"><em>I</em></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[u]', '[/u]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_underline'] ?>"><u>U</u></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[s]', '[/s]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_strike'] ?>"><s>S</s></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[url]', '[/url]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_url'] ?>"><i class="fa-solid fa-link me-1"></i>URL</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[email]', '[/email]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_email'] ?>"><i class="fa-solid fa-at me-1"></i><?= $E['btn_email'] ?></button>

        <!-- Image upload button -->
        <button type="button" class="btn btn-sm btn-outline-secondary" id="imageUploadBtn" data-textarea="<?php echo $textarea_id; ?>" data-bs-toggle="modal" data-bs-target="#imageUploadModal">
            <i class="fa-solid fa-image"></i> <?= $E['btn_upload_image'] ?>
        </button>

        <div class="btn-group position-relative">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle bbcode-color-btn" data-textarea="<?php echo $textarea_id; ?>">🎨 <?= $E['btn_color'] ?></button>
            <div class="color-palette d-none"></div>
        </div>
        <div class="btn-group position-relative">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" id="smileyBtn<?php echo $suffix; ?>" data-textarea="<?php echo $textarea_id; ?>" title="<?= $E['tip_smilies'] ?>">😊</button>
            <div class="smiley-panel d-none border p-2 bg-white shadow-sm position-absolute" id="smileyPanel<?php echo $suffix; ?>" style="z-index:1000;"></div>
        </div>

        <!-- Size selection -->
        <div class="btn-group position-relative">
            <button type="button" class="btn btn-sm btn-outline-secondary size-picker-btn" id="sizeBtn-<?php echo $textarea_id; ?>" data-textarea="<?php echo $textarea_id; ?>"><i class="fa-solid fa-text-height me-1"></i><?= $E['btn_size'] ?></button>
            <div class="size-menu dropdown-menu p-2" id="sizeMenu-<?php echo $textarea_id; ?>"></div>
        </div>

        <!-- Font selection -->
        <div class="btn-group position-relative">
            <button type="button" class="btn btn-sm btn-outline-secondary font-picker-btn" id="fontBtn-<?php echo $textarea_id; ?>" data-textarea="<?php echo $textarea_id; ?>"><i class="fa-solid fa-font me-1"></i><?= $E['btn_font'] ?></button>
            <div class="font-menu dropdown-menu p-2 shadow" id="fontMenu-<?php echo $textarea_id; ?>"></div>
        </div>

        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[center]', '[/center]', '<?php echo $textarea_id; ?>')" title="<?= $E['btn_center'] ?>"><i class="fa-solid fa-align-center me-1"></i><?= $E['btn_center'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[left]', '[/left]', '<?php echo $textarea_id; ?>')" title="<?= $E['btn_left'] ?>"><i class="fa-solid fa-align-left me-1"></i><?= $E['btn_left'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[right]', '[/right]', '<?php echo $textarea_id; ?>')" title="<?= $E['btn_right'] ?>"><i class="fa-solid fa-align-right me-1"></i><?= $E['btn_right'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[align=justify]', '[/align]', '<?php echo $textarea_id; ?>')" title="<?= $E['btn_justify'] ?>"><i class="fa-solid fa-align-justify me-1"></i><?= $E['btn_justify'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[hr]', '', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_hr'] ?>">HR</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[quote]', '[/quote]', '<?php echo $textarea_id; ?>')"><i class="fa-solid fa-quote-left me-1"></i><?= $E['btn_quote'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[code]', '[/code]', '<?php echo $textarea_id; ?>')"><i class="fa-solid fa-code me-1"></i><?= $E['btn_code'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[php]', '[/php]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_php'] ?>">PHP</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[nfo]', '[/nfo]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_nfo'] ?>">NFO</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#torrentModal<?php echo $suffix; ?>" title="<?= $E['tip_torrent'] ?>"><i class="fa-solid fa-magnet"></i> <?= $E['btn_torrent'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#tableModal<?php echo $suffix; ?>" title="<?= $E['tip_table'] ?>"><i class="fa-solid fa-table"></i> <?= $E['btn_table'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[list]\n[*]', '\n[/list]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_ul'] ?>"><i class="fa-solid fa-list-ul"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[list=1]\n[*]', '\n[/list]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_ol'] ?>"><i class="fa-solid fa-list-ol"></i></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[*]', '', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_li'] ?>">[*]</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[spoiler]', '[/spoiler]', '<?php echo $textarea_id; ?>')"><i class="fa-solid fa-eye-slash me-1"></i><?= $E['btn_spoiler'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="insertBBCode('[video=youtube]', '[/video]', '<?php echo $textarea_id; ?>')" title="<?= $E['tip_youtube'] ?>"><i class="fa-solid fa-circle-play me-1"></i>YouTube</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-textarea="<?php echo $textarea_id; ?>" data-bs-toggle="modal" data-bs-target="#videoModal">🎬 <?= $E['btn_video'] ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="togglePreviewBtn<?php echo $suffix; ?>" data-textarea="<?php echo $textarea_id; ?>"><?= $E['btn_preview'] ?></button>
    </div>

<!-- Video Modal -->
<div class="modal fade" id="videoModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">

            <div class="modal-header">
                <h5 class="modal-title"><i class="fa-solid fa-film me-2"></i><?= $E['sec_video'] ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $E['aria_close'] ?>"></button>
            </div>

            <div class="modal-body">

                <!-- URL -->
                <div class="mb-3">
                    <label class="form-label" for="videoUrl"><?= $E['lbl_video_url'] ?></label>
                    <input type="text" class="form-control" id="videoUrl" placeholder="https://...">
                </div>

                <!-- TYPE -->
                <div class="mb-3">
                    <label class="form-label" for="videoType"><?= $E['lbl_video_type'] ?></label>
                    <select class="form-select" id="videoType">
                        <option value="auto"><?= $E['opt_video_auto'] ?></option>
                        <option value="youtube">YouTube</option>
                        <option value="mp4"><?= $E['opt_video_mp4'] ?></option>
                    </select>
                </div>

                <!-- PREVIEW -->
                <div id="videoPreview" class="text-center"></div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $E['btn_cancel'] ?></button>
                <button type="button" class="btn btn-primary" id="insertVideoBtn"><?= $E['btn_insert'] ?></button>
            </div>

        </div>
    </div>
</div>

<!-- Table Builder Modal. form="": поля не относятся к форме страницы, иначе неверное
     число в закрытом окне не давало бы её отправить -->
<div class="modal fade" id="tableModal<?php echo $suffix; ?>" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fa-solid fa-table me-2"></i><?= $E['sec_table'] ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $E['aria_close'] ?>"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2">
                    <div class="col">
                        <label class="form-label"><?= $E['lbl_rows'] ?></label>
                        <input type="number" form="" class="form-control" id="tableRows<?php echo $suffix; ?>" value="2" min="1" max="20">
                    </div>
                    <div class="col">
                        <label class="form-label"><?= $E['lbl_cols'] ?></label>
                        <input type="number" form="" class="form-control" id="tableCols<?php echo $suffix; ?>" value="2" min="1" max="10">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $E['btn_cancel'] ?></button>
                <button type="button" class="btn btn-primary" id="insertTableBtn<?php echo $suffix; ?>"><?= $E['btn_insert'] ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Torrent Embed Modal -->
<div class="modal fade" id="torrentModal<?php echo $suffix; ?>" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fa-solid fa-magnet me-2"></i><?= $E['sec_torrent'] ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $E['aria_close'] ?>"></button>
            </div>
            <div class="modal-body">
                <label class="form-label"><?= $E['lbl_torrent_id'] ?></label>
                <input type="text" inputmode="numeric" class="form-control" id="torrentIdInput<?php echo $suffix; ?>" placeholder="<?= $E['ph_torrent_id'] ?>">
                <div class="form-text"><?= $E['hint_torrent_id'] ?></div>
                <div id="torrentPreview<?php echo $suffix; ?>" class="mt-2"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $E['btn_cancel'] ?></button>
                <button type="button" class="btn btn-primary" id="insertTorrentBtn<?php echo $suffix; ?>"><?= $E['btn_insert'] ?></button>
            </div>
        </div>
    </div>
</div>

<script>
(function() {
    // ── Горячие клавиши Ctrl+B / Ctrl+I / Ctrl+U ─────────────────────────
    // Слушаем документ: само поле стоит на странице ниже, и здесь его ещё нет.
    // e.code, а не e.key: в русской раскладке на клавише B буква «и».
    document.addEventListener('keydown', function(e) {
        if (e.target.id !== '<?php echo $textarea_id; ?>') return;
        if (!(e.ctrlKey || e.metaKey) || e.shiftKey || e.altKey) return;
        var tag = { KeyB: 'b', KeyI: 'i', KeyU: 'u' }[e.code];
        if (!tag) return;
        e.preventDefault();
        insertBBCode('[' + tag + ']', '[/' + tag + ']', '<?php echo $textarea_id; ?>');
    });

    // Enter в полях окон нажимает «Вставить». Окна лежат внутри формы страницы,
    // и без этого Enter отправлял бы саму форму.
    function enterInserts(modalId, btnId) {
        var modal = document.getElementById(modalId);
        if (!modal) return;
        modal.addEventListener('keydown', function(e) {
            if (e.key !== 'Enter' || e.target.tagName !== 'INPUT') return;
            e.preventDefault();
            document.getElementById(btnId).click();
        });
    }
    enterInserts('videoModal', 'insertVideoBtn');
    enterInserts('tableModal<?php echo $suffix; ?>', 'insertTableBtn<?php echo $suffix; ?>');
    enterInserts('torrentModal<?php echo $suffix; ?>', 'insertTorrentBtn<?php echo $suffix; ?>');

    // ── Конструктор таблиц ────────────────────────────────────────────────
    var tblBtn = document.getElementById('insertTableBtn<?php echo $suffix; ?>');
    if (tblBtn) {
        tblBtn.addEventListener('click', function() {
            // Число вне пределов приводим к ближайшему допустимому
            var size = function(id) {
                var input = document.getElementById(id);
                return input.value = Math.max(+input.min, Math.min(+input.max, parseInt(input.value, 10) || 1));
            };
            var rows = size('tableRows<?php echo $suffix; ?>');
            var cols = size('tableCols<?php echo $suffix; ?>');
            var out = '[table]\n';
            for (var r = 0; r < rows; r++) {
                out += '[tr]';
                for (var c = 0; c < cols; c++) {
                    out += '[td]' + agsEdT('table_cell', 'cell') + '[/td]';
                }
                out += '[/tr]\n';
            }
            out += '[/table]';
            insertBBCode(out, '', '<?php echo $textarea_id; ?>');

            var modalEl = document.getElementById('tableModal<?php echo $suffix; ?>');
            var modalInstance = bootstrap.Modal.getInstance(modalEl);
            if (modalInstance) modalInstance.hide();
        });
    }

    // ── Вставка торрент-карточки ────────────────────────────────────────────
    var torrentBtn     = document.getElementById('insertTorrentBtn<?php echo $suffix; ?>');
    var torrentInput   = document.getElementById('torrentIdInput<?php echo $suffix; ?>');
    var torrentPreview = document.getElementById('torrentPreview<?php echo $suffix; ?>');
    var torrentTimer   = null;

    // Достаём ID из чего угодно: голого числа, полного URL (torrent-17.html),
    // query-параметра (?id=17) или markdown-ссылки со всем этим внутри.
    function extractTorrentId(raw) {
        raw = raw || '';
        var m = raw.match(/torrent-(\d+)\.html/i)
             || raw.match(/[?&](?:id|tid)=(\d+)/i)
             || raw.match(/(\d+)/);
        return m ? m[1] : '';
    }

    if (torrentInput && torrentPreview) {
        torrentInput.addEventListener('input', function() {
            clearTimeout(torrentTimer);
            var id = extractTorrentId(torrentInput.value);
            if (!id) {
                torrentPreview.innerHTML = '';
                return;
            }
            torrentTimer = setTimeout(function() {
                // Карточку рисует та же функция, что и в предпросмотре текста (bbcode_tools.js)
                torrentPreview.innerHTML = '<div class="bbcode-torrent-embed" data-torrent-id="' + id + '"><div class="text-muted small"><i class="fa-solid fa-spinner fa-spin me-1"></i>' + escapeHtmlPreview(agsEdT('loading_preview', 'Loading preview…')) + '</div></div>';
                loadTorrentPreviewsIn(torrentPreview);
            }, 400);
        });
    }

    if (torrentBtn && torrentInput) {
        torrentBtn.addEventListener('click', function() {
            var id = extractTorrentId(torrentInput.value);
            if (!id) {
                torrentInput.focus();
                return;
            }
            clearTimeout(torrentTimer);
            insertBBCode('[torrent=' + id + ']', '', '<?php echo $textarea_id; ?>');
            torrentInput.value = '';
            if (torrentPreview) torrentPreview.innerHTML = '';

            var modalEl = document.getElementById('torrentModal<?php echo $suffix; ?>');
            var modalInstance = bootstrap.Modal.getInstance(modalEl);
            if (modalInstance) modalInstance.hide();
        });
    }
})();
</script>

<?php
    $toolbar_output = ob_get_clean();

    // Modal content (outside <form>)
    ob_start();
?>
    <!-- Image Upload Modal -->
    <div class="modal fade" id="imageUploadModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fa-solid fa-image me-2"></i><?= $E['sec_image'] ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= $E['aria_close'] ?>" tabindex="-1"></button>
                </div>
                <ul class="nav nav-tabs px-3">
                    <li class="nav-item">
                        <a class="nav-link active" data-bs-toggle="tab" href="#tab-url" tabindex="-1"><i class="fa-solid fa-link me-1"></i><?= $E['tab_url'] ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" data-bs-toggle="tab" href="#tab-upload" tabindex="-1"><i class="fa-solid fa-upload me-1"></i><?= $E['tab_upload'] ?></a>
                    </li>
                </ul>
                <div class="modal-body tab-content">
                    <div class="tab-pane fade show active" id="tab-url">
                        <div class="mb-3">
                            <label class="form-label" for="imageUrl5"><?= $E['lbl_image_url'] ?></label>
                            <input type="text" class="form-control" id="imageUrl5" placeholder="https://">
                        </div>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label" for="imageWidth"><?= $E['lbl_width'] ?></label>
                                <input type="number" class="form-control" id="imageWidth" min="1" max="2000">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="imageHeight"><?= $E['lbl_height'] ?></label>
                                <input type="number" class="form-control" id="imageHeight" min="1" max="2000">
                            </div>
                        </div>
                    </div>
                    <div class="tab-pane fade" id="tab-upload">
                        <div class="mb-3">
                            <label class="form-label" for="imageUpload"><?= $E['lbl_select_image'] ?></label>
                            <input type="file" class="form-control" id="imageUpload" accept="image/*">
                        </div>
                        <div class="progress d-none" id="uploadProgress">
                            <div class="progress-bar" role="progressbar" style="width: 0%"></div>
                        </div>
                        <div id="uploadPreview" class="mt-2 text-center"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= $E['btn_cancel'] ?></button>
                    <button type="button" class="btn btn-primary" id="insertImageBtn"><?= $E['btn_insert'] ?></button>
                </div>
            </div>
        </div>
    </div>
<?php
    $modal_output = ob_get_clean();

    return [
        'toolbar' => $toolbar_output,
        'modal' => $modal_output
    ];
}
