<?php
use Radiance\Pos\Num;

/**
 * The rules of RadOSPOS's Item Kits screen (controllers/Item_kits.php, models/Item_kit.php, Item_kit_items.php,
 * views/item_kits/*), as plain PHP (no framework, no connection) so they are unit-tested: what the kit form saves, what
 * it refuses, the list's wholesale and retail totals (Item_kits::_add_totals_to_item_kit). Amounts are whole numbers:
 * the discount in centavos, quantities in thousandths (core/schema_map.php).
 *
 * Fixed on purpose (DECISIONS.md "fixed outright"): every check runs on the server. OSPOS checked only the name and
 * the kit number in the browser and posted the rest to MySQL as typed, so a blank or non-number discount, quantity
 * or sequence failed the save ("Item Kit add or update failed"), and extra decimals were rounded by MySQL; here each
 * is named, and more decimals than the column holds are refused, never rounded. The kit number is also checked on
 * the server. A Kit Item cleared on the form saves the kit with none (OSPOS posted '' and MySQL refused it, so a kit
 * item could never be removed). Components must be standard or amount-entry items that are not deleted (what the
 * form offers), and the Kit Item a kit-type item; an item a kit already holds stays allowed.
 */
final class Item_kit_rules
{
    /** constants.php */
    public const PERCENT = 0;
    public const FIXED = 1;
    public const PRICE_ALL = 0;
    public const PRICE_KIT = 1;
    public const PRICE_KIT_ITEMS = 2;
    public const PRINT_ALL = 0;
    public const PRINT_PRICED = 1;
    public const PRINT_KIT = 2;
    public const HAS_STOCK = 0;
    public const ITEM = 0;
    public const ITEM_KIT = 1;
    public const ITEM_AMOUNT_ENTRY = 2;

    /** varchar(255) */
    public const TEXT_MAX = 255;

    /**
     * The posted kit form (Item_kits::save)
     * @param array{
     *   existing: array<string, mixed>|null, existing_items: array<int, true>, item: callable(int): ?array,
     *   number_taken: callable(string): bool, allow_duplicates: bool
     * } $context existing: the kit's row (null = new); existing_items: the items it holds now; item: an item's row
     * @return array{kit: array<string, mixed>, items: list<array{item_id: int, quantity: int, kit_sequence: int}>, errors: array<string, array{key: string, args: list<string>}>}
     */
    public static function parse(array $post, array $context): array
    {
        $errors = [];
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? $post[$key] : '';
        $existing = $context['existing'];

        $name = $text('name');
        if (trim($name) === '') {
            $errors['name'] = self::error('items_name_required');
        } elseif (mb_strlen($name) > self::TEXT_MAX) {
            $errors['name'] = self::error('rpos_catalogue_too_long', 'lang:item_kits_name', 'text:' . self::TEXT_MAX);
        }

        $number = $text('item_kit_number');
        if (mb_strlen($number) > self::TEXT_MAX) {
            $errors['item_kit_number'] = self::error('rpos_catalogue_too_long', 'lang:item_kits_item_kit_number', 'text:' . self::TEXT_MAX);
        } elseif (trim($number) !== '' && !$context['allow_duplicates'] && ($context['number_taken'])($number)) {
            // Item_kits::check_item_number (Item_kit::item_number_exists), now also on the server
            $errors['item_kit_number'] = self::error('item_kits_item_kit_number_duplicate');
        }

        // the Kit Item: none (0), the kit's own, or an item of type kit that is not deleted (items/suggest_kits)
        $kit_item = trim($text('kit_item_id'));
        $kit_item_id = 0;
        if ($kit_item !== '' && $kit_item !== '0') {
            $row = ctype_digit($kit_item) ? ($context['item'])((int) $kit_item) : null;
            $own = $existing !== null && (int) $existing['item_id'] === (int) $kit_item;
            if ($row === null || (!$own && ((int) $row['deleted'] !== 0 || (int) $row['item_type'] !== self::ITEM_KIT))) {
                $errors['item_name'] = self::error('rpos_catalogue_kit_item_invalid');
            } else {
                $kit_item_id = (int) $kit_item;
            }
        }

        // Item_kits::save: no type posted is a percent discount
        $type = $post['kit_discount_type'] ?? null;
        if ($type === null || $type === '') {
            $type = (string) self::PERCENT;
        }
        if (!in_array($type, ['0', '1'], true)) {
            $errors['kit_discount_type'] = self::error('rpos_catalogue_choose', 'lang:item_kits_discount_type');
            $type = '0';
        }
        $discount = self::decimal($text('kit_discount'), 2, 13);
        if ($discount === null) {
            $errors['kit_discount'] = self::error('rpos_catalogue_kit_discount_number');
        }
        $price_option = $text('price_option');
        if (!in_array($price_option, ['0', '1', '2'], true)) {
            $errors['price_option'] = self::error('rpos_catalogue_choose', 'lang:item_kits_price_option');
        }
        $print_option = $text('print_option');
        if (!in_array($print_option, ['0', '1', '2'], true)) {
            $errors['print_option'] = self::error('rpos_catalogue_choose', 'lang:item_kits_print_option');
        }
        $description = $text('description');
        if (mb_strlen($description) > self::TEXT_MAX) {
            $errors['description'] = self::error('rpos_catalogue_too_long', 'lang:item_kits_description', 'text:' . self::TEXT_MAX);
        }

        // item_kit_qty[item_id] => quantity, item_kit_seq[item_id] => sequence, in the order the table shows them
        $items = [];
        $quantities = is_array($post['item_kit_qty'] ?? null) ? $post['item_kit_qty'] : [];
        $sequences = is_array($post['item_kit_seq'] ?? null) ? $post['item_kit_seq'] : [];
        foreach ($quantities as $item_id => $quantity_text) {
            if (!is_int($item_id) && !ctype_digit((string) $item_id)) {
                continue;
            }
            $item_id = (int) $item_id;
            $row = ($context['item'])($item_id);
            $label = $row !== null ? (string) $row['name'] : (string) $item_id;
            $held = isset($context['existing_items'][$item_id]);
            if ($row === null || (!$held && ((int) $row['deleted'] !== 0 || !in_array((int) $row['item_type'], [self::ITEM, self::ITEM_AMOUNT_ENTRY], true)))) {
                $errors['item_qty_' . $item_id] = self::error('rpos_catalogue_kit_component_invalid', 'text:' . $label);
                continue;
            }
            $quantity = self::decimal(is_string($quantity_text) ? $quantity_text : '', 3, 12);
            if ($quantity === null) {
                $errors['item_qty_' . $item_id] = self::error('rpos_catalogue_kit_quantity_number', 'text:' . $label);
            }
            $sequence_text = is_string($sequences[$item_id] ?? null) ? trim($sequences[$item_id]) : '';
            if (!preg_match('/^[+-]?[0-9]{1,9}$/', $sequence_text)) {
                $errors['item_seq_' . $item_id] = self::error('rpos_catalogue_kit_sequence_number', 'text:' . $label);
            }
            $items[] = ['item_id' => $item_id, 'quantity' => (int) $quantity, 'kit_sequence' => (int) $sequence_text];
        }

        return [
            'kit' => [
                'name' => $name,
                'item_kit_number' => $number,
                'item_id' => $kit_item_id,
                'kit_discount' => (int) $discount,
                'kit_discount_type' => (int) $type,
                'price_option' => (int) $price_option,
                'print_option' => (int) $print_option,
                'description' => $description,
            ],
            'items' => $items,
            'errors' => $errors,
        ];
    }

    /**
     * A number as MySQL took it from the posted text (no thousands separators, no locale), at most $scale decimals and
     * $whole whole digits, as a scaled integer; null when blank or not such a number
     */
    public static function decimal(string $text, int $scale, int $whole): ?int
    {
        $text = trim($text);
        if (!preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        if (strlen(rtrim($m[3] ?? '', '0')) > $scale || strlen(ltrim($m[2], '0')) > $whole) {
            return null;
        }

        return \Radiance\Money::parse($text, $scale);
    }

    /**
     * A stored amount as the form shows it (to_quantity_decimals): the shop's decimals, but never fewer than the value
     * has (OSPOS showed a quantity of 1.5 as "2" with no quantity decimals, so saving the form changed the kit)
     */
    public static function input_amount(int $value, int $scale, int $decimals): string
    {
        $decimals = max(0, min($scale, $decimals));
        while ($decimals < $scale && $value % (10 ** ($scale - $decimals)) !== 0) {
            $decimals++;
        }

        return \Radiance\Money::to_decimal(\Radiance\Money::rescale($value, $scale, $decimals), $decimals);
    }

    /**
     * Item_kits::_add_totals_to_item_kit(), with OSPOS's own arithmetic (PHP floats at 14 digits, bcmath at the shop's
     * working scale, round() half up): the wholesale total is every component's cost x quantity; the retail total is
     * the kit item's own price plus the components the price option counts (all of them; or, with "Kit and Stock",
     * the stocked ones), less the kit discount.
     * @param array{unit_price: int}|null $kit_item the kit's Kit Item (null: none)
     * @param list<array{cost_price: int, unit_price: int, quantity: int, stock_type: int}> $components
     * @param array{kit_discount: int, kit_discount_type: int, price_option: int} $kit
     * @return array{cost: Num, unit: Num}
     */
    public static function totals(?array $kit_item, array $components, array $kit, int $currency_decimals, int $scale): array
    {
        $cost = Num::zero();
        $unit = Num::scaled($kit_item !== null ? (int) $kit_item['unit_price'] : 0, 2)->float14();
        foreach ($components as $component) {
            $quantity = Num::scaled((int) $component['quantity'], 3);
            $cost = $cost->add(Num::scaled((int) $component['cost_price'], 2)->mul($quantity));
            if ((int) $kit['price_option'] === self::PRICE_ALL || ((int) $kit['price_option'] === self::PRICE_KIT_ITEMS && (int) $component['stock_type'] === self::HAS_STOCK)) {
                $unit = $unit->add(Num::scaled((int) $component['unit_price'], 2)->mul($quantity));
            }
        }
        $discount = Num::scaled((int) $kit['kit_discount'], 2);
        $off = (int) $kit['kit_discount_type'] === self::PERCENT ? Num::bc_mul($unit, Num::bc_div($discount, 100, $scale), $scale) : $discount;

        return ['cost' => $cost, 'unit' => $unit->sub($off->round($currency_decimals))];
    }

    /**
     * An error in words: its language key filled with its arguments, each "lang:<key>" (a label, in the person's
     * language) or "text:<value>" (a name)
     * @param array{key: string, args: list<string>} $error
     */
    public static function message(array $error): string
    {
        $line = \Radiance\Lang::line($error['key']);
        $args = [];
        foreach ($error['args'] as $i => $arg) {
            $args[] = str_starts_with($arg, 'lang:') ? self::label(substr($arg, 5), !str_starts_with($line, '%' . ($i + 1))) : (string) substr($arg, 5);
        }

        return \Radiance\Lang::line($error['key'], ...$args);
    }

    /** A label for a sentence: inside one it starts small, unless it is in title case or in capitals */
    private static function label(string $key, bool $inside): string
    {
        $label = \Radiance\Lang::line($key);
        if ($inside && preg_match('/^\p{Lu}\p{Ll}/u', $label) && !preg_match('/^\S+\s+\p{Lu}/u', $label)) {
            $label = mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
        }

        return $label;
    }

    /** @return array{key: string, args: list<string>} */
    private static function error(string $key, string ...$args): array
    {
        return ['key' => $key, 'args' => $args];
    }
}
