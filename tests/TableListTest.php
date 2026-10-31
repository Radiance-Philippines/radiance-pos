<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/table/Table_list.php: bootstrap-table's page links, the markup RadOSPOS's CSS draws (classes, sort arrows,
 * "Showing 1 to 25 of N rows"), escaping and the export menu.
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

    private function list(array $extra = []): Table_list
    {
        $query = new Table_query([
            'from' => '{products} p',
            'sortable' => ['id' => 'p.id', 'name' => 'p.name'],
            'search' => ['p.name'],
            'default_sort' => ['id', 'asc'],
        ]);

        return new Table_list($extra + [
            'id' => 'products',
            'url' => 'http://shop.test/demo/products/search',
            'export_name' => 'products',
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
        $html = $this->list(['next' => '<a class="tw-btn" href="http://shop.test/demo/products/view">New Product</a>'])->body($this->fetched([], [], 0));
        $this->assertStringContainsString('<tr class="no-records-found"><td colspan="5"><div class="rpos-table-empty"><span>No Products to display.</span><a class="tw-btn" href="http://shop.test/demo/products/view">New Product</a></div></td></tr>', $html, 'none yet: its words and the next step (#156)');
        $this->assertStringNotContainsString('ul class="pagination', $html);
        $this->assertStringContainsString('<div class="fixed-table-pagination" style="display: none;">', $html, 'bootstrap-table hides "Showing 0 to 0 of 0 rows" under an empty list');
    }

    /** #156: an empty list narrowed by a search or a filter never says "none yet": nothing matches, and the way back */
    public function test_a_search_or_a_filter_that_finds_nothing_says_nothing_matches(): void
    {
        $next = ['next' => '<a href="http://shop.test/demo/products/view">New Product</a>'];
        foreach ([$this->list($next)->body($this->fetched(['search' => 'zzz'], [], 0)), $this->list($next + ['filtered' => true])->body($this->fetched([], [], 0))] as $html) {
            $this->assertStringContainsString('Nothing matches your search or filters.', $html);
            $this->assertStringContainsString('<a class="tw-btn tw-btn-default tw-btn-sm" href="http://shop.test/demo/products"><span class="glyphicon glyphicon-remove rpos-icon" aria-hidden="true"></span>Show everything</a>', $html, 'the page itself: no search, no filter (its icon, #179)');
            $this->assertStringNotContainsString('No Products to display.', $html);
            $this->assertStringNotContainsString('New Product', $html);
        }
        $html = $this->list(['filtered' => true, 'clear_url' => 'http://shop.test/demo/sales/manage'])->body($this->fetched([], [], 0));
        $this->assertStringContainsString('href="http://shop.test/demo/sales/manage"><span class="glyphicon glyphicon-remove rpos-icon" aria-hidden="true"></span>Show everything</a>', $html);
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
        $this->assertStringContainsString('<div class="export btn-group" data-rpos-export-name="products">', $html);
    }

    public function test_the_export_menu_is_bootstrap_table_exports_as_radospos_sets_it(): void
    {
        $html = $this->list()->render('', $this->fetched([], [], 0));
        $this->assertMatchesRegularExpression('#<div class="export btn-group" data-rpos-export-name="products">\s*<button class="btn btn-default btn-sm dropdown-toggle" aria-label="Export" data-toggle="dropdown" type="button" title="Export data"#', $html);
        preg_match_all('#<li role="menuitem" data-type="([a-z]+)"><a href="\#" data-rpos-export-type="\1">([^<]+)</a></li>#', $html, $items);
        $this->assertSame(['json', 'xml', 'csv', 'txt', 'sql', 'excel', 'pdf'], $items[1], 'manage_tables.js exportTypes, in its order');
        $this->assertSame(['JSON', 'XML', 'CSV', 'TXT', 'SQL', 'MS-Excel', 'PDF'], $items[2], 'the extension\'s TYPE_NAME');
        $this->assertStringNotContainsString('data-rpos-export=', $html, 'made in the browser from the page on screen, no server file');
        $this->assertSame(array_combine($items[1], $items[2]), Table_list::EXPORT_TYPES);
    }

    public function test_the_export_wording_is_the_same_english_in_both_languages(): void
    {
        // RadOSPOS shows bootstrap-table export's own "Export data" / "Export": its locale has no formatExport
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_table_lang.php';
            $this->assertSame('Export data', $lang['rpos_table_export_data'], $code);
            $this->assertSame('Export', $lang['rpos_table_export'], $code);
        }
    }

    public function test_a_heading_of_a_no_break_space_is_an_action_column(): void
    {
        // Daily Sales' invoice and receipt columns: RadOSPOS's '&nbsp' titles, which the export reads (JSON: 0)
        $list = new Table_list([
            'id' => 'sales',
            'query' => new Table_query(['from' => '{sales} s', 'sortable' => ['id' => 's.id'], 'default_sort' => ['id', 'asc']]),
            'columns' => ['id' => ['title' => 'ID'], 'receipt' => ['title' => "\u{00A0}", 'action' => true, 'value' => static fn (array $r): string => '']],
        ]);
        $html = $list->render('', $this->fetched([], [['id' => 1]], 1));
        $this->assertStringContainsString('data-field="receipt" data-col="receipt"><div class="th-inner">' . "\u{00A0}" . '</div>', $html);
        $this->assertStringNotContainsString('data-field="receipt" data-rpos-local', $html, 'not in the column chooser');
        $this->assertStringContainsString('<td class="print_hide" data-col="receipt" data-card="action">', $html);
    }

    public function test_the_layout_loads_the_export_and_names_its_pdf_libraries(): void
    {
        $layout = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $this->assertStringContainsString('<script src="<?php echo rpos_asset(\'js/rpos-export.js\'); ?>" defer data-jspdf="<?php echo rpos_asset(\'js/lib/jspdf.min.js\'); ?>" data-autotable="<?php echo rpos_asset(\'js/lib/jspdf.plugin.autotable.js\'); ?>"></script>', $layout);
        $this->assertFileExists(__DIR__ . '/../public/js/rpos-export.js');
        // RadOSPOS's own files, byte for byte (bower_components: jspdf 1.3.5 dist/jspdf.min.js, jspdf-autotable 2.0.17)
        $this->assertSame('60777f13c397e68e4672ac871dab37c47de2eda3fccfc2a632b2f758b3097c86', hash_file('sha256', __DIR__ . '/../public/js/lib/jspdf.min.js'));
        $this->assertSame('1c8380c4d64b8615ca952d0241ef49a1d215f08343008cd4e100c6c13bedb1b4', hash_file('sha256', __DIR__ . '/../public/js/lib/jspdf.plugin.autotable.js'));
    }

    public function test_a_list_without_an_export_name_has_no_export_menu(): void
    {
        $list = new Table_list([
            'id' => 'plain',
            'query' => new Table_query(['from' => '{x} x', 'sortable' => ['id' => 'x.id'], 'default_sort' => ['id', 'asc']]),
            'columns' => ['id' => ['title' => 'ID']],
        ]);
        $this->assertStringNotContainsString('class="export btn-group"', $list->render('', $this->fetched([], [], 0)));
        $this->assertFalse(method_exists(Table_list::class, 'csv'), 'no server file: the export is the page on screen (public/js/rpos-export.js)');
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

    public function test_the_multiselect_tick_comes_before_the_text_as_bootstrap_select_draws_it(): void
    {
        $html = Table_list::multiselect('employee', 'employee', ['2' => 'Company Admin'], ['2'], '[Select]');
        $this->assertStringContainsString('<span class="glyphicon glyphicon-ok check-mark" aria-hidden="true"></span><span class="text">Company Admin</span>', $html);
        $this->assertStringNotContainsString('bs-ok-default', $html);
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
