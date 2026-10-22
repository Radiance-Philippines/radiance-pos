<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

final class LangTest extends TestCase
{
    protected function setUp(): void
    {
        Lang::use('en-US');
        Lang::load('giftcards');
        Lang::load('rpos_items');
    }

    public function test_ospos_numbered_placeholders(): void
    {
        $this->assertSame('Gift Card 123 remaining value is ₱5.00!', Lang::line('giftcards_remaining_balance', '123', '₱5.00'));
        $this->assertSame('Gift Card %1 remaining value is %2!', Lang::line('giftcards_remaining_balance'));
    }

    public function test_printf_numbered_placeholders_stay_printf(): void
    {
        $ref = new ReflectionProperty(Lang::class, 'lines');
        $lines = $ref->getValue();
        $lines['t_positional'] = '%1$s must be a number from %2$s to %3$s.';
        $ref->setValue(null, $lines);
        $this->assertSame('Barcode Width must be a number from 60 to 350.', Lang::line('t_positional', 'Barcode Width', '60', '350'));
    }

    public function test_printf_placeholders_and_a_line_that_does_not_fit(): void
    {
        $this->assertStringContainsString('800', Lang::line('rpos_items_image_dimensions', '800', '680'));
        $this->assertSame('no_such_key', Lang::line('no_such_key', 'x'));
    }
}
