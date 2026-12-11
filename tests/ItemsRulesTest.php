<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/items/Item_rules.php: what a posted item form saves (Items::save), the inventory arithmetic in thousandths
 * (Items::save_inventory), what deleting writes (Inventory::reset_quantity), the notice wording (C-025, C-026).
 */
require_once __DIR__ . '/../modules/items/Item_rules.php';

final class ItemsRulesTest extends TestCase
{
    protected function setUp(): void
    {
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1']);
    }

    private function context(array $extra = []): array
    {
        return $extra + [
            'existing' => null,
            'locations' => [1 => 'stock', 2 => 'branch'],
            'current_quantities' => [],
            'destination_tax' => true,
            'tax_category_ids' => [1, 2],
            'supplier_ids' => [3, 4],
            'item_types' => [Item_rules::ITEM, Item_rules::ITEM_KIT],
            'default_pack_name' => 'Each',
            'multi_pack' => false,
            'include_hsn' => false,
            'barcode_taken' => static fn (string $number): bool => $number === '4800016644702',
        ];
    }

    private function post(array $extra = []): array
    {
        return $extra + [
            'item_number' => '', 'name' => 'Biogesic 500mg', 'category' => 'MEDICINE', 'supplier_id' => '',
            'cost_price' => '4.75', 'unit_price' => '6.50', 'tax_category_id' => '1',
            'quantity_1' => '10', 'quantity_2' => '0', 'receiving_quantity' => '1', 'reorder_level' => '2',
            'description' => '', 'stock_type' => '0', 'item_type' => '0',
        ];
    }

    /** Aikido (Improper Input Validation): a negative price, quantity or tax rate turned every sale of the item around */
    public function test_an_item_takes_no_negative_price_quantity_or_tax_rate(): void
    {
        $r = Item_rules::parse_item($this->post(['cost_price' => '-1', 'unit_price' => '-6.50', 'receiving_quantity' => '-2', 'reorder_level' => '-1']), $this->context());
        $this->assertSame('items_cost_price_number', $r['errors']['cost_price']);
        $this->assertSame('items_unit_price_number', $r['errors']['unit_price']);
        $this->assertSame('items_quantity_number', $r['errors']['receiving_quantity']);
        $this->assertSame('items_reorder_level_number', $r['errors']['reorder_level']);

        $r = Item_rules::parse_item($this->post(['tax_names' => ['VAT'], 'tax_percents' => ['-12']]), $this->context(['destination_tax' => false]));
        $this->assertSame('items_tax_percent_number', $r['errors']['tax_percent_0']);

        $r = Item_rules::parse_item($this->post(['qty_per_pack' => '-6']), $this->context(['multi_pack' => true]));
        $this->assertSame(1000, $r['item']['qty_per_pack'], 'a pack of less than nothing is a pack of one');

        $r = Item_rules::parse_bulk(['cost_price' => '-5', 'unit_price' => '-0.01', 'tax_names' => ['VAT'], 'tax_percents' => ['-1']], ['supplier_ids' => [], 'destination_tax' => false]);
        $this->assertSame(['cost_price' => 'items_cost_price_number', 'unit_price' => 'items_unit_price_number', 'tax_percent_0' => 'items_tax_percent_number'], $r['errors']);

        $this->assertSame(0, Item_rules::measure('0', 2, true), 'zero is a price (a free item)');
    }

    public function test_a_new_item_is_saved_in_whole_centavos_and_thousandths(): void
    {
        $r = Item_rules::parse_item($this->post(['cost_price' => '1,234.5', 'quantity_1' => '2.75', 'reorder_level' => '0.5']), $this->context());
        $this->assertSame([], $r['errors']);
        $this->assertSame(123450, $r['item']['cost_price']);
        $this->assertSame(650, $r['item']['unit_price']);
        $this->assertSame(500, $r['item']['reorder_level']);
        $this->assertSame(1000, $r['item']['receiving_quantity']);
        $this->assertSame([1 => 0, 2 => 0], $r['quantities'], 'a new item starts at 0: its stock comes from Receiving or Update Inventory');
        $this->assertNull($r['item']['item_number'], 'no barcode is NULL (the "Empty Barcode" filter finds it)');
        $this->assertNull($r['item']['supplier_id']);
        $this->assertSame(1, $r['item']['tax_category_id']);
        $this->assertSame(['allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0], array_intersect_key($r['item'], array_flip(['allow_alt_description', 'is_serialized', 'deleted'])));
        $this->assertSame(['hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each'], array_intersect_key($r['item'], array_flip(['qty_per_pack', 'pack_name', 'hsn_code'])));
    }

    /** @return array<string, array{array<string, string>, string, string}> post, field, language key */
    public static function refusals(): array
    {
        return [
            'no name' => [['name' => '  '], 'name', 'items_name_required'],
            'no category' => [['category' => ''], 'category', 'items_category_required'],
            'barcode of another item' => [['item_number' => ' 4800016644702 '], 'item_number', 'items_item_number_duplicate'],
            'no wholesale price' => [['cost_price' => ''], 'cost_price', 'items_cost_price_required'],
            'wholesale not a number' => [['cost_price' => '4.75abc'], 'cost_price', 'items_cost_price_number'],
            'retail with three decimals (never rounded)' => [['unit_price' => '6.505'], 'unit_price', 'items_unit_price_number'],
            'no receiving quantity' => [['receiving_quantity' => ''], 'receiving_quantity', 'items_quantity_required'],
            'reorder level not a number' => [['reorder_level' => 'x'], 'reorder_level', 'items_reorder_level_number'],
            'a supplier that does not exist' => [['supplier_id' => '99'], 'supplier_id', 'items_error_adding_updating'],
            'a tax category that does not exist' => [['tax_category_id' => '7'], 'tax_category_id', 'items_error_adding_updating'],
            'a name past 255 characters' => [['name' => str_repeat('x', 256)], 'name', 'items_error_adding_updating'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_form_with_a_problem_is_refused(array $post, string $field, string $key): void
    {
        $r = Item_rules::parse_item($this->post($post), $this->context());
        $this->assertSame($key, $r['errors'][$field] ?? null, json_encode($r['errors']));
    }

    public function test_a_receiving_quantity_of_zero_becomes_one(): void
    {
        $this->assertSame(1000, Item_rules::parse_item($this->post(['receiving_quantity' => '0']), $this->context())['item']['receiving_quantity']);
        $this->assertSame(2500, Item_rules::parse_item($this->post(['receiving_quantity' => '2.5']), $this->context())['item']['receiving_quantity']);
    }

    /** owner, 2026-10-24: "pls remove quantity updates on edit items" / "quantity can only be updated on recieving or on the dedicated update stock modal" */
    public function test_the_item_form_never_changes_the_stock(): void
    {
        $context = $this->context(['current_quantities' => [1 => 12000, 2 => 3500]]);
        $r = Item_rules::parse_item($this->post(['quantity_1' => '999', 'quantity_2' => 'abc']), $context);
        $this->assertSame([], $r['errors'], 'posted quantities are not even read');
        $this->assertSame([1 => 12000, 2 => 3500], $r['quantities']);
        $this->assertSame([], Item_rules::quantity_changes([1 => 12000, 2 => 3500], $r['quantities'], false), 'so an edit writes no inventory row');
    }

    public function test_a_temporary_item_has_no_stock(): void
    {
        $r = Item_rules::parse_item($this->post(['item_type' => '3', 'quantity_1' => '5']), $this->context(['item_types' => [0, 3]]));
        $this->assertSame([3, 1, 0, 0], [$r['item']['item_type'], $r['item']['stock_type'], $r['item']['receiving_quantity'], $r['item']['reorder_level']]);
        $this->assertSame([1 => 0, 2 => 0], $r['quantities']);
    }

    public function test_an_item_type_the_person_may_not_choose_keeps_the_items_own(): void
    {
        // a kit edited by someone without the item kits grant: both radios disabled, nothing posted
        $post = $this->post();
        unset($post['item_type']);
        $r = Item_rules::parse_item($post, $this->context(['existing' => ['item_type' => 1, 'hsn_code' => ''], 'item_types' => []]));
        $this->assertSame(Item_rules::ITEM_KIT, $r['item']['item_type']);
        // a forged "kit" from someone without the grant
        $r = Item_rules::parse_item($this->post(['item_type' => '1']), $this->context(['item_types' => [0]]));
        $this->assertSame(Item_rules::ITEM, $r['item']['item_type']);
        $r = Item_rules::parse_item($this->post(['stock_type' => '1']), $this->context());
        $this->assertSame(Item_rules::HAS_NO_STOCK, $r['item']['stock_type']);
    }

    public function test_checkboxes_are_on_when_posted(): void
    {
        $r = Item_rules::parse_item($this->post(['allow_alt_description' => '1', 'is_serialized' => '1', 'is_deleted' => '1']), $this->context());
        // the alternate description is gone (owner, 2026-11-08): a posted one is not read, a new item has none; nor is a
        // Deleted box ("yung mga deleted na checkbox pa tanggal"): the list's Delete / Restore change it
        $this->assertSame([0, 1, 0], [$r['item']['allow_alt_description'], $r['item']['is_serialized'], $r['item']['deleted']]);
        // an item that had them keeps its stored marks (its old sales reprint their descriptions as they were; an
        // archived item stays archived when it is saved)
        $kept = Item_rules::parse_item($this->post([]), $this->context(['existing' => ['item_type' => 0, 'hsn_code' => '', 'allow_alt_description' => 1, 'deleted' => 1]]));
        $this->assertSame([1, 1], [$kept['item']['allow_alt_description'], $kept['item']['deleted']]);
    }

    public function test_item_taxes_in_the_base_system(): void
    {
        $post = $this->post(['tax_names' => ['VAT', 'Local'], 'tax_percents' => ['12', '']]);
        $r = Item_rules::parse_item($post, $this->context(['destination_tax' => false]));
        $this->assertSame([['name' => 'VAT', 'percent' => 12000]], $r['taxes'], 'a blank percent is no tax');
        $this->assertArrayNotHasKey('tax_category_id', $r['item']);
        $r = Item_rules::parse_item($this->post(['tax_names' => ['VAT'], 'tax_percents' => ['12.5x']]), $this->context(['destination_tax' => false]));
        $this->assertSame('items_tax_percent_number', $r['errors']['tax_percent_0']);
    }

    public function test_multiple_packs(): void
    {
        $r = Item_rules::parse_item($this->post(['qty_per_pack' => '12', 'pack_name' => 'Box of twelve', 'low_sell_item_id' => '1465']), $this->context(['multi_pack' => true]));
        $this->assertSame([12000, 'Box of t', 1465], [$r['item']['qty_per_pack'], $r['item']['pack_name'], $r['item']['low_sell_item_id']]);
    }

    /** @return array<string, array{int, string, int|null, int|null}> now, typed, change, new total (thousandths) */
    public static function adjustments(): array
    {
        return [
            'add five' => [10000, '5', 5000, 15000],
            'take two' => [10000, '-2', -2000, 8000],
            'below zero' => [-2000, '-1', -1000, -3000],
            'a fraction' => [1500, '-0.25', -250, 1250],
            'thousandths exactly (no float drift)' => [100, '0.2', 200, 300],
            'grouped thousands' => [0, '1,000', 1000000, 1000000],
            'plus sign' => [0, '+3', 3000, 3000],
            'zero' => [7000, '0', 0, 7000],
            'blank' => [7000, '', null, null],
            'four decimals' => [7000, '1.0001', null, null],
            'text' => [7000, 'five', null, null],
        ];
    }

    #[DataProvider('adjustments')]
    public function test_inventory_adjust_arithmetic_in_thousandths(int $now, string $typed, ?int $change, ?int $total): void
    {
        $result = Item_rules::adjust($now, $typed);
        $this->assertSame($change === null ? null : ['change' => $change, 'total' => $total], $result);
    }

    public function test_the_item_form_changes_only_moved_quantities_and_all_of_a_new_item(): void
    {
        $this->assertSame([1 => ['old' => 10000, 'new' => 12500, 'change' => 2500]], Item_rules::quantity_changes([1 => 10000, 2 => 0], [1 => 12500, 2 => 0], false));
        $this->assertSame([2 => ['old' => 0, 'new' => 3000, 'change' => 3000]], Item_rules::quantity_changes([1 => 10000], [1 => 10000, 2 => 3000], false), 'a location with no row yet counts as 0');
        $this->assertSame([1 => ['old' => 0, 'new' => 0, 'change' => 0], 2 => ['old' => 0, 'new' => 5000, 'change' => 5000]], Item_rules::quantity_changes([], [1 => 0, 2 => 5000], true), 'a new item gets a row at every location, even 0');
        $this->assertSame([], Item_rules::quantity_changes([1 => 5000], [1 => 5000], false));
    }

    public function test_deleting_resets_every_location_with_stock(): void
    {
        $this->assertSame([1 => -12000, 3 => -500, 4 => 2000], Item_rules::delete_resets([1 => 12000, 2 => 0, 3 => 500, 4 => -2000]));
    }

    public function test_notice_wording(): void
    {
        $srp = Item_rules::srp_notice(1465, 'Biogesic <500>', '₱6.50', '₱7.00');
        $this->assertSame('ITEM BIOGESIC <500> SRP UPDATE', $srp['title']);
        $this->assertSame('1465 | <b>BIOGESIC &lt;500&gt;</b> | Updated SRP from ₱6.50 to ₱7.00', $srp['message']);
        $inv = Item_rules::inventory_notice(1465, 'Biogesic', 10000, 5000, 15000, 'stock', 'Manual Edit of Quantity');
        $this->assertSame('ITEM BIOGESIC INVENTORY UPDATE', $inv['title']);
        $this->assertSame("1465 | <b>BIOGESIC</b> | Current quantity [10.000] | Update quantity [5] | New total quantity [15] on [stock]\n\nComments: Manual Edit of Quantity", $inv['message']);
        $dialog = Item_rules::inventory_notice(7, 'x', 1500, -250, 1250, null, 'counted');
        $this->assertSame("7 | <b>X</b> | Current quantity [1.500] | Update quantity [-0.25] | New total quantity [1.25]\n\nComments: counted", $dialog['message']);
    }

    /** @return array<string, array{int, int, int, bool, string}> */
    public static function inputAmounts(): array
    {
        return [
            'money' => [123450, 2, 2, true, '1,234.50'],
            'money, no grouping' => [123450, 2, 2, false, '1234.50'],
            'a shop with whole pesos keeps the centavos it has' => [375, 2, 0, false, '3.75'],
            'a shop with whole pesos, whole price' => [400, 2, 0, false, '4'],
            'quantity, no decimals' => [12000, 3, 0, false, '12'],
            'a fractional stock is not rounded for editing' => [1500, 3, 0, false, '1.5'],
            'thousandths' => [1, 3, 0, false, '0.001'],
            'negative' => [-2000, 3, 0, false, '-2'],
        ];
    }

    #[DataProvider('inputAmounts')]
    public function test_the_form_shows_amounts_exactly(int $value, int $scale, int $decimals, bool $grouping, string $text): void
    {
        $this->assertSame($text, Item_rules::input_amount($value, $scale, $decimals, $grouping));
    }

    public function test_tax_percent_and_plain_quantity(): void
    {
        $this->assertSame('12.00', Item_rules::tax_percent(12000, 2));
        $this->assertSame('12.13', Item_rules::tax_percent(12125, 2), 'half up');
        $this->assertSame('-2', Item_rules::plain_quantity(-2000));
        $this->assertSame('0', Item_rules::plain_quantity(0));
        $this->assertSame('0.001', Item_rules::plain_quantity(1));
    }

    public function test_picture_names_are_safe_and_unique(): void
    {
        $taken = ['biogesic.jpg' => true, 'biogesic1.jpg' => true];
        $exists = static fn (string $name): bool => isset($taken[$name]);
        $this->assertSame('biogesic2.jpg', Item_rules::picture_name('biogesic.JPG', 'jpg', $exists));
        $this->assertSame('passwd.png', Item_rules::picture_name('../../etc/passwd.png', 'png', $exists), 'no folders');
        $this->assertSame('shell_php.png', Item_rules::picture_name('shell.php.png', 'png', $exists), 'one extension, the real one');
        $this->assertSame('item.gif', Item_rules::picture_name('....gif', 'gif', $exists));
        $this->assertDoesNotMatchRegularExpression('/\.php/', Item_rules::picture_name('x.php', 'jpg', $exists));
    }
}
