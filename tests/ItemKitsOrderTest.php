<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * A kit's items in the order dragged (#254; owner: "yung item kit order gawen nalang drag and drop pati sa web
 * version"): the kit form draws each line's handle with its place (1, 2, 3…) and keeps the stored sequence in a hidden
 * item_kit_seq, so what is posted is what Item_kit_rules always read; the browser part moves the lines by pointer
 * (mouse, finger) and by ↑ / ↓ and renumbers them from the order shown (public/js/rpos-catalogue.js).
 */
require_once __DIR__ . '/../modules/item_kits/Item_kit_rules.php';
if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/BirFormsTest.php: whichever loads first sets it
}

final class ItemKitsOrderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Lang::use('en-US');
        foreach (['common', 'items', 'item_kits', 'rpos_catalogue'] as $file) {
            Lang::load($file);
        }
    }

    private function render(array $items): string
    {
        $item_kit_id = 1;
        $values = ['item_kit_number' => 'KIT-1', 'name' => 'First Aid Kit', 'kit_item' => '', 'kit_item_id' => '0', 'kit_discount_type' => '0', 'kit_discount' => '',
            'price_option' => '0', 'print_option' => '0', 'description' => ''];
        $errors = [];
        ob_start();
        require dirname(__DIR__) . '/modules/item_kits/views/form.php';

        return (string) ob_get_clean();
    }

    public function test_each_line_has_a_handle_with_its_place_and_keeps_its_sequence_hidden(): void
    {
        $html = $this->render([
            ['item_id' => 4, 'name' => 'Povidone-Iodine', 'kit_sequence' => '0', 'quantity' => '1'],
            ['item_id' => 7, 'name' => 'Gauze Pad', 'kit_sequence' => '3', 'quantity' => '2'],
            ['item_id' => 9, 'name' => 'Micropore Tape', 'kit_sequence' => '5', 'quantity' => '1'],
        ]);
        $this->assertSame(3, substr_count($html, 'data-rpos-kit-grip'));
        preg_match_all('/data-rpos-kit-pos aria-hidden="true">(\d+)</', $html, $m);
        $this->assertSame(['1', '2', '3'], $m[1], 'each line shows its place');
        $this->assertStringContainsString('<input type="hidden" id="item_seq_7" name="item_kit_seq[7]" value="3">', $html, 'the posted field, as stored');
        $this->assertStringContainsString('aria-label="Move Gauze Pad" aria-describedby="rpos_kit_drag_hint"', $html);
        $this->assertSame(0, preg_match('/name="item_kit_seq\[\d+\]"[^>]*inputmode/', $html), 'no sequence to type');
        $this->assertStringContainsString('id="rpos_kit_drag_hint">Drag a line by its handle', $html);
        $this->assertStringContainsString('aria-live="polite" data-rpos-kit-live', $html);
        $this->assertStringContainsString('data-moved-label="%1 is now number %2 of %3."', $html);

        // what it posts is read as before: the sequences, the quantities
        $parsed = Item_kit_rules::parse(['item_kit_number' => 'KIT-1', 'name' => 'First Aid Kit', 'kit_item_id' => '0', 'kit_discount_type' => '0', 'kit_discount' => '',
            'price_option' => '0', 'print_option' => '0', 'description' => '', 'item_kit_qty' => ['7' => '2', '4' => '1'], 'item_kit_seq' => ['7' => '1', '4' => '2']], [
            'existing' => null, 'existing_items' => [], 'item' => static fn (int $id): array => ['item_id' => $id, 'name' => 'Item ' . $id, 'item_type' => 0, 'stock_type' => 0, 'deleted' => 0],
            'number_taken' => static fn (string $n): bool => false, 'allow_duplicates' => false,
        ]);
        $this->assertSame([[7, 1], [4, 2]], array_map(static fn (array $i): array => [$i['item_id'], $i['kit_sequence']], $parsed['items']));
    }

    public function test_the_lines_move_by_pointer_and_keys_and_renumber_with_the_motion_rules(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/js/rpos-catalogue.js');
        foreach (["addEventListener('pointerdown'", 'setPointerCapture', "addEventListener('pointercancel', kitDrop)", "e.key !== 'ArrowUp' && e.key !== 'ArrowDown'",
            'function kitRenumber(table)', "row.style.transition = 'none';", "'(prefers-reduced-motion: reduce)'", "kitSlide(drag.row, dy, 300,"] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-item-kits.css');
        $this->assertStringContainsString('touch-action: none', $css, 'a finger on the handle drags the line, not the dialog');
        $this->assertStringContainsString('min-height: 44px', $css);
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include dirname(__DIR__) . '/language/' . $code . '/rpos_catalogue_lang.php';
            foreach (['rpos_catalogue_kit_drag_hint', 'rpos_catalogue_kit_move', 'rpos_catalogue_kit_moved'] as $key) {
                $this->assertNotSame('', $lang[$key] ?? '', "$code $key");
            }
        }
    }
}
