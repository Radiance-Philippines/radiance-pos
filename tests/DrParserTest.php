<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Dr_parser;

/*
 * The DR layout parser (#196, core/Pos/Dr_parser) on synthetic DR text in the layout of a pharmacy distributor's DR
 * (Order No., Date, Instruction; QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT under section headings; Page Total and the
 * VAT Inclusive Running Total), and the arithmetic self-check of a line (qty x price = amount, per box or per piece,
 * a box with a remainder priced per its box). Every figure here is made up.
 */
final class DrParserTest extends TestCase
{
    private const PAGE = [
        'SAMPLE DRUG DISTRIBUTION INC',
        'Order No.: 1068780',
        'Date: 03/18/2026',
        'Instruction: 3 - SEPARATE',
        'Page 1 of 2',
        'QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT',
        'First or Second Floor',
        '30 KIT ACCUTECH ONE STEP PREGNANCY TEST 20241102 2027/11 12.96 388.80',
        '2 BOT SAMPLE COUGH 300MG/5ML SYR 120ML PONKAN (RED)186YPE 2028/07 132.58 265.16',
        'Fourth Floor',
        '2 X 6 SAMPLE BALM 10G A12345 2027/09 216.02 432.04',
        '2 X 12 — 6 JAR SAMPLE RUB 25G B2201 2027/10 776.16 1,940.40',
        '1 X 500 + 100 TAB SAMPLE PARA 500MG 24ABC-01 2028/01 2,040.00 2,448.00',
        '3 BOT SAMPLE SYRUP 60ML - / 10.00 30.00',
        'Page Total: 5,504.40',
        'VAT Inclusive Running Total (PhP): 5,504.40',
        'Prepared By: Checked By:',
        '03/18/2026 1:06:06 PM Page 1',
    ];

    public function test_the_header_the_lines_their_sections_and_the_totals_read(): void
    {
        $p = Dr_parser::parse(self::PAGE);
        $this->assertSame(['dr_no' => '1068780', 'date' => '2026-03-18', 'instruction' => '3 - SEPARATE', 'page' => 1, 'pages' => 2], $p['header']);
        $this->assertSame(550440, $p['page_total']);
        $this->assertSame(550440, $p['running_total']);
        $this->assertSame([], $p['unread']);
        $this->assertCount(6, $p['lines']);
        $first = $p['lines'][0];
        $this->assertSame(['30 KIT', 'ACCUTECH ONE STEP PREGNANCY TEST', '20241102', '2027/11', 1296, 38880, 'First or Second Floor', 1],
            [$first['qty_text'], $first['description'], $first['lot'], $first['expiry'], $first['price'], $first['amount'], $first['section'], $first['line']]);
        // the lot printed against the description's last word
        $this->assertSame(['SAMPLE COUGH 300MG/5ML SYR 120ML PONKAN (RED)', '186YPE'], [$p['lines'][1]['description'], $p['lines'][1]['lot']]);
        $this->assertSame(['2 X 6', 'Fourth Floor'], [$p['lines'][2]['qty_text'], $p['lines'][2]['section']]);
        $this->assertSame(['2 X 12 — 6 JAR', 'SAMPLE RUB 25G', 194040], [$p['lines'][3]['qty_text'], $p['lines'][3]['description'], $p['lines'][3]['amount']]);
        $this->assertSame(['1 X 500 + 100 TAB', 'SAMPLE PARA 500MG', '24ABC-01'], [$p['lines'][4]['qty_text'], $p['lines'][4]['description'], $p['lines'][4]['lot']]);
        // "-" and "/" printed for no lot and no expiry
        $this->assertSame(['3 BOT', 'SAMPLE SYRUP 60ML', '-', '/'], [$p['lines'][5]['qty_text'], $p['lines'][5]['description'], $p['lines'][5]['lot'], $p['lines'][5]['expiry']]);
        $this->assertSame(550440, array_sum(array_column($p['lines'], 'amount')), 'the lines add up to the Page Total');
    }

    public function test_a_line_that_does_not_read_is_kept_and_the_totals_may_sit_on_the_next_line(): void
    {
        $p = Dr_parser::parse(['Order No.: 1080444', 'Date: 04/22/2026', 'QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT',
            '5 BOT SAMPLE DROPS 15ML L1 2027/02 10.00 50.00', '4 BOT SAMPLE GEL 2O25/0l 1O.0O 4O.OO', 'Page Total:', '50.00', 'VAT Inclusive Running Total (PhP):', '1,050.00']);
        $this->assertCount(1, $p['lines']);
        $this->assertSame(['4 BOT SAMPLE GEL 2O25/0l 1O.0O 4O.OO'], $p['unread'], 'a line the reader garbled is kept for the person to type');
        $this->assertSame([5000, 105000], [$p['page_total'], $p['running_total']]);
    }

    public function test_both_totals_on_one_line_each_take_their_own_figure(): void
    {
        $p = Dr_parser::parse(['Order No.: 1', '1 BOT SAMPLE A L1 2027/02 10.00 10.00', 'Page Total: 10.00 VAT Inclusive Running Total (PhP): 1,210.00']);
        $this->assertSame([1000, 121000], [$p['page_total'], $p['running_total']]);
    }

    /**
     * a page photographed at a slant: the reader groups its words by height, so a DR row comes out in pieces (the
     * description with its expiry and price, the amount alone, the quantity on the next line); its boxes put it back
     */
    public function test_a_slanted_pages_rows_put_back_together_from_the_readers_boxes(): void
    {
        $slope = 0.022;
        $box = static function (string $t, float $x, float $row_y, float $w) use ($slope): array {
            $cx = $x + $w / 2;

            return [$t, $x, $row_y + $slope * (1020 - $cx) - 12, $w, 24];
        };
        $rows = [
            ['5BOT', '—SAMPLE CLEANSER 150ML', null, '2029/03', '35.01', '175.05'],
            ['2X6', 'SAMPLE BALM 10G', 'A12345', '2027/09', '216.02', '432.04'],
            ['1X12', 'SAMPLE POWDER 50G', null, '1', '298.92', '298.92'],
        ];
        $lines = [[['Order No.:', 761, 96, 84, 22], ['2045001', 968, 93, 71, 24]], [['Date:', 796, 124, 49, 22], ['03/18/2026', 953, 122, 86, 19]],
            [['QUANTITY', 128, 221, 100, 24], ['DESCRIPTION OF ARTICLES', 307, 229, 229, 24], ['LOT NO.', 617, 222, 74, 24], ['EXPIRE', 720, 218, 66, 24], ['PRICE', 825, 216, 59, 23], ['AMOUNT', 932, 216, 89, 25]]];
        $y = 270.0;
        foreach ($rows as $n => [$qty, $desc, $lot, $exp, $price, $amount]) {
            if ($n === 2) {
                $lines[] = [$box('Fourth Floor', 105, $y, 137)];
                $y += 26;
            }
            // the reader's lines: the description, its lot, expiry and price; the amount alone; the quantity alone
            $lines[] = array_values(array_filter([$box($desc, 226, $y, 360), $lot !== null ? $box($lot, 600, $y, 80) : null, $box($exp, 707, $y, 68), $box($price, 863, $y, 52)]));
            $lines[] = [$box($amount, 991, $y, 57)];
            $lines[] = [$box($qty, 126, $y, 58)];
            $y += 26;
        }
        $lines[] = [['Page Total: 906.01', 820, $y + 20, 200, 24]];
        $lines[] = [['VAT Inclusive Running Total (PhP): 906.01', 700, $y + 46, 320, 24]];
        $text = Dr_parser::lines_from_boxes($lines);
        $this->assertNotNull($text);
        $p = Dr_parser::parse($text);
        $this->assertSame([['5BOT', 'SAMPLE CLEANSER 150ML', '-', '2029/03', 3501, 17505, ''], ['2X6', 'SAMPLE BALM 10G', 'A12345', '2027/09', 21602, 43204, ''], ['1X12', 'SAMPLE POWDER 50G', '-', '/', 29892, 29892, 'Fourth Floor']],
            array_map(static fn (array $l): array => [$l['qty_text'], $l['description'], $l['lot'], $l['expiry'], $l['price'], $l['amount'], $l['section']], $p['lines']));
        $this->assertSame(['2045001', '2026-03-18', 90601, 90601], [$p['header']['dr_no'], $p['header']['date'], $p['page_total'], $p['running_total']]);
        foreach ($p['lines'] as $l) {
            $this->assertTrue(Dr_parser::check($l['qty_text'], $l['price'], $l['amount'])['ok'], $l['qty_text']);
        }
        // no columns' heading among the boxes: the reader's own lines are read instead
        $this->assertNull(Dr_parser::lines_from_boxes([[['30 KIT TEST 1 2027/11 12.96 388.80', 10, 10, 500, 24]]]));
    }

    public function test_the_marks_a_reader_leaves_around_a_line(): void
    {
        $l = Dr_parser::article('一 4BOT EYE DROPS 7.5ML 2541012 2028/10 90.25 361.00');
        $this->assertSame(['4BOT', 'EYE DROPS 7.5ML', '2541012'], [$l['qty_text'], $l['description'], $l['lot']]);
        $this->assertSame('5 BOT', Dr_parser::qty_norm(Dr_parser::article('SBOT一 SAMPLE ORAL 60ML 25BACS50 2028/09 117.73 588.65')['qty_text']), 'S read for 5');
        $this->assertSame(['12 PACK', 'SAMPLE LYTE 250ML', 'X22T25C'], array_values(array_intersect_key(array_map('strval', (array) Dr_parser::article('/12 PACK SAMPLE LYTE 250ML一 X22T25C 2028/11 44.78 537.36')), array_flip(['qty_text', 'description', 'lot']))));
        $this->assertSame('-', Dr_parser::article('12BOT SAMPLE OIL 25ML 一 / 21.99 263.88')['lot']);
        $p = Dr_parser::parse(['1068780', 'Customer: SAMPLE Order No.: 03/18/2026', 'QUANTITY', 'Vol Sin. DESCRIPTION OF ARTICLES LOT NO. EXPIRE', 'PRICE AMOUNT',
            '2X6 SAMPLE CLAY 4G 6\'S 804210925 2027/09 30.44 60.88', '(GREY)', 'Fourth Floor', '5 BOT SAMPLE FEMME 250ML EXK287 2030/11 44.30 221.50']);
        $this->assertSame(['1068780', '2026-03-18'], [$p['header']['dr_no'], $p['header']['date']], 'the number alone on its line, the date with its label elsewhere');
        $this->assertSame(["SAMPLE CLAY 4G 6'S (GREY)", 'Fourth Floor'], [$p['lines'][0]['description'], $p['lines'][1]['section']], 'a description\'s second line joins it; "PRICE AMOUNT" is no section');
    }

    public function test_the_arithmetic_self_check(): void
    {
        $ok = static fn (string $q, int $price, int $amount): array => array_intersect_key(Dr_parser::check($q, $price, $amount), array_flip(['ok', 'why', 'per', 'units', 'pieces', 'unit_size']));
        // a plain count
        $this->assertSame(['ok' => true, 'why' => '', 'per' => 1, 'units' => 30.0, 'pieces' => 30.0, 'unit_size' => 1], $ok('30 KIT', 1296, 38880));
        // A X B priced per box: 2 boxes of 6
        $this->assertSame(['ok' => true, 'why' => '', 'per' => 1, 'units' => 2.0, 'pieces' => 12.0, 'unit_size' => 6], $ok('2 X 6', 21602, 43204));
        // A X B priced per piece: 12 pieces
        $this->assertSame(['ok' => true, 'why' => '', 'per' => 1, 'units' => 12.0, 'pieces' => 12.0, 'unit_size' => 1], $ok('2 X 6', 3600, 43200));
        // "1 X100" with no space
        $this->assertTrue($ok('1 X100', 62475, 62475)['ok']);
        // a box with a remainder: 1 X 500 + 100 TAB is 600 pieces at the price of 500
        $this->assertSame(['ok' => true, 'why' => '', 'per' => 500, 'units' => 1.2, 'pieces' => 600.0, 'unit_size' => 500], $ok('1 X 500 + 100 TAB', 204000, 244800));
        $this->assertSame(30.0, $ok('2 X 12 — 6 JAR', 77616, 194040)['pieces']);
        $this->assertSame(120.0, $ok('1 X 100 20 TAB', 125000, 150000)['pieces']);
        // the per-piece price rounded on the DR: 50 pieces of 388.45 / 30
        $this->assertTrue($ok('1 X 30 — 20 TAB', 38845, 64745)['ok']);
        // a misread: 5 bottles at 10.00 are not 40.00 (4 is no reading of "5 BOT"), and a missing price
        $this->assertSame(['ok' => false, 'why' => 'units'], array_intersect_key($ok('5 BOT', 1000, 4000), ['ok' => 0, 'why' => 0]));
        $this->assertSame('arith', $ok('5 BOT', 1000, 4321)['why']);
        $this->assertSame('no_price', Dr_parser::check('5 BOT', null, 4000)['why']);
        $this->assertSame(5.0, Dr_parser::check('5 BOT', null, 4000)['pieces'], 'what the quantity says, all the same');
    }

    public function test_quantity_forms(): void
    {
        $this->assertSame(['a' => 1, 'b' => 500, 'r' => 100, 'unit' => 'TAB', 'pieces' => 600.0, 'box' => 500], array_intersect_key(Dr_parser::qty('1 X 500 + 100 TAB'), array_flip(['a', 'b', 'r', 'unit', 'pieces', 'box'])));
        $this->assertSame(['n' => 3.0, 'unit' => 'BOT', 'pieces' => 3.0, 'box' => 1], array_intersect_key(Dr_parser::qty('3 BOT'), array_flip(['n', 'unit', 'pieces', 'box'])));
        $this->assertSame('2 X 12 6 JAR', Dr_parser::qty_norm('2 X 12 — 6 JAR'));
        $this->assertSame('1 X 100', Dr_parser::qty_norm('1 x100'));
        $this->assertSame('30 KIT', Dr_parser::qty_prefix('30 KIT ACCUTECH ONE STEP'));
        $this->assertSame('2 X 6', Dr_parser::qty_prefix('2 X 6 3M MICROPORE TAPE'), 'a description starting with a number is not a remainder');
        $this->assertSame(123456, Dr_parser::centavos('1,234.56'));
    }
}
