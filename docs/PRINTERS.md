# Printing receipts straight to a thermal printer (#383)

POS v3 web can print a receipt to a 58 mm or 80 mm ESC/POS thermal printer **from the browser, with no driver and no
print window**: over USB (WebUSB), Bluetooth LE (Web Bluetooth) or Bluetooth Classic / USB-serial (Web Serial), in
Chrome or Edge on Ubuntu, Android and Windows. The choice of printer is **this device's own** (`localStorage`, never
saved in the shop). With no printer set, or if sending fails, the page's `window.print()` runs exactly as before.

| File | What |
|---|---|
| `ts/rpos-escpos.ts` | the **reference encoder** `encode(blocks, options) -> Uint8Array` (pure, deterministic) and the page reader `readFeed(element) -> blocks`; `window.RposEscpos` |
| `ts/rpos-printer.ts` | the senders (WebUSB, Web Bluetooth LE, Web Serial), what the device remembers, `window.RposPrinter` |
| `ts/rpos-printer-settings.ts` | Settings > Receipt > Direct printer (this device) |
| `tools/escpos-vectors.mjs` | p310.json -> `tests/escpos/escpos_vectors.json` (blocks and bytes per receipt, 58 and 80 mm); `--bin <dir>` writes sample `.bin` files |
| `tests/escpos/escpos.test.mjs` | unit checks of every fixed rule below and the pinned vectors (`npm run test:escpos`) |
| `tools/escpos-reader-check.mjs` | proof that the browser reader gives the same blocks as `gen_p310.php` (see Testing) |
| `tools/escpos-documents-check.mjs`, `escpos-documents-prep.php` | the same for the readings and slips, on a seeded shop (section 3.1) |
| `tools/linux/thermal-printer-setup.sh` | Ubuntu: the udev rule for WebUSB (and an optional raw CUPS queue) |

The Rust core (radiance-pos-apps#36) ports `encode` **byte for byte**: everything it needs is on this page, and
`tests/escpos/escpos_vectors.json` is the check (every vector's bytes must match, hex, for paper 58 and 80, cut on).

## 1. Input: the blocks

The blocks are the ones radiance-pos-apps' `core/tests/vectors/gen_p310.php` defines (its top comment is their
definition; `p310.json` has real ones):

```
["L", cell]                          a line across the paper
["R", table, [cell, ...], id]        a row of the receipt's table number `table`
["G", file]                          the shop's logo
["B", text, height, modules, bars]   the barcode: its label, height, width in modules, bars = start,width pairs in modules
["V", [cell, ...]]                   a voided sale's VOID mark
cell = [runs, span, align, size, above, below, id]     runs = [[text, bold 0|1], ...]
align "l" "c" "r"; size in percent; above / below "" "solid" "dashed" "thin"
```

`readFeed` makes them from the page's `.radiance-printer-feed` (from its `#receipt_wrapper`) with the same rules as
`gen_p310.php` (`own`, `inherit`, `runs`, `inline_chars`, `rule`, `cell_of`, `walk`), driven by tags, classes, ids and
inline styles (not by computed CSS, so the result is the same in every browser).

Options: `paper` 58 or 80, `cut` true or false, `logo` (optional bitmap, below).

## 2. Output: the byte contract

All numbers are bytes in hex unless said. `W` = characters per line, `DOTS` = dots per line:

| paper | W | DOTS | bytes per raster row |
|---|---|---|---|
| 58 mm | 32 | 384 | 48 |
| 80 mm | 48 | 576 | 72 |

Font A only. The whole job is:

```
1B 40            ESC @           reset
1B 74 00         ESC t 0         code page PC437
<the blocks, in order>
1B 64 04         ESC d 4         feed 4 lines
1D 56 01         GS V 1          partial cut (only when cut = true; a printer with no cutter ignores it)
```

### 2.1 Text to bytes

1. Each run's text is normalised to **NFC** (`String.normalize('NFC')`), then read by Unicode code point.
2. Each code point becomes **one byte**:
   - U+000A stays `0A` (a line break inside a cell);
   - U+0009 (tab) and U+00A0 (no-break space) become `20`;
   - U+0020 to U+007E: itself;
   - U+20B1 (peso sign) becomes `50` ("P");
   - U+2022 (bullet) becomes `2A` ("*");
   - U+2010 to U+2015 and U+2212 (dashes, minus) become `2D`; U+2018, U+2019, U+201A, U+2032 become `27`;
     U+201C, U+201D, U+201E, U+2033 become `22`;
   - a character in the CP437 upper half (the table in `ts/rpos-escpos.ts`, `CP437_HIGH`: byte `80` is C-cedilla ... `FE`;
     U+00A0, the table's `FF`, is a space as above) becomes its byte (n-tilde `A4`, N-tilde `A5`, e-acute `82`,
     middle dot `FA`);
   - anything else (an emoji, a euro sign, a control character) becomes `3F` ("?"), once per code point.
3. Every character carries its run's bold flag.

### 2.2 Word wrap, alignment, a printed line

`wrap(text, width)`: width = max(1, width).

1. Cut the text at every `0A` into paragraphs.
2. Cut a paragraph at **every single space** into words (so two spaces give an empty word between them and are kept
   while the line has room).
3. Greedy: `line` starts as none. For each word:
   - longer than `width`: if the line is not none and not empty, push it; cut the word into pieces of `width`
     characters, push every full piece, and the rest (maybe shorter, maybe empty) becomes the line;
   - line is none: the word is the line;
   - `len(line) + 1 + len(word) <= width`: the line is `line + " " + word`;
   - otherwise push the line, and the word is the new line.
4. At the end of the paragraph push the line (an empty paragraph gives one empty line).
5. Every line loses its **trailing spaces**.

`place(line, width, align)`: room = max(0, width - len(line)); `r`: room spaces before the line; `c`: floor(room / 2)
spaces before it; `l`: as it is. Padding spaces are never bold.

A printed line = its bytes, with bold switched on and off along it, then `0A`:

- when a character's bold differs from the current state: `1B 45 01` (on) or `1B 45 00` (off) before it (state starts off);
- at the end of the line, if bold is still on: `1B 45 00`;
- then `0A`.

### 2.3 Size

A cell with `size >= 150` is **double**: its room is `floor(W / 2)`; each of its lines is printed as
`1D 21 11` + the line + `0A` + `1D 21 00` (so a normal line follows every double line). Alignment is counted in
that half width. Below 150 (the receipts use 100 and 90) the cell is normal. In a table row the size is ignored
(table cells are always normal size).

### 2.4 The blocks

**`L`**: if `above` is not empty, the rule line; then the cell's lines (wrapped to its room, placed by its `align`,
trailing spaces cut, printed as above); then the `below` rule. A cell with **no runs at all** and a rule (a reading's
dividing line) prints only its rule(s), no blank line.

**Rule lines** (a full-width line): `solid` and `thin`: `W` times `2D` ("-"); `dashed`: "-" at even positions,
space at odd positions, `W` characters, trailing space cut (`- - - ... -`); the void mark's rule is `W` times `3D`
("="). A rule line is **not printed when the line just before it was the same kind of rule** (a row's bottom rule and the
next row's top rule print once). Any other printed line, a barcode or a logo clears that memory.

**`R`**: consecutive `R` blocks with the **same table index** are one table, laid out as in 2.5.

**`B`** (barcode), `[text, height, modules, bars]`:
1. `scale` = 2 if `modules * 2 <= DOTS`, else 1. `width` = min(DOTS, modules * scale). `left` = floor((DOTS - width) / 2).
2. `height` = max(1, min(height, 80)) dot rows.
3. One row of `DOTS / 8` bytes, the leftmost dot the high bit: for each `(start, width)` in `bars`, every `x` from
   `start * scale` up to (not including) `(start + width) * scale`, and under the drawing's `width`, sets dot `left + x`
   to 1 (black). Every one of the `height` rows is that row.
4. `GS v 0`: `1D 76 30 00 xL xH yL yH` + the rows. `xL xH` = `DOTS / 8` little endian (`30 00` for 58 mm, `48 00` for
   80 mm), `yL yH` = the number of rows little endian (`50 00` for 80 rows).
5. If `text` is not empty: its first wrapped line, placed centred, printed as a normal line.

**`G`** (logo): prints nothing unless `options.logo` is given: `{width, height, data}`, one bit per dot, each row
`ceil(width / 8)` bytes (the left dot the high bit, 1 = black). It is placed in a full-width raster the way the barcode
is (`left = floor((DOTS - min(width, DOTS)) / 2)`, dots beyond `DOTS` are cut) and sent as one `GS v 0` with
`height` rows. The browser makes the bitmap from the receipt's `<img>` (`ts/rpos-printer.ts`, `logoBitmap`): drawn
on a white canvas scaled by `min(1, DOTS / naturalWidth, 160 / naturalHeight)`, a dot is black when its alpha is over 127 and
its luminance `0.299 R + 0.587 G + 0.114 B` is under 128. The vectors are made with no logo.

**`V`** (void mark): a `=` rule; each cell of the list printed with its own size and bold but **centred** (the title
cell is size 200, so double); a `=` rule.

### 2.5 Tables

The block form has no column widths, so they come from the content. Input: the table's rows, each a list of cells with
a `span` (at least 1). Steps:

1. `N` = the largest sum of spans over the rows (the number of columns). A cell starts at the column given by the sum of
   the spans before it in its row. A row with fewer than `N` columns simply ends early.
2. For every column `c >= 1`: `natural[c]` = the longest line (a `0A` ends a line; length in characters after 2.1) of any
   cell with `span = 1` that starts at `c`; 0 if none. Cells that span columns, and the cells of column 0, do not count.
3. `first` = `W - sum(natural[1..N-1]) - (N - 1)` (one space between columns). `widths[0] = first`, `widths[c] = natural[c]`.
4. **Stacked** when `N > 1` and `first < 10`. If stacked, the widths of columns `1..N-1` are shortened until
   `sum(widths[1..N-1]) + max(0, N - 2) <= W`: repeatedly take one character off the widest of them (the leftmost when equal).
5. A cell's width is the sum of the `widths` of the columns it covers plus one per gap inside it (at least 1).
6. Each row, in order:
   1. the row's `above` rule = the first non-empty `above` among its cells (printed with the rule memory of 2.4); its
      `below` rule likewise, printed after the row.
   2. **Not stacked** (or a stacked row with one cell): wrap every cell to its width; the row has as many lines as its
      tallest cell; each line is the cells side by side, one space between neighbours, each placed in its width by its
      `align` and padded with spaces to that width; then the line is cut to `W` characters and its trailing spaces
      cut; printed as a normal line. Missing lines of a shorter cell are empty.
   3. **Stacked** with more than one cell:
      1. Lay the other cells out as in 6.2 (starting at the column after the first cell's span), moved right so they
         end at the paper's right edge: they get `W - (sum of their widths + gaps between them)` spaces of lead. This
         gives `others`, a list of lines (each with its trailing spaces cut but its leading spaces kept).
      2. The first cell is wrapped to `W` (`head`; no lines at all when it has no text: an item's price row has an
         empty first cell).
      3. **One line**: when `head` is exactly one line and `others` has at least one line, let `p` be the index of the
         first non-space character of `others[0]`. If `p` exists and `len(head[0]) + 1 <= p` (the first cell, a single
         line, ends at least one space before where the others begin), print ONE line: `head[0]`, spaces up to column
         `p`, then `others[0]` from column `p` on (the first cell is at column 0 whatever its `align`). Its trailing
         spaces are cut; then print `others[1..]` as normal lines.
      4. Otherwise (the first cell wraps, has a line break, or leaves no room): print `head` lines, each placed by the
         first cell's `align` with trailing spaces cut, then every line of `others`.
7. A table's rows are printed one after the other; the next block (or a different table index) ends the table.

Worked example of the one-line rule (58 mm; Price 7, Qty 3, Amount 10, so `first = 9` and the table is stacked):

```
Item      Price   Qty     Amount
          P999.00 1      P999.00
Cash Payment          -P1,000.00
TOTAL:    4 Items      P1,034.53
A very long item name that wraps
                           P5.00
```

Worked example (58 mm, widths: Price 5, Qty 3, Amount 6, so `first = 15`, not stacked):

```
Item            Price Qty Amount
Biogesic 500mg
                P6.50 1    P6.50
CHANGE                    P13.50
```

The default receipt (C1 since #404, `modules/sales/views/receipt_default.php`) is a table of two columns (three with
the taxed mark), so `first` is the paper less the longest amount and every amount ends in the same column. Its
indents are `&nbsp;` (U+00A0 prints as a space and is not collapsed), and "TOTAL&nbsp; n Items" keeps its two spaces:

```
--------------------------------
Mefenamic Acid 500mg Capsule
  8 x P8.00             P64.00 T
Losartan Potassium 50mg Tablet
  35 x P14.00          P490.00
--------------------------------
TOTAL  2 Items         P554.00
GCASH                  P554.00
CHANGE                   P0.00
--------------------------------
VATable Sales           P57.14
VAT Amount (12%)         P6.86
VAT-Exempt Sales       P490.00
Zero-Rated Sales         P0.00
```

## 3. Sending: what each transport does

`ts/rpos-printer.ts`. The bytes are cut into chunks and sent in order; nothing is retried except where said.

| Transport | API | Connect | Chunk | Pause | After the job |
|---|---|---|---|---|---|
| USB | WebUSB | `usb.requestDevice({filters: [{classCode: 7}]})`, or the one `usb.getDevices()` lists with the saved vendor/product/serial; `open()`, `selectConfiguration(1)` if none, claim the interface with an alternate of class 7 that has a **bulk OUT** endpoint | 4096 bytes per `transferOut` | none (USB flow control) | `releaseInterface`, `close` |
| Bluetooth LE | Web Bluetooth | `bluetooth.requestDevice({acceptAllDevices: true, optionalServices})`, or `bluetooth.getDevices()` with the saved id; `gatt.connect()`; the first characteristic with write or write-without-response in the first of these services that has one: `000018f0-0000-1000-8000-00805f9b34fb`, `e7810a71-73ae-499d-8c15-faa9aef0c3f2`, `49535343-fe7d-4ae5-8fa9-9fafd205e455`, `0000ff00-0000-1000-8000-00805f9b34fb` | 100 bytes; when a write fails the chunk is halved (down to 20) and tried again | 20 ms after each chunk | the link stays up (it survives page swaps) |
| Serial (Bluetooth SPP, USB-serial) | Web Serial | `serial.requestPort({allowedBluetoothServiceClassIds: ['00001101-0000-1000-8000-00805f9b34fb']})`, or `serial.getPorts()` with the saved USB ids; `open({baudRate: 9600})` (a Bluetooth port ignores the rate) | 1024 bytes per `write` | none | `close` |

BLE writes use `writeValueWithoutResponse` when the characteristic and the browser have it, else
`writeValueWithResponse` (or `writeValue`).

What the device remembers (`localStorage`): `rpos_direct_printer` (`{kind, name, vid, pid, serial, id}`),
`rpos_direct_paper` (`58` or `80`, default 58), `rpos_direct_cut` (`0` = no cut, default on). **Connect** in Settings
opens the browser's chooser and the link, sends nothing, and saves the choice; **Test print** sends a test slip (shop
name at double size, the time, `n-tilde N-tilde e-acute peso P`, a 1234567890 ruler of W characters, bold, normal,
double).

Printing from the pages (`ts/rpos-sales.ts`, `ts/rpos-receivings.ts`): the Print button, and print-after-sale at the
page's load, call `RposPrinter.print(gesture, done)`. With no printer set: `window.print()`. With one: the page's
receipt is read, encoded and sent; if the page has no receipt, or sending fails (a toast says why, in the page's
language, except when the person just closed the browser's chooser), `window.print()` runs. The Print button's tap is the
gesture that lets the browser ask for a printer again when it can't find the saved one without asking; the print at page
load has no gesture, so a browser that needs a tap falls back to `window.print()` there.

Wired: the sale's receipt (`sales/receipt`, all five templates), a void slip (`sales/void_slip`), a receiving's
receipt (`receivings/receipt`), the BIR **X-Reading and Z-Reading** print view (`reports/bir/x_reading|z_reading?format=print`),
the **cash count slip** (`cashups/slip/<id>`) and the **e-wallet service slip** (`cashups/ewallet_slip/<id>`). Receipts
have `.radiance-printer-feed`; the readings and slips carry `data-rpos-escpos` on their `<main>` (no style on it: the
page looks the same on screen and in `window.print()`), their Print button calls `RposPrinter.print(true)` when the
scripts are there, and `window.print()` otherwise. Not wired, still `window.print()`: Daily Sales' list print
(`data-rpos-print`: it prints the page's list, not a receipt), orders (`orders/show`), the other reports, the other BIR
forms (A4), certificates, the document view (`sales/document`).

### 3.1 Document printouts (readings and slips)

A feed with `data-rpos-escpos` is read in **document mode** (`readFeed`): the same functions as for receipts, plus:
`header`, `main`, `section`, `article`, `dl`, `dt`, `hr` and `h1` to `h6` are blocks; `hr` is a block `["L", cell]` with no
runs and `above = "dashed"`; headings, `strong`, and the classes `rpos-cashup-slip-shop|title|sub|deleted|shift|strong`,
`rpos-bir-tape-heading|title|mark` are bold; `rpos-cashup-slip-head|verdict|printed|signs` and
`rpos-bir-tape-head|title|mark|foot` are centred; a `th` is not bold by itself; in a table, a `td` after the first cell
is right aligned (a `rpos-cashup-slip-note` stays left); `h2.rpos-cashup-slip-sub` has a dashed rule above; a signature
line (`rpos-cashup-slip-sign-line`) is 24 underscores and a line break; a reading's line (`.rpos-bir-tape-line`: `dt` label,
`dd` value) is one `R` row of its own table (label left, value right); an `article` (one reading) is followed by a blank
line. U+2022 (the masked number's bullets) is a `*`. The reader was checked on real rendered pages
(`tools/escpos-documents-check.mjs`): 32 pages (X readings of three days, the open Z and closed Zs, three cash count
slips, one A4 slip, three e-wallet slips, en-US and tl-PH) read with every printed character present, in order.
Vectors: `tests/escpos/escpos_document_vectors.json` (16: `name`, `kind` x_reading / z_reading / cashup_slip /
ewallet_slip, `language`, `blocks`, `bytes` for 58 and 80 mm).

### 3.2 The on-screen printer's feed runs with the paper (#388)

When this device prints straight to its printer, the receipt page's printer animation follows the real printer
(`ts/rpos-printer.ts`, `public/css/rpos-sales.css`; motion only, the receipt at rest is unchanged):

- while the printer connects, the receipt waits at the printer's slit and the LED blinks (`rpos-sync-wait` on
  `.radiance-printer`; for a print after a sale a tiny inline script in the receipt page adds it before the first paint);
- the feed starts the moment the bytes start going out (`onStart` of the sender: after the USB interface is claimed, the BLE
  characteristic found, or the serial port opened) and lasts as long as the paper takes (`rpos-sync-run`,
  `--rpos-sync-ms`), in `paperMm / 3` steps (8 to 400), the stepped look;
- **paper length from the bytes** (`RposEscpos.paperDots`): every `0A` is one line of **30 dots** (Font A is 24 dots
  high plus the printer's default line spacing); `GS ! n` makes a line `(n & 15) + 1` times as tall (a double size line is 60);
  every `GS v 0` raster is its row count (the data is skipped); `ESC d n` is `n` lines; 8 dots to the mm;
- **speed**: `PAPER_MM_PER_S = 60` mm/s (a named constant in `ts/rpos-escpos.ts`; the XP-58 class of printers is 50 to 90),
  so a 120 mm receipt takes 2 s;
- if sending is slower than the paper (BLE), the feed holds one step short of the end until the last byte is sent, then
  finishes; the LED stops blinking when both are done (`rpos-sync-done`);
- the Print button replays it with each direct print; any failure, a print with no printer set, `window.print()` or the
  fallback after an error: the classes come off and the page's own animation and timing are exactly as before; reduced
  motion: no motion at all.

## 4. Setup per system

Chrome or Edge, at an address that is HTTPS (or `localhost`): the three APIs need a secure page. A page asks for the
printer once (Settings > Receipt > Direct printer > Connect); after that it finds it again by itself where the browser
allows.

### Ubuntu / Linux (USB)

WebUSB needs the logged-in user to own the printer's USB node. Run once: `sudo bash tools/linux/thermal-printer-setup.sh`
(it writes `/etc/udev/rules.d/70-radiance-thermal-printer.rules`: `TAG+="uaccess"` for every USB device that has a
printer-class interface, `ENV{ID_USB_INTERFACES}=="*:0701*"`, and reloads udev; run again and nothing changes), then
unplug and plug the printer. If you also want other programs to print to it, `--cups usb://...` (from `lpinfo -v`) adds
a raw CUPS queue. The Linux kernel's `usblp` driver, and CUPS' USB backend, may be bound to a printer-class interface; if
Chrome says the device is busy or access is denied after the rule is in, stop the CUPS job or queue using it
(`lpstat -t`), unplug and plug, and try again (`sudo modprobe -r usblp` for a printer no program needs through the
kernel). Bluetooth LE and Serial need nothing but Chrome's Bluetooth.

### Windows

Windows' `usbprint.sys` owns USB printers, so Chrome's WebUSB **cannot claim** a USB printer unless its driver is
replaced with WinUSB (Zadig), which also stops Windows printing to it: not recommended in a shop. Use **Bluetooth LE in
Chrome** (Connect by Bluetooth; the printer must be advertising, not paired as Classic only), or **Bluetooth Classic via
Web Serial** (Connect by serial: pair the printer in Windows first; the chooser lists it by its SPP service), or the
Windows app.

### Android

Chrome: **Bluetooth LE** (Connect by Bluetooth, location permission may be asked by Android) or **USB OTG** with
WebUSB (Connect by USB; plug the printer in with an OTG cable; Android asks to let Chrome use it). Web Serial is not in
Chrome for Android.

### Bluetooth Classic on a desktop

Desktop Chrome, **Web Serial**: pair the printer in the system's Bluetooth settings first (PIN usually `0000` or
`1234`), then Connect by serial or Bluetooth classic: the browser's chooser lists the paired printer's serial port.

### The XP-58 / JP58H / YICHIP POS58 tested here

USB `0fe6:811e` "YICHIP POS58 Printer" (printer class 07/01/02, bulk OUT endpoint 1, interrupt IN 0x81) printed raw
ESC/POS sent to endpoint 1. Bluetooth name `JP58H-BDAC`: SPP (`00001101-...`) and BLE with service `000018f0-...`
(write characteristic usually `00002af1-...`) and `e7810a71-73ae-499d-8c15-faa9aef0c3f2` (write characteristic
usually `bef8d6c9-9c21-4c9e-b632-bd58c1009f9f`).

## 5. Testing

On ribs02 (`ribs` skill), never the laptop:

```
npm ci && npm run check && npm run build
npm run test:escpos                     # builds, then the unit checks and the pinned vectors
node tools/escpos-vectors.mjs <p310.json>                 # remake tests/escpos/escpos_vectors.json
node tools/escpos-vectors.mjs <p310.json> --bin <dir>     # sample .bin files for the real printer (58 mm, cut on)
```

`p310.json` is radiance-pos-apps `core/tests/vectors/p310.json` (made by its `gen_p310.php`). The vectors are one
receipt per case, language, template and voided or not.

The reader's proof (`tools/escpos-reader-check.mjs`, header says how): a scratch copy of `gen_p310.php` also dumps each
receipt's HTML; the reader runs on that HTML in headless Chrome and its blocks must equal what PHP's HTML5 parser gave.
721 of 721 receipts (all five templates, voided ones, en-US and tl-PH) were equal.
