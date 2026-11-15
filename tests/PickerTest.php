<?php
use PHPUnit\Framework\TestCase;
use Radiance\Picker;

/**
 * The register pickers (core/Picker.php): the markup bootstrap-select 1.13.18 makes of the register's
 * "selectpicker show-menu-arrow" selects, so its CSS and the Radiance rules draw it the same, with the select kept
 * inside to carry the value the register's forms post.
 */
final class PickerTest extends TestCase
{
    private function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($doc);
    }

    public function test_the_plugins_markup_with_the_select_inside(): void
    {
        $x = $this->dom(Picker::select('mode', 'return', ['receive' => 'Receive', 'return' => 'Return'], ['id' => 'rpos-mode']));
        $wrapper = $x->query('//div[@data-rpos-picker]')->item(0);
        $this->assertSame('dropdown bootstrap-select show-menu-arrow bs3 fit-width', $wrapper->getAttribute('class'));

        $select = $x->query('//div[@data-rpos-picker]/select')->item(0);
        $this->assertSame('mode', $select->getAttribute('name'));
        $this->assertSame('rpos-mode', $select->getAttribute('id'));
        $this->assertSame('selectpicker show-menu-arrow', $select->getAttribute('class'));
        $this->assertSame('return', $x->query('//select/option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame(2, $x->query('//select/option')->length);

        $button = $x->query('//div[@data-rpos-picker]/button')->item(0);
        $this->assertSame('btn dropdown-toggle btn-default btn-sm', $button->getAttribute('class'));
        $this->assertSame('Return', $button->getAttribute('title'));
        $this->assertSame('false', $button->getAttribute('aria-expanded'));
        $this->assertSame('Return', trim($x->query('//div[@class="filter-option-inner-inner"]')->item(0)->textContent));
        $this->assertSame(1, $x->query('//button/span[@class="bs-caret"]/span[@class="caret"]')->length);

        // the menu: one li per option, the chosen one "selected active"
        $items = $x->query('//div[@class="dropdown-menu open"]/div[@class="inner open"]/ul[contains(@class, "dropdown-menu inner")]/li');
        $this->assertSame(2, $items->length);
        $this->assertSame('', $items->item(0)->getAttribute('class'));
        $this->assertSame('selected active', $items->item(1)->getAttribute('class'));
        $a = $x->query('a', $items->item(1))->item(0);
        $this->assertSame('dropdown-item active selected', $a->getAttribute('class'));
        $this->assertSame('return', $a->getAttribute('data-value'));
        $this->assertSame('true', $a->getAttribute('aria-selected'));
        $this->assertSame('Return', $x->query('span[@class="text"]', $a)->item(0)->textContent);
    }

    public function test_auto_width_disabled_and_a_value_the_list_does_not_have(): void
    {
        $x = $this->dom(Picker::select('payment_type', 'Gone', ['Cash' => 'Cash', 'GCash' => 'GCash'], ['id' => 'payment_types', 'width' => 'auto', 'disabled' => true]));
        $wrapper = $x->query('//div[@data-rpos-picker]')->item(0);
        $this->assertSame('dropdown bootstrap-select show-menu-arrow bs3 disabled', $wrapper->getAttribute('class'));
        $this->assertTrue($x->query('//select')->item(0)->hasAttribute('disabled'));
        $this->assertSame('auto', $x->query('//select')->item(0)->getAttribute('data-width'));
        $button = $x->query('//button')->item(0);
        $this->assertStringContainsString('disabled', $button->getAttribute('class'));
        $this->assertSame('-1', $button->getAttribute('tabindex'));
        // data-width="auto": the plugin lets the menu be as narrow as its options
        $this->assertSame('min-width: 0px;', $x->query('//div[@class="dropdown-menu open"]')->item(0)->getAttribute('style'));
        // a select shows its first option when the chosen value is not offered
        $this->assertSame('Cash', $button->getAttribute('title'));
        $this->assertSame('Cash', $x->query('//select/option[@selected]')->item(0)->getAttribute('value'));
    }

    public function test_a_css_width_and_a_place_in_the_tab_order(): void
    {
        // #350: the return's reason, as wide as the boxes around it and in the register's numbered Tab order
        $x = $this->dom(Picker::select('return_reason', '', ['' => 'Choose a reason', 'other' => 'Other'], ['id' => 'rpos-return-reason', 'width' => '100%', 'tabindex' => 7]));
        $wrapper = $x->query('//div[@data-rpos-picker]')->item(0);
        $this->assertSame('dropdown bootstrap-select show-menu-arrow bs3', $wrapper->getAttribute('class'), 'neither fit-width nor auto');
        $this->assertSame('width: 100%;', $wrapper->getAttribute('style'));
        $this->assertSame('100%', $x->query('//select')->item(0)->getAttribute('data-width'));
        $this->assertSame('-1', $x->query('//select')->item(0)->getAttribute('tabindex'), 'the select stays out of the Tab order');
        $this->assertSame('7', $x->query('//button')->item(0)->getAttribute('tabindex'));
        $this->assertSame('', $x->query('//div[@class="dropdown-menu open"]')->item(0)->getAttribute('style'));
        // a disabled picker is never in the Tab order; and without the option the button keeps its natural place
        $this->assertSame('-1', $this->dom(Picker::select('r', '', ['' => 'A'], ['tabindex' => 7, 'disabled' => true]))->query('//button')->item(0)->getAttribute('tabindex'));
        $this->assertFalse($this->dom(Picker::select('r', '', ['' => 'A']))->query('//button')->item(0)->hasAttribute('tabindex'));
        $this->assertFalse($this->dom(Picker::select('r', '', ['' => 'A'], ['width' => 'auto']))->query('//div[@data-rpos-picker]')->item(0)->hasAttribute('style'));
    }

    public function test_numeric_keys_and_escaping(): void
    {
        $html = Picker::select('stock_location', '2', [1 => 'Main <Store>', 2 => 'Branch "B" & Co'], ['id' => 'rpos-location']);
        $this->assertStringNotContainsString('<Store>', $html);
        $x = $this->dom($html);
        $this->assertSame('2', $x->query('//select/option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame('Branch "B" & Co', $x->query('//button')->item(0)->getAttribute('title'));
        $this->assertSame('Main <Store>', $x->query('//li/a/span[@class="text"]')->item(0)->textContent);
    }
}
