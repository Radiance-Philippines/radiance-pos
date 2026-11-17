# Vendored code

## Trongate v2 — engine/ and some modules/
- Source: https://github.com/trongate/trongate-framework, branch `master`, commit **fe9d653**
  ("Release 2.2026.1019"), MIT (`LICENSE-trongate.txt`).
- Taken as they are: `engine/` (all), `public/index.php`, and the modules `file`, `flashdata`, `form`, `image`,
  `language`, `pagination`, `string_service`, `trongate_email`, `url`, `utilities`, `validation`.
- **Left out on purpose**: `setup` (anyone could reach it and it resets the admin accounts), `trongate_control`
  (Flo, a code generator that writes into `modules/` and runs SQL), `welcome`, `login`,
  `trongate_administrators`, `trongate_tokens`, `trongate_security` (Trongate's own users; radiance-pos signs in
  with the shop's employees), `module_relations`, `image_uploader`.
- **Replaced**: `modules/db/Db.php` (transactions, the table prefix, checked column names, no SHOW TABLES per
  call) and `modules/templates` (the Radiance layout).
- **Engine patches: one.** `engine/Core.php` decides vendor/module assets on the URL's PATH only (not the query
  string), so a search containing `_module` or `/vendor/` reaches its controller; `modules/guard` makes the same test.
  Re-apply it on an upgrade. `ENV` is never `dev` (config/config.php forces it), so the engine's dev-only paths
  (auto-login, the SQL import wizard that redirects to trongate_control) never run.
- Upgrading: diff the new release's `engine/` and the kept modules against these files, review, copy, run the
  tests. Never copy `setup` or `trongate_control` back.

## htmx — public/js/lib/htmx.min.js
- htmx.org **2.0.4** (https://unpkg.com/htmx.org@2.0.4/dist/htmx.min.js), BSD-0, sha256 `e209dda5c8235479…`.

## Radiance Flow's browser client — public/js/lib/flow-live.js (radiance-flow#8)
- The screens' WebSocket to Flow's `/ws` (binary protobuf frames, resume by offset, reconnect with backoff), loaded by
  `ts/rpos-live.ts` only on a shop with `LIVE_TRANSPORT=ws` (never otherwise). Not hand-written: it is the built bundle of
  `clients/js` in https://github.com/Radiance-Philippines/radiance-flow at commit **20249b071a6ad99ea27ba298f2a00bc6b10d26a2**
  (`dist/flow-live.js`, IIFE, global `RadianceFlowLive`, es2020, minified, 77,362 bytes, sha256
  `6f4b5ded188302bf5aab65b12656b162286610a0488f9bf43a68cabdd72fdc78`); it carries @bufbuild/protobuf (protobuf-es, Apache-2.0).
- Rebuild (on ribs02, never the laptop): in a radiance-flow checkout at the commit to take, `cd clients/js && npm ci &&
  npm run build` (buf generates `src/gen` from `proto/`, esbuild bundles `dist/flow-live.js`), copy `dist/flow-live.js` over
  this file and update the commit and sha256 above. `npm test` there checks the frames' bytes against the Rust server's.

## The chat's document preview — public/js/lib/preview (#125)
- Loaded only in the chat's sandboxed preview frame (modules/chat/views/preview.php), and only the ones of the kind of
  file opened (Chat_files::PREVIEWS); never on the POS pages themselves. Exactly as the packages ship them (fetched on
  the ribs02 build server, `npm pack` / SheetJS's own CDN tarball); all parse at ES2022 or lower (es-check), for the
  cashier PCs' Chrome 99/109. Licence texts and versions: `public/license/<name>.license|.version`.
- docx-preview **0.4.1** (Apache-2.0, Volodymyr Baydalka) `dist/docx-preview.min.js`, sha256 `c4a133c65a112799…`, with
  JSZip **3.10.2** (MIT or GPLv3, MIT taken) `dist/jszip.min.js`, sha256 `7f839b2d4688b845…`: Word (.docx).
- SheetJS Community Edition **0.20.3** (Apache-2.0; https://cdn.sheetjs.com/xlsx-0.20.3/xlsx-0.20.3.tgz, not npm's old
  0.18.5) `dist/xlsx.mini.min.js`, sha256 `0cb353f830d72883…`: Excel (.xlsx) and CSV.
- PDF.js (pdfjs-dist) **3.11.174** (Apache-2.0, Mozilla) `legacy/build/pdf.min.js` sha256 `978fd1b2d134a98e…` and
  `legacy/build/pdf.worker.min.js` sha256 `38cde5311957b86b…`: the last classic-script build (4.x and later are ES
  modules, which a sandboxed frame cannot load from the shop without CORS). Run with `isEvalSupported: false` (the fix
  for CVE-2024-4367 in that line) and no worker thread (the worker script runs in the frame, `pdfjsWorker`).
- marked **18.1.2** (MIT) `lib/marked.umd.js`, sha256 `9eb730d2362ae1a8…`, then DOMPurify **3.4.17** (Apache-2.0 or
  MPL-2.0, Apache taken) `dist/purify.min.js`, sha256 `cd37898f9782adf5…`: Markdown (.md).
- Upgrading: fetch the new release on ribs02, check it with es-check es2022, replace the file, update the hash here and
  the .version file, run tests/ChatPreviewHttpTest.php and open each kind in the chat.

## bootstrap-select — public/css/lib/bootstrap-select.min.css
- bootstrap-select **1.13.18** (SnapAppointments, MIT), `dist/css/bootstrap-select.min.css` exactly as the package
  ships it, sha256 `a58e1dc9c68f4888…`. Only the CSS: the register pages' pickers are drawn with the plugin's markup by
  `core/Picker.php` and opened by `ts/rpos-picker.ts` (no jQuery).

## Radiance's own design — public/css, public/images, language/
- Radiance's own work, not vendored: the built Radiance CSS (`radiance-base.css`, `tailwind.css` (its dark mode turned
  from slate to Tailwind's stone grays on 2026-10-24, owner: "i want stone better than slate"), `widgets.css`,
  `login.min.css`), the page frame `rpos-layout.css`, Sinag, and the language lines in Radiance's own words (#184,
  owner, 2026-10-31: "its a totally different product"). Step 4 rebuilds the CSS with Tailwind 4 from radiance-pos's
  own views and checks it screenshot by screenshot.

## Lucide — core/ModuleIcons.php
- Lucide **1.59.0** (ISC, © Lucide Icons and Contributors; the icons taken from Feather are MIT, © Cole Bemis), the line
  icons react-icons ships as "lu": the SVG elements of the 22 module icons (house, users, tag, layers, truck,
  chart-column, package-open, shopping-basket, id-card, gift, message-square-text, megaphone, percent, tags, wallet,
  folders, banknote, settings, building-2, database, history, layout-grid) copied from lucide-react 1.59.0's
  `dist/esm/icons`, checked equal element by element; drawn inline in each module's squircle tile
  (public/css/rpos-module-icons.css; #115, owner 2026-10-25: "palitan na ang mga icon. squircle. react icons."). The
  glyphicons in radiance-base.css are Lucide icons too. No CDN, no React. Licence text: `public/license/lucide.license`.
  Since #179 also `list-checks` (the setup list's tile), and `public/css/rpos-icons.css`: 120 more line icons as glyphicon
  classes for the buttons' leading icons (`rpos_icon()`), made by `tools/glyphs.mjs` from lucide-react 1.59.0's own
  `dist/esm/icons/*.mjs` (the package unpacked on ribs02 at /srv/build/lucide-1.59/x/package), never fetched at run time.

## NameCase — modules/people/lib/People_namecase.php
- tamtamchik/namecase **1.0.6** (MIT), the name-casing for people's names, ported to PHP 8.5 as it is; its expected
  values on 63 names were generated with the original library on PHP 7.4.

## Barcode encoders — modules/barcodes/lib/Symbology.php
- A port of emberlabs Barcode Creator (MIT, © 2011 emberlabs.org; the Code 39 drawing is based on Charles J.
  Scheffold's public-domain generator) and PEAR Image_Barcode2's EAN (PHP License 3.0, © 2005 The PHP Group / Didier
  Fournout); every pixel run checked against the original classes (modules/barcodes/proof).

## Barcode fonts — public/fonts
- SansationLight.ttf (Sansation 1.2, © 2008 Bernd Montag, "free to distribute, personal and commercial"),
  b-de-bonita-shadow.ttf (B de bonita 2.002, deFharo, SIL OFL 1.1, Reserved Font Name "B de bonita"),
  fontawesome-webfont.ttf (FontAwesome 4.0.2, SIL OFL 1.1). **Arial.ttf is left out on purpose**
  (Monotype's licence does not allow passing it on); the sheet uses the device's own Arial.

## Licence texts — public/license
- The texts shown on Settings > License (Radiance POS V3's own notice, Lucide, and the ones above). The old module icons (Elegant Themes'
  Beautiful Flat Icons, GPL-2.0) and their licence were removed on 2026-10-26 (owner: "delete them"); Lucide draws them (#115).

## daterangepicker — public/css/lib/daterangepicker.css
- bootstrap-daterangepicker 2.1.27 (MIT, Dan Grossman): daterangepicker.css exactly as the package ships it.
  Only the stylesheet: ts/rpos-table.ts draws the plugin's markup (presets, Apply / Cancel,
  the start and end boxes, two linked calendars, the time selects) without jQuery or moment (owner, 2026-10-23:
  "bakit nawala yung date picker???").

## Chartist — public/js/lib/chartist*
- Chartist.js 0.9.8 (MIT / WTFPL, Gion Kunz) with chartist-plugin-axistitle 0.0.7, -barlabels 0.0.5,
  -pointlabels 0.0.4 and -tooltip 0.0.17 (MIT / WTFPL): the packages' own .min.js files.
  chartist.min.css holds Chartist's and the tooltip plugin's own rules (labels 1.2rem).


## jsPDF and jsPDF-AutoTable — public/js/lib/jspdf.min.js, public/js/lib/jspdf.plugin.autotable.js
- jsPDF 1.3.5 (MIT, © 2010-2016 James Hall; dist/jspdf.min.js, sha256 `60777f13c397e68e…`) and jsPDF-AutoTable 2.0.17
  (MIT, © 2014 Simon Bengtsson; dist/jspdf.plugin.autotable.js, sha256 `1c8380c4d64b8615…`): byte for byte the packages'
  own files. ts/rpos-export.ts loads them the first time a list's PDF is asked
  for (the layout names them: data-jspdf, data-autotable). Licence texts in public/license.

## tableExport.jquery.plugin — ported in ts/rpos-export.ts and modules/reports/Report_export.php
- tableExport.jquery.plugin 1.10.22 (MIT, © 2015-2021 hhurz), with bootstrap-table 1.18.3's export extension menu: not
  shipped. Its algorithm for JSON, XML, CSV, TXT, SQL, MS-Excel and PDF is ported without jQuery (the lists, in the
  browser) and to PHP (the reports, on the server), so the files come out as the plugin makes them. Licence text in public/license.

## The DR reader — public/js/lib/ocr/rpos-ocr.min.js and the site's /rpos-ocr/v6-tiny/ (#144)
- Loaded only in the supplier paper form (modules/supplier_papers, ts/rpos-papers-ocr.ts), when a DR / invoice
  photo is chosen; never on the cashier's screens. Built on ribs02 by `tools/ocr/build.sh` (esbuild bundle of
  `tools/ocr/entry.mjs`; versions pinned in `tools/ocr/package.json` + `package-lock.json`).
- ppu-paddle-ocr **6.6.1** (MIT, PT Perkasa Pilar Utama) `/web` with ppu-ocv **4.0.0** (MIT) and onnxruntime-web
  **1.23.2** (MIT, Microsoft), its WebAssembly build only (`onnxruntime-web/wasm`, one thread). Bundle sha256
  `0cdc1ae68b33e1bf…`.
- The site's `/rpos-ocr/v6-tiny/` (uploaded once for every shop, outside the releases; tools/ocr/README.md):
  PaddleOCR **PP-OCRv6 tiny** (Baidu, Apache-2.0) `PP-OCRv6_tiny_det.ort` (1.9 MB, sha256 `2816e82d26a09d6a…`),
  `PP-OCRv6_tiny_rec.ort` (4.5 MB, `efc46adf1bde1e05…`), `ppocrv6_tiny_dict.txt` (`2f3717bbd530b681…`), from
  https://huggingface.co/snowfluke/ppu-paddle-ocr-models; onnxruntime-web's `ort-wasm-simd-threaded.wasm` (11.9 MB,
  `45eaee27761ad883…`) and `.mjs` (`90a557d15c02bac4…`). Licence texts: `public/license/rpos-ocr.license`.

## QR Code Generator — public/js/lib/qrcode.js (#171)
- qrcode-generator **2.0.4** (MIT, © 2009 Kazuhiko Arase; npm `dist/qrcode.js`, sha512 checked against the registry's
  integrity, sha256 `79ec86f82856005b…`): byte for byte, plain ES5 (the Windows 7 cashier PCs). ts/rpos-refer.ts
  draws the Refer & earn link's QR with it, its corners softened. Licence text in public/license.

## Leaflet — public/js/lib/leaflet (#204)
- Leaflet **1.9.4** (BSD-2-Clause, © 2010-2023 Volodymyr Agafonkin, © 2010-2011 CloudMade; npm `dist/leaflet.js` and
  `dist/leaflet.css`, the tarball's sha512 checked against the registry's integrity; sha256 `db49d009c841f5ca…` and `a783710282418482…`),
  byte for byte, plain ES5 (the shops' older PCs). Its LICENSE beside it and in public/license. Loaded only when a
  time clock spot's map is on the page (ts/rpos-spot.ts, Settings > Time clock); its marker images are not shipped
  (the pin is our own round dot).
- The map's tiles come from OpenStreetMap's tile server and the address search from OpenStreetMap's place search
  (Nominatim), both © OpenStreetMap contributors (ODbL), credited on every map; they are asked from the browser, at the
  owner's or an admin's own use: a search only when Find is pressed, at most one a second, as their usage policies ask.

## sodium_compat — core/lib/sodium_compat (#178)
- paragonie/sodium_compat **2.5.2** (ISC, © Paragon Initiative Enterprises; https://github.com/paragonie/sodium_compat,
  tag `v2.5.2` = commit `5cbae9d0ad987e01…`, tarball sha256 `2baa8f2d91acc1bc…`): `autoload.php`, `lib/`, `src/` and
  `LICENSE` exactly as tagged (all 49 files checked against the tag's git blobs). Pure PHP libsodium.
- Loaded ONLY when the PHP running a shop has no sodium extension (`Radiance\SupportPass::sodium()`), so Radiance
  support's pass (Ed25519) is still checked. Hostinger's PHP 8.5 dropped the extension on 2026-10-30 and every pass was
  refused as `not_configured`; a host setting can no longer switch support sign-in off. When it runs, the error log says
  so once per request ("this PHP has no sodium extension …"); `no_sodium` is the refusal if neither is there.
  Licence text in public/license.
- Upgrading: fetch the new tag on the ribs02 build server, check every file against the tag's git blobs, replace the
  folder, update this entry and public/license/sodium_compat.version, run tests/SupportSsoTest.php (its no-extension test
  runs `php -n`).

## TypeScript, esbuild and the libraries' types: package.json (#291; build tools only, nothing of theirs ships)
- typescript **7.0.2** (Apache-2.0, Microsoft) checks `ts/` (`tsc`, strict, no emit); esbuild **0.28.2** (MIT, Evan
  Wallace) strips the types and minifies for the release, the same esbuild the CSS has always gone through. Both run on
  ribs02 and in CI only (`tools/build-js.sh`); their pinned versions and hashes are in `package-lock.json`.
- Types only, at the versions in `public/js/lib`: htmx.org **2.0.4** (BSD-0, its own `dist/htmx.esm.d.ts`),
  qrcode-generator **2.0.4** (MIT, its own `dist/qrcode.d.ts`), @types/leaflet **1.9.22** (MIT, DefinitelyTyped) for
  Leaflet 1.9.4. Wired in `ts/types/vendor.d.ts`. The pages still load the vendored files; these packages' code is
  never served.
- Upgrading a vendored library: move its types package to the same version, or correct the file's own `declare`
  for Chartist, jsPDF, the DR reader and the chat preview's libraries, then run `tools/build-js.sh --check`.
