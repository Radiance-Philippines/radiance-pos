<?php
use PHPUnit\Framework\TestCase;
use Radiance\Papers;

/*
 * The suppliers' papers matched to the receivings (#140, core/Papers): the DR number read the same however it is typed,
 * a paper matched by its number, then by its amount near its date, then by one person's split receivings summed; each
 * receiving used once; a statement's pasted lines; the months the papers cover.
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
}
