<?php
use PHPUnit\Framework\TestCase;

/*
 * The alternate description is gone (owner, 2026-11-08, via the PM: "tanggalin na naten yung support for alt
 * description"): no "Allow alternate description" on the item form, in bulk edit or read from a CSV import; no
 * description to type on a line of the sales or the receiving register. What was stored stays: the items' column and
 * their marks (Item_rules keeps an item's own, ItemsRulesTest), the sales lines' descriptions, and the receipts' rule
 * that prints a marked item's stored description, so every old receipt reprints as it was.
 */
final class AltDescriptionGoneTest extends TestCase
{
    private static function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    }

    public function test_nothing_offers_or_reads_it_any_more(): void
    {
        foreach (['modules/items/views/form.php', 'modules/items/views/bulk.php'] as $view) {
            $this->assertStringNotContainsString('allow_alt_description', self::source($view), $view);
        }
        foreach (['modules/sales/views/register.php', 'modules/receivings/views/register.php'] as $view) {
            $this->assertStringNotContainsString('name="description"', self::source($view), $view . ': no description to type');
            $this->assertStringNotContainsString("allow_alt_description']", self::source($view), $view);
        }
        // the registers keep the line's own description whatever is posted
        $this->assertStringContainsString("                \$post['description'] = \$line->description;\n", self::source('modules/sales/Sales.php'));
        $this->assertStringContainsString("'description' => \$line['description'],", self::source('modules/receivings/Receivings.php'));
        $this->assertStringNotContainsString("'Allow Alt Description' => 'allow_alt_description'", self::source('modules/items/Item_import.php'));
    }

    public function test_what_was_stored_still_prints(): void
    {
        // the receipts' rule is unchanged: a marked item's stored description, as on the day it was sold
        $this->assertStringContainsString("(int) (\$line['allow_alt_description'] ?? 0) === 1) && (string) (\$line['description'] ?? '') !== ''", self::source('modules/sales/Sales_print.php'));
        $this->assertStringContainsString("(int) \$item['allow_alt_description'] === 1 && (string) \$item['description'] !== ''", self::source('modules/sales/views/document_page.php'));
        // no migration drops the column or clears its marks (the sync's triggers name it, as every column of items)
        $sql = implode("\n", array_map('file_get_contents', glob(dirname(__DIR__) . '/migrations/00[0-9][0-9]_*.sql') ?: []));
        $this->assertDoesNotMatchRegularExpression('/DROP\s+COLUMN\s+"?allow_alt_description|UPDATE\s+"?(\w+_)?items"?\s+SET[^;]*allow_alt_description/i', $sql, 'no migration drops or clears it');
    }
}
