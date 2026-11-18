<?php
use PHPUnit\Framework\TestCase;

/*
 * Reports > Every transaction in detail (#406; owner, 2026-11-18: "bug kapag clinick ang expand / items sa isang sales
 * transaction nag auauto close"): a sale's items stay open once the "+" opened them.
 * The browser run is tests/e2e/detail-expand.mjs (Playwright, ribs02); these are the rules it proved, kept in the suite:
 * the page navigator (ts/rpos-boost.ts) leaves a link that is only "#" to the browser (its .hash is empty, so it was
 * told by the href: the page was fetched again over the lines the click had opened), and the report puts the opened
 * rows back, by their unique id, when its rows are swapped (ts/rpos-reports.ts).
 */
final class DetailExpandTest extends TestCase
{
    private static function source(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../' . $file);
    }

    public function test_the_navigator_leaves_a_link_that_is_only_a_hash_to_the_browser(): void
    {
        $boost = self::source('ts/rpos-boost.ts');
        $this->assertStringContainsString("/^#/.test(a.getAttribute('href') || '')", $boost);
        $this->assertStringNotContainsString("if (a.hash && addressOf(a.href) === shown) { return false; }", $boost, 'a.hash is empty for href="#"');
    }

    public function test_the_detail_icon_is_a_hash_link_the_navigator_must_not_take(): void
    {
        $table = self::source('modules/reports/Report_table.php');
        $this->assertMatchesRegularExpression('/<a class="detail-icon" href="#"[^>]*data-rpos-report-detail>/', $table);
        $this->assertStringContainsString("data-uniqueid=", $table, 'the rows are told apart by their id, to open them again');
    }

    public function test_the_report_puts_the_opened_rows_back_after_its_rows_are_swapped(): void
    {
        $reports = self::source('ts/rpos-reports.ts');
        $this->assertStringContainsString("document.addEventListener('htmx:beforeSwap'", $reports);
        $this->assertStringContainsString("tr[data-uniqueid]", $reports);
        $this->assertMatchesRegularExpression("/htmx:afterSettle[^\\n]*\\n[^\\n]*reopen\\(\\)/", $reports);
    }

    public function test_the_browser_check_is_committed(): void
    {
        $check = self::source('tests/e2e/detail-expand.mjs');
        foreach (['rpos-table-refresh', 'still open after a click elsewhere', 'still open after the report reloaded its rows'] as $needle) {
            $this->assertStringContainsString($needle, $check);
        }
    }
}
