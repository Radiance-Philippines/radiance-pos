# modules/table: the shared list table

Every list screen (items, customers, suppliers, employees, kits, gift cards, sales, expenses...) is a
bootstrap-table. This module draws the table on the server, with bootstrap-table's markup and classes, so the
Radiance CSS (`public/css/*.css`: `.bootstrap-table`, `.fixed-table-container`, `.table`, pagination) draws it,
and HTMX fetches the rows. `modules/items` is the first user.

What a list gets:

| | |
|---|---|
| sort | a click on a header: ascending, then descending; only whitelisted columns (SQL `ORDER BY` from the whitelist, never from the request); equal values in id order |
| search | as you type, one request per typed burst (`hx-trigger="input changed delay:300ms"`: also catches paste and the clear button); `LIKE '%text%'` on each search column, OR-ed, with `%`, `_` and `!` escaped (`ESCAPE '!'`), bound parameters; a new search starts at page 1 |
| pages | page sizes 10 / 25 / 50 / 100 (and the shop's `lines_per_page` if it is another number; it is the default), the menu cut as bootstrap-table's smartDisplay (a size shows if it is the first or the one before it is under the row count: 4 rows offer 10, 30 rows 10 / 25 / 50); "Showing 1 to 25 of 1444 rows"; bootstrap-table's page links (`1 2 3 4 5 ... 58`); a page past the end shows the last page; none of it under an empty list |
| selection | row checkboxes (`ids[]`), select-all for the page, a click on a row ticks it (clickToSelect), `.selected` rows; toolbar buttons marked `data-rpos-needs-selection` are enabled only with a selection |
| columns | the column chooser, remembered per employee in localStorage (`localStorage[employee]["rpos-table:<list>"][field]`) |
| export | the "Export data" menu (bootstrap-table's export extension with exportDataType `basic`): JSON, XML, CSV, TXT, SQL, MS-Excel and PDF of the page on screen with the columns shown, made in the browser by `ts/rpos-export.ts` with tableExport.jquery.plugin's rules, byte for byte the plugin's files (PDF: jsPDF + AutoTable), named `<export_name>.<ext>` |
| sticky header | a copy of the head fixed at the top of the window while the table scrolls under it, as wide as the table's box (the 1170 px cap in tailwind.css is lifted), sorting works from it |
| phones (< 768 px) | each row is bootstrap-table's card view, built from the cells by `rpos-table.js` and drawn by `widgets.css` / `tailwind.css`: the select box in the corner, every shown column's title over its value (empty values left out), the first shown column whose key ends in `name` as the headline, the untitled columns as bordered buttons under a divider; a tap on the card ticks it, its edit button opens the record; an empty list's message in the dashed box |
| dialog | `dialog_link()` opens a record form in the slide-over dialog (`modal-dlg`), as a native `<dialog>` |
| toasts | top centre (C-091), above an open dialog |

## Files

| File | What |
|---|---|
| `Table.php` | the Trongate module (not reachable by URL): `query()`, `define()`, `dialog()` (`assets()` now prints nothing: the layout loads the files) |
| `Table_query.php` | the SQL: whitelisted sort, search, paging, count. No framework, unit-tested (`tests/TableQueryTest.php`) |
| `Table_list.php` | the markup: toolbar, table, pagination, toolbar widgets (date range, multi-select), the dialog link, the export menu (`tests/TableListTest.php`) |
| `views/dialog.php` | the dialog and the toast container: `Table::dialog()` prints them once per request and the layout calls it at the end of the body, so every page has them |
| `public/css/rpos-table.css` | bootstrap-table's base rules, the sticky header, cards, dialog, toasts, the skeleton bars. The layout loads it on every page |
| `public/css/rpos-motion.css`, `ts/rpos-motion.ts` | every screen's loading states and motion, one system: the skeleton shapes put where something loads (only after 0.2 s), content coming in, menus opening and closing, the press; all off under reduced motion. The layout loads them on every page |
| `ts/rpos-table.ts` | the browser part of the list: dropdowns, columns, selection, sticky header, phone cards, date range, export, highlight |
| `ts/rpos-dialog.ts` | the dialog (open, title, footer buttons, Submit / New, Enter, Esc, close), toasts, small form helpers |
| `ts/rpos-export.ts` | the Export data menu's seven files (tableExport.jquery.plugin's algorithm on the table's cells; `window.rposExport.file(list, type)`); the PDF libraries in `public/js/lib` load on the first PDF |

Wording: `bootstrap_tables_lang.php`, `common_lang.php`, `datepicker_lang.php`, and the module's own
`rpos_table_lang.php` (en-US and tl-PH, same keys). Load `bootstrap_tables`, `datepicker` and `rpos_table` in the
module that draws a list.

## Using it from a module

```php
class Items extends Trongate
{
    public function index(): void
    {
        $list = $this->list($_GET);
        $this->templates->radiance([
            'view_module' => 'items', 'view_file' => 'manage',
            'table_html' => $list->render($toolbar_html, $list->fetch(new Db(), $_GET)),
            'dialog_html' => $this->table->dialog(),            // print once: dialog + toasts
        ]);
    }

    public function search(): void   // GET: the rows again (HTMX), with the state it keeps
    {
        $list = $this->list($_GET);
        echo $list->body($list->fetch(new Db(), $_GET), true);
    }

    private function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'items.item_id, items.name, items.unit_price, item_quantities.quantity',
            'from' => '{items} items JOIN {item_quantities} item_quantities ON item_quantities.item_id = items.item_id AND item_quantities.location_id = :location_id',
            'where' => ['items.deleted = :deleted'],                  // AND-ed
            'params' => ['location_id' => 1, 'deleted' => 0],
            'sortable' => ['items.item_id' => 'items.item_id', 'name' => 'items.name', 'unit_price' => 'items.unit_price'],
            'search' => ['items.name', 'items.item_number'],          // LIKE '%text%', OR-ed
            'default_sort' => ['items.item_id', 'asc'],               // a key of sortable
            'tiebreak' => 'items.item_id',                            // unique: pages never repeat a row
            // 'group_by' => 'items.item_id',                         // optional: then the count counts groups
        ]);

        return $this->table->define([
            'id' => 'items',                                          // DOM ids items-table, items-body, items-query, items-grid
            'url' => rpos_url('items/search'),
            'export_name' => 'items',                                 // optional: the Export data menu, its files items.json, items.csv...
            'query' => $query,
            'key' => 'item_id',                                       // the row's id: data-uniqueid, the checkbox value
            'page_size' => (int) \Radiance\AppConfig::get('lines_per_page', '10'),
            'storage_key' => (string) $_SESSION['rpos_person_id'],    // whose column choices
            'no_rows' => \Radiance\Lang::line('items_no_items_to_display'),
            'selectable' => true,                                     // row checkboxes (default)
            'prepare' => fn (array $rows): array => $rows,            // optional: add data to a page of rows (one query, not one per row)
            'columns' => [
                'items.item_id' => ['title' => 'ID', 'field' => 'item_id'],
                'name' => ['title' => 'Item Name'],
                'unit_price' => [
                    'title' => 'Retail Price',
                    'value' => fn (array $r): string => rpos_e(\Radiance\Money::format((int) $r['unit_price'])),  // HTML, escaped by you
                ],
                'edit' => [                                           // no title: an action column (not in the chooser; exported empty)
                    'title' => '',
                    'value' => fn (array $r): string => Table_list::dialog_link(rpos_url('items/view/' . (int) $r['item_id']), 'Update Item', '<span class="glyphicon glyphicon-edit"></span>', ['submit' => 'Submit']),
                ],
            ],
            'card_line' => fn (array $r): string => rpos_e(\Radiance\Money::format((int) $r['unit_price'])),   // optional: a one-line summary (HTML), not drawn (the card view shows the columns), unless 'compact_cards'
        ]);
    }
}
```

A column: `title` (text, already in the person's language), `field` (the row key shown, escaped; default the
column's key), or `value` (a function returning **escaped HTML**; the export reads it as tableExport reads
the cell), `card` (the cell's `data-card`: `action` for an untitled column, `open` on the edit link; the phone card
picks its headline and buttons itself), `class`, `switchable`
(in the column chooser; default true for titled columns), `sortable` (default: the key is in the query's
`sortable`; a column can only sort if the query allows it).

`compact_cards => true` (Settings > Table): a phone card is the headline, `card_line` as one muted line and a
select box; the other columns stay out of the card. The untitled column's buttons (put them in a
`<div class="rpos-row-actions" data-rpos-more="Actions for X">`) open in a bottom sheet from the card's ⋯ button or a tap
on the card; on a laptop and a tablet they stay in the row, right-aligned.

### The toolbar

`render($toolbar_html, ...)` puts the module's toolbar inside the list's `<form>`: every named field in it goes with
every request (filters), and a `change` refreshes the list. Mark a field that must not refresh the list with
`data-rpos-local="1"`. Use `id="toolbar"` (the CSS lays it out on phones). Ready-made widgets:

- `Table_list::date_range($start, $end, $ranges, $date_format)`: the date range field, sending `start_date`
  and `end_date` (YYYY-MM-DD); `$ranges` = label => [from, to] (see `Items_list::date_ranges()` for the shops' list).
- `Table_list::multiselect($name, $id, $options, $selected, $none_text)`: the "[Select]" multi-select, sending `$name[]`.
- A bulk button: `data-rpos-needs-selection`, and `hx-include="#<id>-body input[name='ids[]']:checked"`. A POST from a
  toolbar button also sends the list's form (filters, sort, page), so it can answer with `$list->body(...)` directly.

### Requests

The list sends `search`, `sort` (a key of `sortable`), `order` (`asc`/`desc`), `limit`, `offset` and the toolbar's
fields. Anything else in `sort`/`order` falls back to the default; `limit` outside the page sizes falls back to the
shop's; `offset` is put on a page and inside the result.

### Dialogs and events

- `Table_list::dialog_link($url, $title, $inner_html, $buttons, $tag = 'a', $class = 'modal-dlg', $loading = '')`: a
  link (or a button) that GETs `$url` into the dialog. `$buttons`: `['submit' => label]`, add `'new' => label` for a
  "New ..." dialog (saves and stays open); none = a Close button. Enter in a field presses the default button: the
  form's wrapper says which with `data-rpos-dialog-default="submit|new|close"`. `$loading` is the skeleton shown while
  the dialog loads when its content is not a form's fields: `rows`, `board`, `tables`, or two joined (`fields+rows`);
  `data-rpos-dialog-width="750"` on the link opens it at the width its content will give it.
- The form in the dialog: `hx-post`, `hx-target` its own wrapper, `hx-swap="outerHTML"`, `hx-sync="this:drop"`,
  `data-rpos-dialog-form`, and a hidden `<input name="rpos_action" data-rpos-action>` (`submit` or `new`).
  `data-rpos-confirm="..."` with `data-rpos-confirm-when="#a, #b"` asks first when one of those fields is filled.
- The server answers a problem with the form again (status 200, messages in `#error_message_box`, fields
  `.has-error`), and success with `HX-Trigger` events and `HX-Reswap: none`:
  - `rpos-toast`: `{"type": "success"|"danger", "message": "..."}`;
  - `rpos-table-refresh`: `{"table": "<id>", "highlight": "12:15"}`: the list reloads with its own filters and page,
    and lights up those rows for a moment;
  - `rpos-dialog-close`: `true`.
  Keep the HX-Trigger JSON ASCII (`json_encode` without `JSON_UNESCAPED_UNICODE`): a header is read as Latin-1.

## Notes

- Trongate picks module assets by the URL's path only (radiance-pos engine patch), so a search containing `_module`
  or `/vendor/` reaches the list.
- The stylesheet and scripts are static files in `public/` loaded by the layout's `<head>`, cached by change time.
