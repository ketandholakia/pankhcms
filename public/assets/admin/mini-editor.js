/**
 * MiniEditor - a tiny dependency-free rich text editor for the PankhCMS
 * page builder.
 *
 * Design contract:
 * - The textarea remains the source of truth for form submission. The
 *   contenteditable area is a convenience layer: every input event is
 *   synced back into textarea.value.
 * - The SERVER-side allowlist sanitizer (App\Core\HtmlSanitizer) stays
 *   the trust boundary. This editor only blocks obviously unsafe URLs
 *   (javascript:, data:, vbscript:, ...) as a courtesy, never as
 *   security.
 * - No external dependencies, no separate stylesheet: CSS is injected
 *   from this file.
 *
 * Exposed API (window.MiniEditor):
 * - attach(textarea, { uploadUrl, onChange, placeholder })
 * - detachAll(root)      destroy editors inside a container
 * - saveAll(root)        push current HTML into each textarea
 * - isSafeUrl(url)       same policy as HtmlSanitizer::isSafeUrl()
 */
(function () {
    'use strict';

    var STYLE_ID = 'mini-editor-styles';
    var editors = [];

    /* ------------------------------------------------------------------
     * URL policy (mirrors App\Core\HtmlSanitizer::isSafeUrl)
     * ------------------------------------------------------------------ */
    function isSafeUrl(url) {
        url = String(url === null || url === undefined ? '' : url).trim();
        if (url === '') {
            return false;
        }

        // Control characters and whitespace are ignored by some parsers
        // when resolving schemes; strip them before inspecting.
        var clean = url.replace(/[\x00-\x20\x7f]/g, '');
        if (clean === '') {
            return false;
        }

        var colon = clean.indexOf(':');
        if (colon !== -1) {
            var scheme = clean.slice(0, colon).toLowerCase();
            return scheme === 'http' || scheme === 'https' ||
                scheme === 'mailto' || scheme === 'tel';
        }

        // "//host" inherits the page scheme; everything else is relative.
        return true;
    }

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    /* ------------------------------------------------------------------
     * Styles (injected once)
     * ------------------------------------------------------------------ */
    function injectStyles() {
        if (document.getElementById(STYLE_ID)) {
            return;
        }

        var css = [
            '.mini-editor{border:1px solid #d1d5db;border-radius:6px;background:#fff;margin-bottom:8px;}',
            '.mini-editor-toolbar{display:flex;flex-wrap:wrap;gap:2px;padding:4px;border-bottom:1px solid #e5e7eb;background:#f9fafb;border-radius:6px 6px 0 0;}',
            '.mini-editor-toolbar button{border:1px solid transparent;background:transparent;border-radius:4px;cursor:pointer;font-size:12px;line-height:1;padding:5px 8px;color:#374151;font-family:inherit;}',
            '.mini-editor-toolbar button:hover{background:#e5e7eb;}',
            '.mini-editor-toolbar button.mini-editor-active{background:#dbeafe;border-color:#93c5fd;}',
            '.mini-editor-status{font-size:11px;color:#b91c1c;margin-left:6px;align-self:center;}',
            '.mini-editor-editable{min-height:120px;padding:10px 12px;outline:none;font-size:14px;line-height:1.5;color:#111827;overflow-y:auto;}',
            '.mini-editor-editable:empty::before{content:attr(data-placeholder);color:#9ca3af;pointer-events:none;}',
            '.mini-editor-editable img{max-width:100%;height:auto;}',
            '.mini-editor-editable blockquote{border-left:3px solid #d1d5db;margin:6px 0;padding:2px 12px;color:#4b5563;}',
            '.mini-editor textarea{display:block;width:100%;border:0;border-radius:0 0 6px 6px;padding:10px 12px;font:12px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;color:#111827;outline:none;}'
        ].join('');

        var style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent = css;
        document.head.appendChild(style);
    }

    /* ------------------------------------------------------------------
     * Plain-text paste helper: blank lines become paragraph breaks.
     * ------------------------------------------------------------------ */
    function plainTextToHtml(text) {
        var paragraphs = String(text).replace(/\r\n/g, '\n').split(/\n{2,}/);
        var html = '';
        for (var i = 0; i < paragraphs.length; i++) {
            var chunk = paragraphs[i];
            if (chunk === '') {
                continue;
            }
            html += '<p>' + escapeHtml(chunk).replace(/\n/g, '<br>') + '</p>';
        }
        return html === '' ? '<p><br></p>' : html;
    }

    /* ------------------------------------------------------------------
     * Editor instance
     * ------------------------------------------------------------------ */
    function createEditor(textarea, options) {
        var settings = options || {};
        var state = {
            textarea: textarea,
            sourceMode: false,
            wrap: null,
            editable: null,
            status: null,
            fileInput: null,
            sourceButton: null,
            statusTimer: null
        };

        function flash(message) {
            if (!state.status) {
                return;
            }
            state.status.textContent = message;
            if (state.statusTimer) {
                window.clearTimeout(state.statusTimer);
            }
            state.statusTimer = window.setTimeout(function () {
                state.status.textContent = '';
            }, 2500);
        }

        function sync() {
            if (state.sourceMode) {
                return;
            }
            textarea.value = state.editable.innerHTML;
            if (typeof settings.onChange === 'function') {
                settings.onChange(textarea.value);
            }
        }

        function exec(command, value) {
            state.editable.focus();
            document.execCommand(command, false, value || null);
            sync();
        }

        function setSourceMode(on) {
            state.sourceMode = on;
            if (on) {
                textarea.value = state.editable.innerHTML;
                textarea.style.display = 'block';
                state.editable.style.display = 'none';
                state.sourceButton.classList.add('mini-editor-active');
            } else {
                state.editable.innerHTML = textarea.value;
                textarea.style.display = 'none';
                state.editable.style.display = 'block';
                state.sourceButton.classList.remove('mini-editor-active');
                sync();
            }
        }

        function insertLink() {
            var url = window.prompt('Link URL (http, https, mailto, tel or relative):');
            if (url === null) {
                return;
            }
            url = String(url).trim();
            if (url === '') {
                return;
            }
            if (!isSafeUrl(url)) {
                flash('Blocked unsafe URL');
                return;
            }
            var selection = window.getSelection();
            var hasSelection = selection &&
                selection.rangeCount > 0 &&
                state.editable.contains(selection.anchorNode) &&
                !selection.isCollapsed;
            state.editable.focus();
            if (hasSelection) {
                document.execCommand('createLink', false, url);
            } else {
                document.execCommand('insertHTML', false,
                    '<a href="' + escapeHtml(url) + '">' + escapeHtml(url) + '</a>');
            }
            sync();
        }

        function unlink() {
            exec('unlink');
        }

        function uploadImage() {
            state.fileInput.value = '';
            state.fileInput.click();
        }

        function handleImageFile(file) {
            if (!file) {
                return;
            }
            if (!settings.uploadUrl) {
                flash('No upload URL configured');
                return;
            }

            var formData = new FormData();
            formData.append('file', file);

            // The admin layout patches window.fetch to attach the CSRF
            // header for same-origin POSTs; nothing extra needed here.
            fetch(settings.uploadUrl, { method: 'POST', body: formData })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    var url = data && data.url;
                    if (!url && data && data.media && data.media.url) {
                        url = data.media.url;
                    }
                    if (!url) {
                        flash('Upload failed');
                        return;
                    }
                    if (!isSafeUrl(url)) {
                        flash('Blocked unsafe upload URL');
                        return;
                    }
                    exec('insertImage', url);
                })
                .catch(function () {
                    flash('Upload failed');
                });
        }

        function buildToolbar() {
            var toolbar = document.createElement('div');
            toolbar.className = 'mini-editor-toolbar';

            var items = [
                { label: 'B', title: 'Bold (Ctrl+B)', run: function () { exec('bold'); } },
                { label: 'I', title: 'Italic (Ctrl+I)', run: function () { exec('italic'); } },
                { label: 'U', title: 'Underline (Ctrl+U)', run: function () { exec('underline'); } },
                { label: 'H2', title: 'Heading 2', run: function () { exec('formatBlock', '<h2>'); } },
                { label: 'H3', title: 'Heading 3', run: function () { exec('formatBlock', '<h3>'); } },
                { label: 'P', title: 'Paragraph', run: function () { exec('formatBlock', '<p>'); } },
                { label: '\u2022 List', title: 'Bulleted list', run: function () { exec('insertUnorderedList'); } },
                { label: '1. List', title: 'Numbered list', run: function () { exec('insertOrderedList'); } },
                { label: '\u201D', title: 'Quote', run: function () { exec('formatBlock', '<blockquote>'); } },
                { label: 'Link', title: 'Insert link', run: insertLink },
                { label: 'Unlink', title: 'Remove link', run: unlink },
                { label: 'Image', title: 'Upload and insert image', run: uploadImage },
                { label: 'Clear', title: 'Clear formatting', run: function () { exec('removeFormat'); } }
            ];

            for (var i = 0; i < items.length; i++) {
                var item = items[i];
                var button = document.createElement('button');
                button.type = 'button';
                button.title = item.title;
                button.textContent = item.label;
                button.addEventListener('click', function (runner) {
                    return function (event) {
                        event.preventDefault();
                        runner();
                    };
                }(item.run));
                toolbar.appendChild(button);
            }

            var sourceButton = document.createElement('button');
            sourceButton.type = 'button';
            sourceButton.title = 'Toggle HTML source';
            sourceButton.textContent = '</>';
            sourceButton.addEventListener('click', function (event) {
                event.preventDefault();
                setSourceMode(!state.sourceMode);
            });
            toolbar.appendChild(sourceButton);
            state.sourceButton = sourceButton;

            var status = document.createElement('span');
            status.className = 'mini-editor-status';
            toolbar.appendChild(status);
            state.status = status;

            return toolbar;
        }

        function buildFileInput() {
            var input = document.createElement('input');
            input.type = 'file';
            input.accept = 'image/*';
            input.style.display = 'none';
            input.addEventListener('change', function () {
                if (input.files && input.files[0]) {
                    handleImageFile(input.files[0]);
                }
            });
            return input;
        }

        injectStyles();

        var wrap = document.createElement('div');
        wrap.className = 'mini-editor';

        var editable = document.createElement('div');
        editable.className = 'mini-editor-editable';
        editable.contentEditable = 'true';
        editable.dataset.placeholder = settings.placeholder || '';
        editable.innerHTML = textarea.value || '';

        wrap.appendChild(buildToolbar());
        wrap.appendChild(editable);
        wrap.appendChild(state.fileInput = buildFileInput());

        textarea.parentNode.insertBefore(wrap, textarea);
        wrap.appendChild(textarea);
        textarea.style.display = 'none';
        textarea.dataset.miniEditor = '1';

        editable.addEventListener('input', sync);
        editable.addEventListener('paste', function (event) {
            event.preventDefault();
            var clipboard = event.clipboardData || window.clipboardData;
            var text = clipboard ? clipboard.getData('text/plain') : '';
            if (!text) {
                return;
            }
            state.editable.focus();
            document.execCommand('insertHTML', false, plainTextToHtml(text));
            sync();
        });

        // Dropped files are ignored: default browser navigation/insert
        // is suppressed, the event keeps bubbling so block reordering
        // (drag & drop of builder blocks) still works.
        wrap.addEventListener('dragover', function (event) {
            event.preventDefault();
        });
        wrap.addEventListener('drop', function (event) {
            event.preventDefault();
        });

        state.wrap = wrap;
        state.editable = editable;
        return state;
    }

    /* ------------------------------------------------------------------
     * Public API
     * ------------------------------------------------------------------ */
    function attach(textarea, options) {
        if (!textarea || textarea.dataset.miniEditor === '1') {
            // Already attached (or nothing to attach): keep the existing
            // editor and its settings.
            for (var i = 0; i < editors.length; i++) {
                if (editors[i].textarea === textarea) {
                    return editors[i];
                }
            }
            return null;
        }

        var editor = createEditor(textarea, options);
        editors.push(editor);
        return editor;
    }

    function detachAll(root) {
        for (var i = editors.length - 1; i >= 0; i--) {
            var editor = editors[i];
            if (root && editor.textarea && !root.contains(editor.textarea)) {
                continue;
            }

            if (editor.wrap && editor.wrap.parentNode) {
                editor.wrap.parentNode.insertBefore(editor.textarea, editor.wrap);
                editor.wrap.parentNode.removeChild(editor.wrap);
            }
            editor.textarea.style.display = '';
            delete editor.textarea.dataset.miniEditor;
            editors.splice(i, 1);
        }
    }

    function saveAll(root) {
        for (var i = 0; i < editors.length; i++) {
            var editor = editors[i];
            if (root && editor.textarea && !root.contains(editor.textarea)) {
                continue;
            }
            if (editor.sourceMode) {
                // The textarea itself was edited; its value is current.
                continue;
            }
            editor.textarea.value = editor.editable.innerHTML;
        }
    }

    window.MiniEditor = {
        attach: attach,
        detachAll: detachAll,
        saveAll: saveAll,
        isSafeUrl: isSafeUrl
    };
})();
