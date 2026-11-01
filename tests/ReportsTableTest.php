<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_table.php: a report's table as bootstrap-table showed it (client side): the date
 * column newest first, each sort keeping the order of the one before for equal values (it sorted in place), the
 * sorters (date_sorter, number_sorter, text in the locale's order), pages, the rows' lines, the markup.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/reports/Report_format.php';
require_once __DIR__ . '/../modules/reports/Report_export.php';
require_once __DIR__ . '/../modules/reports/Report_table.php';

final class ReportsTableTest extends TestCase
{
    protected function setUp(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'bootstrap_tables', 'rpos_table', 'reports', 'rpos_reports'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    private static function engine(): array
    {
        return [
            ['key' => 'id', 'kind' => 'int', 'format' => 'plain'],
            ['key' => 'sale_time', 'kind' => 'date', 'format' => 'datetime'],
            ['key' => 'employee_name', 'kind' => 'text', 'format' => 'text'],
            ['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity'],
            ['key' => 'total', 'kind' => 'money', 'scale' => 2, 'format' => 'currency'],
            ['key' => 'payment_type', 'kind' => 'text', 'format' => 'text'],
            ['key' => 'comment', 'kind' => 'text', 'format' => 'text'],
            ['key' => 'tax_percent', 'kind' => 'text', 'format' => 'text'],
        ];
    }

    private static function catalog(): array
    {
        $c = static fn (string $key, string $title, ?string $sorter = null, bool $sortable = true, bool $visible = true): array => compact('key', 'title', 'sorter', 'sortable', 'visible');

        return [$c('id', 'reports_sale_id'), $c('sale_time', 'reports_date', 'date'), $c('employee_name', 'reports_sold_by'), $c('quantity', 'reports_quantity'),
            $c('total', 'reports_total', 'number'), $c('payment_type', 'reports_payment_type', null, false), $c('comment', 'reports_comments', null, true, false),
            $c('tax_percent', 'reports_tax_percent', 'number'), $c('not_in_answer', 'reports_name')];
    }

    private static function rows(): array
    {
        return [
            ['id' => 1, 'sale_time' => '2025-03-01 09:00:00', 'employee_name' => 'Ana', 'quantity' => 3, 'total' => 120000, 'payment_type' => 'Cash 1,200.00', 'comment' => 'x', 'tax_percent' => '12.00%'],
            ['id' => 2, 'sale_time' => '2025-03-02 09:00:00', 'employee_name' => 'Ben', 'quantity' => 1, 'total' => 900, 'payment_type' => 'Cash 9.00', 'comment' => '', 'tax_percent' => '5.00%'],
            ['id' => 3, 'sale_time' => '2025-03-02 09:00:00', 'employee_name' => 'Ana', 'quantity' => 1000, 'total' => -500, 'payment_type' => 'GCash 5.00', 'comment' => null, 'tax_percent' => '0.00%'],
            ['id' => 4, 'sale_time' => '2025-03-03 10:00:00', 'employee_name' => 'Ben', 'quantity' => 3, 'total' => 900, 'payment_type' => 'Cash 9.00', 'comment' => '', 'tax_percent' => '12.00%'],
        ];
    }

    private static function table(array $extra = []): Report_table
    {
        $line = static fn (string $key): string => \Radiance\Lang::line($key);

        return new Report_table($extra + [
            'id' => 'report_test',
            'url' => 'http://shop.test/demo/reports/rows',
            'export_url' => 'http://shop.test/demo/reports/export',
            'storage_key' => '1',
            'page_size' => 2,
            'columns' => Report_table::resolve(self::catalog(), self::engine(), $line),
            'details' => null,
            'edit' => null,
            'no_rows' => 'No Items to display.',
            'uniqueid' => 'id',
        ], new Report_format(['currency_symbol' => '₱', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A']));
    }

    private static function ids(Report_table $table, array $get): array
    {
        $rows = self::rows();
        $state = $table->state($get, count($rows));

        return array_map(static fn (int $p): int => $rows[$p]['id'], $table->order($rows, $state));
    }

    public function testColumnsFollowTheCatalogOverTheEngine(): void
    {
        $columns = self::table()->columns();
        $this->assertSame(['id', 'sale_time', 'employee_name', 'quantity', 'total', 'payment_type', 'comment', 'tax_percent'], array_column($columns, 'key'), 'a column the engine does not give is left out');
        $this->assertSame('Trans. no.', $columns[0]['title_text']);
        $with = Report_table::resolve([['key' => 'item_name', 'title' => 'reports_item_name', 'sorter' => null, 'sortable' => true, 'visible' => true], ['key' => 'last_week_purchased', 'title' => 'reports_rating_last_7_days', 'sorter' => null, 'sortable' => true, 'visible' => true]],
            [['key' => 'item_name', 'kind' => 'text'], ['key' => '1', 'kind' => 'quantity', 'scale' => 3, 'format' => 'plain'], ['key' => '2', 'kind' => 'quantity', 'scale' => 3, 'format' => 'plain'], ['key' => 'last_week_purchased', 'kind' => 'quantity', 'scale' => 3]],
            static fn (string $k): string => $k, ['1' => 'stock', '2' => 'Branch']);
        $this->assertSame(['item_name', '1', '2', 'last_week_purchased'], array_column($with, 'key'), 'Item ratings: a column per location after the name');
        $this->assertSame('Branch', $with[2]['title_text']);
    }

    public function testOpensNewestFirstAndEqualDatesKeepTheirOrder(): void
    {
        $this->assertSame([4, 2, 3, 1], self::ids(self::table(), []));
        $state = self::table()->state([], 4);
        $this->assertSame(['sale_time', 'desc', true], [$state['sort'], $state['order'], $state['sorted']]);
        $this->assertSame('sale_time:desc', Report_table::sorts_text($state));
    }

    public function testASortKeepsTheOrderOfTheOneBefore(): void
    {
        // Sold By after newest first: Ana (3 then 1: newest first), then Ben (4 then 2)
        $this->assertSame([3, 1, 4, 2], self::ids(self::table(), ['sort' => 'employee_name', 'order' => 'asc', 'sorts' => 'sale_time:desc']));
        // the same column again: descending; equal names still newest first
        $this->assertSame([4, 2, 3, 1], self::ids(self::table(), ['sort' => 'employee_name', 'order' => 'desc', 'sorts' => 'employee_name:asc,sale_time:desc']));
        // quantity after Sold By asc after newest first
        $this->assertSame([2, 4, 1, 3], self::ids(self::table(), ['sort' => 'quantity', 'order' => 'asc', 'sorts' => 'employee_name:desc,sale_time:desc']));
        // a column that cannot sort is ignored
        $this->assertSame([4, 2, 3, 1], self::ids(self::table(), ['sort' => 'payment_type', 'order' => 'asc']));
        $state = self::table()->state(['sort' => 'quantity', 'order' => 'asc', 'sorts' => 'employee_name:desc,bogus:asc,sale_time:desc'], 4);
        $this->assertSame('quantity:asc,employee_name:desc,sale_time:desc', Report_table::sorts_text($state));
    }

    public function testSorters(): void
    {
        // number_sorter on the figures; equal totals keep the default newest first
        $this->assertSame([3, 4, 2, 1], self::ids(self::table(), ['sort' => 'total', 'order' => 'asc']));
        $this->assertSame([1, 4, 2, 3], self::ids(self::table(), ['sort' => 'total', 'order' => 'desc']));
        // number_sorter on a text figure: its digits ("12.00%" is 1200)
        $this->assertSame([3, 2, 4, 1], self::ids(self::table(), ['sort' => 'tax_percent', 'order' => 'asc']));
        // a quantity is sorted by its value (never the text "1,000" before "3")
        $this->assertSame([3, 4, 1, 2], self::ids(self::table(), ['sort' => 'quantity', 'order' => 'desc']));
        $ids = self::ids(self::table(), ['sort' => 'comment', 'order' => 'asc']);
        $this->assertSame(1, end($ids), 'empty comments first, "x" last');
        // plain numbers in a text column compare as numbers (bootstrap-table's isNumeric)
        $this->assertSame([4, 3, 2, 1], self::ids(self::table(), ['sort' => 'id', 'order' => 'desc']));
    }

    public function testTextInTheLocalesOrder(): void
    {
        // localeCompare: letters first, then case (lower before upper), accents with their letter
        $column = ['key' => 'name', 'title' => 'reports_name', 'sorter' => null, 'sortable' => true, 'visible' => true, 'engine' => ['key' => 'name', 'kind' => 'text']];
        $rows = [['name' => 'b'], ['name' => 'B'], ['name' => 'Ñora'], ['name' => 'a'], ['name' => 'nora'], ['name' => 'A'], ['name' => '10 CC SYRINGE']];
        [$keys, $flags] = Report_table::sort_keys($rows, $column);
        $positions = array_keys($rows);
        array_multisort($keys, SORT_ASC, $flags, $positions, SORT_ASC, SORT_NUMERIC);
        $this->assertSame(['10 CC SYRINGE', 'a', 'A', 'b', 'B', 'nora', 'Ñora'], array_map(static fn (int $p): string => $rows[$p]['name'], $positions));
    }

    public function testPagesAndPageSizes(): void
    {
        $table = self::table();
        $page = $table->page(self::rows(), ['offset' => '2']);
        $this->assertSame([3, 1], array_column($page['rows'], 'id'));
        $this->assertSame(2, $page['state']['page']);
        $this->assertSame(4, $page['total']);
        $page = $table->page(self::rows(), ['offset' => '99']);
        $this->assertSame(2, $page['state']['page'], 'past the end: the last page');
        $page = $table->page(self::rows(), ['limit' => '10']);
        $this->assertCount(4, $page['rows']);
        $page = $table->page(self::rows(), ['limit' => '7']);
        $this->assertSame(2, $page['state']['limit'], 'only bootstrap-table\'s sizes or the shop\'s');
    }

    /** #205: links drawn after one column's figure (Detailed Receivings: each receiving's DR after its reference) */
    public function testLinksAfterAColumnsFigure(): void
    {
        $asked = [];
        $table = self::table(['page_size' => 25, 'links' => ['employee_name', static function (array $rows) use (&$asked): array {
            $asked = array_column($rows, 'id');

            return ['1' => ' <a href="http://shop.test/demo/receiving_drafts/show/9" class="rpos-report-dr">DR 3001</a>'];
        }]]);
        $html = $table->body($table->page(self::rows(), []));
        $this->assertStringContainsString('>Ana <a href="http://shop.test/demo/receiving_drafts/show/9" class="rpos-report-dr">DR 3001</a></td>', $html);
        $this->assertSame(1, substr_count($html, 'rpos-report-dr'), 'only on the row it is for');
        $this->assertEqualsCanonicalizing([1, 2, 3, 4], $asked, 'asked once, for the page\'s rows');
        $this->assertStringNotContainsString('rpos-report-dr', self::table(['page_size' => 25])->body(self::table(['page_size' => 25])->page(self::rows(), [])), 'none without');
    }

    public function testMarkup(): void
    {
        $table = self::table(['page_size' => 25]);
        $page = $table->page(self::rows(), []);
        $html = $table->render('<form id="report_filters"></form>', ['snapshot' => str_repeat('a', 32), 'path' => 'reports/x'], $page);
        $this->assertStringContainsString('id="report_test-table" data-rpos-table="report_test" data-storage-key="1"', $html);
        $this->assertStringContainsString('<div class="bs-bars pull-left"><form id="report_filters"></form></div>', $html);
        $this->assertStringContainsString('<input type="checkbox" data-field="comment" data-rpos-local="1" value="6">', $html, 'Comments unticked in the chooser');
        $this->assertStringContainsString('data-field="total" data-rpos-local="1" value="4" checked="checked"', $html);
        foreach (['json' => 'JSON', 'xml' => 'XML', 'csv' => 'CSV', 'txt' => 'TXT', 'sql' => 'SQL', 'excel' => 'MS-Excel'] as $type => $label) {
            $this->assertStringContainsString('<li role="menuitem" data-type="' . $type . '"><a href="http://shop.test/demo/reports/export/' . $type . '" data-rpos-export="http://shop.test/demo/reports/export/' . $type . '">' . $label . '</a></li>', $html);
        }
        $this->assertStringContainsString('data-rpos-report-print="http://shop.test/demo/reports/export/pdf">PDF</a>', $html);
        $this->assertStringContainsString('aria-label="Export" data-toggle="dropdown" type="button" title="Export data"', $html, 'bootstrap-table export\'s own English, in every language');
        $this->assertStringContainsString('<input type="hidden" name="sorts" id="report_test-sorts" value="sale_time:desc">', $html);
        $this->assertMatchesRegularExpression('#<th class="" data-field="sale_time" data-col="sale_time" aria-sort="descending"><div class="th-inner sortable both desc" role="button"#', $html);
        $this->assertStringContainsString('<div class="th-inner">Paid by</div>', $html, 'not sortable');
        $this->assertStringContainsString('<td class="" data-col="total" data-label="Total">-₱5.00</td>', $html);
        $this->assertStringContainsString('<td class="" data-col="sale_time" data-label="Date">03/03/2025 10:00:00 AM</td>', $html);
        $this->assertStringContainsString('<tr data-index="0" data-uniqueid="4">', $html);
        $this->assertStringContainsString('1 to 4 of 4 lines', $html);
        $this->assertStringNotContainsString('detail-icon', $html);
        $empty = $table->body($table->page([], []));
        $this->assertStringContainsString('<tr class="no-records-found"><td colspan="8">No Items to display.</td></tr>', $empty);
        $this->assertStringContainsString('hx-swap-oob="true"', $table->rows_response($page));
    }

    public function testRowsWithTheirLines(): void
    {
        $line_columns = [
            ['key' => 'name', 'title_text' => 'Name', 'engine' => ['key' => 'name', 'kind' => 'text', 'format' => 'text']],
            ['key' => 'quantity', 'title_text' => 'Quantity', 'engine' => ['key' => 'quantity', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity'], 'pack_engine' => ['key' => 'receiving_quantity', 'kind' => 'quantity', 'scale' => 0, 'format' => 'quantity']],
            ['key' => 'discount', 'title_text' => 'Discount', 'engine' => ['key' => 'discount', 'kind' => 'money', 'scale' => 2, 'format' => 'discount']],
            ['key' => 'attribute_3', 'attribute' => '3', 'title_text' => 'Brand', 'engine' => ['key' => 'attribute_3', 'kind' => 'text']],
        ];
        $table = self::table(['page_size' => 25, 'details' => $line_columns, 'edit' => static fn (array $r): string => '<a href="#e' . (int) $r['id'] . '">E</a>']);
        $page = $table->page(self::rows(), []);
        $page['details'] = ['4' => [[['name' => 'Paracetamol & co', 'quantity' => 2, 'receiving_quantity' => 12, 'discount' => 1000, 'discount_type' => 0, 'location_name' => 'Main', 'attributes' => ['3' => 'Biogesic']]], null]];
        $html = $table->body($page);
        $this->assertStringContainsString('<a class="detail-icon" href="#" role="button" aria-expanded="false" aria-controls="report_test-detail-0"', $html);
        $this->assertStringContainsString('<tr class="detail-view" id="report_test-detail-0" hidden><td colspan="10">', $html, 'the lines span the + column, the columns and the edit column');
        $this->assertStringContainsString('<td data-sort="Paracetamol &amp; co">Paracetamol &amp; co</td><td data-sort="2">2 x 12 [Main]</td><td data-sort="1000">10.00%</td><td data-sort="Biogesic">Biogesic</td>', $html);
        $this->assertStringContainsString('<td class="print_hide rpos-report-edit"><a href="#e4">E</a></td>', $html);
        $this->assertStringContainsString('<th data-field="1" data-numeric="1"><div class="th-inner sortable both" role="button" tabindex="0">Quantity</div>', $html);
        // a row whose lines did not come: the empty lines table
        $this->assertStringContainsString('<tr class="no-records-found"><td colspan="4">No Items to display.</td></tr>', $html);
    }

    public function testRewardPointsUnderTheLines(): void
    {
        $line_columns = [['key' => 'name', 'title_text' => 'Name', 'engine' => ['key' => 'name', 'kind' => 'text', 'format' => 'text']]];
        $rows = [self::rows()[0], self::rows()[1]];
        $page = ['state' => self::table()->state([], 2), 'rows' => $rows, 'total' => 2,
            'details' => ['1' => [[['name' => 'A']], [['used' => '0', 'earned' => '1.5']]], '2' => [[['name' => 'B']], null]]];
        // the shop gives points and the report has some: every row's lines get the points table
        $html = self::table(['details' => $line_columns, 'rewards' => true, 'any_rewards' => true])->body($page);
        $this->assertStringContainsString('<th data-field="0" data-numeric="1"><div class="th-inner sortable both" role="button" tabindex="0">Points used</div>', $html);
        $this->assertStringContainsString('<td data-sort="0">0</td><td data-sort="1.5">1.5</td>', $html);
        $this->assertSame(2, substr_count($html, 'Points earned'));
        // points off, or none in the report: no points table
        $this->assertStringNotContainsString('Points used', self::table(['details' => $line_columns, 'rewards' => false, 'any_rewards' => true])->body($page));
        $this->assertStringNotContainsString('Points used', self::table(['details' => $line_columns, 'rewards' => true, 'any_rewards' => false])->body($page));
    }

    public function testSeparatorRow(): void
    {
        $table = self::table();
        $this->assertSame('--', $table->cell($table->columns()[4], ['_separator' => true, 'total' => null]));
    }
}
