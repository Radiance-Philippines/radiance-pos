#!/usr/bin/env node
/*
 * tools/glyphs.mjs: Lucide icons as glyphicon classes (public/css/rpos-icons.css), drawn as the vendored ones in
 * radiance-base.css are (a mask of the line icon in the text's colour, round caps and joins).
 *   node tools/glyphs.mjs <lucide-react package dir> <icon name>...   prints one CSS line per icon
 * The package is lucide-react 1.59.0 (ISC, public/license/lucide.license), unpacked anywhere (ribs02: /srv/build/lucide-1.59/x/package);
 * the SVG elements are read from its dist/esm/icons/<name>.mjs, never fetched.
 */
import { readFileSync } from 'node:fs';

const [dir, ...names] = process.argv.slice(2);
if (!dir || names.length === 0) {
    console.error('usage: node tools/glyphs.mjs <lucide-react package dir> <icon name>...');
    process.exit(2);
}
const encode = (svg) => svg.replace(/"/g, "'").replace(/</g, '%3C').replace(/>/g, '%3E').replace(/#/g, '%23');
for (const name of names) {
    let src = readFileSync(`${dir}/dist/esm/icons/${name}.mjs`, 'utf8');
    // an old name is an alias of the icon's file (history -> rotate-ccw-clock)
    for (let alias = src.match(/export \{ default \} from '\.\/([a-z0-9-]+)\.mjs'/); alias; alias = src.match(/export \{ default \} from '\.\/([a-z0-9-]+)\.mjs'/)) {
        src = readFileSync(`${dir}/dist/esm/icons/${alias[1]}.mjs`, 'utf8');
    }
    const node = src.slice(src.indexOf('node: ['), src.indexOf('};'));
    const elements = [];
    for (const m of node.matchAll(/\[\s*"([a-z]+)",\s*\{([^}]*)\}\s*\]/g)) {
        const attrs = [];
        for (const a of m[2].matchAll(/([A-Za-z][\w-]*):\s*"([^"]*)"/g)) {
            if (a[1] !== 'key') { attrs.push(`${a[1].replace(/[A-Z]/g, (c) => '-' + c.toLowerCase())}="${a[2]}"`); }
        }
        elements.push(`<${m[1]} ${attrs.join(' ')}/>`);
    }
    if (elements.length === 0) { throw new Error(`${name}: no elements`); }
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" fill="none" stroke="#000" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24">${elements.join('')}</svg>`;
    console.log(`.glyphicon-${name}{--glyph:url("data:image/svg+xml;charset=utf-8,${encode(svg)}")}`);
}
