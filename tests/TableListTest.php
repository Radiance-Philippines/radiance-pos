<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/table/Table_list.php: bootstrap-table's page links, the markup RadOSPOS's CSS draws (classes, sort arrows,
 * "Showing 1 to 25 of N rows"), escaping, and the CSV export's formula guard.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';

final class TableListTest extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱']);
        \Radiance\Lang::use('en-US');
        foreach (['common', 'bootstrap_tables', 'rpos_table'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    /** @return array<string, array{int, int, list<int|string>}> page, pages, links (bootstrap-table initPagination) */
    public static function pageLinks(): array
    {
        return [
            'one page' => [1, 1, [1]],
            'three pages' => [2, 3, [1, 2, 3]],
            'six pages' => [1, 6, [1, 2, 3, 4, 5, 6]],
            'first of 58 (RadOSPOS shows 1 2 3 4 5 ... 58)' => [1, 58, [1, 2, 3, 4, 5, '...', 58]],
            'third of 58' => [3, 58, [1, 2, 3, 4, 5, '...', 58]],
            'fourth of 58' => [4, 58, [1, 2, 3, 4, 5, '...', 58]],
            'fifth of 58' => [5, 58, [1, '...', 4, 5, 6, '...', 58]],
            'middle of 58' => [30, 58, [1, '...', 29, 30, 31, '...', 58]],
            'last of 58' => [58, 58, [1, '...', 54, 55, 56, 57, 58]],
            'past the end' => [99, 58, [1, '...', 54, 55, 56, 57, 58]],
        ];
    }

    #[DataProvider('pageLinks')]
    public function test_page_links_are_bootstrap_tables(int $page, int $pages, array $links): void
    {
        $this->assertSame($links, Table_list::pages($page, $pages));
    }

    private function list(): Table_list
    {
        $query = new Table_query([
            'from' => '{products} p',
            'sortable' => ['id' => 'p.id', 'name' => 'p.name'],
            'search' => ['p.name'],
            'default_sort' => ['id', 'asc'],
        ]);

        return new Table_list([
            'id' => 'products',
            'url' => 'http://shop.test/demo/products/search',
            'export_url' => 'http://shop.test/demo/products/export',
            'query' => $query,
            'key' => 'id',
            'page_size' => 25,
            'no_rows' => 'No Products to display.',
            'columns' => [
                'id' => ['title' => 'ID'],
                'name' => ['title' => 'Name'],
                'price' => ['title' => 'Price', 'value' => static fn (array $r): string => rpos_e(\Radiance\Money::format((int) $r['price']))],
                'edit' => ['title' => '', 'value' => static fn (array $r): string => Table_list::dialog_link('http://shop.test/demo/products/view/' . (int) $r['id'], 'Update', '<span class="glyphicon glyphicon-edit"></span>', ['submit' => 'Submit'])],
            ],
        ]);
    }

    private function fetched(array $get, array $rows, int $total): array
    {
        $query = new Table_query(['from' => '{products} p', 'sortable' => ['id' => 'p.id', 'name' => 'p.name'], 'default_sort' => ['id', 'asc']]);

        return ['state' => Table_query::clamp($query->state($get, 25), $total), 'rows' => $rows, 'total' => $total];
    }

    public function test_the_body_has_bootstrap_tables_markup(): void
    {
        $html = $this->list()->body($this->fetched(['sort' => 'name', 'order' => 'desc', 'offset' => '25'], [['id' => 7, 'name' => 'Biogesic <b>500</b>', 'price' => 650]], 1444), true);
        $this->assertStringContainsString('<div class="fixed-table-container"', $html);
        $this->assertStringContainsString('<table id="products-grid" class="table-striped table-bordered table table-hover"', $html);
        $this->assertStringContainsString('<input name="btSelectAll" type="checkbox"', $html);
        $this->assertStringContainsString('<tr data-index="0" data-uniqueid="7">', $html);
        $this->assertStringContainsString('<input data-index="0" name="ids[]" value="7" type="checkbox"', $html);
        $this->assertStringContainsString('Biogesic &lt;b&gt;500&lt;/b&gt;', $html, 'values are escaped');
        $this->assertStringNotContainsString('<b>500</b>', $html);
        $this->assertStringContainsString('₱6.50', $html);
        $this->assertStringContainsString('<span class="pagination-info">Showing 26 to 50 of 1444 rows</span>', $html);
        $this->assertMatchesRegularExpression('/<div class="th-inner sortable both desc"[^>]*hx-vals="\{&quot;sort&quot;:&quot;name&quot;,&quot;order&quot;:&quot;asc&quot;/', $html, 'the sorted column shows its arrow and flips on the next click');
        $this->assertMatchesRegularExpression('/<div class="th-inner sortable both"[^>]*hx-vals="\{&quot;sort&quot;:&quot;id&quot;,&quot;order&quot;:&quot;asc&quot;/', $html);
        $this->assertStringContainsString('<div class="th-inner">Price</div>', $html, 'a column the query cannot sort has no sort link');
        $this->assertStringContainsString('<li class="page-item active"><a class="page-link" aria-label="to page 2" aria-current="page"', $html);
        $this->assertStringContainsString('<span class="page-size">25</span>', $html);
        $this->assertStringContainsString('id="products-state" hidden hx-swap-oob="true"', $html);
        $this->assertStringContainsString('<input type="hidden" name="sort" value="name">', $html);
        $this->assertStringContainsString('<input type="hidden" name="offset" value="25">', $html);
        $this->assertStringContainsString('data-rpos-dialog hx-get="http://shop.test/demo/products/view/7" hx-target="#rpos-dialog-message"', $html);
        $this->assertStringContainsString('data-btn-submit="Submit"', $html);
    }

    public function test_no_rows_says_so_and_hides_the_pagination(): void
    {
        $html = $this->list()->body($this->fetched(['search' => 'zzz'], [], 0));
        $this->assertStringContainsString('<tr class="no-records-found"><td colspan="5">No Products to display.</td></tr>', $html);
        $this->assertStringNotContainsString('ul class="pagination', $html);
        $this->assertStringContainsString('<div class="fixed-table-pagination" style="display: none;">', $html, 'bootstrap-table hides "Showing 0 to 0 of 0 rows" under an empty list');
    }

    public function test_the_pagination_shows_under_rows(): void
    {
        $html = $this->list()->body($this->fetched([], [['id' => 1, 'name' => 'A', 'price' => 1]], 4));
        $this->assertStringContainsString('<div class="fixed-table-pagination">', $html, 'no display of its own: the CSS stacks it on a phone, as on RadOSPOS');
        $this->assertStringContainsString('page-list', $html, 'the page-size button shows even with fewer rows than a page, as on RadOSPOS');
        $this->assertStringContainsString('<span class="page-size">25</span>', $html);
        $this->assertSame(1, preg_match_all('/<li role="menuitem"[^>]*><a[^>]*>(\d+)<\/a>/', $html, $m));
        $this->assertSame(['10'], $m[1], '4 rows: the menu offers only 10');
    }

    /** @return array<string, array{int, int, list<int>}> page size, rows, the sizes offered (bootstrap-table smartDisplay) */
    public static function pageSizes(): array
    {
        return [
            'no rows' => [25, 0, [10]],
            '4 rows (RadOSPOS customers)' => [25, 4, [10]],
            '10 rows' => [25, 10, [10]],
            '11 rows' => [25, 11, [10, 25]],
            '25 rows' => [25, 25, [10, 25]],
            '34 rows (RadOSPOS Daily Sales)' => [25, 34, [10, 25, 50]],
            '51 rows' => [25, 51, [10, 25, 50, 100]],
            '1444 rows' => [25, 1444, [10, 25, 50, 100]],
            "the shop's own size, 20, 15 rows" => [20, 15, [10, 20]],
            "the shop's own size, 20, 30 rows" => [20, 30, [10, 20, 25, 50]],
        ];
    }

    #[DataProvider('pageSizes')]
    public function test_the_page_size_menu_offers_what_the_rows_need(int $limit, int $total, array $sizes): void
    {
        $this->assertSame($sizes, Table_list::page_sizes($limit, $total));
    }

    public function test_the_default_sort_shows_no_arrow(): void
    {
        $html = $this->list()->body($this->fetched([], [['id' => 1, 'name' => 'A', 'price' => 1]], 1), true);
        $this->assertStringContainsString('<div class="th-inner sortable both" role="button"', $html);
        $this->assertStringNotContainsString('sortable both asc', $html);
        $this->assertStringContainsString('<input type="hidden" name="sort" value="">', $html);
    }

    public function test_the_shell_has_the_toolbar_search_columns_and_export(): void
    {
        $html = $this->list()->render('<div id="toolbar">X</div>', $this->fetched(['search' => 'a"b'], [], 0));
        $this->assertStringContainsString('<div class="bootstrap-table bootstrap3 rpos-table" id="products-table"', $html);
        $this->assertStringContainsString('<div class="bs-bars pull-left"><div id="toolbar">X</div></div>', $html);
        $this->assertStringContainsString('<input class="form-control input-sm search-input" type="search" name="search" value="a&quot;b"', $html);
        $this->assertStringContainsString('hx-trigger="input changed delay:300ms"', $html, 'one request per typed burst');
        $this->assertStringContainsString('<input type="checkbox" data-field="name" data-rpos-local="1" value="2" checked="checked"> <span>Name</span>', $html);
        $this->assertStringNotContainsString('data-field="edit" data-rpos-local', $html, 'actions are not in the column chooser');
        $this->assertStringContainsString('data-rpos-export="http://shop.test/demo/products/export"', $html);
    }

    public function test_csv_cells_that_would_run_as_formulas_are_quoted(): void
    {
        $this->assertSame(["'=HYPERLINK(\"x\")", "'+1", "'@SUM(A1)", '-2', '-12.50', '1,234.50', 'Biogesic', ''], Table_list::csv_safe(['=HYPERLINK("x")', '+1', '@SUM(A1)', '-2', '-12.50', '1,234.50', 'Biogesic', '']));
        $this->assertSame(["'-cmd"], Table_list::csv_safe(['-cmd']));
    }

    public function test_the_multiselect_names_its_choice(): void
    {
        $options = ['a' => 'Empty Barcode Items', 'b' => 'Out Of Stock Items', 'c' => 'Deleted'];
        $this->assertStringContainsString('<div class="filter-option-inner-inner">[Select]</div>', Table_list::multiselect('filters', 'filters', $options, [], '[Select]'));
        $one = Table_list::multiselect('filters', 'filters', $options, ['b'], '[Select]');
        $this->assertStringContainsString('<div class="filter-option-inner-inner">Out Of Stock Items</div>', $one);
        $this->assertStringContainsString('<li class="selected"><label class="rpos-option"><input type="checkbox" name="filters[]" value="b" checked>', $one);
        $this->assertStringContainsString('<div class="filter-option-inner-inner">2 selected</div>', Table_list::multiselect('filters', 'filters', $options, ['a', 'c'], '[Select]'));
    }

    public function test_the_date_range_shows_the_shops_date_format(): void
    {
        $html = Table_list::date_range('2010-01-01', '2026-10-21', ['Today' => ['2026-10-21', '2026-10-21']], 'm/d/Y');
        $this->assertStringContainsString('value="01/01/2010 - 10/21/2026"', $html);
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2010-01-01" data-rpos-start>', $html);
        $this->assertStringContainsString('data-start="2026-10-21" data-end="2026-10-21" data-label="10/21/2026 - 10/21/2026">Today</button>', $html);
    }

    public function test_the_date_range_has_the_daterangepickers_two_calendars(): void
    {
        // owner, 2026-10-23: "bakit nawala yung date picker???" (RadOSPOS shows the presets beside two calendars)
        $html = Table_list::date_range('2026-10-01', '2026-10-21', ['Today' => ['2026-10-21', '2026-10-21']], 'm/d/Y');
        $this->assertStringContainsString('<div class="dropdown-menu daterangepicker rpos-daterange-menu ltr show-calendar opensright">', $html);
        $this->assertStringContainsString('<div class="calendar left" data-rpos-side="left"><div class="daterangepicker_input">', $html);
        $this->assertStringContainsString('<div class="calendar right" data-rpos-side="right"><div class="daterangepicker_input">', $html);
        $this->assertSame(2, substr_count($html, '<div class="calendar-table"></div>'));
        $this->assertStringContainsString('class="applyBtn btn tw-btn tw-btn-sm tw-btn-success" disabled data-rpos-apply>', $html);
        $this->assertStringContainsString('data-min="2010-01-01" data-max="' . date('Y-m-d') . '"', $html);
        $this->assertStringNotContainsString('calendar-time', $html, 'no time selects for a shop reporting by date');
        // the calendar boxes and selects never go out with the list's requests
        $this->assertStringNotContainsString('name="daterangepicker_start"', $html);

        $timed = Table_list::date_range('2026-10-21 00:00:00', '2026-10-21 23:59:59', [], 'm/d/Y', 'h:i:s A', ['local' => true, 'width' => null]);
        $this->assertStringContainsString('value="10/21/2026 12:00:00 AM - 10/21/2026 11:59:59 PM"', $timed);
        $this->assertStringContainsString('data-time-format="h:i:s A"', $timed);
        $this->assertSame(2, substr_count($timed, '<div class="calendar-time">'));
        $this->assertStringContainsString('<input type="hidden" name="start_date" value="2026-10-21 00:00:00" data-rpos-start data-rpos-local="1">', $timed);
        $this->assertStringNotContainsString('style="width', $timed);
    }

    public function test_a_list_id_is_checked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Table_list(['id' => 'x"><script>', 'query' => new Table_query(['from' => 't', 'sortable' => ['a' => 'a'], 'default_sort' => ['a', 'asc']])]);
    }
}
