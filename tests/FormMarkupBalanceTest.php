<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * The item and kit forms open and close every div, form and fieldset they have (the PM's review of #267: a stray
 * </div> left by removing "Kind of item" and "Kit item" closed the dialog's wrapper early, putting every field after
 * it outside #item_form_wrap / #item_kit_form_wrap). Counted in the view files, and in the kit form as it renders.
 */
require_once __DIR__ . '/../modules/item_kits/Item_kit_rules.php';
if (!defined('BASE_URL')) {
    define('BASE_URL', 'http://shop.test/demo/'); // the same as tests/BirFormsTest.php: whichever loads first sets it
}

final class FormMarkupBalanceTest extends TestCase
{
    private static function balanced(string $html, string $where): void
    {
        foreach (['div', 'form', 'fieldset'] as $tag) {
            TestCase::assertSame(preg_match_all('/<' . $tag . '\b/i', $html), preg_match_all('/<\/' . $tag . '>/i', $html), "$where: <$tag> opened and closed alike");
        }
    }

    public function test_the_item_and_kit_forms_are_balanced(): void
    {
        foreach (['modules/items/views/form.php', 'modules/item_kits/views/form.php'] as $view) {
            self::balanced((string) file_get_contents(dirname(__DIR__) . '/' . $view), $view);
        }
    }

    public function test_the_kit_form_renders_balanced(): void
    {
        Lang::use('en-US');
        foreach (['common', 'items', 'item_kits', 'rpos_catalogue'] as $file) {
            Lang::load($file);
        }
        $item_kit_id = 1;
        $values = ['item_kit_number' => 'KIT-1', 'name' => 'First Aid Kit', 'kit_item' => '', 'kit_item_id' => '0', 'kit_discount_type' => '0', 'kit_discount' => '',
            'price_option' => '0', 'print_option' => '0', 'description' => ''];
        $items = [['item_id' => 4, 'name' => 'Povidone-Iodine', 'kit_sequence' => '1', 'quantity' => '1']];
        $errors = [];
        ob_start();
        require dirname(__DIR__) . '/modules/item_kits/views/form.php';
        $html = (string) ob_get_clean();
        self::balanced($html, 'the kit form');
        $this->assertStringEndsWith('</div>', trim($html), 'the wrapper closes last');
    }
}
