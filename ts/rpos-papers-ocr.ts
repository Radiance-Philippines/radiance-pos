/*
 * The DR reader in the supplier paper form (#144; owner, 2026-10-28: "scanning it will run a ocr model from china
 * most leightweight. with limitation.", dialog: in the browser, pre-fill + DR photos only). When a DR / invoice photo
 * is chosen, PaddleOCR's PP-OCRv6 tiny reads it on this device (public/js/lib/ocr/rpos-ocr.min.js, its models from
 * the site's /rpos-ocr/; the first time about 18 MB, then from the browser's cache), the shop reads the lines
 * (supplier_papers/read: core/Papers::read_dr), and the DR number, date, total and supplier are filled in where the
 * owner has not typed yet, marked to be checked. Nothing is saved until Save; a PDF, a statement or a photo that
 * does not read leaves the form as it is.
 */
// The DR reader's bundle (public/js/lib/ocr/rpos-ocr.min.js, built from tools/ocr/entry.mjs) sets window.RposOcr once it
// has loaded; this file and ts/rpos-drafts.ts load it. Declared: only what the two of them use of it.
declare global {
    /** What the reader made of a photo (it also gives text and confidence: not used) */
    interface RposOcrResult {
        /** the lines' text, top to bottom */
        lines: string[];
        /** each line's words, with where each sits on the canvas */
        boxes: { text: string; box: { x: number; y: number; width: number; height: number } }[][];
    }
    interface RposOcrReader {
        /** base: where its models and runtime are served (the site's /rpos-ocr/<version>/) */
        read: (canvas: HTMLCanvasElement, base: string) => Promise<RposOcrResult>;
    }
    interface Window {
        RposOcr?: RposOcrReader;
    }
}
(function () {
    if (window.rposPapersOcr) {
        return;
    }
    window.rposPapersOcr = true;
    /** What supplier_papers/read answers (core/Papers::read_dr): '' / 0 where nothing was read */
    interface PaperRead {
        reference: string;
        date: string;
        total: string;
        supplier_id: number;
    }
    var loading: Promise<RposOcrReader> | null = null;
    var turn = 0;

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

    // the photo upright and at most 1600 px on its long side: enough for a DR's print, light for an old PC
    function canvasOf(file: File) {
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
            return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) { return draw(bmp, bmp.width, bmp.height); });
        }
        return new Promise<HTMLCanvasElement>(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () { URL.revokeObjectURL(url); resolve(draw(img, img.naturalWidth, img.naturalHeight)); };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('not a picture')); };
            img.src = url;
        });
    }

    function say(status: HTMLElement, text: string, kind: string) {
        status.hidden = text === '';
        status.textContent = text;
        status.className = 'rpos-papers-ocr' + (kind ? ' is-' + kind : '');
    }

    function fill(form: HTMLFormElement, read: PaperRead, status: HTMLElement) {
        var filled: string[] = [];
        var field = function <T extends Element = HTMLInputElement>(name: string) { return form.querySelector<T>('[name="' + name + '"]'); };
        var mark = function (el: Element, label: string) { el.classList.add('is-ocr'); filled.push(label); };
        var ref = field('reference');
        if (ref && read.reference && ref.value.trim() === '') { ref.value = read.reference; mark(ref, status.dataset.fieldReference!); }
        var date = field('paper_date');
        // the date the form starts with (today) is not the owner's own
        if (date && read.date && (date.value === '' || date.value === date.defaultValue)) { date.value = read.date; mark(date, status.dataset.fieldDate!); }
        var total = field('total');
        if (total && read.total && total.value.trim() === '') { total.value = read.total; mark(total, status.dataset.fieldTotal!); }
        var supplier = field<HTMLSelectElement>('supplier_id');
        if (supplier && read.supplier_id && supplier.value === '0' && supplier.querySelector('option[value="' + read.supplier_id + '"]')) {
            supplier.value = String(read.supplier_id);
            mark(supplier, status.dataset.fieldSupplier!);
        }
        return filled;
    }

    document.addEventListener('change', function (e) {
        var input = e.target as HTMLInputElement | null;
        if (!input || input.name !== 'paper_file' || !input.closest) {
            return;
        }
        var form = input.closest<HTMLFormElement>('#rpos_papers_form');
        var status = form && form.querySelector<HTMLElement>('[data-rpos-papers-ocr]');
        if (!status) {
            return;
        }
        var mine = ++turn;
        var file = input.files && input.files[0];
        var kind = (form!.querySelector<HTMLInputElement>('[data-rpos-papers-kind]:checked') || {} as { value?: string }).value;
        // a DR's photo only (owner's ruling): a PDF, a spreadsheet or a statement is typed in
        if (!file || kind !== 'dr' || !/^image\/(jpeg|png|webp)$/.test(file.type)) {
            say(status, '', '');
            return;
        }
        say(status, window.RposOcr ? status.dataset.reading! : status.dataset.first!, 'busy');
        bundle(status.dataset.src!)
            .then(function (ocr) { return canvasOf(file!).then(function (canvas) { return ocr.read(canvas, status!.dataset.base!); }); })
            .then(function (result) {
                if (mine !== turn) { return null; }
                if (!result.lines.length) { throw new Error('nothing read'); }
                var body = new FormData();
                result.lines.slice(0, 200).forEach(function (line) { body.append('lines[]', line); });
                var token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
                return fetch(status!.dataset.read!, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-CSRF-Token': token ? token.content : '' } })
                    .then(function (r) { if (!r.ok) { throw new Error('HTTP ' + r.status); } return r.json(); });
            })
            .then(function (read: PaperRead | null) {
                if (read === null || mine !== turn) { return; }
                var filled = fill(form!, read, status!);
                say(status!, filled.length ? status!.dataset.done!.replace('%1', filled.join(', ')) : status!.dataset.none!, filled.length ? 'done' : 'none');
            })
            .catch(function () {
                if (mine === turn) { say(status!, status!.dataset.failed!, 'none'); }
            });
    });
    // a field the owner changes is theirs: its mark goes
    document.addEventListener('input', function (e) {
        if (e.target && (e.target as Element).classList && (e.target as Element).classList.contains('is-ocr')) { (e.target as Element).classList.remove('is-ocr'); }
    });
}());
