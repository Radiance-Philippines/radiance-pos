/*
 * ESC/POS receipts (#383): the REFERENCE encoder, and the reader that turns the receipt on the page into its blocks.
 *
 * encode(blocks, {paper, cut, logo}) -> Uint8Array is PURE and deterministic: the same blocks and options give the same
 * bytes anywhere. The Rust core (radiance-pos-apps#36) ports it byte for byte, so every rule is written in
 * docs/PRINTERS.md, and tests/escpos/ pins the bytes for every p310 receipt (tools/escpos-vectors.mjs).
 * readFeed(element) is the DOM twin of radiance-pos-apps' core/tests/vectors/gen_p310.php (own, inherit, runs, rule,
 * cell_of, walk): the page's .radiance-printer-feed read into the same blocks (tools/escpos-reader-check.mjs proves it).
 * Both are sent by ts/rpos-printer.ts. No other file is needed to use them: window.RposEscpos.
 *
 * Blocks (what gen_p310.php defines): ["L", cell] a line; ["R", table, [cell...], id] a table row (consecutive rows of
 * one table index make one table); ["G", file] the logo; ["B", text, height, modules, bars] the barcode (bars: start,
 * width pairs in modules); ["V", [cell...]] a voided sale's mark. cell: [runs, span, align, size, above, below, id],
 * runs: [[text, bold], ...].
 */
(function () {
    'use strict';

    type Run = RposRun;
    type Cell = RposCell;
    type Block = RposBlock;
    type Bitmap = RposBitmap;
    type Options = RposEscposOptions;
    /** One character on the paper: its CP437 byte and whether it is bold */
    interface Ch { c: number; b: boolean }

    if (window.RposEscpos) { return; }

    var SPACE = 0x20, LF = 0x0a;
    /** A table whose first column would be narrower than this stacks its first cell above the rest (docs/PRINTERS.md) */
    var MIN_FIRST = 10;
    var BAR_HEIGHT_MAX = 80;

    // CP437 0x80..0xFF as Unicode, in byte order
    var CP437_HIGH = 'ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■ ';
    var CP437: Record<number, number> = {};
    Array.from(CP437_HIGH).forEach(function (ch, i) {
        // U+00A0 (the table's last slot) is a space everywhere in this encoder, so it is not mapped here
        if (i < 127) { CP437[ch.codePointAt(0)!] = 0x80 + i; }
    });
    var PUNCTUATION: Record<number, number> = {
        0x20b1: 0x50, // ₱ -> P
        0x2022: 0x2a, // • (a masked number's dots) -> *
        0x2010: 0x2d, 0x2011: 0x2d, 0x2012: 0x2d, 0x2013: 0x2d, 0x2014: 0x2d, 0x2015: 0x2d, 0x2212: 0x2d, // dashes, minus -> -
        0x2018: 0x27, 0x2019: 0x27, 0x201a: 0x27, 0x2032: 0x27, // single curly quotes -> '
        0x201c: 0x22, 0x201d: 0x22, 0x201e: 0x22, 0x2033: 0x22 // double curly quotes -> "
    };

    /** One code point's byte: ASCII as it is; tab and U+00A0 a space; a few signs by hand; CP437's own letters; else ? */
    var byteOf = function (cp: number): number {
        if (cp === 0x0a) { return LF; }
        if (cp === 0x09 || cp === 0xa0) { return SPACE; }
        if (cp >= 0x20 && cp <= 0x7e) { return cp; }
        if (PUNCTUATION[cp] !== undefined) { return PUNCTUATION[cp]; }
        if (CP437[cp] !== undefined) { return CP437[cp]; }
        return 0x3f;
    };

    /** The runs as characters: NFC first, then each code point to its byte (U+000A stays a line break) */
    var chars = function (runs: Run[]): Ch[] {
        var out: Ch[] = [];
        runs.forEach(function (run) {
            var bold = !!run[1];
            Array.from(run[0].normalize('NFC')).forEach(function (ch) { out.push({ c: byteOf(ch.codePointAt(0)!), b: bold }); });
        });
        return out;
    };

    var plain = function (text: string): Ch[] { return chars([[text, 0]]); };
    var spaces = function (n: number): Ch[] {
        var out: Ch[] = [];
        for (var i = 0; i < n; i++) { out.push({ c: SPACE, b: false }); }
        return out;
    };
    var trimEnd = function (line: Ch[]): Ch[] {
        var n = line.length;
        while (n > 0 && line[n - 1].c === SPACE) { n--; }
        return line.slice(0, n);
    };

    /**
     * Word wrap at `width`: a line break (U+000A) ends a paragraph; a paragraph is cut at single spaces into words
     * (empty words keep double spaces); a word goes on the line while it fits after one space, else it starts the next;
     * a word longer than the width is cut every `width` characters. Trailing spaces of every line are dropped.
     */
    var wrap = function (text: Ch[], width: number): Ch[][] {
        var w = Math.max(1, width);
        var lines: Ch[][] = [];
        var paragraph: Ch[][] = [[]];
        text.forEach(function (ch) {
            if (ch.c === LF) { paragraph.push([]); } else { paragraph[paragraph.length - 1].push(ch); }
        });
        // the paragraphs, one after the other (a Ch[] per paragraph)
        paragraph.forEach(function (para) {
            var words: Ch[][] = [[]];
            para.forEach(function (ch) {
                if (ch.c === SPACE) { words.push([]); } else { words[words.length - 1].push(ch); }
            });
            var line: Ch[] | null = null;
            words.forEach(function (word) {
                if (word.length > w) {
                    if (line !== null && line.length > 0) { lines.push(line); }
                    var at = 0;
                    while (word.length - at > w) { lines.push(word.slice(at, at + w)); at += w; }
                    line = word.slice(at);
                } else if (line === null) {
                    line = word.slice();
                } else if (line.length + 1 + word.length <= w) {
                    line = line.concat(spaces(1), word);
                } else {
                    lines.push(line);
                    line = word.slice();
                }
            });
            lines.push(line === null ? [] : line);
        });
        return lines.map(trimEnd);
    };

    /** A line placed in `width` characters: left (as it is), centre (floor of half the room before it), right */
    var place = function (line: Ch[], width: number, align: string): Ch[] {
        var room = Math.max(0, width - line.length);
        if (align === 'r') { return spaces(room).concat(line); }
        if (align === 'c') { return spaces(Math.floor(room / 2)).concat(line); }
        return line;
    };

    var ruleLine = function (kind: string, width: number): Ch[] {
        if (kind === 'dashed') {
            var out: Ch[] = [];
            for (var i = 0; i < width; i++) { out.push({ c: i % 2 === 0 ? 0x2d : SPACE, b: false }); }
            return trimEnd(out);
        }
        var s: Ch[] = [];
        for (var j = 0; j < width; j++) { s.push({ c: kind === '=' ? 0x3d : 0x2d, b: false }); }
        return s;
    };

    var encode = function (blocks: Block[], options: Options): Uint8Array {
        var W = options.paper === 80 ? 48 : 32;
        var DOTS = options.paper === 80 ? 576 : 384;
        var out: number[] = [];
        var lastRule = '';
        var put = function (...bytes: number[]) { bytes.forEach(function (b) { out.push(b); }); };

        // one printed line: bold switched on and off along it; size 2 is double width and height (GS ! 0x11)
        var emit = function (line: Ch[], double: boolean) {
            var bold = false;
            line.forEach(function (ch) {
                if (ch.b !== bold) { put(0x1b, 0x45, ch.b ? 1 : 0); bold = ch.b; }
                out.push(ch.c);
            });
            if (bold) { put(0x1b, 0x45, 0); }
            put(LF);
            if (double) { put(0x1d, 0x21, 0x00); }
        };
        var normal = function (line: Ch[]) { lastRule = ''; emit(line, false); };
        // a rule line ("solid", "thin", "dashed", or "=" for the void mark); not twice in a row
        var rule = function (kind: string) {
            if (kind === lastRule) { return; }
            emit(ruleLine(kind, W), false);
            lastRule = kind;
        };

        // a wrapped cell as printed lines at its size; double size has half the room and its own GS ! pair
        var cellLines = function (cell: Cell, align: string): void {
            var double = cell[3] >= 150;
            var width = double ? Math.floor(W / 2) : W;
            var lines = wrap(chars(cell[0]), width).map(function (l) { return place(l, width, align); });
            lines.forEach(function (l) {
                lastRule = '';
                if (double) { put(0x1d, 0x21, 0x11); }
                emit(trimEnd(l), double);
            });
        };

        // GS v 0 raster, full paper width: `rows` are arrays of dot rows packed to DOTS / 8 bytes
        var raster = function (rows: Uint8Array[]) {
            var bytes = DOTS / 8;
            put(0x1d, 0x76, 0x30, 0x00, bytes & 255, bytes >> 8, rows.length & 255, rows.length >> 8);
            rows.forEach(function (row) { for (var i = 0; i < row.length; i++) { out.push(row[i]); } });
            lastRule = '';
        };

        var barcode = function (block: ['B', string, number, number, number[]]) {
            var modules = block[3], bars = block[4];
            var scale = modules * 2 <= DOTS ? 2 : 1;
            var width = Math.min(DOTS, modules * scale);
            var left = Math.floor((DOTS - width) / 2);
            var height = Math.max(1, Math.min(block[2], BAR_HEIGHT_MAX));
            var row = new Uint8Array(DOTS / 8);
            for (var i = 0; i + 1 < bars.length; i += 2) {
                for (var x = bars[i] * scale; x < (bars[i] + bars[i + 1]) * scale && x < width; x++) {
                    var dot = left + x;
                    row[dot >> 3] |= 0x80 >> (dot & 7);
                }
            }
            var rows: Uint8Array[] = [];
            for (var y = 0; y < height; y++) { rows.push(row); }
            raster(rows);
            if (block[1] !== '') { normal(place(trimEnd(wrap(plain(block[1]), W)[0] || []), W, 'c')); }
        };

        var logo = function (bitmap: Bitmap) {
            var stride = Math.ceil(bitmap.width / 8);
            var width = Math.min(bitmap.width, DOTS);
            var left = Math.floor((DOTS - width) / 2);
            var rows: Uint8Array[] = [];
            for (var y = 0; y < bitmap.height; y++) {
                var row = new Uint8Array(DOTS / 8);
                for (var x = 0; x < width; x++) {
                    if (bitmap.data[y * stride + (x >> 3)] & (0x80 >> (x & 7))) {
                        var dot = left + x;
                        row[dot >> 3] |= 0x80 >> (dot & 7);
                    }
                }
                rows.push(row);
            }
            if (rows.length > 0) { raster(rows); }
        };

        // ------------------------------------------------------------- tables
        var firstRule = function (cells: Cell[], at: number): string {
            for (var i = 0; i < cells.length; i++) { if (cells[i][at] !== '') { return cells[i][at] as string; } }
            return '';
        };
        var table = function (rows: Cell[][]) {
            var columns = 0;
            rows.forEach(function (cells) {
                columns = Math.max(columns, cells.reduce(function (n, c) { return n + Math.max(1, c[1]); }, 0));
            });
            var texts = rows.map(function (cells) { return cells.map(function (c) { return chars(c[0]); }); });
            // columns after the first take their longest single-span content (the longest line of a cell)
            var natural: number[] = [];
            for (var c = 0; c < columns; c++) { natural.push(0); }
            rows.forEach(function (cells, r) {
                var start = 0;
                cells.forEach(function (cell, i) {
                    var span = Math.max(1, cell[1]);
                    if (span === 1 && start > 0) {
                        var longest = 0, run = 0;
                        texts[r][i].forEach(function (ch) { if (ch.c === LF) { run = 0; } else { run++; longest = Math.max(longest, run); } });
                        natural[start] = Math.max(natural[start], longest);
                    }
                    start += span;
                });
            });
            var rest = natural.slice(1).reduce(function (n, v) { return n + v; }, 0);
            var first = W - rest - (columns - 1);
            var stacked = columns > 1 && first < MIN_FIRST;
            var widths = natural.slice();
            widths[0] = first;
            if (stacked) {
                // too wide to sit beside a first column: the widest column loses a character until all fit one line
                while (widths.slice(1).reduce(function (n, v) { return n + v; }, 0) + Math.max(0, columns - 2) > W) {
                    var widest = 1;
                    for (var k = 2; k < columns; k++) { if (widths[k] > widths[widest]) { widest = k; } }
                    widths[widest]--;
                }
            }
            var span = function (from: number, count: number): number {
                var n = count - 1;
                for (var i = from; i < from + count && i < columns; i++) { n += widths[i]; }
                return Math.max(1, n);
            };
            // cells side by side from column `from`: `lines` printed lines, a space between neighbours
            var sideBySide = function (cells: Cell[], texts: Ch[][], from: number, firstStart: number, lead: number): Ch[][] {
                var made: Ch[][] = [];
                var start = firstStart;
                var parts: Ch[][][] = [];
                var widthsOf: number[] = [];
                var count = 0;
                cells.forEach(function (cell, i) {
                    var n = Math.max(1, cell[1]);
                    var width = span(start, n);
                    var lines = wrap(texts[i], width);
                    parts.push(lines.map(function (l) { return place(l, width, cell[2]); }));
                    widthsOf.push(width);
                    count = Math.max(count, lines.length);
                    start += n;
                });
                for (var line = 0; line < count; line++) {
                    var row: Ch[] = spaces(lead);
                    parts.forEach(function (lines, i) {
                        var l = lines[line] || [];
                        if (i > 0) { row = row.concat(spaces(1)); }
                        row = row.concat(l, spaces(Math.max(0, widthsOf[i] - l.length)));
                    });
                    made.push(trimEnd(row).slice(0, W));
                }
                return made;
            };
            rows.forEach(function (cells, r) {
                var above = firstRule(cells, 4), below = firstRule(cells, 5);
                if (above !== '') { rule(above); }
                var firstSpan = Math.max(1, cells[0][1]);
                if (stacked && cells.length > 1) {
                    var head = cells[0];
                    var width = W;
                    var others = cells.slice(1);
                    var used = 0;
                    for (var cc = firstSpan; cc < columns; cc++) { used += widths[cc]; }
                    used += Math.max(0, columns - firstSpan - 1);
                    var made = sideBySide(others, texts[r].slice(1), firstSpan, firstSpan, Math.max(0, W - used));
                    // (a first cell with no words, as on an item's price row, prints no line of its own)
                    var headLines = texts[r][0].length > 0 ? wrap(texts[r][0], width) : [];
                    var begin = 0;
                    if (headLines.length === 1 && made.length > 0) {
                        // one line: a first cell that is a single line and ends at least one space before where the
                        // others' first line starts (its first character) shares that line with it
                        var at = 0;
                        while (at < made[0].length && made[0][at].c === SPACE) { at++; }
                        if (at < made[0].length && headLines[0].length + 1 <= at) {
                            normal(headLines[0].concat(spaces(at - headLines[0].length), made[0].slice(at)));
                            begin = 1;
                            headLines = [];
                        }
                    }
                    headLines.forEach(function (l) { normal(trimEnd(place(l, width, head[2]))); });
                    made.slice(begin).forEach(normal);
                } else {
                    sideBySide(cells, texts[r], 0, 0, 0).forEach(normal);
                }
                if (below !== '') { rule(below); }
            });
        };

        // ------------------------------------------------------------- the blocks
        put(0x1b, 0x40, 0x1b, 0x74, 0x00);
        var i = 0;
        while (i < blocks.length) {
            var block = blocks[i];
            if (block[0] === 'R') {
                var rows: Cell[][] = [];
                var index = block[1];
                while (i < blocks.length && blocks[i][0] === 'R' && (blocks[i] as ['R', number, Cell[], string])[1] === index) {
                    rows.push((blocks[i] as ['R', number, Cell[], string])[2]);
                    i++;
                }
                table(rows);
                continue;
            }
            i++;
            if (block[0] === 'L') {
                var cell = block[1];
                if (cell[4] !== '') { rule(cell[4]); }
                // (a line with no words but a rule, as a reading's <hr>, prints only its rules)
                if (cell[0].length > 0 || (cell[4] === '' && cell[5] === '')) { cellLines(cell, cell[2]); }
                if (cell[5] !== '') { rule(cell[5]); }
            } else if (block[0] === 'B') {
                barcode(block);
            } else if (block[0] === 'G') {
                if (options.logo) { logo(options.logo); }
            } else if (block[0] === 'V') {
                rule('=');
                block[1].forEach(function (cell) { cellLines(cell, 'c'); });
                rule('=');
            }
        }
        put(0x1b, 0x64, 0x04);
        if (options.cut) { put(0x1d, 0x56, 0x01); }
        return new Uint8Array(out);
    };

    // ----------------------------------------------------------------- the page's receipt read into blocks
    // (gen_p310.php's own(), inherit(), runs(), inline_chars(), rule(), cell_of() and walk(), on the DOM)

    interface Ctx { align: string; bold: boolean; size: number }
    interface Own { align: string | null; bold: boolean; size: number | null }
    type Pair = [string, boolean];

    /** Reading a document printout (data-rpos-escpos: a BIR reading, a cash count slip) rather than a receipt: its own rules */
    var ext = false;
    var EXT_CENTRE = ['rpos-cashup-slip-head', 'rpos-cashup-slip-verdict', 'rpos-cashup-slip-printed', 'rpos-cashup-slip-signs',
        'rpos-bir-tape-head', 'rpos-bir-tape-title', 'rpos-bir-tape-mark', 'rpos-bir-tape-foot'];
    var EXT_BOLD = ['rpos-cashup-slip-shop', 'rpos-cashup-slip-title', 'rpos-cashup-slip-sub', 'rpos-cashup-slip-deleted',
        'rpos-cashup-slip-shift', 'rpos-cashup-slip-strong', 'rpos-bir-tape-heading', 'rpos-bir-tape-title', 'rpos-bir-tape-mark'];
    var classes = function (e: Element): string[] { return (e.getAttribute('class') || '').split(/\s+/).filter(Boolean); };
    var styleOf = function (e: Element): Record<string, string> {
        var out: Record<string, string> = {};
        (e.getAttribute('style') || '').split(';').forEach(function (decl) {
            var at = decl.indexOf(':');
            if (at >= 0) { out[decl.slice(0, at).trim().toLowerCase()] = decl.slice(at + 1).trim().toLowerCase(); }
        });
        return out;
    };
    var tagOf = function (e: Element): string { return e.localName.toLowerCase(); };

    var own = function (e: Element): Own {
        var tag = tagOf(e), id = e.getAttribute('id') || '', cls = classes(e), style = styleOf(e);
        var align: string | null = null;
        if (tag === 'th') { align = 'l'; }
        if (cls.indexOf('total-value') >= 0 || cls.indexOf('discount') >= 0) { align = 'r'; }
        if (cls.indexOf('rpos-void-mark') >= 0) { align = 'c'; }
        if (id === 'receipt_header' || id === 'sale_return_policy' || id === 'barcode') { align = 'c'; }
        if (style['text-align'] !== undefined) {
            var named: Record<string, string> = { left: 'l', center: 'c', right: 'r' };
            align = named[style['text-align']] || align;
        }
        if (ext) {
            if (EXT_CENTRE.some(function (c) { return cls.indexOf(c) >= 0; })) { align = 'c'; }
            if (style['text-align'] !== undefined) { align = { left: 'l', center: 'c', right: 'r' }[style['text-align']] || align; }
        }
        var extBold = ext && (/^h[1-6]$/.test(tag) || EXT_BOLD.some(function (c) { return cls.indexOf(c) >= 0; }));
        var bold = extBold || (tag === 'th' && !ext) || tag === 'b' || tag === 'strong' || id === 'company_name' || cls.indexOf('discount') >= 0
            || cls.indexOf('rpos-void-mark') >= 0 || cls.indexOf('rpos-void-mark-title') >= 0
            || ['bold', '700', '800', '900'].indexOf(style['font-weight'] || '') >= 0;
        var size: number | null = null;
        if (id === 'company_name') { size = 150; }
        if (cls.indexOf('rpos-void-mark-title') >= 0) { size = 200; }
        var m = /^(\d+)%$/.exec(style['font-size'] || '');
        if (m) { size = parseInt(m[1], 10); }
        return { align: align, bold: bold, size: size };
    };
    var inherit = function (ctx: Ctx, e: Element): Ctx {
        var o = own(e);
        return { align: o.align === null ? ctx.align : o.align, bold: ctx.bold || o.bold, size: o.size === null ? ctx.size : o.size };
    };

    var isSpace = function (c: string): boolean { return c === ' ' || c === '\t' || c === '\r' || c === '\f'; };
    /** (char, bold) pairs as a browser prints them: white space collapsed, none at a line's ends, merged by weight */
    var runsOf = function (pairs: Pair[]): Run[] {
        var out: Pair[] = [];
        var space = true;
        pairs.forEach(function (p) {
            var c = p[0];
            if (c === '\n') {
                if (out.length > 0 && out[out.length - 1][0] === ' ') { out.pop(); }
                out.push([c, p[1]]);
                space = true;
            } else if (isSpace(c)) {
                if (!space) { out.push([' ', p[1]]); space = true; }
            } else {
                out.push([c, p[1]]);
                space = false;
            }
        });
        if (out.length > 0 && out[out.length - 1][0] === ' ') { out.pop(); }
        if (out.length > 0 && out[out.length - 1][0] === '\n') { out.pop(); }
        var merged: Run[] = [];
        out.forEach(function (p) {
            var bold = p[1] ? 1 : 0;
            if (merged.length > 0 && merged[merged.length - 1][1] === bold) { merged[merged.length - 1][0] += p[0]; } else { merged.push([p[0], bold]); }
        });
        return merged;
    };
    var textPairs = function (data: string, bold: boolean): Pair[] {
        return Array.from(data.replace(/\n/g, ' ')).map(function (c): Pair { return [c, bold]; });
    };
    var inlineChars = function (node: Node, bold: boolean): Pair[] {
        var out: Pair[] = [];
        node.childNodes.forEach(function (child) {
            if (child.nodeType === 3) {
                out = out.concat(textPairs((child as Text).data, bold));
            } else if (child.nodeType === 1) {
                var el = child as Element;
                if (tagOf(el) === 'br') {
                    out.push(['\n', bold]);
                } else if (ext && classes(el).indexOf('rpos-cashup-slip-sign-line') >= 0) {
                    // a line to sign on: 24 underscores, its label on the next line
                    out = out.concat(textPairs('________________________', false), [['\n', false] as Pair]);
                } else if (classes(el).indexOf('print_hide') < 0) {
                    out = out.concat(inlineChars(el, bold || own(el).bold));
                }
            }
        });
        return out;
    };
    var ruleOf = function (style: Record<string, string>, side: string): string {
        var value = style['border-' + side] || '';
        if (value === '') { return ''; }
        if (value.indexOf('dashed') >= 0) { return 'dashed'; }
        return value.indexOf('1px') === 0 ? 'thin' : 'solid';
    };
    var cellOf = function (pairs: Pair[], span: number, ctx: Ctx, above: string, below: string, id: string): Cell {
        return [runsOf(pairs), span, ctx.align, ctx.size, above, below, id];
    };
    var RECEIPT_BLOCKS = ['div', 'p', 'table'];
    var EXT_BLOCKS = RECEIPT_BLOCKS.concat(['header', 'main', 'section', 'article', 'dl', 'dt', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6']);
    var blockTags = function (): string[] { return ext ? EXT_BLOCKS : RECEIPT_BLOCKS; };
    var hasBlocks = function (e: Element): boolean {
        return Array.from(e.children).some(function (c) { return blockTags().indexOf(tagOf(c)) >= 0 || tagOf(c) === 'img' || tagOf(c) === 'svg'; });
    };
    var basename = function (src: string): string {
        var clean = src.split('?')[0].split('#')[0];
        var name = clean.slice(clean.lastIndexOf('/') + 1);
        try { return decodeURIComponent(name); } catch (e) { return name; }
    };

    interface Paper { tables: string[]; blocks: Block[]; table: number }
    var walk = function (container: Element, ctx: Ctx, paper: Paper): void {
        var pending: Pair[] = [];
        var replaced = false;
        var flush = function () {
            var cell = cellOf(pending, 1, ctx, '', '', '');
            if (cell[0].length > 0) { paper.blocks.push(['L', cell]); }
            pending = [];
        };
        container.childNodes.forEach(function (child) {
            if (child.nodeType === 3) { pending = pending.concat(textPairs((child as Text).data, ctx.bold)); return; }
            if (child.nodeType !== 1) { return; }
            var el = child as Element;
            var tag = tagOf(el), cls = classes(el);
            if (cls.indexOf('print_hide') >= 0) { return; }
            if (tag === 'br') {
                if (!(replaced && pending.length === 0)) { pending.push(['\n', ctx.bold]); }
                replaced = false;
                return;
            }
            if (blockTags().indexOf(tag) < 0 && tag !== 'img' && tag !== 'svg') {
                pending = pending.concat(inlineChars(el, ctx.bold || own(el).bold));
                return;
            }
            flush();
            replaced = tag === 'img' || tag === 'svg';
            var inner = inherit(ctx, el);
            if (ext && tag === 'hr') {
                paper.blocks.push(['L', [[], 1, 'l', 100, 'dashed', '', '']]);
            } else if (ext && cls.indexOf('rpos-bir-tape-line') >= 0) {
                // a reading's line: its label (dt) left and its value (dd) right, a table of its own so that the value
                // takes only what it needs and a long label wraps in the rest
                var parts = Array.from(el.children);
                var cells0: Cell[] = parts.map(function (part, n) {
                    var c = inherit(inner, part);
                    return cellOf(inlineChars(part, c.bold), 1, { align: n === 0 ? 'l' : 'r', bold: c.bold, size: c.size }, '', '', part.getAttribute('id') || '');
                });
                paper.table = paper.tables.length;
                paper.tables.push('');
                paper.blocks.push(['R', paper.table, cells0, '']);
            } else if (tag === 'img') {
                paper.blocks.push(['G', basename(el.getAttribute('src') || '')]);
            } else if (tag === 'svg') {
                var bars: number[] = [];
                Array.from(el.getElementsByTagName('rect')).forEach(function (rect) {
                    if (rect.getAttribute('width') === '100%') { return; }
                    bars.push(Math.trunc(parseInt(rect.getAttribute('x') || '0', 10) / 2));
                    bars.push(Math.trunc(parseInt(rect.getAttribute('width') || '0', 10) / 2));
                });
                paper.blocks.push(['B', el.getAttribute('aria-label') || '', parseInt(el.getAttribute('height') || '0', 10) || 0,
                    Math.trunc((parseInt(el.getAttribute('width') || '0', 10) || 0) / 2), bars]);
            } else if (cls.indexOf('rpos-void-mark') >= 0) {
                var lines: Cell[] = [];
                Array.from(el.children).forEach(function (line) {
                    if (classes(line).indexOf('print_hide') < 0) {
                        var c = inherit(inner, line);
                        lines.push(cellOf(inlineChars(line, c.bold), 1, c, '', '', line.getAttribute('id') || ''));
                    }
                });
                paper.blocks.push(['V', lines]);
            } else if (tag === 'table') {
                paper.table = paper.tables.length;
                paper.tables.push(el.getAttribute('id') || '');
                var rows: Element[] = [];
                Array.from(el.children).forEach(function (part) {
                    var pt = tagOf(part);
                    if (pt === 'thead' || pt === 'tbody' || pt === 'tfoot') {
                        Array.from(part.children).forEach(function (tr) { if (tagOf(tr) === 'tr') { rows.push(tr); } });
                    } else if (pt === 'tr') {
                        rows.push(part);
                    }
                });
                rows.forEach(function (tr) {
                    var rowCtx = inherit(inner, tr);
                    var rowStyle = styleOf(tr);
                    var cells: Cell[] = [];
                    var column = 0;
                    Array.from(tr.children).forEach(function (td) {
                        var tt = tagOf(td);
                        if (tt !== 'td' && tt !== 'th') { return; }
                        var c = inherit(rowCtx, td);
                        // a document's table: its values (the cells after the first) sit at the right, a note at the left
                        if (ext && tt === 'td' && column > 0 && classes(td).indexOf('rpos-cashup-slip-note') < 0 && styleOf(td)['text-align'] === undefined) { c.align = 'r'; }
                        var style = styleOf(td);
                        var above = ruleOf(style, 'top') || ruleOf(rowStyle, 'top');
                        var below = ruleOf(style, 'bottom') || ruleOf(rowStyle, 'bottom');
                        var span = Math.max(1, parseInt(td.getAttribute('colspan') || '1', 10) || 1);
                        cells.push(cellOf(inlineChars(td, c.bold), span, c, above, below, td.getAttribute('id') || ''));
                        column += span;
                    });
                    if (cells.length > 0) { paper.blocks.push(['R', paper.table, cells, tr.getAttribute('id') || '']); }
                });
            } else if (hasBlocks(el)) {
                walk(el, inner, paper);
                // (a document of several readings: a blank line between them)
                if (ext && tag === 'article') { paper.blocks.push(['L', [[['', 0]], 1, 'l', 100, '', '', '']]); }
            } else {
                var cell = cellOf(inlineChars(el, inner.bold), 1, inner, ext && cls.indexOf('rpos-cashup-slip-sub') >= 0 ? 'dashed' : '', '', el.getAttribute('id') || '');
                if (cell[0].length > 0) { paper.blocks.push(['L', cell]); }
            }
        });
        flush();
    };

    /** The receipt on the page (its .radiance-printer-feed, from #receipt_wrapper) as blocks; null where there is none */
    var readFeed = function (feed: Element | null): Block[] | null {
        var wrapper = feed ? (feed.querySelector('#receipt_wrapper') || feed) : null;
        if (!wrapper || !feed) { return null; }
        var paper: Paper = { tables: [], blocks: [], table: -1 };
        ext = !!feed.getAttribute('data-rpos-escpos');
        try { walk(wrapper, { align: 'l', bold: false, size: 100 }, paper); } finally { ext = false; }
        return paper.blocks;
    };

    /** The page's test slip (Settings > Receipt > Test print): shop name, time, CP437 check, ruler, bold, double size */
    var testBlocks = function (shop: string, time: string, paper: 58 | 80): Block[] {
        var W = paper === 80 ? 48 : 32;
        var line = function (text: string, align: string, size: number, bold: number): Block {
            return ['L', [[[text, bold]], 1, align, size, '', '', '']];
        };
        var ruler = '1234567890'.repeat(5).slice(0, W);
        return [
            line(shop, 'c', 150, 1),
            line(time, 'c', 100, 0),
            line('ñ Ñ é ₱ P', 'l', 100, 0),
            line(ruler, 'l', 100, 0),
            line('Bold', 'l', 100, 1),
            line('Normal', 'l', 100, 0),
            line('Double', 'l', 200, 0)
        ];
    };

    // ----------------------------------------------------------------- how long the paper takes (#388)
    /** The printer's speed for the on-screen feed to keep up with: 60 mm of paper a second (docs/PRINTERS.md) */
    var PAPER_MM_PER_S = 60;
    var DOTS_PER_MM = 8;
    /** A text line's pitch: Font A is 24 dots high, plus the printer's default line spacing (30 dots in all, ESC 2) */
    var LINE_DOTS = 30;

    /**
     * The length of paper the bytes print, in dots (8 to the mm): every line feed is one line (30 dots; GS ! n makes it
     * (n & 15) + 1 times as tall, so a double size line is 60), every GS v 0 raster is its row count, ESC d n is n lines.
     * Reads the commands encode() writes: ESC @ / ESC t n / ESC E n (2 or 3 bytes), GS ! n, GS V m, GS v 0 m xL xH yL yH + data.
     */
    var paperDots = function (bytes: Uint8Array): number {
        var dots = 0, height = 1, i = 0;
        while (i < bytes.length) {
            var b = bytes[i];
            if (b === 0x1b) {
                var c = bytes[i + 1];
                if (c === 0x40) { i += 2; height = 1; } else if (c === 0x74 || c === 0x45) { i += 3; } else if (c === 0x64) { dots += bytes[i + 2] * LINE_DOTS; i += 3; } else { i += 2; }
            } else if (b === 0x1d) {
                var d = bytes[i + 1];
                if (d === 0x21) { height = (bytes[i + 2] & 15) + 1; i += 3; } else if (d === 0x56) { i += 3; } else if (d === 0x76 && bytes[i + 2] === 0x30) {
                    var width = bytes[i + 4] + bytes[i + 5] * 256, rows = bytes[i + 6] + bytes[i + 7] * 256;
                    dots += rows;
                    i += 8 + width * rows;
                } else { i += 2; }
            } else {
                if (b === LF) { dots += LINE_DOTS * height; }
                i++;
            }
        }
        return dots;
    };
    var paperMm = function (bytes: Uint8Array): number { return paperDots(bytes) / DOTS_PER_MM; };
    /** How long the paper takes to come out, in ms */
    var feedMs = function (bytes: Uint8Array): number { return Math.round(paperMm(bytes) / PAPER_MM_PER_S * 1000); };

    window.RposEscpos = { encode: encode, readFeed: readFeed, testBlocks: testBlocks, paperDots: paperDots, paperMm: paperMm, feedMs: feedMs, speed: PAPER_MM_PER_S };
})();
