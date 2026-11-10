/*
 * Upload DR (#196, modules/receiving_drafts): the lines step reads each page's photo on this phone or PC with the DR
 * reader of Supplier papers (public/js/lib/ocr/rpos-ocr.min.js, PaddleOCR in the browser: the photo never leaves the
 * device again, only its text goes to the shop), sends the lines to the shop's DR parser (receiving_drafts/read) and
 * leaves the text in the page's box to correct. Also: a confirm before a button that removes or keeps a DR for good,
 * a busy word on an upload, "other branches" following "this branch" on a line, and Enter in the item search never
 * submitting the form. Without this script every form still works (the text is typed and read with its button).
 */
(function () {
    if (window.rposDrafts) {
        return;
    }
    window.rposDrafts = true;
    /** What receiving_drafts/read answers to the lines sent: how many it read, the rows it could not, the text */
    interface DraftRead {
        lines: number;
        unread: string[];
        text: string;
        next: string;
    }
    // the reader itself (window.RposOcr) is declared in ts/rpos-papers-ocr.ts
    var loading: Promise<RposOcrReader> | null = null;

    function bundle(src: string) {
        if (window.RposOcr) {
            return Promise.resolve(window.RposOcr);
        }
        if (loading === null) {
            loading = new Promise<RposOcrReader>(function (resolve, reject) {
                var s = document.createElement('script');
                s.src = src;
                s.onload = function () { window.RposOcr ? resolve(window.RposOcr) : reject(new Error('no reader')); };
                s.onerror = function () { loading = null; reject(new Error('no reader')); };
                document.head.appendChild(s);
            });
        }
        return loading;
    }

    // signed out meanwhile: refused, or sent to the sign-in page (modules/guard)
    function signedOut(r: Response) {
        return r.status === 401 || r.status === 403 || (r.redirected && /\/login(?:[/?#]|$)/.test(r.url));
    }

    // the page's photo, as the shop kept it, upright and at most 1600 px on its long side (as the papers' reader)
    function canvasOf(url: string) {
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (signedOut(r)) { throw new Error('expired'); }
            if (!r.ok) { throw new Error('HTTP ' + r.status); }
            return r.blob();
        }).then(function (blob) {
            var draw = function (img: CanvasImageSource, w: number, h: number) {
                var scale = Math.min(1, 1600 / Math.max(w, h));
                var c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(w * scale));
                c.height = Math.max(1, Math.round(h * scale));
                c.getContext('2d')!.drawImage(img, 0, 0, c.width, c.height);
                return c;
            };
            // a feature test (an older browser draws it through an <img>)
            if ((window as Partial<Window>).createImageBitmap) {
                return createImageBitmap(blob).then(function (bmp) { return draw(bmp, bmp.width, bmp.height); });
            }
            return new Promise<HTMLCanvasElement>(function (resolve, reject) {
                var u = URL.createObjectURL(blob);
                var img = new Image();
                img.onload = function () { URL.revokeObjectURL(u); resolve(draw(img, img.naturalWidth, img.naturalHeight)); };
                img.onerror = function () { URL.revokeObjectURL(u); reject(new Error('not a picture')); };
                img.src = u;
            });
        });
    }

    function say(el: HTMLElement | null, text: string, kind: string) {
        if (!el) { return; }
        el.hidden = text === '';
        el.textContent = text;
        el.className = 'rpos-drafts-ocr' + (kind ? ' is-' + kind : '');
    }

    // one page read: the photo -> its lines -> the shop's parser; resolves with how many lines it found
    function readPage(box: HTMLElement, page: HTMLElement) {
        var status = page.querySelector<HTMLElement>('[data-rpos-drafts-status]');
        var text = page.querySelector<HTMLTextAreaElement>('[data-rpos-drafts-text]');
        var button = page.querySelector<HTMLButtonElement>('[data-rpos-drafts-read]');
        if (!navigator.onLine) {
            say(status, box.dataset.offline!, 'none');
            return Promise.resolve(0);
        }
        if (button) { button.disabled = true; }
        say(status, window.RposOcr ? box.dataset.reading! : box.dataset.first!, 'busy');
        return bundle(box.dataset.bundle!)
            .then(function (ocr) { return canvasOf(page.dataset.src!).then(function (canvas) { return ocr.read(canvas, box.dataset.base!); }); })
            .then(function (result) {
                if (!result.lines.length) { throw new Error('nothing read'); }
                if (text) { text.value = result.lines.join('\n'); }
                say(status, box.dataset.sending!, 'busy');
                var body = new FormData();
                body.append('page', page.dataset.rposDraftsPage!);
                result.lines.slice(0, 400).forEach(function (line) { body.append('lines[]', line); });
                // where each word sits, when the reader gives it: the shop puts a slanted row back together
                if (result.boxes && result.boxes.length) {
                    body.append('boxes', JSON.stringify(result.boxes.slice(0, 400).map(function (line) {
                        return line.slice(0, 60).map(function (b) {
                            var r = b.box || {};
                            return [String(b.text || ''), Math.round(r.x || 0), Math.round(r.y || 0), Math.round(r.width || 0), Math.round(r.height || 0)];
                        });
                    })));
                }
                var token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
                return fetch(box.dataset.read!, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-CSRF-Token': token ? token.content : '' } })
                    .then(function (r) {
                        if (signedOut(r)) { throw new Error('expired'); }
                        if (!r.ok) { throw new Error('HTTP ' + r.status); }
                        return r.json();
                    });
            })
            .then(function (read: DraftRead) {
                // the text as the shop read it (the rows put back together), to correct and read again
                if (text && typeof read.text === 'string' && read.text !== '') { text.value = read.text; }
                // (replace() takes the counts as their text)
                var words = read.lines > 0 ? box.dataset.done!.replace('%1', read.lines as unknown as string) : box.dataset.none!;
                if (read.unread && read.unread.length) { words += ' ' + box.dataset.unread!.replace('%1', read.unread.length as unknown as string); }
                say(status, words, read.lines > 0 ? 'done' : 'none');
                return read.lines;
            })
            .catch(function (e: Error) {
                say(status, e && e.message === 'expired' ? box.dataset.expired! : box.dataset.failed!, 'none');
                return 0;
            })
            .then(function (n) {
                if (button) { button.disabled = false; }
                return n;
            });
    }

    document.addEventListener('click', function (e) {
        var one = (e.target as Element).closest && (e.target as Element).closest('[data-rpos-drafts-read]');
        var all = (e.target as Element).closest && (e.target as Element).closest<HTMLButtonElement>('[data-rpos-drafts-read-all]');
        var box = document.querySelector<HTMLElement>('[data-rpos-drafts-ocr]');
        if ((!one && !all) || !box) {
            return;
        }
        e.preventDefault();
        if (one) {
            readPage(box, one.closest<HTMLElement>('[data-rpos-drafts-page]')!).then(function (n) {
                if (n > 0) { var next = document.querySelector<HTMLElement>('[data-rpos-drafts-next]'); if (next) { next.focus(); } }
            });
            return;
        }
        // every page with a photo, one after another (an old PC reads one at a time), then on to the check
        all!.disabled = true;
        var pages: HTMLElement[] = Array.prototype.slice.call(box.querySelectorAll('[data-rpos-drafts-page][data-src]'));
        var total = 0;
        pages.reduce(function (p, page) { return p.then(function () { return readPage(box!, page).then(function (n) { total += n; }); }); }, Promise.resolve())
            .then(function () {
                all!.disabled = false;
                if (total > 0) { window.location.href = box!.dataset.next!; }
            });
    });

    // a removal, or a DR kept for good: asked first
    document.addEventListener('submit', function (e) {
        var submitter = e.submitter;
        var ask = (submitter && submitter.dataset && submitter.dataset.rposDraftsConfirm) || ((e.target as HTMLFormElement).dataset && (e.target as HTMLFormElement).dataset.rposDraftsConfirm);
        if (ask && !window.confirm(ask)) {
            e.preventDefault();
            return;
        }
        var busy = submitter && submitter.dataset && submitter.dataset.rposDraftsBusy;
        if (busy) {
            // (a busy word is on a submit button only)
            submitter!.dataset.rposDraftsWords = submitter!.textContent!;
            submitter!.lastChild!.textContent = busy;
            setTimeout(function () { (submitter as HTMLButtonElement).disabled = true; }, 0);
        }
    }, true);

    // this branch's quantity typed: the other branches get the rest of the DR's
    document.addEventListener('input', function (e) {
        if (!(e.target as HTMLInputElement).matches || !(e.target as HTMLInputElement).matches('[data-rpos-drafts-here]')) {
            return;
        }
        var line = (e.target as HTMLInputElement).closest<HTMLElement>('[data-rpos-drafts-line]');
        var other = line && line.querySelector<HTMLInputElement>('[data-rpos-drafts-other]');
        var all = line ? parseInt(line.dataset.drQty!, 10) : NaN;
        var here = parseFloat((e.target as HTMLInputElement).value);
        if (other && !isNaN(all) && !isNaN(here) && here >= 0 && here * 1000 <= all) {
            var rest = Math.round(all - here * 1000) / 1000;
            other.value = String(rest);
        }
    });

    // Enter in the item search looks it up, never submits the lines
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.target as Element).matches && (e.target as Element).matches('[data-rpos-drafts-term]')) {
            e.preventDefault();
            if (window.htmx) { window.htmx.trigger(e.target!, 'search'); }
        }
    });

    // offline: said at once on the lines step (the photos are kept; read them back online, or type the lines)
    function offline() {
        var el = document.querySelector<HTMLElement>('[data-rpos-drafts-offline]');
        if (el) { el.hidden = navigator.onLine; }
    }
    window.addEventListener('online', offline);
    window.addEventListener('offline', offline);
    // now and on every page swapped in (#222, public/js/rpos-boost.js; a page without it: once, at load)
    (window.rposPage || function (fn) { if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { fn(document); }); } else { fn(document); } })(offline);
}());
