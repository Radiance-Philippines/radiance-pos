// The proof that the move to TypeScript changed nothing a shop runs (#291): each ts/rpos*.ts and the old
// public/js/rpos*.js of a release, both through the release's own esbuild (chrome99, its syntax and whitespace
// minifying), byte for byte. Only the minifier's renaming of local names is left out: it picks the short names by how
// often each letter appears in the source, type text included, so a typed file gets other letters for the same code
// (checked on ribs02: identical code, only the one-letter names differ). Renaming a local never changes what runs.
//   git archive <ref> public/js | tar -x -C <dir>      (on ribs02)
//   node tools/js-same.mjs <dir>/public/js [diffs-dir]
// Prints "same" or "DIFFERS" per file and exits 1 if any differs. With a diffs dir, each file that differs gets the
// readable (unminified) old and new beside each other there, for `diff -u`. A fix made on purpose differs: list it in the PR.
// The esbuild settings are tools/build-js.sh's (tsconfigRaw: not tsconfig.json's strict, which adds a "use strict" line).
import { build } from 'esbuild';
import { readdirSync, mkdirSync, writeFileSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';

const [oldDir, diffs] = process.argv.slice(2);
if (!oldDir) {
    console.error('usage: node tools/js-same.mjs <old public/js dir> [diffs dir]');
    process.exit(2);
}
const root = resolve(import.meta.dirname, '..');
const names = readdirSync(join(root, 'ts')).filter((f) => /^rpos.*\.ts$/.test(f)).map((f) => basename(f, '.ts')).sort();
const olds = new Set(readdirSync(oldDir).filter((f) => /^rpos.*\.js$/.test(f)).map((f) => basename(f, '.js')));
const run = async (file, minify) => {
    const out = await build({ entryPoints: [file], write: false, minifyWhitespace: minify, minifySyntax: minify, target: 'chrome99', logLevel: 'silent', absWorkingDir: root,
        tsconfigRaw: { compilerOptions: { useDefineForClassFields: true } } });
    return out.outputFiles[0].text;
};
let bad = 0;
for (const name of names) {
    if (!olds.has(name)) {
        console.log(`new      ${name}`);
        continue;
    }
    olds.delete(name);
    const ts = join(root, 'ts', name + '.ts');
    const js = join(resolve(oldDir), name + '.js');
    const same = (await run(ts, true)) === (await run(js, true));
    console.log(`${same ? 'same   ' : 'DIFFERS'}  ${name}`);
    if (!same) {
        bad++;
        if (diffs) {
            mkdirSync(diffs, { recursive: true });
            writeFileSync(join(diffs, name + '.old.js'), await run(js, false));
            writeFileSync(join(diffs, name + '.new.js'), await run(ts, false));
        }
    }
}
for (const name of olds) {
    console.log(`GONE     ${name}`);
    bad++;
}
console.log(bad ? `${bad} of ${names.length} differ` : `all ${names.length} the same`);
process.exit(bad ? 1 : 0);
