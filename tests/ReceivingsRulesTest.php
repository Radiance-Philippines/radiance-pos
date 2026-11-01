<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;

/*
 * modules/receivings' plain rules: the notices a saved receiving posts (Receiving save(), byte
 * for byte where nothing is escaped), the ship-pack choices, the cart's boxes, the Edit dialog's date.
 */
require_once __DIR__ . '/../modules/receivings/Receivings_rules.php';

final class ReceivingsRulesTest extends TestCase
{
    private static function line(int $item_id, string $name, string $received, string $srp_before, string $srp, bool $changed, int $location = 1): array
    {
        return ['item_id' => $item_id, 'location' => $location, 'name' => $name, 'received' => Num::of($received), 'srp_before' => Num::of($srp_before),
            'srp' => Num::of($srp), 'cost_before' => Num::zero(), 'cost' => Num::zero(), 'prices_changed' => $changed];
    }

    private static function peso(Num $n): string
    {
        return '₱' . $n->round(2)->text(2);
    }

    public function test_a_receiving_posts_one_notice_per_location_then_the_srp_notice(): void
    {
        $saved = [
            self::line(2758, 'NATURES SPRING- 1L', '20', '15', '15', false),
            self::line(3057, 'WILKINS 1.5 ML', '6', '45', '47', true),
            // a cost-only change is in no notice (the price branch writes a line only when the SRP changed)
            self::line(1474, 'ADVIL', '10', '11', '11', true),
        ];
        $notices = Receivings_rules::notices($saved, 364, 'https://pos.radianceph.com/pgt/receivings/receipt/364', self::peso(...), [1 => 'stock']);
        $this->assertCount(2, $notices);
        $this->assertSame([
            'stock_location' => 1,
            'title' => '<a href="https://pos.radianceph.com/pgt/receivings/receipt/364" target="_blank" rel="noopener noreferrer" data-receiving-id="364">RECV 364 INVENTORY UPDATES</a>',
            'message' => "2758 | <b>NATURES SPRING- 1L</b> | Received quantity [20] on [stock]\n\n3057 | <b>WILKINS 1.5 ML</b> | Updated SRP from ₱45.00 to ₱47.00 | Received quantity [6] on [stock]\n",
            'acknowledgeable' => 1,
            'acknowledgement_type' => 'RECEIVING',
        ], $notices[0], 'the text of notice 960 on the pgt copy, with its line breaks');
        $this->assertSame([-1, 'RECV 364 SRP UPDATES', "3057 | <b>WILKINS 1.5 ML</b> | Updated SRP from ₱45.00 to ₱47.00\n", 0, 'NONE'],
            [$notices[1]['stock_location'], strip_tags($notices[1]['title']), $notices[1]['message'], $notices[1]['acknowledgeable'], $notices[1]['acknowledgement_type']]);
    }

    public function test_a_requisition_notices_each_location_in_the_order_its_lines_reach_it(): void
    {
        $saved = [self::line(5, 'A', '5', '1', '1', false, 2), self::line(5, 'A', '-5', '1', '1', false, 1)];
        $notices = Receivings_rules::notices($saved, 9, 'u', self::peso(...), [1 => 'stock', 2 => 'branch']);
        $this->assertSame([2, 1], array_column($notices, 'stock_location'));
        $this->assertSame("5 | <b>A</b> | Received quantity [-5] on [stock]\n", $notices[1]['message']);
        $this->assertSame([], Receivings_rules::notices([self::line(5, 'A', '1', '1', '1', true)], 9, 'u', self::peso(...), []), 'only a cost change: no notice at all');
    }

    public function test_names_are_escaped_in_the_notice(): void
    {
        $notices = Receivings_rules::notices([self::line(1, 'B&B <i>', '1', '1', '1', false)], 2, 'x"y', self::peso(...), [1 => 'R&D']);
        $this->assertSame("1 | <b>B&amp;B &lt;i&gt;</b> | Received quantity [1] on [R&amp;D]\n", $notices[0]['message']);
        $this->assertStringContainsString('href="x&quot;y"', $notices[0]['title']);
    }

    public function test_the_received_quantity_prints_as_a_php_float(): void
    {
        $this->assertSame('20', Receivings_rules::received_text(Num::of('20.000')));
        $this->assertSame('15', Receivings_rules::received_text(Num::of('1.5')->mul(Num::of('10'))));
        $this->assertSame('-3', Receivings_rules::received_text(Num::of('-3')));
        $this->assertSame('2.5', Receivings_rules::received_text(Num::of('2.500')));
    }

    public function test_pack_choices(): void
    {
        $q = static fn (Num $n): string => $n->text();
        $this->assertSame(['12' => 'x12', '1' => 'x1'], Receivings_rules::pack_choices(Num::of('12'), Num::of('12'), $q));
        $this->assertSame(['1' => 'x1'], Receivings_rules::pack_choices(Num::of('1'), Num::of('1'), $q));
        $this->assertSame(['1' => 'x1'], Receivings_rules::pack_choices(Num::zero(), Num::of('1'), $q), 'a pack of 0 is x1');
        $this->assertSame(['5' => 'x5', '12' => 'x12', '1' => 'x1'], Receivings_rules::pack_choices(Num::of('12'), Num::of('5'), $q), 'the line keeps its own pack');
        $this->assertSame(['2.5' => 'x2.5', '1' => 'x1'], Receivings_rules::pack_choices(Num::of('2.5'), Num::of('1'), $q), 'the value is the pack itself, not as shown');
    }

    public function test_a_box_never_shows_fewer_decimals_than_its_value(): void
    {
        $this->assertSame('1.5', Receivings_rules::input_amount(Num::of('1.5'), 0, true), 'never shown as "2", so the next edit never receives 2');
        $this->assertSame('10', Receivings_rules::input_amount(Num::of('10'), 0, true));
        $this->assertSame('1,234.50', Receivings_rules::input_amount(Num::of('1234.5'), 2, true));
        $this->assertSame('1234.50', Receivings_rules::input_amount(Num::of('1234.5'), 2, false));
        $this->assertSame('-1,000', Receivings_rules::input_amount(Num::of('-1000'), 0, true));
        $this->assertSame('8.755', Receivings_rules::input_amount(Num::of('8.755'), 2, true));
    }

    public function test_the_edit_dialog_date(): void
    {
        $this->assertSame('2026-10-21 09:15:00', Receivings_rules::parse_datetime('10/21/2026 09:15:00 AM', 'm/d/Y h:i:s A'));
        $this->assertSame('2026-10-21 21:15:00', Receivings_rules::parse_datetime(' 10/21/2026 09:15:00 PM ', 'm/d/Y h:i:s A'));
        $this->assertNull(Receivings_rules::parse_datetime('13/45/2026 09:15:00 AM', 'm/d/Y h:i:s A'), 'no rolling over into the next year');
        $this->assertNull(Receivings_rules::parse_datetime('yesterday', 'm/d/Y h:i:s A'));
        $this->assertNull(Receivings_rules::parse_datetime('', 'm/d/Y h:i:s A'));
    }

    public function test_the_date_locks_24_hours_after_the_receiving_was_made_and_an_untouched_box_keeps_the_stored_time(): void
    {
        // #199: locked once more than 24 hours have passed since it was made
        $now = new DateTimeImmutable('2026-11-01 10:00:00');
        $this->assertFalse(Receivings_rules::date_locked('2026-11-01 09:00:00', $now), 'an hour old');
        $this->assertFalse(Receivings_rules::date_locked('2026-10-31 10:00:00', $now), 'exactly 24 hours: not yet');
        $this->assertTrue(Receivings_rules::date_locked('2026-10-31 09:59:59', $now), 'a second past 24 hours');
        $this->assertTrue(Receivings_rules::date_locked('2026-09-01 08:00:00', $now));
        $this->assertTrue(Receivings_rules::date_locked('not a time', $now), 'a time that does not read is locked');
        // the box as the dialog drew it is the stored time, to the second, even in a format without seconds
        $this->assertSame('2026-10-21 09:15:37', Receivings_rules::posted_time('10/21/2026 09:15 AM', '2026-10-21 09:15:37', 'm/d/Y h:i A'));
        $this->assertSame('2026-10-21 09:15:37', Receivings_rules::posted_time(' 10/21/2026 09:15:37 AM ', '2026-10-21 09:15:37', 'm/d/Y h:i:s A'));
        $this->assertSame('2026-10-20 09:15:00', Receivings_rules::posted_time('10/20/2026 09:15:00 AM', '2026-10-21 09:15:37', 'm/d/Y h:i:s A'), 'a typed date is read');
        $this->assertNull(Receivings_rules::posted_time('', '2026-10-21 09:15:37', 'm/d/Y h:i:s A'));
    }

    public function test_the_expiry_box_speaks_yyyy_mm_dd_and_the_engine_the_shops_format(): void
    {
        $this->assertSame('12/31/2027', Receivings_rules::picked_date('2027-12-31', 'm/d/Y'));
        $this->assertSame('31/12/2027', Receivings_rules::picked_date('2027-12-31', 'd/m/Y'));
        $this->assertSame('', Receivings_rules::picked_date('2027-02-30', 'm/d/Y'));
        $this->assertSame('', Receivings_rules::picked_date('', 'm/d/Y'));
        $this->assertSame('2027-12-31', Receivings_rules::date_value('12/31/2027', 'm/d/Y'));
        $this->assertSame('', Receivings_rules::date_value('', 'm/d/Y'));
    }

    public function test_text_limits_count_characters(): void
    {
        $this->assertFalse(Receivings_rules::too_long(str_repeat('ñ', 30), Receivings_rules::MAX_DESCRIPTION));
        $this->assertTrue(Receivings_rules::too_long(str_repeat('a', 31), Receivings_rules::MAX_DESCRIPTION));
        $this->assertFalse(Receivings_rules::too_long(null, Receivings_rules::MAX_REFERENCE));
    }
}
