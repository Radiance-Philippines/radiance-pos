// ESC/POS vectors (#383): the reference encoder's bytes for every receipt of radiance-pos-apps' p310.json.
//
//   node tools/escpos-vectors.mjs <p310.json> [out.json]        (default out: tests/escpos/escpos_vectors.json)
//   node tools/escpos-vectors.mjs <p310.json> --bin <dir>       sample .bin files for the real printer (58 mm, cut)
//
// p310.json is made by radiance-pos-apps' core/tests/vectors/gen_p310.php (its "cases": per case a language and ops;
// a receipt op has php.receipt.blocks). Per case and language: the block list and the encoder's bytes as hex, for paper
// 58 and 80, cut on, no logo (the vectors have none): one receipt per case, language, template and voided or not. The Rust core (radiance-pos-apps#36) must give the same bytes.
// Needs the build (tools/build-js.sh): it loads public/js/rpos-escpos.js, the code the browser runs.
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { cliPath } from './cli-path.mjs';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

/** window.RposEscpos from the built file */
export function load() {
    const file = path.join(root, 'public/js/rpos-escpos.js');
    const window = {};
    vm.runInNewContext(fs.readFileSync(file, 'utf8'), { window, console });
    if (!window.RposEscpos) { throw new Error('rpos-escpos.js did not set window.RposEscpos'); }
    return window.RposEscpos;
}

export const hex = (bytes) => Buffer.from(bytes).toString('hex');

/** Every receipt of p310.json as {case, language, index, template, voided, blocks} */
export function receipts(p310) {
    const out = [];
    for (const [name, c] of Object.entries(p310.cases)) {
        let index = 0;
        for (const op of c.ops) {
            const r = op.php && op.php.receipt;
            if (!r || !r.blocks) { continue; }
            out.push({ case: name, language: c.lang, index: index++, template: r.template, voided: !!r.voided, blocks: r.blocks });
        }
    }
    return out;
}

export function vectors(p310, escpos) {
    const seen = new Map();
    const list = [];
    for (const r of receipts(p310)) {
        // per case, language and template (voided or not): the first receipt of each; the rest read the same shapes
        const key = [r.case, r.language, r.template, r.voided].join('|');
        if (seen.has(key)) { seen.get(key).same += 1; continue; }
        const v = {
            case: r.case, language: r.language, index: r.index, template: r.template, voided: r.voided, same: 1, blocks: r.blocks,
            bytes: {
                58: hex(escpos.encode(r.blocks, { paper: 58, cut: true })),
                80: hex(escpos.encode(r.blocks, { paper: 80, cut: true }))
            }
        };
        seen.set(key, v);
        list.push(v);
    }
    return { description: 'ESC/POS vectors of the reference encoder (ts/rpos-escpos.ts), docs/PRINTERS.md; cut on, no logo; bytes in hex', vectors: list };
}

/** A few of each kind of document printout: the readings and slips of pages.json (names as the harvest gives them) */
export function documentPages(pages) {
    const wanted = (p) => {
        if (p.blocks.length < 5) { return false; }
        return ['x_reading-2026-11-17', 'x_reading-2026-11-03', 'z_reading', 'z_reading-2', 'cashup-92', 'cashup-91', 'ewallet-106', 'ewallet-105'].includes(p.name);
    };
    return pages.filter(wanted);
}

export function documentVectors(pages, escpos) {
    const names = { 'x_reading-2026-11-17': 'x_reading', 'x_reading-2026-11-03': 'x_reading', z_reading: 'z_reading', 'z_reading-2': 'z_reading' };
    return {
        description: 'ESC/POS vectors of document printouts (BIR X and Z readings, cash count slip, e-wallet slip) read from real rendered pages by ts/rpos-escpos.ts readFeed (data-rpos-escpos), docs/PRINTERS.md; cut on, no logo; bytes in hex',
        vectors: documentPages(pages).map((p) => ({
            name: p.name, kind: p.name.startsWith('x_') ? 'x_reading' : (names[p.name] || (p.name.startsWith('cashup') ? 'cashup_slip' : 'ewallet_slip')),
            language: p.lang, blocks: p.blocks,
            bytes: { 58: hex(escpos.encode(p.blocks, { paper: 58, cut: true })), 80: hex(escpos.encode(p.blocks, { paper: 80, cut: true })) }
        }))
    };
}

if (process.argv[1] === fileURLToPath(import.meta.url) && process.argv[2] === '--documents') {
    const pages = JSON.parse(fs.readFileSync(cliPath(process.argv[3], 'pages json'), 'utf8')).pages;
    const out = cliPath(process.argv[4] || path.join(root, 'tests/escpos/escpos_document_vectors.json'), 'out');
    const v = documentVectors(pages, load());
    fs.mkdirSync(path.dirname(out), { recursive: true });
    fs.writeFileSync(out, JSON.stringify(v));
    console.log(`${out}: ${v.vectors.length} vectors, ${fs.statSync(out).size} bytes`);
    process.exit(0);
}
if (process.argv[1] === fileURLToPath(import.meta.url) && process.argv[2] === '--documents-bin') {
    const pages = JSON.parse(fs.readFileSync(cliPath(process.argv[3], 'pages json'), 'utf8')).pages.filter((p) => p.lang === 'en-US');
    const dir = cliPath(process.argv[4], 'bin dir');
    fs.mkdirSync(dir, { recursive: true });
    const pick = { 'x-reading': 'x_reading-2026-11-17', 'z-reading': 'z_reading-2', 'cashup-slip': 'cashup-91', 'ewallet-slip': 'ewallet-106' };
    const escpos = load();
    for (const [file, name] of Object.entries(pick)) {
        const p = pages.find((x) => x.name === name);
        const target = path.join(dir, `${file}-58mm.bin`);
        fs.writeFileSync(target, escpos.encode(p.blocks, { paper: 58, cut: true }));
        console.log(target, `(${p.url})`);
    }
    process.exit(0);
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
    const [, , input, second, third] = process.argv;
    if (!input) {
        console.error('usage: node tools/escpos-vectors.mjs <p310.json> [out.json | --bin <dir>]');
        process.exit(2);
    }
    const p310 = JSON.parse(fs.readFileSync(cliPath(input, 'p310.json'), 'utf8'));
    const escpos = load();
    if (second === '--bin') {
        // one default, one BIR and one voided receipt, en-US, 58 mm, with the cut
        const binDir = cliPath(third, 'bin dir');
        fs.mkdirSync(binDir, { recursive: true });
        const all = receipts(p310).filter((r) => r.language === 'en-US');
        const pick = {
            default: all.find((r) => r.template === 'receipt_default' && !r.voided && r.blocks.length > 20),
            bir: all.find((r) => r.template === 'receipt_bir' && !r.voided && r.blocks.length > 20),
            void: all.find((r) => r.voided && r.template === 'receipt_default')
        };
        for (const [name, r] of Object.entries(pick)) {
            const file = path.join(binDir, `receipt-${name}-58mm.bin`);
            fs.writeFileSync(file, escpos.encode(r.blocks, { paper: 58, cut: true }));
            console.log(file, `(case ${r.case}, ${r.template}${r.voided ? ', voided' : ''})`);
        }
    } else {
        const out = cliPath(second || path.join(root, 'tests/escpos/escpos_vectors.json'), 'out');
        const v = vectors(p310, escpos);
        fs.mkdirSync(path.dirname(out), { recursive: true });
        fs.writeFileSync(out, JSON.stringify(v));
        console.log(`${out}: ${v.vectors.length} vectors, ${fs.statSync(out).size} bytes`);
    }
}
