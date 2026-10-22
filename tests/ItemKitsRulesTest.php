<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;

/*
 * modules/item_kits Item_kit_rules: what the kit form saves and refuses, and the list's wholesale / retail totals
 * worked out with OSPOS's own arithmetic (Item_kits::_add_totals_to_item_kit).
 */
require_once __DIR__ . '/../modules/item_kits/Item_kit_rules.php';

final class ItemKitsRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'items', 'item_kits', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    /** items by id: 1, 2 standard; 3 a kit-type item; 5 a deleted standard item; 6 a deleted kit item; 7 amount entry */
    private static function context(?array $existing = null, array $held = [], array $taken = []): array
    {
        $items = [
            1 => ['item_id' => 1, 'name' => 'Biogesic', 'item_type' => 0, 'deleted' => 0],
            2 => ['item_id' => 2, 'name' => 'Neozep', 'item_type' => 0, 'deleted' => 0],
            3 => ['item_id' => 3, 'name' => 'Flu Care Kit', 'item_type' => 1, 'deleted' => 0],
            5 => ['item_id' => 5, 'name' => 'Old', 'item_type' => 0, 'deleted' => 1],
            6 => ['item_id' => 6, 'name' => 'Old kit', 'item_type' => 1, 'deleted' => 1],
            7 => ['item_id' => 7, 'name' => 'Rice (per peso)', 'item_type' => 2, 'deleted' => 0],
        ];

        return [
            'existing' => $existing,
            'existing_items' => $held,
            'item' => static fn (int $id): ?array => $items[$id] ?? null,
            'number_taken' => static fn (string $n): bool => in_array(strtolower(rtrim($n)), $taken, true),
            'allow_duplicates' => false,
        ];
    }

    private static function post(array $over = []): array
    {
        return $over + [
            'item_kit_number' => 'KIT-FLU', 'name' => 'Flu Care Kit', 'kit_item_id' => '3', 'kit_discount_type' => '0', 'kit_discount' => '10',
            'price_option' => '0', 'print_option' => '1', 'description' => 'Cold season',
            'item_kit_qty' => ['1' => '2', '2' => '1.5'], 'item_kit_seq' => ['1' => '0', '2' => '1'],
        ];
    }

    public function test_the_form_is_saved_as_ospos_saves_it(): void
    {
        $result = Item_kit_rules::parse(self::post(), self::context());
        $this->assertSame([], $result['errors']);
        $this->assertSame([
            'name' => 'Flu Care Kit', 'item_kit_number' => 'KIT-FLU', 'item_id' => 3, 'kit_discount' => 1000, 'kit_discount_type' => 0,
            'price_option' => 0, 'print_option' => 1, 'description' => 'Cold season',
        ], $result['kit']);
        $this->assertSame([['item_id' => 1, 'quantity' => 2000, 'kit_sequence' => 0], ['item_id' => 2, 'quantity' => 1500, 'kit_sequence' => 1]], $result['items']);
    }

    public function test_no_discount_type_posted_is_a_percent_and_no_kit_item_is_none(): void
    {
        $post = self::post(['kit_item_id' => '']);
        unset($post['kit_discount_type']);
        $result = Item_kit_rules::parse($post, self::context());
        $this->assertSame([], $result['errors']);
        $this->assertSame(0, $result['kit']['kit_discount_type']);
        // OSPOS posted '' when "Kit Item" was cleared and MySQL refused it: the kit item can be removed now
        $this->assertSame(0, $result['kit']['item_id']);
        // no items posted: a kit with none (Item_kit_items::save deleted them all)
        unset($post['item_kit_qty'], $post['item_kit_seq']);
        $this->assertSame([], Item_kit_rules::parse($post, self::context())['items']);
    }

    public function test_every_field_is_checked_on_the_server(): void
    {
        $result = Item_kit_rules::parse(self::post([
            'name' => '  ', 'item_kit_number' => 'kit-flu ', 'kit_item_id' => '1', 'kit_discount_type' => '2', 'kit_discount' => '',
            'price_option' => '3', 'print_option' => '', 'description' => str_repeat('d', 256),
            'item_kit_qty' => ['1' => '1.2345', '3' => '1', '5' => '1', '9' => '1', '7' => 'x'], 'item_kit_seq' => ['1' => '1.5', '7' => '0'],
        ]), self::context(null, [], ['kit-flu']));
        $this->assertSame([
            'name', 'item_kit_number', 'item_name', 'kit_discount_type', 'kit_discount', 'price_option', 'print_option', 'description',
            'item_qty_1', 'item_seq_1', 'item_qty_3', 'item_qty_5', 'item_qty_9', 'item_qty_7',
        ], array_keys($result['errors']));
        $this->assertSame('Item Name is a required field.', Item_kit_rules::message($result['errors']['name']));
        $this->assertSame('Item Kit Number is already present in the database.', Item_kit_rules::message($result['errors']['item_kit_number']));
        $this->assertSame('Flu Care Kit cannot be part of an item kit.', Item_kit_rules::message($result['errors']['item_qty_3']));
        $this->assertSame('The quantity of Biogesic must be a number with at most 3 decimals.', Item_kit_rules::message($result['errors']['item_qty_1']));
        $this->assertSame('Item Kit Description is too long (255 characters at most).', Item_kit_rules::message($result['errors']['description']));
    }

    public function test_the_discount_is_read_as_mysql_read_the_posted_text(): void
    {
        foreach (['10' => 1000, '10.5' => 1050, '10.' => 1000, '.5' => 50, '-2' => -200, ' 7 ' => 700, '0' => 0] as $text => $centavos) {
            $this->assertSame($centavos, Item_kit_rules::decimal((string) $text, 2, 13), "'$text'");
        }
        // blank, separators and exponents were refused by MySQL, extra decimals rounded: all refused here
        foreach (['', 'abc', '1,000', '1e1', '10.555', '12345678901234'] as $text) {
            $this->assertNull(Item_kit_rules::decimal($text, 2, 13), "'$text'");
        }
    }

    public function test_items_the_kit_already_holds_stay_allowed(): void
    {
        $existing = ['item_kit_id' => 1, 'item_id' => 6];
        $result = Item_kit_rules::parse(self::post(['kit_item_id' => '6', 'item_kit_qty' => ['5' => '1', '7' => '2'], 'item_kit_seq' => ['5' => '0', '7' => '1']]), self::context($existing, [5 => true]));
        $this->assertSame([], $result['errors'], 'a deleted kit item it has, a deleted item it holds, an amount-entry item');
        $this->assertSame(6, $result['kit']['item_id']);
    }

    public function test_a_quantity_is_shown_with_all_its_decimals(): void
    {
        $this->assertSame('2', Item_kit_rules::input_amount(2000, 3, 0));
        $this->assertSame('1.5', Item_kit_rules::input_amount(1500, 3, 0));
        $this->assertSame('1.50', Item_kit_rules::input_amount(1500, 3, 2));
        $this->assertSame('0.125', Item_kit_rules::input_amount(125, 3, 2));
    }

    public function test_the_list_totals_follow_the_price_option(): void
    {
        $kit_item = ['unit_price' => 2000];
        $components = [
            ['cost_price' => 11900, 'unit_price' => 13500, 'quantity' => 1000, 'stock_type' => 0],
            ['cost_price' => 850, 'unit_price' => 1100, 'quantity' => 2000, 'stock_type' => 1],
        ];
        $text = static fn (array $t): array => [$t['cost']->text(2), $t['unit']->text(2)];
        // Kit and Components: kit item 20 + 135 + 22 = 177, less 10% (17.70) = 159.30; wholesale 119 + 17 = 136
        $this->assertSame(['136.00', '159.30'], $text(Item_kit_rules::totals($kit_item, $components, ['kit_discount' => 1000, 'kit_discount_type' => 0, 'price_option' => 0], 2, 4)));
        // Kit Only: the kit item's price alone, less a fixed 5.00
        $this->assertSame(['136.00', '15.00'], $text(Item_kit_rules::totals($kit_item, $components, ['kit_discount' => 500, 'kit_discount_type' => 1, 'price_option' => 1], 2, 4)));
        // Kit and Stock: the stocked component only (155), less 12.5% = 19.375 -> 19.38 (round half up)
        $this->assertSame(['136.00', '135.62'], $text(Item_kit_rules::totals($kit_item, $components, ['kit_discount' => 1250, 'kit_discount_type' => 0, 'price_option' => 2], 2, 4)));
        // no Kit Item (OSPOS read an empty item: 0)
        $this->assertSame(['136.00', '157.00'], $text(Item_kit_rules::totals(null, $components, ['kit_discount' => 0, 'kit_discount_type' => 0, 'price_option' => 0], 2, 4)));
    }
}
