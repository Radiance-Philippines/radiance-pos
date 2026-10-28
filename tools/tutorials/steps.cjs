#!/usr/bin/env node
/*
 * The tutorials' words under each video (#146), from what Sinag said in its recordings, so the page and the video never
 * differ: node tools/tutorials/steps.cjs <raw dir> <clip ...>
 * For each clip: <raw>/<clip>.json (Taglish) and <raw>/<clip>.en.json (English, record.cjs) give the title (the title
 * card) and the numbered steps; the clip's own `lead` ({ tl, en }) the line under the title. Written into
 * language/<code>/rpos_tutorials_lang.php as rpos_tutorial_<id>_title|_lead|_steps (the steps joined by |): replaced
 * where they are, else added at the end of both files in the same order (tests/TutorialsTest: same keys, same order).
 */
const fs = require('fs');
const path = require('path');

const [raw, ...clips] = process.argv.slice(2);
if (!raw || clips.length === 0) {
    console.error('usage: steps.cjs <raw dir> <clip ...>');
    process.exit(2);
}
const root = path.join(__dirname, '../..');
const files = { tl: path.join(root, 'language/tl-PH/rpos_tutorials_lang.php'), en: path.join(root, 'language/en-US/rpos_tutorials_lang.php') };
const php = (s) => String(s).replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\$/g, '\\$');
const texts = { tl: fs.readFileSync(files.tl, 'utf8'), en: fs.readFileSync(files.en, 'utf8') };
for (const clip of clips) {
    const key = 'rpos_tutorial_' + clip.replace(/-/g, '_');
    const lead = require(path.join(__dirname, 'clips', clip + '.cjs')).lead || {};
    for (const lang of ['tl', 'en']) {
        const meta = JSON.parse(fs.readFileSync(path.join(raw, clip + (lang === 'tl' ? '' : '.en') + '.json'), 'utf8'));
        const values = { _title: meta.title, _steps: (meta.steps || []).join('|') };
        if (lead[lang]) { values._lead = lead[lang]; }
        for (const part of ['_title', '_lead', '_steps']) {
            if (values[part] === undefined || values[part] === '') { continue; }
            const line = '$lang["' + key + part + '"] = "' + php(values[part]) + '";';
            const re = new RegExp('^\\$lang\\["' + key + part + '"\\] = ".*";$', 'm');
            texts[lang] = re.test(texts[lang]) ? texts[lang].replace(re, () => line) : texts[lang].replace(/\s*$/, '\n') + line + '\n';
        }
    }
    console.log(clip + ': ' + key);
}
fs.writeFileSync(files.tl, texts.tl);
fs.writeFileSync(files.en, texts.en);
