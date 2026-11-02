<?php
/**
 * A report's table: the rows stay on the server (Report_snapshot) and the
 * table is drawn a page at a time with modules/table's markup, page links and page sizes, so the Radiance CSS draws
 * it as a bootstrap-table and modules/table's script gives it the column chooser and the dropdowns:
 * - the columns are the report model's (Report_catalog), their figures formatted as the reports print them
 *   (Report_format); Comments starts hidden and stays in the column chooser (8496173);
 * - it opens sorted by its date column, newest first (d09de4d), else in the engine's order; a click on a
 *   header sorts ascending, the next one descending, equal values keep the report's order (a stable sort, as
 *   bootstrap-table's). date_sorter compares the dates; number_sorter the digits of the figure; any other column
 *   compares its text in the locale's order, and a money or quantity column its value (never the text, so
 *   "999" comes before "1,234");
 * - a detailed report's rows open their lines (the + / - of bootstrap-table's detail view), with the reward points
 *   when the shop gives them; the edit link opens the sale's Update or the receiving's Edit dialog.
 * Plain PHP (no framework, no connection), unit-tested.
 */
final class Report_table
{
    /** @var list<array<string, mixed>> */
    private array $columns;

    /**
     * @param array<string, mixed> $definition id, url (rows), export_url, storage_key, page_size, columns (resolved:
     *   key, title, sorter, sortable, visible, engine), details (resolved detail columns or null), edit (callable(row):
     *   string, HTML) or null, no_rows, rewards (bool), uniqueid (row key), links (optional: [column key, callable(the
     *   page's rows): array<row id, string HTML>]: links drawn after that column's figure, e.g. a receiving's DRs, #205),
     *   after (optional: [column key, callable(row): string HTML]: a small line under that column's figure in each row,
     *   e.g. My Dashboard's "After expenses" per branch, #211; on the screen only, as the totals' "After tax")
     */
    public function __construct(private array $definition, private Report_format $format)
    {
        $this->columns = $definition['columns'];
    }

    public function id(): string
    {
        return (string) $this->definition['id'];
    }

    /**
     * The columns of a report: the catalog's titles and sort rules over the engine's formats (a column the engine
     * does not give is left out); Item ratings gets one column per stock location after the name
     * @param list<array<string, mixed>> $catalog Report_catalog columns
     * @param list<array<string, mixed>> $engine the answer's columns
     * @param array<string, string> $locations location id => name (Item ratings)
     * @param callable(string): string $line
     * @return list<array<string, mixed>>
     */
    public static function resolve(array $catalog, array $engine, callable $line, array $locations = []): array
    {
        $by_key = [];
        foreach ($engine as $column) {
            $by_key[(string) $column['key']] = $column;
        }
        $out = [];
        foreach ($catalog as $i => $column) {
            if (!isset($by_key[$column['key']])) {
                continue;
            }
            $out[] = $column + ['engine' => $by_key[$column['key']]] + ['title_text' => $line($column['title'])];
            if ($i === 0 && $locations !== []) {
                foreach ($locations as $id => $name) {
                    if (isset($by_key[(string) $id])) {
                        $out[] = ['key' => (string) $id, 'title' => '', 'title_text' => (string) $name, 'sorter' => null, 'sortable' => true, 'visible' => true, 'engine' => $by_key[(string) $id], 'zero_when_null' => true];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The request's sort, order, page size and offset (bootstrap-table's), clamped into the rows. bootstrap-table
     * sorted its rows where they stood, so every sort kept the order of the one before for equal values (Sold By
     * after the default newest first lists each seller's sales newest first): "sorts" carries those earlier sorts,
     * newest first, one per column. None yet = the first date_sorter column newest first (d09de4d), else the
     * engine's order. A sort keeps the page, as bootstrap-table's did.
     * @return array{sort: string, order: string, limit: int, offset: int, page: int, sorted: bool, search: string, sorts: list<array{0: string, 1: string}>}
     */
    public function state(array $get, int $total): array
    {
        $sortable = [];
        foreach ($this->columns as $column) {
            if ($column['sortable']) {
                $sortable[$column['key']] = true;
            }
        }
        $history = [];
        foreach (explode(',', is_string($get['sorts'] ?? null) ? $get['sorts'] : '') as $item) {
            [$key, $order] = array_pad(explode(':', $item, 2), 2, 'asc');
            if (isset($sortable[$key]) && !isset($history[$key]) && count($history) < 20) {
                $history[$key] = $order === 'desc' ? 'desc' : 'asc';
            }
        }
        if ($history === []) {
            // the sort the table opened with comes first (bootstrap-table's sortName / sortOrder at init)
            foreach ($this->columns as $column) {
                if ($column['sorter'] === 'date') {
                    $history = [$column['key'] => 'desc'];
                    break;
                }
            }
        }
        $sort = is_string($get['sort'] ?? null) ? $get['sort'] : '';
        if (isset($sortable[$sort])) {
            unset($history[$sort]);
            $history = [$sort => ($get['order'] ?? '') === 'desc' ? 'desc' : 'asc'] + $history;
        }
        $sorts = [];
        foreach ($history as $key => $order) {
            $sorts[] = [(string) $key, $order];
        }
        $state = [
            'sort' => $sorts[0][0] ?? '',
            'order' => $sorts[0][1] ?? 'asc',
            'search' => '',
            'limit' => Table_query::limit($get['limit'] ?? null, max(1, (int) $this->definition['page_size'])),
            'offset' => max(0, (int) (is_scalar($get['offset'] ?? null) ? $get['offset'] : 0)),
            'page' => 1,
            'sorted' => $sorts !== [],
            'sorts' => $sorts,
        ];

        return Table_query::clamp($state, $total);
    }

    /** The sorts as the state form sends them back ("total:desc,sale_time:desc") */
    public static function sorts_text(array $state): string
    {
        return implode(',', array_map(static fn (array $s): string => $s[0] . ':' . $s[1], $state['sorts'] ?? []));
    }

    /**
     * The rows' positions in the order asked: by the newest sort, equal values by the sorts before it, then in the
     * report's order (bootstrap-table's stable sorts, one after the other)
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    public function order(array $rows, array $state): array
    {
        $positions = array_keys($rows);
        if ($rows === [] || empty($state['sorts'])) {
            return $positions;
        }
        $by_key = [];
        foreach ($this->columns as $c) {
            $by_key[$c['key']] = $c;
        }
        $args = [];
        $keysets = [];
        foreach ($state['sorts'] as $i => [$key, $order]) {
            if (!isset($by_key[$key])) {
                continue;
            }
            [$keysets[$i], $flags] = self::sort_keys($rows, $by_key[$key]);
            $args[] = &$keysets[$i];
            $args[] = $order === 'desc' ? SORT_DESC : SORT_ASC;
            $args[] = $flags;
        }
        if ($args === []) {
            return $positions;
        }
        $args[] = &$positions;
        $args[] = SORT_ASC;
        $args[] = SORT_NUMERIC;
        array_multisort(...$args);

        return $positions;
    }

    /**
     * Each row's sort key for a column and how to compare them
     * @param list<array<string, mixed>> $rows
     * @return array{0: list<int|float|string>, 1: int}
     */
    public static function sort_keys(array $rows, array $column): array
    {
        $key = $column['key'];
        $kind = (string) ($column['engine']['kind'] ?? 'text');
        $numeric_kind = in_array($kind, ['money', 'quantity', 'percent', 'int'], true);
        $keys = [];
        if ($column['sorter'] === 'date' || $kind === 'date') {
            foreach ($rows as $row) {
                $keys[] = (string) ($row[$key] ?? '');
            }

            return [$keys, SORT_STRING];
        }
        if ($numeric_kind) {
            foreach ($rows as $row) {
                $value = $row[$key] ?? 0;
                $keys[] = is_numeric($value) ? $value + 0 : 0;
            }

            return [$keys, SORT_NUMERIC];
        }
        if ($column['sorter'] === 'number') {
            // number_sorter(): +text.replace(/[^\-0-9]+/g, '')
            foreach ($rows as $row) {
                $digits = (string) preg_replace('/[^\-0-9]+/', '', (string) ($row[$key] ?? ''));
                $keys[] = is_numeric($digits) ? (int) $digits : 0;
            }

            return [$keys, SORT_NUMERIC];
        }
        $texts = [];
        $all_numeric = true;
        foreach ($rows as $row) {
            $text = (string) ($row[$key] ?? '');
            $texts[] = $text;
            if (!is_numeric(trim($text))) {
                $all_numeric = false;
            }
        }
        if ($all_numeric) {
            return [array_map(static fn (string $t): float => (float) trim($t), $texts), SORT_NUMERIC];
        }
        // bootstrap-table compares text with localeCompare (ICU's order: case and accents after the letters)
        $collator = class_exists('Collator') ? new Collator('en_US') : null;
        foreach ($texts as $text) {
            $keys[] = $collator !== null ? (string) $collator->getSortKey($text) : mb_strtolower($text);
        }

        return [$keys, SORT_STRING];
    }

    /** A cell's text */
    public function cell(array $column, array $row): string
    {
        $value = $row[$column['key']] ?? null;
        if ($value === null && !empty($column['zero_when_null'])) {
            $value = 0;
        }
        if (!empty($row['_separator'])) {
            return '--';
        }

        return $this->format->cell($column['engine'], $value, $row);
    }

    /**
     * The toolbar (the report's inputs on the left, the columns and export menus on the right), the state form and
     * the table
     * @param array<string, string> $hidden more fields the state form sends (snapshot token, report path)
     */
    public function render(string $filters_html, array $hidden, array $page): string
    {
        $id = $this->id();
        $list = $this->list();
        $state = $page['state'];
        ob_start(); ?>
<div class="bootstrap-table bootstrap3 rpos-table rpos-report" id="<?= $id ?>-table" data-rpos-table="<?= $id ?>" data-storage-key="<?= rpos_e((string) $this->definition['storage_key']) ?>" data-rpos-report-table>
    <div class="fixed-table-toolbar">
        <div class="bs-bars pull-left"><?= $filters_html ?></div>
        <div class="columns columns-right btn-group pull-right print_hide">
            <div class="keep-open btn-group" title="<?= rpos_t('tables_columns') ?>">
                <button class="btn btn-default btn-sm dropdown-toggle" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="<?= rpos_t('tables_columns') ?>" title="<?= rpos_t('tables_columns') ?>">
                    <i class="glyphicon glyphicon-th icon-th"></i>
                    <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" role="menu">
                    <?php foreach ($this->columns as $n => $column) : ?>
                    <li class="dropdown-item-marker" role="menuitem"><label><input type="checkbox" data-field="<?= rpos_e($column['key']) ?>" data-rpos-local="1" value="<?= (int) $n ?>"<?= $column['visible'] ? ' checked="checked"' : '' ?>> <span><?= rpos_e($column['title_text']) ?></span></label></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="export btn-group">
                <button class="btn btn-default btn-sm dropdown-toggle" aria-label="<?= rpos_t('rpos_table_export') ?>" data-toggle="dropdown" type="button" title="<?= rpos_t('rpos_table_export_data') ?>" aria-haspopup="true" aria-expanded="false">
                    <i class="glyphicon glyphicon-export icon-share"></i>
                    <span class="caret"></span>
                </button>
                <ul class="dropdown-menu" role="menu">
                    <?php foreach (Report_export::TYPES as $type => $label) : ?>
                    <?php $href = rpos_e($this->definition['export_url'] . '/' . $type); ?>
                    <li role="menuitem" data-type="<?= rpos_e($type) ?>"><a href="<?= $href ?>"<?= $type === 'pdf' ? ' data-rpos-report-print="' . $href . '"' : ' data-rpos-export="' . $href . '"' ?>><?= rpos_e($label) ?></a></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>
    <form id="<?= $id ?>-query" method="get" action="<?= rpos_e((string) $this->definition['url']) ?>" data-rpos-table-form autocomplete="off" hidden>
        <?php foreach ($hidden as $name => $value) : ?>
        <input type="hidden" name="<?= rpos_e($name) ?>" value="<?= rpos_e($value) ?>"<?= $name === 'snapshot' ? ' id="' . $id . '-snapshot"' : '' ?>>
        <?php endforeach; ?>
        <?= $list->state_inputs($state, false) ?>
        <?= $this->sorts_input($state, false) ?>
    </form>
    <?= $this->body($page) ?>
    <div class="clearfix"></div>
</div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * One page of the table: the head, the rows (with their detail rows), the pagination
     * @param array{state: array, rows: list<array<string, mixed>>, total: int, details?: array} $page
     */
    public function body(array $page): string
    {
        $id = $this->id();
        $state = $page['state'];
        $rows = $page['rows'];
        $details = $this->definition['details'] ?? null;
        $edit = $this->definition['edit'] ?? null;
        $span = count($this->columns) + ($details !== null ? 1 : 0) + ($edit !== null ? 1 : 0);
        $key = (string) ($this->definition['uniqueid'] ?? '');
        [$link_column, $link_html] = isset($this->definition['links']) ? [(string) $this->definition['links'][0], ($this->definition['links'][1])($rows)] : ['', []];
        [$after_column, $after] = isset($this->definition['after']) ? [(string) $this->definition['after'][0], $this->definition['after'][1]] : ['', null];
        ob_start(); ?>
<div id="<?= $id ?>-body" class="rpos-table-body" data-total="<?= (int) $page['total'] ?>">
    <div class="fixed-table-container" style="padding-bottom: 0px;">
        <div class="fixed-table-body" data-rpos-report-scroll>
            <?= Table_list::loading_overlay() ?>
            <table id="<?= $id ?>-grid" class="table-striped table-bordered table table-hover" data-rpos-report-grid>
                <thead>
                    <tr>
                        <?php if ($details !== null) : ?>
                        <th class="detail print_hide" data-field="_detail"><div class="th-inner"></div><div class="fht-cell"></div></th>
                        <?php endif; ?>
                        <?php foreach ($this->columns as $column) : ?>
                        <?= $this->header_cell($column, $state) ?>
                        <?php endforeach; ?>
                        <?php if ($edit !== null) : ?>
                        <th class="print_hide" data-field="edit"><div class="th-inner "></div><div class="fht-cell"></div></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($rows === []) : ?>
                    <tr class="no-records-found"><td colspan="<?= $span ?>"><?= rpos_e((string) $this->definition['no_rows']) ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $index => $row) : ?>
                    <?php $uid = $key !== '' ? rpos_e((string) ($row[$key] ?? '')) : ''; ?>
                    <tr data-index="<?= (int) $index ?>"<?= $uid !== '' ? ' data-uniqueid="' . $uid . '"' : '' ?><?= $details !== null ? ' data-has-detail-view="true"' : '' ?>>
                        <?php if ($details !== null) : ?>
                        <td class="rpos-report-expand print_hide"><a class="detail-icon" href="#" role="button" aria-expanded="false" aria-controls="<?= $id ?>-detail-<?= (int) $index ?>" aria-label="<?= rpos_t('rpos_reports_show_lines') ?>" data-rpos-report-detail><i class="glyphicon glyphicon-plus icon-plus"></i></a></td>
                        <?php endif; ?>
                        <?php foreach ($this->columns as $column) : ?>
                        <td class="" data-col="<?= rpos_e($column['key']) ?>" data-label="<?= rpos_e($column['title_text']) ?>"><?= rpos_e($this->cell($column, $row)) ?><?= $column['key'] === $link_column ? (string) ($link_html[(string) ($row['id'] ?? '')] ?? '') : '' ?><?= $after !== null && $column['key'] === $after_column ? $after($row) : '' ?></td>
                        <?php endforeach; ?>
                        <?php if ($edit !== null) : ?>
                        <td class="print_hide rpos-report-edit"><?= $edit($row) ?></td>
                        <?php endif; ?>
                    </tr>
                    <?php if ($details !== null) : ?>
                    <tr class="detail-view" id="<?= $id ?>-detail-<?= (int) $index ?>" hidden><td colspan="<?= $span ?>"><?= $this->detail_tables($page['details'][(string) ($row[$key] ?? '')] ?? [[], null]) ?></td></tr>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?= $this->list()->pagination($state, (int) $page['total']) ?>
</div>
        <?php

        return (string) ob_get_clean();
    }

    /** The rows request's answer: the body, and the state the form keeps (out of band) */
    public function rows_response(array $page): string
    {
        return $this->body($page) . $this->list()->state_inputs($page['state'], true) . $this->sorts_input($page['state'], true);
    }

    private function sorts_input(array $state, bool $oob): string
    {
        return '<input type="hidden" name="sorts" id="' . $this->id() . '-sorts" value="' . rpos_e(self::sorts_text($state)) . '"' . ($oob ? ' hx-swap-oob="true"' : '') . '>';
    }

    private function header_cell(array $column, array $state): string
    {
        $id = $this->id();
        $classes = 'th-inner ' . ($column['sortable'] ? 'sortable both' : '');
        $aria = '';
        $attributes = '';
        if ($column['sortable']) {
            $current = !empty($state['sorted']) && $state['sort'] === $column['key'];
            if ($current) {
                $classes .= ' ' . $state['order'];
                $aria = ' aria-sort="' . ($state['order'] === 'desc' ? 'descending' : 'ascending') . '"';
            }
            $next = $current && $state['order'] === 'asc' ? 'desc' : 'asc';
            $attributes = ' role="button" tabindex="0" hx-get="' . rpos_e((string) $this->definition['url']) . '" hx-target="#' . $id . '-body" hx-swap="outerHTML"'
                . ' hx-sync="#' . $id . '-table:replace" hx-indicator="#' . $id . '-table" hx-include="#' . $id . '-query"'
                . ' hx-vals="' . rpos_e((string) json_encode(['sort' => $column['key'], 'order' => $next])) . '"'
                . ' hx-trigger="click, keydown[key==\'Enter\'||key==\' \']"';
        }

        return '<th class="" data-field="' . rpos_e($column['key']) . '" data-col="' . rpos_e($column['key']) . '"' . $aria . '>'
            . '<div class="' . rpos_e(trim($classes)) . '"' . $attributes . '>' . rpos_e($column['title_text']) . '</div><div class="fht-cell"></div></th>';
    }

    /**
     * A row's lines as a detail view (a bootstrap-table of the lines, sortable in the browser), then
     * the reward points used and earned when the shop gives points
     * @param array{0: list<array<string, mixed>>, 1: mixed} $detail
     */
    private function detail_tables(array $detail): string
    {
        $columns = $this->definition['details'];
        [$lines, $rewards] = $detail;
        $html = $this->nested_table($columns, array_map(fn (array $line): array => $this->detail_cells($columns, $line), $lines));
        if (!empty($this->definition['rewards']) && !empty($this->definition['any_rewards'])) {
            $reward_columns = [['title_text' => \Radiance\Lang::line('reports_used'), 'numeric' => true], ['title_text' => \Radiance\Lang::line('reports_earned'), 'numeric' => true]];
            $reward_rows = [];
            foreach (is_array($rewards) ? $rewards : [] as $reward) {
                $reward_rows[] = [[(string) ($reward['used'] ?? ''), (string) ($reward['used'] ?? '')], [(string) ($reward['earned'] ?? ''), (string) ($reward['earned'] ?? '')]];
            }
            $html .= $this->nested_table($reward_columns, $reward_rows);
        }

        return $html;
    }

    /**
     * One line's cells: [text, sort value]; the quantity with its stock location when the shop has several
     * ("3 [Main]"), a receiving's pack ("2 x 12"), then the line's attributes
     * @return list<array{0: string, 1: string}>
     */
    private function detail_cells(array $columns, array $line): array
    {
        $cells = [];
        foreach ($columns as $column) {
            if (isset($column['attribute'])) {
                $value = (string) ($line['attributes'][$column['attribute']] ?? '');
                $cells[] = [$value, $value];
                continue;
            }
            $value = $line[$column['key']] ?? null;
            $text = $this->format->cell($column['engine'], $value, $line);
            if ($column['key'] === 'quantity') {
                $pack = $line['receiving_quantity'] ?? null;
                if ($pack !== null && isset($column['pack_engine']) && (float) $this->format->decimal($pack, (int) ($column['pack_engine']['scale'] ?? 0)) > 1) {
                    $text .= ' x ' . $this->format->cell($column['pack_engine'], $pack, $line);
                }
                if (array_key_exists('location_name', $line)) {
                    $text .= ' [' . (string) $line['location_name'] . ']';
                }
            }
            $cells[] = [$text, is_numeric($value) ? (string) $value : $text];
        }

        return $cells;
    }

    /**
     * @param list<array<string, mixed>> $columns
     * @param list<list<array{0: string, 1: string}>> $rows
     */
    private function nested_table(array $columns, array $rows): string
    {
        $html = '<div class="bootstrap-table bootstrap3 rpos-report-lines"><div class="fixed-table-toolbar"></div><div class="fixed-table-container" style="padding-bottom: 0px;"><div class="fixed-table-body">'
            . '<table class="table table-bordered table-hover" data-rpos-report-lines><thead><tr>';
        foreach ($columns as $i => $column) {
            $numeric = !empty($column['numeric']) || in_array((string) ($column['engine']['kind'] ?? ''), ['money', 'quantity', 'percent', 'int'], true);
            $html .= '<th data-field="' . (int) $i . '"' . ($numeric ? ' data-numeric="1"' : '') . '><div class="th-inner sortable both" role="button" tabindex="0">' . rpos_e((string) $column['title_text']) . '</div><div class="fht-cell"></div></th>';
        }
        $html .= '</tr></thead><tbody>';
        if ($rows === []) {
            $html .= '<tr class="no-records-found"><td colspan="' . count($columns) . '">' . rpos_e((string) $this->definition['no_rows']) . '</td></tr>';
        }
        foreach ($rows as $i => $cells) {
            $html .= '<tr data-index="' . (int) $i . '">';
            foreach ($cells as [$text, $sort]) {
                $html .= '<td data-sort="' . rpos_e($sort) . '">' . rpos_e($text) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div></div></div>';
    }

    /** modules/table's list, for its page links and the state inputs (its query is never run) */
    private function list(): Table_list
    {
        static $lists = [];
        $id = $this->id();

        return $lists[$id . "\0" . $this->definition['url']] ??= new Table_list([
            'id' => $id,
            'url' => (string) $this->definition['url'],
            'query' => new Table_query(['from' => '-', 'sortable' => ['-' => '-'], 'default_sort' => ['-', 'asc']]),
            'columns' => [],
            'page_size' => (int) $this->definition['page_size'],
            'selectable' => false,
        ]);
    }

    /**
     * A page: the rows of the page in the order asked, the state, the total
     * @param list<array<string, mixed>> $rows every row of the report
     * @return array{state: array, rows: list<array<string, mixed>>, total: int, positions: list<int>}
     */
    public function page(array $rows, array $get): array
    {
        $state = $this->state($get, count($rows));
        $positions = $this->order($rows, $state);
        $slice = array_slice($positions, $state['offset'], $state['limit']);
        $page_rows = [];
        foreach ($slice as $p) {
            $page_rows[] = $rows[$p];
        }

        return ['state' => $state, 'rows' => $page_rows, 'total' => count($rows), 'positions' => $positions];
    }

    /** @return list<array<string, mixed>> */
    public function columns(): array
    {
        return $this->columns;
    }
}
