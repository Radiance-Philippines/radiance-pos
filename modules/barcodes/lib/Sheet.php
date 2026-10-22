<?php
namespace RposBarcodes;

require_once __DIR__ . '/Symbology.php';

/**
 * The barcode sheet's rules (RadOSPOS libraries/Barcode_lib.php: get_barcode_config, barcode_instance, barcode_seed,
 * display_barcode, manage_display_layout; CodeIgniter's character_limiter), with no database and no framework.
 */
final class Sheet
{
    /** Barcode_lib::get_barcode_config: the Settings > Barcode values the sheet reads */
    public const CONFIG_KEYS = [
        'company', 'barcode_content', 'barcode_type', 'barcode_font', 'barcode_font_size', 'barcode_height', 'barcode_width',
        'barcode_first_row', 'barcode_second_row', 'barcode_third_row', 'barcode_num_in_row', 'barcode_page_width',
        'barcode_page_cellspacing', 'barcode_generate_if_empty', 'barcode_formats',
    ];

    /** @param callable(string): string $get AppConfig::get */
    public static function config(callable $get): array
    {
        $config = [];
        foreach (self::CONFIG_KEYS as $key) {
            $config[$key] = $get($key);
        }

        return $config;
    }

    /** PHP's empty() on a stored value: null, '' and '0' are empty (OSPOS's test for "no item number") */
    public static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === '0' || $value === 0 || $value === false;
    }

    /** A setting as PHP reads it in an if (): '' and '0' are off */
    public static function on(mixed $value): bool
    {
        return !self::blank($value);
    }

    /**
     * Barcode_lib::barcode_instance + barcode_seed: the symbology that draws the item and what it encodes. The
     * configured type when the item number validates for it (or there is none and generate-if-empty is on), else Code 128
     * (also for a type it does not know); the item number unless the content is "id" or there is none; else the
     * generated number (generate-if-empty) or the item id.
     * @param array{item_id: int|string, item_number: ?string} $item
     * @return array{type: string, seed: ?string}
     */
    public static function instance(array $item, array $config): array
    {
        $type = in_array($config['barcode_type'] ?? '', Symbology::TYPES, true) ? (string) $config['barcode_type'] : 'Code128';
        $number = $item['item_number'] ?? null;
        $generate = self::on($config['barcode_generate_if_empty'] ?? '');
        $valid = (self::blank($number) && $generate) || Symbology::validate($type, $number === null ? null : (string) $number);
        if (!$valid) {
            $type = 'Code128';
        }
        if (($config['barcode_content'] ?? '') !== 'id' && !self::blank($number)) {
            $seed = (string) $number;
        } elseif ($generate) {
            $seed = Symbology::generate($type, (string) $item['item_id']);
        } else {
            $seed = (string) $item['item_id'];
        }

        return ['type' => $type, 'seed' => $seed];
    }

    /**
     * Items::generate_barcodes, generate-if-empty: the item number RadOSPOS writes for an item that has none
     * (Barcode_lib::barcode_instance(...)->getData()): Code 128 / Code 39 the item's id, EAN-13 "200" + the id padded
     * to 9 digits + its check digit, EAN-8 the id padded to 7 digits + its check digit. Null when nothing is written.
     */
    public static function generated_number(array $item, array $config): ?string
    {
        if (!self::blank($item['item_number'] ?? null) || !self::on($config['barcode_generate_if_empty'] ?? '')) {
            return null;
        }

        return self::instance($item, $config)['seed'];
    }

    /**
     * Barcode_lib::manage_display_layout: one text row of a label, cut to 40 characters (character_limiter)
     * @param array{name?: string, category?: ?string, cost_price?: mixed, unit_price?: mixed, item_id: int|string, item_number?: ?string} $item
     * @param callable(string): string $line Lang::line
     * @param callable(mixed): string $money to_currency
     * @return array{0: string, 1: bool} the text, and whether it was cut (an ellipsis follows it)
     */
    public static function layout(string $layout_type, array $item, array $config, callable $line, callable $money): array
    {
        $result = '';
        if ($layout_type === 'name') {
            $result = $line('items_name') . ' ' . ($item['name'] ?? '');
        } elseif ($layout_type === 'category' && isset($item['category'])) {
            $result = $line('items_category') . ' ' . $item['category'];
        } elseif ($layout_type === 'cost_price' && isset($item['cost_price'])) {
            $result = $line('items_cost_price') . ' ' . $money($item['cost_price']);
        } elseif ($layout_type === 'unit_price' && isset($item['unit_price'])) {
            $result = $line('items_unit_price') . ' ' . $money($item['unit_price']);
        } elseif ($layout_type === 'company_name') {
            $result = (string) ($config['company'] ?? '');
        } elseif ($layout_type === 'item_code') {
            $result = ($config['barcode_content'] ?? '') !== 'id' && isset($item['item_number']) ? (string) $item['item_number'] : (string) $item['item_id'];
        }

        return self::limit($result, 40);
    }

    /**
     * CodeIgniter's character_limiter($str, $n): under $n characters as it is; else white space folded and cut after
     * the word that reaches $n, with "…" when something was left out
     * @return array{0: string, 1: bool}
     */
    public static function limit(string $str, int $n): array
    {
        if (mb_strlen($str) < $n) {
            return [$str, false];
        }
        $str = (string) preg_replace('/ {2,}/', ' ', str_replace(["\r", "\n", "\t", "\v", "\f"], ' ', $str));
        if (mb_strlen($str) <= $n) {
            return [$str, false];
        }
        $out = '';
        foreach (explode(' ', trim($str)) as $val) {
            $out .= $val . ' ';
            if (mb_strlen($out) >= $n) {
                $out = trim($out);

                return [$out, mb_strlen($out) !== mb_strlen($str)];
            }
        }

        return ['', false]; // character_limiter returns nothing here (it cannot happen with a 40-character limit)
    }

    /** barcode_sheet.php: body class "font_" + the font file's name without ".ttf" ("0", none, gives "font_") */
    public static function font_class(string $font): string
    {
        return 'font_' . substr($font, 0, -4);
    }

    /**
     * One label (Barcode_lib::display_barcode): its three text rows and its barcode, or why the barcode cannot be drawn
     * @return array{rows: list<array{0: string, 1: bool}>, drawing: ?Drawing, seed: ?string, error: ?array{value: string, type: string}}
     */
    public static function label(array $item, array $config, callable $line, callable $money): array
    {
        $rows = [];
        foreach (['barcode_first_row', 'barcode_second_row', 'barcode_third_row'] as $row) {
            $rows[] = self::layout((string) ($config[$row] ?? ''), $item, $config, $line, $money);
        }
        ['type' => $type, 'seed' => $seed] = self::instance($item, $config);
        $drawing = null;
        $error = null;
        try {
            if ($seed === null || $seed === '') {
                throw new Unencodable($type, (string) $seed);
            }
            $drawing = Symbology::draw($type, $seed, (int) ($config['barcode_width'] ?? 250), (int) ($config['barcode_height'] ?? 50));
        } catch (Unencodable $e) {
            $error = ['value' => $e->value, 'type' => $e->type];
        }

        return ['rows' => $rows, 'drawing' => $drawing, 'seed' => $seed, 'error' => $error];
    }
}
