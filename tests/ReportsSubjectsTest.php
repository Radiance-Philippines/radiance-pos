<?php
use PHPUnit\Framework\TestCase;

/*
 * The Reports page by subject (#187; owner, 2026-10-31: "its hard to navigate the reports"; modules/reports/Report_catalog.php
 * SUBJECTS, subjects(), views(), bento()): every report the shop has is in exactly one row, at the view its name says;
 * the page lists each report a person may open exactly once, under its subject, from the very links listing() gives
 * them (the grants as before, #96 included); a subject with nothing to open is not drawn; a report's Graph / Table /
 * Detail toggle offers only the views that person opens; the tiles' places on a laptop and a tablet; the page's
 * wording in English and Taglish.
 */
require_once __DIR__ . '/../modules/reports/Report_catalog.php';
require_once __DIR__ . '/../modules/reports/bir/Bir_catalog.php';

final class ReportsSubjectsTest extends TestCase
{
    /** every reports_* grant a shop's owner holds (deploy/new-shop-seed.sql, migrations 0012 and 0019) */
    private const ALL = ['reports', 'reports_categories', 'reports_customers', 'reports_dashboards', 'reports_discounts', 'reports_employees',
        'reports_expenses_categories', 'reports_inventory', 'reports_items', 'reports_operations', 'reports_payments', 'reports_receivings',
        'reports_sales', 'reports_sales_all', 'reports_sales_taxes', 'reports_suppliers', 'reports_taxes'];

    /** a grant's or report line's words, as Lang gives them in English ('' for a key without one) */
    private static function line(): callable
    {
        $lines = [];
        foreach (['reports', 'rpos_reports'] as $file) {
            $lang = [];
            include __DIR__ . '/../language/en-US/' . $file . '_lang.php';
            $lines += $lang;
        }

        return static fn (string $key): string => $lines[$key] ?? '';
    }

    /** @return list<string> every report of the page's rows, in order (a report twice is there twice) */
    private static function reports(array $subjects): array
    {
        $out = [];
        foreach ($subjects as $tile) {
            foreach ($tile['rows'] as $row) {
                foreach ($row['views'] as $report) {
                    $out[] = $report;
                }
            }
        }

        return $out;
    }

    /** @return list<string> every report listing() links, in its groups */
    private static function linked(array $groups): array
    {
        $out = [];
        foreach ([$groups['graphical'], $groups['summary'], $groups['detailed'], $groups['inventory'] ?? []] as $links) {
            foreach ($links as [$report]) {
                $out[] = $report;
            }
        }

        return $out;
    }

    public function testEveryReportIsInOneRowAtTheViewItsNameSays(): void
    {
        $seen = [];
        foreach (Report_catalog::SUBJECTS as $subject => $def) {
            foreach ($def['rows'] as $row => $line) {
                foreach ($line['views'] as $view => $report) {
                    $this->assertContains($view, Report_catalog::VIEWS, "$subject/$row");
                    $this->assertArrayNotHasKey($report, $seen, $report . ' is in one row only');
                    $seen[$report] = $view;
                }
            }
        }
        $every = [...Report_catalog::names(), Report_catalog::OPERATIONS_REPORT];
        sort($every);
        $placed = array_keys($seen);
        sort($placed);
        $this->assertSame($every, $placed, 'every report the shop has is on the page');
        foreach ($seen as $report => $view) {
            $expected = match (true) {
                str_starts_with($report, 'graphical_summary_'), $report === Report_catalog::OPERATIONS_REPORT => 'graph',
                str_starts_with($report, 'summary_'), str_starts_with($report, 'inventory_') => 'table',
                default => 'detail',
            };
            $this->assertSame($expected, $view, $report);
            $this->assertSame($view, Report_catalog::place($report)[2], $report);
        }
        $this->assertNull(Report_catalog::place('summary_remittances'));
        // the owner's tiles, in his order (the dialog, 2026-10-31)
        $this->assertSame(['sales', 'stock', 'people', 'money_out', 'taxes'], array_keys(Report_catalog::SUBJECTS));
        $this->assertSame(['sales', 'busy_hours', 'graph'], Report_catalog::place('operations_heatmap'));
        $this->assertSame(['sales', 'branches', 'table'], Report_catalog::place('summary_dashboards'));
        $this->assertSame(['money_out', 'receivings', 'detail'], Report_catalog::place('detailed_receivings'));
        $this->assertSame(['people', 'employees', 'detail'], Report_catalog::place('specific_employee'));
    }

    public function testTheOwnerSeesEveryReportOnceUnderItsSubject(): void
    {
        $line = self::line();
        $groups = Report_catalog::listing(self::ALL, $line);
        $bir = Bir_catalog::listing(self::ALL);
        $subjects = Report_catalog::subjects($groups, $bir, true);
        $listed = self::reports($subjects);
        $this->assertSame(array_unique($listed), $listed, 'no report twice');
        $linked = array_values(array_unique(self::linked($groups)));
        sort($linked);
        sort($listed);
        $this->assertSame($linked, $listed, 'every report the old page linked, and nothing more');
        $this->assertCount(count(Report_catalog::names()) + 1, $listed, 'the owner opens them all (the heatmap too)');

        $this->assertSame(['sales', 'stock', 'people', 'money_out', 'taxes'], array_column($subjects, 'subject'));
        $rows = [];
        foreach ($subjects as $tile) {
            foreach ($tile['rows'] as $row) {
                $rows[$tile['subject']][$row['row']] = array_keys($row['views']);
            }
        }
        $this->assertSame([
            'sales' => ['transactions' => ['graph', 'table', 'detail'], 'payments' => ['graph', 'table'], 'discounts' => ['graph', 'table', 'detail'],
                'busy_hours' => ['graph'], 'branches' => ['table']],
            'stock' => ['items' => ['graph', 'table'], 'categories' => ['graph', 'table'], 'low_stock' => ['table'], 'stock_in_all' => ['table'], 'item_ratings' => ['table']],
            'people' => ['customers' => ['graph', 'table', 'detail'], 'employees' => ['graph', 'table', 'detail'], 'suppliers' => ['graph', 'table', 'detail']],
            'money_out' => ['expenses' => ['graph', 'table'], 'receivings' => ['detail']],
            'taxes' => ['taxes' => ['graph', 'table'], 'sales_taxes' => ['graph', 'table']],
        ], $rows);
        $this->assertSame(['graph', 'table', 'detail'], $subjects[0]['slots']);
        $this->assertSame(['graph', 'table'], $subjects[1]['slots'], 'no Detail place in Items & stock');
        // Taxes & BIR holds the BIR forms and the activity log; no other tile does
        $this->assertSame($bir, $subjects[4]['bir']);
        $this->assertTrue($subjects[4]['records']);
        foreach (array_slice($subjects, 0, 4) as $tile) {
            $this->assertSame([], $tile['bir']);
            $this->assertFalse($tile['records']);
        }
        // the row's name: the grant's own line (what the old page showed), the hint saying what it answers
        $this->assertSame(['row' => 'transactions', 'label' => 'reports_sales', 'hint' => 'rpos_reports_hint_transactions', 'aliases' => [], 'text' => 'Transactions',
            'views' => ['graph' => 'graphical_summary_sales', 'table' => 'summary_sales', 'detail' => 'detailed_sales']], $subjects[0]['rows'][0]);
        $this->assertSame(['reports_operations'], $subjects[0]['rows'][3]['aliases'], 'found by its old name too');
    }

    public function testOnlyWhatThePersonOpensAndNoEmptyTile(): void
    {
        $line = self::line();
        // the stock clerk: items and stock only
        $clerk = Report_catalog::subjects(Report_catalog::listing(['reports', 'reports_items', 'reports_inventory'], $line), [], false);
        $this->assertSame(['stock'], array_column($clerk, 'subject'), 'no Sales, People, Money out or Taxes & BIR tile');
        $this->assertSame(['items', 'low_stock', 'stock_in_all', 'item_ratings'], array_column($clerk[0]['rows'], 'row'), 'no Categories without its grant');
        // Customers alone: its three views
        $customers = Report_catalog::subjects(Report_catalog::listing(['reports', 'reports_customers'], $line));
        $this->assertSame([['graph' => 'graphical_summary_customers', 'table' => 'summary_customers', 'detail' => 'specific_customer']], array_column($customers[0]['rows'], 'views'));
        // nothing but the activity log: the Taxes & BIR tile with it alone; nothing at all: no tile
        $records = Report_catalog::subjects(Report_catalog::listing(['reports'], $line), [], true);
        $this->assertSame(['taxes'], array_column($records, 'subject'));
        $this->assertSame([], $records[0]['rows']);
        $this->assertSame([], Report_catalog::subjects(Report_catalog::listing(['reports'], $line)));
        $this->assertSame([], Report_catalog::subjects(Report_catalog::listing(['home', 'sales'], $line), [], false, false));
        // a grant with no words (show_report) is left out as before
        $unnamed = Report_catalog::subjects(Report_catalog::listing(['reports', 'reports_taxes'], static fn (string $key): string => ''));
        $this->assertSame([], $unnamed);
        // a BIR form is in Taxes & BIR even without a tax report
        $bir = Report_catalog::subjects(Report_catalog::listing(['reports', 'reports_receivings'], $line), Bir_catalog::listing(['reports', 'reports_receivings']));
        $this->assertSame(['money_out', 'taxes'], array_column($bir, 'subject'));
        $this->assertSame([['bir/certificates', 'rpos_bir_certificates']], $bir[1]['bir']);
    }

    public function testWhoSeesOnlyTheirOwnSalesHasMySalesUnderSales(): void
    {
        $line = self::line();
        // #96: the cashier (Transactions and Customers, not the whole shop's sales): My sales, nothing of the shop's
        $cashier = ['home', 'reports', 'reports_customers', 'reports_sales', 'sales'];
        $mine = Report_catalog::subjects(Report_catalog::listing($cashier, $line, false), Bir_catalog::listing($cashier, false), false, false);
        $this->assertSame(['sales', 'taxes'], array_column($mine, 'subject'));
        $this->assertSame([['row' => 'my_sales', 'label' => 'rpos_reports_my_sales', 'hint' => 'rpos_reports_hint_my_sales', 'aliases' => [], 'text' => 'My sales',
            'views' => ['detail' => 'specific_employee']]], $mine[0]['rows']);
        $this->assertSame([['bir/x_reading', 'rpos_bir_x_reading']], $mine[1]['bir'], 'their own X-Reading');
        // a manager limited to their own: My sales first, then what is not the shop's sales (stock, money out)
        $limited = Report_catalog::subjects(Report_catalog::listing(self::ALL, $line, false), [], false, false);
        $this->assertSame(['sales', 'stock', 'money_out'], array_column($limited, 'subject'));
        $this->assertSame(['my_sales'], array_column($limited[0]['rows'], 'row'));
        $this->assertSame(['low_stock', 'stock_in_all', 'item_ratings'], array_column($limited[1]['rows'], 'row'));
        $this->assertSame([['graph' => 'graphical_summary_expenses_categories', 'table' => 'summary_expenses_categories'], ['detail' => 'detailed_receivings']],
            array_column($limited[2]['rows'], 'views'));
        foreach (self::reports($limited) as $report) {
            $this->assertTrue(Report_catalog::may_open($report, self::ALL, false), $report);
        }
    }

    public function testAReportsToggleOffersTheViewsThePersonOpens(): void
    {
        $this->assertSame(['graph' => 'graphical_summary_sales', 'table' => 'summary_sales', 'detail' => 'detailed_sales'], Report_catalog::views('summary_sales', self::ALL, true));
        $this->assertSame(Report_catalog::views('summary_sales', self::ALL, true), Report_catalog::views('detailed_sales', self::ALL, true), 'the same from any of them');
        $this->assertSame(['graph' => 'graphical_summary_payments', 'table' => 'summary_payments'], Report_catalog::views('graphical_summary_payments', self::ALL, true));
        $this->assertSame(['detail' => 'specific_supplier'], array_slice(Report_catalog::views('summary_suppliers', self::ALL, true), 2));
        $this->assertSame(['table' => 'inventory_low'], Report_catalog::views('inventory_low', self::ALL, true), 'one view: no toggle');
        $this->assertSame(['graph' => 'operations_heatmap'], Report_catalog::views('operations_heatmap', self::ALL, true));
        $this->assertSame([], Report_catalog::views('summary_sales', ['reports', 'reports_items'], true), 'not theirs');
        $this->assertSame([], Report_catalog::views('no_such_report', self::ALL, true));
        // #96: My sales has no graph or table of its own (theirs are the whole shop's employees)
        $this->assertSame(['detail' => 'specific_employee'], Report_catalog::views('specific_employee', ['reports', 'reports_sales'], false));
        $this->assertSame(['graph' => 'graphical_summary_expenses_categories', 'table' => 'summary_expenses_categories'],
            Report_catalog::views('summary_expenses_categories', self::ALL, false), 'expenses are not the shop\'s sales');
    }

    public function testTheBento(): void
    {
        $tile = static fn (string $subject, int $bir = 0): array => ['subject' => $subject, 'bir' => array_fill(0, $bir, ['bir/x', 'x'])];
        // the owner: Sales and Items & stock as tall as People over Money out; Taxes & BIR across under them (laptop and tablet)
        $this->assertSame(['sales' => ['is-tall-d'], 'stock' => ['is-tall-d'], 'people' => [], 'money_out' => [], 'taxes' => ['is-wide-d', 'is-wide-t']],
            Report_catalog::bento([$tile('sales'), $tile('stock'), $tile('people'), $tile('money_out'), $tile('taxes', 11)]));
        // a few BIR forms: one more tile; the last of a row takes the rest of it
        $this->assertSame(['sales' => [], 'stock' => [], 'people' => [], 'money_out' => [], 'taxes' => ['is-rest-d-2', 'is-rest-t']],
            Report_catalog::bento([$tile('sales'), $tile('stock'), $tile('people'), $tile('money_out'), $tile('taxes', 1)]));
        // the stock clerk: three tiles in a row on a laptop, the third across on a tablet
        $this->assertSame(['stock' => [], 'money_out' => [], 'taxes' => ['is-rest-t']], Report_catalog::bento([$tile('stock'), $tile('money_out'), $tile('taxes', 2)]));
        // too few others for Taxes & BIR to run across a laptop: beside them there, across a tablet
        $this->assertSame(['stock' => [], 'money_out' => [], 'taxes' => ['is-wide-t']], Report_catalog::bento([$tile('stock'), $tile('money_out'), $tile('taxes', 3)]));
        $this->assertSame(['money_out' => ['is-rest-d-3', 'is-rest-t']], Report_catalog::bento([$tile('money_out')]));
        $this->assertSame(['sales' => [], 'people' => ['is-rest-d-2']], Report_catalog::bento([$tile('sales'), $tile('people')]));
        $this->assertSame([], Report_catalog::bento([]));
    }

    /** @return list<array{0: string, 1: string}> the #187 lines of language/<code>/rpos_reports_lang.php, in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        $in = false;
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_reports_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (str_contains($line, '(#187;')) {
                $in = true;
                continue;
            }
            if ($in && preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            } elseif ($in && str_starts_with(trim($line), '//')) {
                break;
            }
        }

        return $pairs;
    }

    public function testThePagesWordsInEnglishAndTaglish(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertGreaterThan(30, count($en));
        $this->assertSame(array_column($en, 0), array_column($tl, 0), 'the same keys in the same order');
        // RadOSPOS's Taglish checker's banned words (tests/HomeLanguageTest)
        $banned = ['/\binventor(y|ies)\b/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\brows?\b/iu'];
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%\d/', $value, $a);
            preg_match_all('/%\d/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach ($banned as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
        }
        // every line is used, and every line the page and the subjects use is there
        $code = file_get_contents(__DIR__ . '/../modules/reports/Report_catalog.php') . file_get_contents(__DIR__ . '/../modules/reports/views/listing.php')
            . file_get_contents(__DIR__ . '/../modules/reports/Report_page.php');
        $keys = array_column($en, 0);
        foreach ($keys as $key) {
            $used = str_contains($code, "'" . $key . "'") || (str_starts_with($key, 'rpos_reports_view_') && str_contains($code, "'rpos_reports_view_' . \$view"));
            $this->assertTrue($used, $key . ' is not used');
        }
        $all = [];
        include __DIR__ . '/../language/en-US/rpos_reports_lang.php';
        $all += $lang;
        include __DIR__ . '/../language/en-US/reports_lang.php';
        $all += $lang;
        foreach (Report_catalog::SUBJECTS as $def) {
            $this->assertArrayHasKey($def['title'], $all);
            foreach ($def['rows'] as $row) {
                foreach ([$row['label'], $row['hint'], ...$row['aliases']] as $key) {
                    $this->assertArrayHasKey($key, $all, $key);
                }
            }
        }
    }
}
