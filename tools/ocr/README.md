# The DR reader (#144)

Owner, 2026-10-28: "scanning it will run a ocr model from china most leightweight. with limitation." Dialog: **in
the browser**, **pre-fill + DR photos only**.

When the owner chooses a DR / invoice **photo** in Receivings > Supplier papers > Add a paper, PaddleOCR's
**PP-OCRv6 tiny** (Baidu; the lightest PaddleOCR model) reads it **on the owner's own phone or PC**
(onnxruntime-web, WebAssembly, one thread). The lines it read go to the shop (`supplier_papers/read`,
`core/Papers::read_dr`), which picks out the DR number, the date, the total and the supplier; the form fills in the
fields the owner has not typed, marked to be checked. Nothing is saved until Save. A PDF, a spreadsheet or a statement
is typed in. A total line that does not read cleanly leaves the total empty (never a guess).

Measured 2026-10-28 on the laptop: about 2–5 s a photo after the first time; the first time downloads ~18 MB once
(the browser keeps it).

## Files

| Where | What | Made by |
|---|---|---|
| `tools/ocr/entry.mjs` | `window.RposOcr.read(canvas, base)` | (source) |
| `public/js/lib/ocr/rpos-ocr.min.js` | the bundle (116 KB) | `build.sh` |
| the site's `public_html/rpos-ocr/v6-tiny/` | the models, the dictionary, onnxruntime's wasm + loader, `.htaccess` (types, a year's cache) | `build.sh` → uploaded once |
| `dev/site/rpos-ocr/v6-tiny/` | the same, for a local run (dev/router.php serves `/rpos-ocr/`) | copied from `build.sh`'s out |

## Build (ribs02, never the laptop)

```sh
rsync -a tools/ocr/ ribs:/srv/build/rpos-ocr/kit/
ssh ribs 'bash -s' < tools/ocr/build.sh
rsync -a ribs:/srv/build/rpos-ocr/out/rpos-ocr.min.js public/js/lib/ocr/
rsync -a ribs:/srv/build/rpos-ocr/out/site/ dev/site/rpos-ocr/v6-tiny/
rsync -a ribs:/srv/build/rpos-ocr/kit/package-lock.json tools/ocr/
```

## The site's files (once, and again only when the models change)

The models live outside the releases so a release stays small: upload `out/site/` (with its `.htaccess`) to
`~/domains/posv3.radianceph.com/public_html/rpos-ocr/v6-tiny/` (the owner's go first: it is the live site), then
check `https://posv3.radianceph.com/rpos-ocr/v6-tiny/ppocrv6_tiny_dict.txt` answers 200. A new model goes to a new
folder (`v7-tiny/`) and `Supplier_papers::OCR_BASE` changes with the release, so a browser's cache never mixes them.
