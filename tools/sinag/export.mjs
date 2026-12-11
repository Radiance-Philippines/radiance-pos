#!/usr/bin/env node
/*
 * Sinag's seasons for POS v3 (#220): radianceph is the one source of the costumes, their faces and the calendar
 * (scripts/stickers/costumes.mjs, faces.mjs, calendar.json; owner, 2026-11-07: "radianceph is the source"). This
 * exports them once into files POS v3 serves as they are, so PHP never runs Node:
 *
 *   public/images/sinag/everyday/<face>.webp            the plain Sinag's toast faces (success, warning, danger; info
 *                                                       is Sinag as drawn)
 *   public/images/sinag/seasons/<id>/<layer>.webp       each costume's layers (behind, mid, features, hat, held,
 *                                                       decor, front); <id> is SEASONS[i].id, as calendar.json names it
 *   public/images/sinag/seasons/<id>/face-<face>.webp   a season's own toast faces
 *   config/sinag-seasons.json                           each layer's box, what each face hides, and calendar.json as
 *                                                       it is (core/SinagSeason.php, modules/templates/views/sinag.php)
 *   tests/fixtures/sinag-days.json                      calendar.mjs's Sinag for every day of the table's years, the
 *                                                       reference tests/SinagSeasonTest checks core/SinagSeason against
 *
 * Each picture comes at two sizes: <name>.webp at the base layers' own scale (0.4 px a unit, sharp up to the 240 px
 * update notice) and <name>-sm.webp for a Sinag under 56 px (0.15 px a unit; decor has none, it is left out there).
 * Each layer is drawn on its own (its own SVG document: no two costumes' gradient ids can meet), with the costumes'
 * shared DEFS and Poppins written in, over the 1200 square plus a margin for the props that reach past it, then cut
 * to what it covers; its box is a % of the art, as radianceph's scripts/sinag/layers.py gives the base layers'.
 *
 * Run it on the build server (ribs02; it needs a Chrome), then commit what it wrote:
 *   CHROME=<chrome> node tools/sinag/export.mjs <radianceph dir> <playwright-core dir>
 * The radianceph dir needs scripts/stickers and node_modules/@fontsource/poppins. Env MARGIN (units past the square the
 * props may reach, default 300; it warns when one reaches it), SOURCE (radianceph's commit, for a copy with no git),
 * EVERYDAY_ONLY=1 (the plain Sinag's faces only, no season and an empty calendar: before the owner approves them).
 */
import { mkdir, readFile, rm, writeFile } from "node:fs/promises";
import { existsSync } from "node:fs";
import { createRequire } from "node:module";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";
import { execFileSync } from "node:child_process";

const [srcArg, pwArg] = process.argv.slice(2);
if (!srcArg || !pwArg) {
  console.error("usage: CHROME=<chrome> node tools/sinag/export.mjs <radianceph dir> <playwright-core dir>");
  process.exit(2);
}
const repo = join(dirname(fileURLToPath(import.meta.url)), "..", "..");
const src = resolve(srcArg);
const { chromium } = createRequire(import.meta.url)(resolve(pwArg));

const UNIT = 1200;
const MARGIN = Number(process.env.MARGIN ?? 300);
const SCALE = { lg: 0.4, sm: 0.15 };
const FACES = ["success", "info", "warning", "danger"];
const LAYERS = ["behind", "mid", "features", "hat", "held", "decor", "front"];
const HIDES = ["ring", "face", "eye-l", "eye-r", "mouth", "hand-l", "hand-r"];

const { SEASONS, DEFS, EVERYDAY } = await import(pathToFileURL(join(src, "scripts/stickers/costumes.mjs")).href);
const calFile = join(src, "scripts/stickers/calendar.json");
const calRef = join(src, "scripts/stickers/calendar.mjs");
const EVERYDAY_ONLY = process.env.EVERYDAY_ONLY === "1";
const calendar = existsSync(calFile) && !EVERYDAY_ONLY ? JSON.parse(await readFile(calFile, "utf8")) : { tz: "Asia/Manila", quiet: [], rules: [], years: {} };

let source = process.env.SOURCE || "working tree"; // SOURCE: what radianceph was at, when the copy has no git
try {
  const sha = execFileSync("git", ["-C", src, "rev-parse", "--short", "HEAD"], { encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] }).trim();
  const dirty = execFileSync("git", ["-C", src, "status", "--porcelain", "scripts/stickers"], { encoding: "utf8", stdio: ["ignore", "pipe", "ignore"] }).trim();
  source = dirty ? `${sha} + uncommitted scripts/stickers` : sha;
} catch {
  // a copy without git: "working tree"
}

// Poppins, written into any layer that sets text (the Buwan ng Wika bubble's font-family "P")
const fonts = (
  await Promise.all(
    [400, 600, 700, 800].map(async (w) => {
      const file = join(src, `node_modules/@fontsource/poppins/files/poppins-latin-${w}-normal.woff2`);
      if (!existsSync(file)) return "";
      const b64 = (await readFile(file)).toString("base64");
      return `@font-face{font-family:P;src:url(data:font/woff2;base64,${b64}) format("woff2");font-weight:${w}}`;
    }),
  )
).join("");

const doc = (inner) =>
  `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 ${UNIT} ${UNIT}">` +
  `<defs>${DEFS}</defs>${/font-family/.test(inner) && fonts ? `<style>${fonts}</style>` : ""}${inner}</svg>`;

const browser = await chromium.launch({ executablePath: process.env.CHROME });
const page = await browser.newPage();
await page.setContent("<!doctype html><title>sinag</title>");

/**
 * One layer: drawn over the square plus the margin at the large scale, cut to what it covers (a pixel's room around
 * it), then drawn again in that box at the small scale. null when it draws nothing.
 */
async function render(svg, small) {
  return page.evaluate(
    async ({ svg, unit, margin, scale, small }) => {
      const draw = async (vb, w, h) => {
        const text = svg.replace(/viewBox="[^"]*"/, `viewBox="${vb.join(" ")}" width="${w}" height="${h}"`);
        const url = URL.createObjectURL(new Blob([text], { type: "image/svg+xml" }));
        const img = new Image();
        img.src = url;
        await img.decode();
        await new Promise((r) => setTimeout(r, 30)); // a written-in font
        const c = document.createElement("canvas");
        c.width = w;
        c.height = h;
        const g = c.getContext("2d");
        g.drawImage(img, 0, 0, w, h);
        URL.revokeObjectURL(url);
        return c;
      };
      const full = unit + margin * 2;
      const px = Math.round(full * scale.lg);
      const c = await draw([-margin, -margin, full, full], px, px);
      const data = c.getContext("2d").getImageData(0, 0, px, px).data;
      let x0 = px, y0 = px, x1 = -1, y1 = -1;
      for (let y = 0; y < px; y++) {
        for (let x = 0; x < px; x++) {
          if (data[(y * px + x) * 4 + 3] > 1) {
            if (x < x0) x0 = x;
            if (x > x1) x1 = x;
            if (y < y0) y0 = y;
            if (y > y1) y1 = y;
          }
        }
      }
      if (x1 < 0) return null;
      x0 = Math.max(0, x0 - 1);
      y0 = Math.max(0, y0 - 1);
      x1 = Math.min(px - 1, x1 + 1);
      y1 = Math.min(px - 1, y1 + 1);
      const w = x1 - x0 + 1;
      const h = y1 - y0 + 1;
      const touches = x0 === 0 || y0 === 0 || x1 === px - 1 || y1 === px - 1;
      const cut = document.createElement("canvas");
      cut.width = w;
      cut.height = h;
      cut.getContext("2d").drawImage(c, x0, y0, w, h, 0, 0, w, h);
      // the box in art units, then the small one drawn in it
      const u = (p) => p / scale.lg - margin;
      const vb = [u(x0), u(y0), w / scale.lg, h / scale.lg];
      let sm = null;
      if (small) {
        const sw = Math.max(1, Math.round(vb[2] * scale.sm));
        const sh = Math.max(1, Math.round(vb[3] * scale.sm));
        sm = (await draw(vb, sw, sh)).toDataURL("image/webp", 0.9);
      }
      return { vb, touches, lg: cut.toDataURL("image/webp", 0.9), sm };
    },
    { svg, unit: UNIT, margin: MARGIN, scale: SCALE, small },
  );
}

const out = join(repo, "public/images/sinag");
await rm(join(out, "everyday"), { recursive: true, force: true });
await rm(join(out, "seasons"), { recursive: true, force: true });
const pct = (n) => Math.round((n / UNIT) * 100 * 1000) / 1000;
const warn = [];
let files = 0;
let bytes = 0;

async function save(stem, r) {
  const dir = dirname(join(out, stem));
  await mkdir(dir, { recursive: true });
  for (const [k, uri] of [["", r.lg], ["-sm", r.sm]]) {
    if (!uri) continue;
    if (!uri.startsWith("data:image/webp")) throw new Error(`${stem}: this Chrome makes no webp`);
    const buf = Buffer.from(uri.slice(uri.indexOf(",") + 1), "base64");
    await writeFile(join(out, `${stem}${k}.webp`), buf);
    files++;
    bytes += buf.length;
  }
  if (r.touches) warn.push(`${stem}: reaches the margin (${MARGIN} units); raise MARGIN`);
  return [pct(r.vb[0]), pct(r.vb[1]), pct(r.vb[2])];
}

/** A face { svg, hides } → { box, hides }; box null when it is Sinag as drawn */
async function face(stem, f) {
  if (!f) return null;
  const hides = (f.hides ?? []).filter((h) => {
    if (HIDES.includes(h)) return true;
    warn.push(`${stem}: hides "${h}", not a base layer (${HIDES.join(", ")})`);
    return false;
  });
  const r = f.svg ? await render(doc(f.svg), true) : null;
  return { box: r ? await save(stem, r) : null, hides };
}

const config = {
  about:
    "Made by tools/sinag/export.mjs from radianceph scripts/stickers (costumes.mjs, faces.mjs, calendar.json); do not edit, export again. Read by core/SinagSeason.php.",
  source,
  scale: SCALE,
  margin: MARGIN,
  everyday: { faces: {} },
  seasons: {},
  calendar,
};

for (const k of FACES) config.everyday.faces[k] = await face(`everyday/${k}`, EVERYDAY?.[k]);
console.log("✓ everyday faces");

for (const s of EVERYDAY_ONLY ? [] : SEASONS ?? []) {
  const id = s.id ?? s.slug.replace(/^\d\d-/, "");
  if (id === "sinag") continue; // the plain Sinag
  const c = s.costume?.() ?? {};
  const layers = {};
  for (const name of LAYERS) {
    if (!c[name]) continue;
    const r = await render(doc(c[name]), name !== "decor");
    if (r) layers[name] = await save(`seasons/${id}/${name}`, r);
  }
  for (const name of Object.keys(c)) if (!LAYERS.includes(name)) warn.push(`${id}: layer "${name}" is not one POS draws (${LAYERS.join(", ")})`);
  if (Object.keys(layers).length === 0) continue;
  const faces = {};
  for (const k of FACES) if (s.faces?.[k]) faces[k] = await face(`seasons/${id}/face-${k}`, s.faces[k]);
  config.seasons[id] = { name: s.name, layers, ...(Object.keys(faces).length ? { faces } : {}) };
  console.log(`✓ ${id} (${Object.keys(layers).join(", ")}${Object.keys(faces).length ? `; faces ${Object.keys(faces).join(", ")}` : ""})`);
}
await browser.close();

// the calendar names only seasons that have art
const named = (calendar.rules ?? []).map((r) => r.id);
for (const id of new Set(named)) if (!config.seasons[id]) warn.push(`calendar.json: "${id}" has no costume`);
for (const id of Object.keys(config.seasons)) if (!named.includes(id)) warn.push(`${id}: not in calendar.json, so it never shows`);

// the reference's answer for every day of the table's years and this one and the next (runs of days)
const days = {};
if (!EVERYDAY_ONLY && existsSync(calRef)) {
  const { sinagOn } = await import(pathToFileURL(calRef).href);
  const now = new Date().getUTCFullYear();
  const years = [...new Set([now, now + 1, ...Object.keys(calendar.years ?? {}).map(Number)])].sort((a, b) => a - b);
  const md = (d) => d.toISOString().slice(5, 10);
  for (const year of years) {
    const runs = [];
    for (let t = Date.UTC(year, 0, 1); new Date(t).getUTCFullYear() === year; t += 864e5) {
      const d = new Date(t);
      const id = sinagOn(year, d.getUTCMonth() + 1, d.getUTCDate()).id;
      const last = runs[runs.length - 1];
      if (last && last[2] === id) last[1] = md(d);
      else runs.push([md(d), md(d), id]);
    }
    days[year] = runs;
  }
}

await writeFile(join(repo, "config/sinag-seasons.json"), `${JSON.stringify(config, null, 2)}\n`);
await writeFile(join(repo, "tests/fixtures/sinag-days.json"), `${JSON.stringify(days)}\n`);
console.log(`${files} pictures, ${Math.round(bytes / 1024)} KB; config/sinag-seasons.json (radianceph ${source})`);
for (const w of warn) console.warn(`! ${w}`);
