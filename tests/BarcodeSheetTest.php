<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use RposBarcodes\Decoder;
use RposBarcodes\Sheet;
use RposBarcodes\Store;

/*
 * The barcode sheet (modules/barcodes) on a real SQLite shop file (tests/TaxesStoreTest.php's shop): which items and
 * kits it shows, the item numbers generate-if-empty writes (as RadOSPOS: the id for Code 128 / 39, "200" + id + check
 * digit for EAN-13, id + check digit for EAN-8), never a number another item has, in batches; the text rows; the page.
 */
require_once __DIR__ . '/TaxesStoreTest.php';
require_once __DIR__ . '/../modules/barcodes/lib/Store.php';
require_once __DIR__ . '/../modules/barcodes/lib/Decoder.php';

final class BarcodeSheetTest extends TestCase
{
    private Db $db;
    private string $file;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'items', 'item_kits', 'rpos_extra'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_catalogue_test_shop('barcodes');
        date_default_timezone_set('Asia/Manila');
    }

    protected function tearDown(): void
    {
        rpos_catalogue_test_remove($this->file);
    }

    private static function config(array $overrides = []): array
    {
        return $overrides + [
            'company' => 'PGT Pharmacy', 'barcode_content' => 'id', 'barcode_type' => 'Code128', 'barcode_font' => '0',
            'barcode_font_size' => '10', 'barcode_height' => '50', 'barcode_width' => '250', 'barcode_first_row' => 'category',
            'barcode_second_row' => 'item_code', 'barcode_third_row' => 'unit_price', 'barcode_num_in_row' => '2',
            'barcode_page_width' => '100', 'barcode_page_cellspacing' => '20', 'barcode_generate_if_empty' => '1', 'barcode_formats' => 'null',
        ];
    }

    private function numbers(): array
    {
        return array_column($this->db->select('SELECT item_id, item_number FROM {items} ORDER BY item_id'), 'item_number', 'item_id');
    }

    private function generate(array $ids, array $config): array
    {
        $store = new Store($this->db, 1);
        $rows = $store->items($ids, 1);
        $not_saved = $store->give_numbers($rows, $config);

        return [$rows, $not_saved];
    }

    public function testItemsAtTheListsLocationInIdOrder(): void
    {
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'warehouse', 'deleted' => 0]);
        $this->db->exec('DELETE FROM {item_quantities} WHERE item_id = 2');
        $this->db->insert('item_quantities', ['item_id' => 2, 'location_id' => 2, 'quantity' => 5000]);
        $store = new Store($this->db, 1);
        $this->assertSame([1, 3, 4], array_map('intval', array_column($store->items([4, 1, 2, 3, 99, 0], 1), 'item_id')));
        $this->assertSame([2], array_map('intval', array_column($store->items([4, 1, 2], 2), 'item_id')));
        $this->assertSame([], $store->items([], 1));
        $this->assertSame([], $store->items([1], 0));
    }

    public function testGenerateIfEmptyWritesTheItemIdForCode128(): void
    {
        $this->db->exec("UPDATE {items} SET item_number = 'ABC-9' WHERE item_id = 2");
        $this->db->exec("UPDATE {items} SET item_number = '0' WHERE item_id = 4"); // PHP's empty(): no number
        [$rows, $not_saved] = $this->generate([1, 2, 3, 4], self::config());
        $this->assertSame([], $not_saved);
        $this->assertSame(['1', 'ABC-9', '3', '4'], array_column($rows, 'item_number'));
        $this->assertSame([1 => '1', 2 => 'ABC-9', 3 => '3', 4 => '4'], $this->numbers());
    }

    public function testGenerateIfEmptyEanNumbers(): void
    {
        $this->generate([1], self::config(['barcode_type' => 'Ean13']));
        $this->generate([2], self::config(['barcode_type' => 'Ean8']));
        $numbers = $this->numbers();
        $this->assertSame('2000000000015', $numbers[1]);
        $this->assertSame('00000024', $numbers[2]);
        $this->assertTrue(\RposBarcodes\Symbology::validate('Ean13', $numbers[1]));
        $this->assertTrue(\RposBarcodes\Symbology::validate('Ean8', $numbers[2]));
    }

    public function testNothingIsWrittenWithoutGenerateIfEmpty(): void
    {
        foreach (['0', ''] as $off) {
            [$rows] = $this->generate([1, 2], self::config(['barcode_generate_if_empty' => $off]));
            $this->assertSame([null, null], array_column($rows, 'item_number'));
        }
        $this->assertSame([1 => null, 2 => null, 3 => null, 4 => null], $this->numbers());
    }

    public function testANumberAnotherItemHasIsNotWritten(): void
    {
        $this->db->exec("UPDATE {items} SET item_number = '1' WHERE item_id = 4");
        $this->db->exec("UPDATE {items} SET item_number = '2', deleted = 1 WHERE item_id = 3"); // a deleted item's barcode counts too
        [$rows, $not_saved] = $this->generate([1, 2], self::config());
        $this->assertSame([['Biogesic', '1'], ['Neozep', '2']], $not_saved);
        $this->assertSame(['1', '2'], array_column($rows, 'item_number'), 'the label still shows what RadOSPOS shows');
        $this->assertSame([1 => null, 2 => null, 3 => '2', 4 => '1'], $this->numbers());

        AppConfig::set_all(['allow_duplicate_barcodes' => '1'] + ['currency_symbol' => '₱']);
        [, $not_saved] = $this->generate([1], self::config());
        $this->assertSame([], $not_saved);
        $this->assertSame('1', $this->numbers()[1]);
    }

    public function testManyItemsAreWrittenInBatches(): void
    {
        $this->db->in_batches(range(10, 459), function (Db $db, int $id): void {
            $db->insert('items', ['item_id' => $id, 'name' => 'Item ' . $id, 'category' => '-', 'description' => '', 'cost_price' => 100, 'unit_price' => 200,
                'item_type' => 0, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'hsn_code' => '']);
            $db->insert('item_quantities', ['item_id' => $id, 'location_id' => 1, 'quantity' => 0]);
        }, 200, 0);
        [$rows, $not_saved] = $this->generate(range(10, 459), self::config());
        $this->assertCount(450, $rows);
        $this->assertSame([], $not_saved);
        $this->assertSame(450, (int) $this->db->value("SELECT COUNT(*) FROM {items} WHERE item_id >= 10 AND item_number = CAST(item_id AS TEXT)"));
    }

    public function testKitsAreKitNumbersWithTheListsTotals(): void
    {
        $this->db->insert('item_kits', ['item_kit_id' => 7, 'name' => 'Flu Care Kit', 'description' => '', 'item_id' => 3, 'kit_discount' => 1000, 'kit_discount_type' => 0, 'price_option' => 0, 'print_option' => 0, 'item_kit_number' => '']);
        $this->db->insert('item_kit_items', ['item_kit_id' => 7, 'item_id' => 1, 'quantity' => 2000, 'kit_sequence' => 0]);
        $this->db->insert('item_kit_items', ['item_kit_id' => 7, 'item_id' => 2, 'quantity' => 1000, 'kit_sequence' => 1]);
        $shop = new Shop(['currency_decimals' => '2', 'tax_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1']);
        $rows = (new Store($this->db, 1))->kits([7, 99], $shop);
        $this->assertCount(1, $rows);
        $this->assertSame(['KIT 7', 'KIT 7', 'Flu Care Kit'], [$rows[0]['item_id'], $rows[0]['item_number'], $rows[0]['name']]);
        $display = new Display($shop);
        // cost 2 x 4.75 + 6.00; price: the Kit Item's 20.00 + 2 x 6.50 + 7.99, less 10%
        $this->assertSame(['₱15.50', '₱36.89'], [$display->currency($rows[0]['cost_price']), $display->currency($rows[0]['unit_price'])]);
        $label = Sheet::label($rows[0], self::config(['barcode_first_row' => 'name', 'barcode_second_row' => 'category', 'barcode_third_row' => 'cost_price']), [\Radiance\Lang::class, 'line'], static fn (Num $n): string => $display->currency($n));
        $this->assertSame([['Item name Flu Care Kit', false], ['', false], ['Cost (wholesale) ₱15.50', false]], $label['rows']);
        $this->assertSame('KIT 7', Decoder::code128($label['drawing']->row));
    }

    public function testTextRowsAsBarcodeLib(): void
    {
        $item = ['item_id' => '1465', 'item_number' => '4800016644795', 'name' => 'ACETYLCYSTEINE 200MG EFFERVESCENT TAB 10S', 'category' => 'MED',
            'cost_price' => Num::scaled(996, 2), 'unit_price' => Num::scaled(200000, 2)];
        $money = static fn (Num $n): string => (new Display(new Shop(['currency_decimals' => '2', 'currency_symbol' => '₱', 'thousands_separator' => '1'])))->currency($n);
        $line = [\Radiance\Lang::class, 'line'];
        $config = self::config();
        $this->assertSame(['Item name ACETYLCYSTEINE 200MG EFFERVESCENT', true], Sheet::layout('name', $item, $config, $line, $money));
        $this->assertSame(['Category MED', false], Sheet::layout('category', $item, $config, $line, $money));
        $this->assertSame(['Cost (wholesale) ₱9.96', false], Sheet::layout('cost_price', $item, $config, $line, $money));
        $this->assertSame(['Selling price ₱2,000.00', false], Sheet::layout('unit_price', $item, $config, $line, $money));
        $this->assertSame(['PGT Pharmacy', false], Sheet::layout('company_name', $item, $config, $line, $money));
        $this->assertSame(['1465', false], Sheet::layout('item_code', $item, $config, $line, $money), 'barcode content "id": the id');
        $this->assertSame(['4800016644795', false], Sheet::layout('item_code', $item, ['barcode_content' => 'number'] + $config, $line, $money));
        $this->assertSame(['', false], Sheet::layout('not_show', $item, $config, $line, $money));
        // content "number" with a valid EAN-13 number and type EAN-13: the number, as an EAN-13
        $label = Sheet::label($item, ['barcode_type' => 'Ean13', 'barcode_content' => 'number'] + $config, $line, $money);
        $this->assertSame(['Ean13', '4800016644795'], [$label['drawing']->type, Decoder::ean13($label['drawing']->row)]);
        // Code 39 cannot hold "#": the label says so instead of a barcode (RadOSPOS stopped the whole page)
        $label = Sheet::label(['item_number' => 'A#1'] + $item, ['barcode_type' => 'Code39', 'barcode_content' => 'number'] + $config, $line, $money);
        $this->assertNull($label['drawing']);
        $this->assertSame(['value' => 'A#1', 'type' => 'Code39'], $label['error']);
    }

    public function testThePageAsBarcodeSheetPhp(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        $config = self::config(['barcode_font' => 'SansationLight.ttf', 'barcode_font_size' => '12', 'barcode_num_in_row' => '2', 'barcode_first_row' => 'name']);
        $money = static fn (Num $n): string => '₱' . $n->text(2);
        $labels = [];
        foreach ([['1', '<script>x</script>'], ['2', 'Neozep'], ['3', 'Kit']] as [$id, $name]) {
            $labels[] = Sheet::label(['item_id' => $id, 'item_number' => $id, 'name' => $name, 'category' => '-', 'cost_price' => Num::int(1), 'unit_price' => Num::int(2)], $config, [\Radiance\Lang::class, 'line'], $money);
        }
        $not_saved = [['Bio<b>', '7']];
        ob_start();
        require __DIR__ . '/../modules/barcodes/views/sheet.php';
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('<body class="font_SansationLight" style="font-size:12px">', $html);
        $this->assertStringContainsString('<table cellspacing="20" width="100%">', $html);
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $rows = (new DOMXPath($dom))->query('/html/body/table/tr');
        $this->assertSame(2, $rows->length, 'two labels a row: three labels on two rows');
        $this->assertSame([2, 1], [(new DOMXPath($dom))->query('td', $rows->item(0))->length, (new DOMXPath($dom))->query('td', $rows->item(1))->length]);
        $this->assertSame(3, substr_count($html, '<svg class="rpos-barcode"'));
        $this->assertStringContainsString('Item name &lt;script&gt;x&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>x', $html);
        $this->assertStringContainsString('Bio&lt;b&gt; did not get the item number 7: another item already has it.', $html);
        $this->assertStringContainsString('css/rpos-barcodes.css', $html);
    }
}
