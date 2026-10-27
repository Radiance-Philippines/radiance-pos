/*
 * The chat's document preview (owner, 2026-10-27: "this is download only no preview"; dialog: a browser library, Word,
 * Excel, CSV "+ pdf, md, any other helpful file formats"; #125). Runs in the chat's sandboxed frame
 * (modules/chat/views/preview.php: its own origin, no cookies, no POS page): it says it is ready to the chat
 * (rpos-chat.js), which hands it the file's bytes, and draws them with the library of its kind (Chat_files::PREVIEWS):
 * - docx: docx-preview (pages as Word lays them out), scaled down to the frame's width; on a phone the words flow to
 *   its width instead (a page at 40% cannot be read);
 * - xlsx, csv: SheetJS, each sheet as a table (the first `rows` rows; text as the file shows it, nothing recalculated);
 * - pdf: PDF.js (each page drawn when it comes near, the first `pages` pages; no scripts, no eval);
 * - md: marked, then DOMPurify (a picture from the internet shows its words: nothing is fetched); txt: as text.
 * Links in a document never go anywhere (their address is shown on hover), and nothing is fetched from anywhere.
 */
(function () {
    'use strict';
    var conf = JSON.parse(document.getElementById('rpos-preview').textContent);
    var root = document.getElementById('rpos-preview-root');
    var token = (location.hash || '').slice(1);
    var done = false;

    var label = function (key, n) { return String(conf.labels[key] || '').replace('%1', n === undefined ? '' : Number(n).toLocaleString()); };
    var el = function (tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = text; }
        return e;
    };
    var say = function (key, cls) { root.textContent = ''; root.appendChild(el('p', 'rpos-note ' + (cls || ''), label(key))); };
    var cap = function (key, n) { root.insertBefore(el('p', 'rpos-cap', label(key, n)), root.firstChild); };
    var text = function (buffer) { return new TextDecoder('utf-8').decode(buffer).replace(/^﻿/, ''); };

    // ---------------------------------------------------------------- spreadsheets: a tab per sheet, a table each
    var sheets = function (book) {
        var names = book.SheetNames.filter(function (n, i) {
            var meta = book.Workbook && book.Workbook.Sheets && book.Workbook.Sheets[i];
            return !(meta && meta.Hidden);
        });
        root.textContent = '';
        if (!names.length) { say('empty'); return; }
        var tabs = el('div', 'rpos-tabs');
        tabs.setAttribute('role', 'tablist');
        var box = el('div');
        var show = function (name) {
            tabs.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-selected', b.textContent === name ? 'true' : 'false'); });
            box.textContent = '';
            var rows = XLSX.utils.sheet_to_json(book.Sheets[name], { header: 1, raw: false, defval: '', blankrows: true });
            var width = rows.reduce(function (w, r) {
                for (var c = r.length; c > w; c--) { if (String(r[c - 1]) !== '') { return c; } }
                return w;
            }, 0);
            if (!rows.length || !width) { box.appendChild(el('p', 'rpos-note', label('empty'))); return; }
            if (rows.length > conf.rows) {
                rows = rows.slice(0, conf.rows);
                box.appendChild(el('p', 'rpos-cap', label('rows', conf.rows)));
            }
            var table = el('table');
            var head = el('tr');
            head.appendChild(el('th'));
            for (var c = 0; c < width; c++) { head.appendChild(el('th', '', XLSX.utils.encode_col(c))); }
            table.appendChild(el('thead')).appendChild(head);
            var body = el('tbody');
            rows.forEach(function (r, i) {
                var tr = el('tr');
                tr.appendChild(el('th', '', String(i + 1)));
                for (var c = 0; c < width; c++) {
                    var v = String(r[c] === undefined ? '' : r[c]);
                    var td = el('td', '', v);
                    if (v.length > 40) { td.title = v; }
                    tr.appendChild(td);
                }
                body.appendChild(tr);
            });
            table.appendChild(body);
            var wrap = el('div', 'rpos-sheet');
            wrap.appendChild(table);
            box.appendChild(wrap);
        };
        if (names.length > 1) {
            names.forEach(function (n) {
                var b = el('button', '', n);
                b.type = 'button';
                b.setAttribute('role', 'tab');
                b.addEventListener('click', function () { show(n); });
                tabs.appendChild(b);
            });
            root.appendChild(tabs);
        }
        root.appendChild(box);
        show(names[0]);
    };

    // ---------------------------------------------------------------- Word: its pages, made to fit the frame
    var fitDocx = function () {
        var wrap = root.querySelector('.docx-wrapper');
        if (!wrap) { return; }
        wrap.style.zoom = '';
        var widest = 0;
        wrap.querySelectorAll('section.docx').forEach(function (s) { widest = Math.max(widest, s.offsetWidth); });
        var room = root.clientWidth - 24;
        wrap.style.zoom = widest > room && widest > 0 ? String(Math.max(0.3, room / widest)) : '';
    };

    // ---------------------------------------------------------------- PDF: each page drawn as it comes near
    var pdf = function (buffer) {
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'about:blank'; // never used: the worker is loaded in the page (pdfjsWorker)
        return pdfjsLib.getDocument({ data: new Uint8Array(buffer), isEvalSupported: false, enableXfa: false, disableAutoFetch: true, disableStream: true, useSystemFonts: true }).promise.then(function (doc) {
            return doc.getPage(1).then(function (first) {
                root.textContent = '';
                var pages = el('div', 'rpos-pages');
                root.appendChild(pages);
                var count = Math.min(doc.numPages, conf.pages);
                if (doc.numPages > conf.pages) { cap('pages', conf.pages); }
                var base = first.getViewport({ scale: 1 });
                var width = function () { return Math.min(root.clientWidth - 24, 1100); };
                var draw = function (box) {
                    if (box.getAttribute('data-drawn')) { return; }
                    box.setAttribute('data-drawn', '1');
                    doc.getPage(Number(box.getAttribute('data-page'))).then(function (page) {
                        var one = page.getViewport({ scale: 1 });
                        var scale = width() / one.width;
                        var ratio = Math.min(window.devicePixelRatio || 1, 2);
                        var view = page.getViewport({ scale: scale * ratio });
                        var canvas = el('canvas');
                        canvas.width = Math.floor(view.width);
                        canvas.height = Math.floor(view.height);
                        box.style.width = Math.floor(view.width / ratio) + 'px';
                        box.style.height = Math.floor(view.height / ratio) + 'px';
                        box.appendChild(canvas);
                        return page.render({ canvasContext: canvas.getContext('2d'), viewport: view }).promise;
                    }).catch(function () { box.appendChild(el('p', 'rpos-note is-error', label('failed'))); });
                };
                var near = 'IntersectionObserver' in window ? new IntersectionObserver(function (seen) {
                    seen.forEach(function (s) { if (s.isIntersecting) { near.unobserve(s.target); draw(s.target); } });
                }, { rootMargin: '800px 0px' }) : null;
                for (var i = 1; i <= count; i++) {
                    var box = el('div', 'rpos-page');
                    box.setAttribute('data-page', String(i));
                    box.style.width = Math.floor(width()) + 'px';
                    box.style.height = Math.floor(width() * base.height / base.width) + 'px';
                    pages.appendChild(box);
                    if (near) { near.observe(box); } else if (i <= 3) { draw(box); }
                }
            });
        });
    };

    var draw = {
        docx: function (buffer) {
            root.textContent = '';
            var narrow = root.clientWidth < 640;
            root.classList.toggle('is-narrow', narrow);
            return docx.renderAsync(buffer, root, null, {
                className: 'docx', inWrapper: true, breakPages: !narrow, ignoreWidth: narrow, ignoreHeight: narrow, ignoreLastRenderedPageBreak: true,
                trimXmlDeclaration: true, useBase64URL: true, renderChanges: false, renderComments: false, experimental: false,
            }).then(function () {
                if (narrow) { return; }
                fitDocx();
                window.addEventListener('resize', fitDocx);
            });
        },
        xlsx: function (buffer) {
            sheets(XLSX.read(new Uint8Array(buffer), { type: 'array', dense: true, sheetRows: conf.rows + 1, cellFormula: false, cellHTML: false, cellStyles: false }));
        },
        csv: function (buffer) {
            sheets(XLSX.read(text(buffer), { type: 'string', raw: true, dense: true, sheetRows: conf.rows + 1 }));
        },
        pdf: pdf,
        md: function (buffer) {
            // a picture's address that is not in the file itself goes while the page is still inert: nothing is asked for
            DOMPurify.addHook('afterSanitizeAttributes', function (node) {
                if (node.tagName === 'IMG' && !/^(data|blob):/i.test(node.getAttribute('src') || '')) { node.removeAttribute('src'); node.removeAttribute('srcset'); }
            });
            var paper = el('article', 'rpos-paper');
            paper.innerHTML = DOMPurify.sanitize(marked.parse(text(buffer), { gfm: true, breaks: true, async: false }), {
                USE_PROFILES: { html: true }, FORBID_TAGS: ['style', 'form', 'input', 'button', 'textarea', 'select'], FORBID_ATTR: ['style'],
            });
            paper.querySelectorAll('img').forEach(function (img) {
                if (img.getAttribute('src')) { return; }
                img.replaceWith(document.createTextNode(img.getAttribute('alt') ? '[' + img.getAttribute('alt') + ']' : ''));
            });
            root.textContent = '';
            root.appendChild(paper);
        },
        txt: function (buffer) {
            var t = text(buffer);
            root.textContent = '';
            if (!t.trim()) { say('empty'); return; }
            root.appendChild(el('pre', 'rpos-paper', t));
        },
    };

    // a document's links show where they go, and go nowhere (its own #anchors still move within it)
    var tame = function () {
        root.querySelectorAll('a[href]').forEach(function (a) {
            var href = a.getAttribute('href') || '';
            if (href.charAt(0) === '#') { return; }
            a.title = href;
            a.removeAttribute('href');
            a.classList.add('rpos-link');
        });
    };
    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a');
        if (a && (a.getAttribute('href') || '').charAt(0) !== '#') { e.preventDefault(); }
    }, true);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { parent.postMessage({ rpos: 'preview-esc', token: token }, '*'); }
    });

    window.addEventListener('message', function (e) {
        var d = e.data;
        if (e.source !== parent || done || !d || d.rpos !== 'preview-file' || d.token !== token) { return; }
        done = true;
        if (d.error || !(d.buffer instanceof ArrayBuffer) || !draw[conf.kind]) { say('failed', 'is-error'); return; }
        if (!d.buffer.byteLength) { say('empty'); return; }
        Promise.resolve().then(function () { return draw[conf.kind](d.buffer); }).then(tame, function (err) {
            if (window.console) { console.error(err); }
            say('failed', 'is-error');
        });
    });

    say('loading', 'is-loading');
    parent.postMessage({ rpos: 'preview-ready', token: token }, '*');
}());
