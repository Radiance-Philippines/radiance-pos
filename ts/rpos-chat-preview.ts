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
 * Print (owner, 2026-10-27: "allow print."): once drawn it tells the chat, whose Print button (or Ctrl+P) asks for it;
 * the frame prints its own document (every PDF page drawn first), with the page's styles for paper (preview.php).
 */
// The frame's libraries (VENDOR.md, "The chat's document preview"), only the ones of the file's kind loaded: the calls
// made here, at the vendored versions (they ship no types for them).
/** SheetJS 0.20.3 (xlsx.mini.min.js) */
declare var XLSX: {
    read(data: Uint8Array | string, opts: { type: 'array' | 'string'; raw?: boolean; dense: boolean; sheetRows: number; cellFormula?: boolean; cellHTML?: boolean; cellStyles?: boolean }): XlsxBook;
    utils: {
        /** header: 1 and raw: false: each row as an array of the cells' text as the file shows it (defval for a blank) */
        sheet_to_json(sheet: XlsxSheet, opts: { header: 1; raw: false; defval: string; blankrows: boolean }): string[][];
        /** 0 → "A" */
        encode_col(col: number): string;
    };
};
interface XlsxBook {
    SheetNames: string[];
    Sheets: Record<string, XlsxSheet>;
    /** the workbook's own settings: each sheet's, in SheetNames' order (Hidden: 1 hidden, 2 very hidden) */
    Workbook?: { Sheets?: { Hidden?: number }[] };
}
/** A sheet: only handed back to SheetJS */
interface XlsxSheet {
    [cell: string]: unknown;
}
/** docx-preview 0.4.1 (with JSZip 3.10.2) */
declare var docx: {
    renderAsync(data: ArrayBuffer, bodyContainer: HTMLElement, styleContainer: HTMLElement | null, options: {
        className: string; inWrapper: boolean; breakPages: boolean; ignoreWidth: boolean; ignoreHeight: boolean;
        ignoreLastRenderedPageBreak: boolean; trimXmlDeclaration: boolean; useBase64URL: boolean; renderChanges: boolean;
        renderComments: boolean; experimental: boolean;
    }): Promise<unknown>;
};
/** PDF.js 3.11.174 (legacy/build/pdf.min.js) */
declare var pdfjsLib: {
    GlobalWorkerOptions: { workerSrc: string };
    getDocument(src: { data: Uint8Array; isEvalSupported: boolean; enableXfa: boolean; disableAutoFetch: boolean; disableStream: boolean; useSystemFonts: boolean }): { promise: Promise<PdfDocument> };
};
interface PdfDocument {
    numPages: number;
    /** pages count from 1 */
    getPage(n: number): Promise<PdfPage>;
}
interface PdfPage {
    getViewport(opts: { scale: number }): PdfViewport;
    render(opts: { canvasContext: CanvasRenderingContext2D; viewport: PdfViewport }): { promise: Promise<void> };
}
interface PdfViewport {
    width: number;
    height: number;
}
/** marked 18.1.2 (lib/marked.umd.js) */
declare var marked: {
    parse(src: string, opts: { gfm: boolean; breaks: boolean; async: false }): string;
};
/** DOMPurify 3.4.17 */
declare var DOMPurify: {
    addHook(hook: 'afterSanitizeAttributes', cb: (node: Element) => void): void;
    sanitize(html: string, cfg: { USE_PROFILES: { html: boolean }; FORBID_TAGS: string[]; FORBID_ATTR: string[] }): string;
};

(function () {
    'use strict';
    type PreviewKind = 'docx' | 'xlsx' | 'csv' | 'pdf' | 'md' | 'txt';
    type PreviewLabel = 'loading' | 'failed' | 'empty' | 'rows' | 'pages';
    /** modules/chat/views/preview.php's settings: the kind of file (Chat_files::PREVIEWS), how much is shown, the words */
    interface PreviewConf {
        kind: PreviewKind;
        rows: number;
        pages: number;
        /** the POS page's origin (the only page that may frame this one): messages go only there and are taken only from there */
        origin: string;
        /** "%1" in rows and pages: the count */
        labels: Record<PreviewLabel, string>;
    }
    /** What the chat (rpos-chat.js) posts here: the file's bytes (error: it could not get them), or Print */
    interface PreviewMessage {
        rpos: 'preview-file' | 'preview-print';
        token: string;
        buffer?: ArrayBuffer;
        error?: boolean;
    }
    /** A PDF page's box: rposDrawn once its drawing has started */
    type PdfBox = HTMLElement & { rposDrawn?: Promise<void> };

    var conf: PreviewConf = JSON.parse(document.getElementById('rpos-preview')!.textContent!);
    var root = document.getElementById('rpos-preview-root')!;
    var token = (location.hash || '').slice(1);
    var done = false;
    var drawn = false;
    // what has to be ready before printing: every PDF page drawn (they are drawn as they come near on the screen)
    var prepare: () => Promise<unknown> = function () { return Promise.resolve(); };

    var label = function (key: PreviewLabel, n?: number) { return String(conf.labels[key] || '').replace('%1', n === undefined ? '' : Number(n).toLocaleString()); };
    var el = function <K extends keyof HTMLElementTagNameMap>(tag: K, cls?: string, text?: string) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = text; }
        return e;
    };
    var say = function (key: PreviewLabel, cls?: string) { root.textContent = ''; root.appendChild(el('p', 'rpos-note ' + (cls || ''), label(key))); };
    var cap = function (key: PreviewLabel, n: number) { root.insertBefore(el('p', 'rpos-cap', label(key, n)), root.firstChild); };
    var text = function (buffer: ArrayBuffer) { return new TextDecoder('utf-8').decode(buffer).replace(/^﻿/, ''); };

    // ---------------------------------------------------------------- spreadsheets: a tab per sheet, a table each
    var sheets = function (book: XlsxBook) {
        var names = book.SheetNames.filter(function (n, i) {
            var meta = book.Workbook && book.Workbook.Sheets && book.Workbook.Sheets[i];
            return !(meta && meta.Hidden);
        });
        root.textContent = '';
        if (!names.length) { say('empty'); return; }
        var tabs = el('div', 'rpos-tabs');
        tabs.setAttribute('role', 'tablist');
        var box = el('div');
        var show = function (name: string) {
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
        var wrap = root.querySelector<HTMLElement>('.docx-wrapper');
        if (!wrap) { return; }
        wrap.style.zoom = '';
        var widest = 0;
        wrap.querySelectorAll<HTMLElement>('section.docx').forEach(function (s) { widest = Math.max(widest, s.offsetWidth); });
        var room = root.clientWidth - 24;
        wrap.style.zoom = widest > room && widest > 0 ? String(Math.max(0.3, room / widest)) : '';
    };

    // ---------------------------------------------------------------- PDF: each page drawn as it comes near
    var pdf = function (buffer: ArrayBuffer) {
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
                var draw = function (box: PdfBox) {
                    if (box.rposDrawn) { return box.rposDrawn; }
                    box.setAttribute('data-drawn', '1');
                    box.rposDrawn = doc.getPage(Number(box.getAttribute('data-page'))).then(function (page) {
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
                        return page.render({ canvasContext: canvas.getContext('2d')!, viewport: view }).promise;
                    }).catch(function () { box.appendChild(el('p', 'rpos-note is-error', label('failed'))); });

                    return box.rposDrawn;
                };
                prepare = function () { return Promise.all(Array.prototype.map.call(pages.children, draw)); };
                var near: IntersectionObserver | null = 'IntersectionObserver' in window ? new IntersectionObserver(function (seen) {
                    seen.forEach(function (s) { if (s.isIntersecting) { near!.unobserve(s.target); void draw(s.target as PdfBox); } });
                }, { rootMargin: '800px 0px' }) : null;
                for (var i = 1; i <= count; i++) {
                    var box = el('div', 'rpos-page');
                    box.setAttribute('data-page', String(i));
                    box.style.width = Math.floor(width()) + 'px';
                    box.style.height = Math.floor(width() * base.height / base.width) + 'px';
                    pages.appendChild(box);
                    if (near) { near.observe(box); } else if (i <= 3) { void draw(box); }
                }
            });
        });
    };

    var draw: Record<PreviewKind, (buffer: ArrayBuffer) => Promise<void> | void> = {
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
        root.querySelectorAll<HTMLAnchorElement>('a[href]').forEach(function (a) {
            var href = a.getAttribute('href') || '';
            if (href.charAt(0) === '#') { return; }
            a.title = href;
            a.removeAttribute('href');
            a.classList.add('rpos-link');
        });
    };
    document.addEventListener('click', function (e) {
        var a = (e.target as Element).closest && (e.target as Element).closest('a');
        if (a && (a.getAttribute('href') || '').charAt(0) !== '#') { e.preventDefault(); }
    }, true);
    var printing = false;
    var printNow = function () {
        if (!drawn || printing) { return; }
        printing = true;
        void prepare().then(function () { window.print(); }, function () { window.print(); }).then(function () { printing = false; });
    };
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { parent.postMessage({ rpos: 'preview-esc', token: token }, conf.origin); }
        if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key).toLowerCase() === 'p') { e.preventDefault(); printNow(); }
    });

    window.addEventListener('message', function (e) {
        var d: PreviewMessage | null = e.data;
        if (e.source !== parent || e.origin !== conf.origin || !d || d.token !== token) { return; }
        if (d.rpos === 'preview-print') { printNow(); return; }
        if (done || d.rpos !== 'preview-file') { return; }
        done = true;
        if (d.error || !(d.buffer instanceof ArrayBuffer) || !draw[conf.kind]) { say('failed', 'is-error'); return; }
        if (!d.buffer.byteLength) { say('empty'); return; }
        Promise.resolve().then(function () { return draw[conf.kind](d!.buffer!); }).then(function () {
            tame();
            drawn = true;
            parent.postMessage({ rpos: 'preview-drawn', token: token }, conf.origin);
        }, function (err: unknown) {
            if (window.console) { console.error(err); }
            say('failed', 'is-error');
        });
    });

    say('loading', 'is-loading');
    parent.postMessage({ rpos: 'preview-ready', token: token }, conf.origin);
}());
