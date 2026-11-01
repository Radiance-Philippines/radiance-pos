<?php
use PHPUnit\Framework\TestCase;
use Radiance\Papers;

/*
 * The suppliers' papers matched to the receivings (#140, core/Papers): the DR number read the same however it is typed,
 * a paper matched by its number, then by its amount near its date, then by one person's split receivings summed (one
 * other receiving inside the run left out, #199); each receiving used once; a statement's pasted lines; the months the
 * papers cover.
 */
final class PapersTest extends TestCase
{
    private static function item(string $key, string $ref, string $date, int $amount, int $supplier = 0): array
    {
        return ['key' => $key, 'supplier_id' => $supplier, 'ref_key' => Papers::ref_key($ref), 'date' => $date, 'amount' => $amount];
    }

    private static function recv(int $id, string $ref, string $date, int $total, int $who = 10, int $supplier = 0): array
    {
        return ['receiving_id' => $id, 'supplier_id' => $supplier, 'ref_key' => Papers::ref_key($ref), 'date' => $date, 'total' => $total, 'employee_id' => $who];
    }

    public function test_a_dr_number_reads_the_same_however_it_is_typed(): void
    {
        $this->assertSame('123', Papers::ref_key('DR# 000123'));
        $this->assertSame('123', Papers::ref_key('dr-123'));
        $this->assertSame('123', Papers::ref_key(' 123 '));
        $this->assertSame('1045', Papers::ref_key('SI 10-45'));
        $this->assertSame('20261023B', Papers::ref_key('SAMPLE-DR-2026-10-23-B'), 'its letter kept: not the same DR as -A');
        $this->assertSame('10457X', Papers::ref_key('DR 10457-x'));
        $this->assertSame('CASH', Papers::ref_key('cash'));
        $this->assertSame('', Papers::ref_key(''));
        $this->assertSame('', Papers::ref_key('000'), 'no number to match');
        $this->assertSame('', Papers::ref_key(' - '));
    }

    public function test_by_number_then_amount_then_a_split_delivery_summed(): void
    {
        $items = [
            self::item('dr:1', 'DR-10457', '2026-03-02', 1250000),
            self::item('dr:2', '', '2026-03-10', 480000),
            self::item('dr:3', 'DR 7781', '2026-03-20', 300000),
            self::item('dr:4', 'DR 9999', '2026-03-25', 700000),
        ];
        $receivings = [
            self::recv(1, '10457', '2026-03-04', 1100000),
            // one delivery put in one line at a time by the same person, two days after the paper
            self::recv(2, '', '2026-03-12', 100000),
            self::recv(3, '', '2026-03-12', 180000),
            self::recv(4, '', '2026-03-12', 200000),
            // a single receiving close to DR 7781's amount, three days after
            self::recv(5, '', '2026-03-23', 295000, 11),
            // stock with no paper behind it
            self::recv(6, '', '2026-03-28', 90000),
        ];
        $m = Papers::match($items, $receivings);
        $this->assertSame(['how' => 'number', 'receivings' => [1]], $m['items']['dr:1'], 'the number, whatever the amount');
        $this->assertSame(['how' => 'sum', 'receivings' => [2, 3, 4]], $m['items']['dr:2']);
        $this->assertSame(['how' => 'amount', 'receivings' => [5]], $m['items']['dr:3'], 'no receiving has its number: its amount near its date');
        $this->assertSame(['how' => 'none', 'receivings' => []], $m['items']['dr:4'], 'a delivery that never reached the stock');
        $this->assertSame([6], $m['unmatched']);
    }

    public function test_a_split_delivery_with_one_other_receiving_inside_it(): void
    {
        // #199: the clerk puts DR 480,000.00 in as 100,000 + 180,000 + 200,000, with another delivery's 55,000 put in
        // between; no run adds up without it
        $items = [self::item('dr:1', '', '2026-03-10', 48000000), self::item('dr:2', '', '2026-03-10', 48000000)];
        $receivings = [
            self::recv(2, '', '2026-03-12', 10000000),
            self::recv(3, '', '2026-03-12', 5500000),
            self::recv(4, '', '2026-03-12', 18000000),
            self::recv(5, '', '2026-03-12', 20000000),
            self::recv(6, '', '2026-03-12', 7000000, 11),   // someone else's, as ever: never in the run
        ];
        $m = Papers::match($items, $receivings);
        $this->assertSame(['how' => 'sum', 'receivings' => [2, 4, 5]], $m['items']['dr:1'], 'the one inside is left out');
        $this->assertSame('none', $m['items']['dr:2']['how'], 'never a receiving twice: the same amount again finds nothing');
        $this->assertSame([3, 6], $m['unmatched'], 'the one left out is free, still without a paper');
        // a run that adds up as it is comes first: nothing is left out of it
        $m = Papers::match([self::item('dr:1', '', '2026-03-10', 33500000)], $receivings);
        $this->assertSame([2, 3, 4], $m['items']['dr:1']['receivings']);

        // two other receivings inside it: not the same delivery
        $two = [self::recv(2, '', '2026-03-12', 10000000), self::recv(3, '', '2026-03-12', 5500000), self::recv(4, '', '2026-03-12', 18000000),
            self::recv(7, '', '2026-03-12', 7000000), self::recv(8, '', '2026-03-13', 20000000)];
        $this->assertSame(['how' => 'none', 'receivings' => []], Papers::match([self::item('dr:1', '', '2026-03-10', 48000000)], $two)['items']['dr:1']);

        // at most MAX_PARTS summed with one left out: DR 400,000.00 as 100,000, then another delivery's 500,000, then
        // small lines of 1,000 and the rest in one; in 40 parts it is found, in 41 it is not
        $run = static function (int $smalls): array {
            $list = [self::recv(1, '', '2026-04-02', 10000000), self::recv(2, '', '2026-04-02', 50000000)];
            for ($i = 0; $i < $smalls; $i++) {
                $list[] = self::recv(3 + $i, '', '2026-04-02', 100000);
            }
            $list[] = self::recv(3 + $smalls, '', '2026-04-02', 40000000 - 10000000 - $smalls * 100000);

            return $list;
        };
        $found = Papers::match([self::item('dr:1', '', '2026-04-01', 40000000)], $run(Papers::MAX_PARTS - 2))['items']['dr:1'];
        $this->assertSame('sum', $found['how']);
        $this->assertCount(Papers::MAX_PARTS, $found['receivings']);
        $this->assertNotContains(2, $found['receivings']);
        $this->assertSame(Papers::MAX_PARTS, count(array_unique($found['receivings'])), 'none twice');
        $this->assertSame('none', Papers::match([self::item('dr:1', '', '2026-04-01', 40000000)], $run(Papers::MAX_PARTS - 1))['items']['dr:1']['how'], 'MAX_PARTS + 1 parts: not summed');
    }

    public function test_the_window_the_supplier_and_each_receiving_once(): void
    {
        $items = [
            self::item('a', '', '2026-05-10', 500000, 3),
            self::item('b', '', '2026-05-10', 500000, 3),
            self::item('c', '', '2026-05-10', 200000, 4),
            self::item('d', '', '2026-05-10', 600000),
        ];
        $receivings = [
            self::recv(1, '', '2026-05-07', 500000, 10, 3),  // three days before: too early
            self::recv(2, '', '2026-05-12', 500000, 10, 3),
            self::recv(3, '', '2026-05-18', 500000, 10, 3),  // eight days after: too late
            self::recv(4, '', '2026-05-11', 200000, 10, 5),  // another supplier's
            self::recv(5, '', '2026-05-11', 600000, 10, 0),  // no supplier: fits any
        ];
        $m = Papers::match($items, $receivings);
        $this->assertSame([2], $m['items']['a']['receivings']);
        $this->assertSame('none', $m['items']['b']['how'], 'receiving 2 went to the first paper; 1 and 3 are outside the days');
        $this->assertSame('none', $m['items']['c']['how'], 'not another supplier\'s receiving');
        $this->assertSame([5], $m['items']['d']['receivings']);
        $this->assertSame([1, 3, 4], $m['unmatched']);
        $this->assertTrue(Papers::close(1030000, 1000000));
        $this->assertFalse(Papers::close(1031000, 1000000));
    }

    public function test_a_statements_pasted_lines(): void
    {
        $parsed = Papers::parse_lines("DR-1001, 2026-03-02, 12,500.00\n\nDR 1002\t3/5/2026\t₱4,800\nnot a line\nDR-1003; 03/09/26; \"1,200.5\"\nDR-1004, 2026-02-30, 100");
        $this->assertSame([
            ['reference' => 'DR-1001', 'date' => '2026-03-02', 'amount' => 1250000],
            ['reference' => 'DR 1002', 'date' => '2026-03-05', 'amount' => 480000],
            ['reference' => 'DR-1003', 'date' => '2026-03-09', 'amount' => 120050],
        ], $parsed['lines']);
        $this->assertSame([4, 6], $parsed['bad'], 'the line that does not read, and February 30');
    }

    public function test_the_months_the_papers_cover(): void
    {
        $this->assertSame(['2026-03' => true, '2026-05' => true, '2026-06' => true, '2026-07' => true], Papers::months([
            ['kind' => 'dr', 'paper_date' => '2026-03-02', 'period_to' => ''],
            ['kind' => 'statement', 'paper_date' => '2026-05-01', 'period_to' => '2026-07-31'],
            ['kind' => 'dr', 'paper_date' => '', 'period_to' => ''],
        ]));
    }

    /** the suppliers of the DR reader's cases */
    private const SUPPLIERS = [['person_id' => 10, 'name' => 'SAMPLE Pharma Distributor Inc.'], ['person_id' => 11, 'name' => 'SAMPLE Generics Trading'], ['person_id' => 12, 'name' => 'Zuellig Pharma Corporation']];

    public function test_a_dr_photos_lines_read_by_the_browsers_ocr(): void
    {
        // PP-OCRv6 tiny's own lines off a tilted, blurred sales invoice (#144, recorded 2026-10-28)
        $invoice = ['SAMPLE Generics Trading', '12 Rizal Ave., Lipa City · Tel. (043) 756-1234', 'SALES INVOICE No. 118843', 'Sold to: Radiance Demo Pharmacy Date: Oct 21,2026',
            'Insulin glargine pen 5 850.00', '4,250.00', 'Metformin 500mg tablet 300 1.50', '450.00', 'Subtotal 4,700.00', 'TOTAL 4,700.00'];
        $this->assertSame(['reference' => '118843', 'date' => '2026-10-21', 'total' => '4,700.00', 'supplier_id' => 11], Papers::read_dr($invoice, self::SUPPLIERS, '2026-10-28'));
        // a DR whose total the OCR misread ("1,228.00" lost its 1): left for the owner, never the largest line instead
        $dr = ['SAMPLE PHARMA DISTRIBUTOR INC.', '88 Katipunan Ave., Quezon City · TIN 000-123-456-000', 'DELIVERY RECEIPT DR No. 0055021', 'Delivered to: Radiance Demo Pharmacy Date: 10/26/2026',
            'Vitamin C 500 mg capsule 24 9.50 228.00', 'Paraceta mol 500 mg tablet 100 2.00 200.00', 'Losartan 50 mg tablet 200 4.00 800.00', 'TOTAL AMOUNT DUE,228.00', 'Received by:'];
        $this->assertSame(['reference' => '0055021', 'date' => '2026-10-26', 'total' => '', 'supplier_id' => 10], Papers::read_dr($dr, self::SUPPLIERS, '2026-10-28'));
        $this->assertSame('55021', Papers::ref_key('0055021'), 'still the same DR as 55021 for the matching');
    }

    public function test_what_the_dr_reader_will_not_guess(): void
    {
        // the total beside its words or under them; a subtotal or VAT line is not it; a paper with no total line: its largest amount
        $this->assertSame('12,500.00', Papers::read_dr(['DR# 7781', 'VATABLE SALES 11,160.71', 'GRAND TOTAL', 'P 12,500.00'], [], '2026-10-28')['total']);
        $this->assertSame('980.50', Papers::read_dr(['Invoice 5521', 'Gauze 10 98.05 980.50'], [], '2026-10-28')['total']);
        // a phone number or a TIN is not the DR number; a date too far back or ahead is a misread
        $read = Papers::read_dr(['Tel. 0917-123-4567', 'TIN 123-456-789-000', 'Date: 10/26/2019', 'Received 26 Oct 2026'], [], '2026-10-28');
        $this->assertSame(['reference' => '', 'date' => '2026-10-26', 'total' => '', 'supplier_id' => 0], $read);
        $this->assertSame('', Papers::read_dr(['Date: 11/30/2026'], [], '2026-10-28')['date']);
        // a supplier only when most of its own words show (not just "Pharma")
        $this->assertSame(0, Papers::read_dr(['PHARMA PLUS DRUGSTORE', 'DR No. 1234'], self::SUPPLIERS, '2026-10-28')['supplier_id']);
        $this->assertSame(12, Papers::read_dr(['ZUELLIG PHARMA CORP', 'DR No. 1234'], self::SUPPLIERS, '2026-10-28')['supplier_id']);
        $this->assertSame(['reference' => '', 'date' => '', 'total' => '', 'supplier_id' => 0], Papers::read_dr([], self::SUPPLIERS, '2026-10-28'));
    }
}
