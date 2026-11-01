<?php
use PHPUnit\Framework\TestCase;

/*
 * The Investigation's DR lines (#198, Investigation_checks::dr_lines) on a test shop file (the tests' shop_ prefix, with
 * migrations/0031's drafts): every class of a DR line from made-up DRs, the receivings used once and oldest DR first,
 * the window (2 days before, 90 after), the branch, an add-back by hand that names the delivery's day (in English or
 * Filipino), one that names none, a line with no item, a draft not approved; who keyed what, its value at the DR's
 * price and how late; one person's lines. Then the split receivings told apart (one sitting, over the day, over days
 * in a row), and the Notice to Explain's sentences of the new checks in both languages. #205: a receiving linked to
 * its DR answers that DR first and no other.
 */
require_once __DIR__ . '/../modules/investigation/lib/Investigation_checks.php';
require_once __DIR__ . '/../modules/nte/lib/Nte_document.php';

final class InvestigationDrLinesTest extends TestCase
{
    private Db $db;
    private string $file = '';
    private PDO $pdo;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-drlines-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('drlines' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_merge(array_keys(require __DIR__ . '/../core/schema_map.php'), ['rpos_migrations']);
        $this->db->pdo()->exec((string) preg_replace_callback('/"([a-z0-9_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        rpos_test_live_tables($this->db);
        $this->pdo = $this->db->pdo();
        $this->seed();
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $end) {
            @unlink($this->file . $end);
        }
    }

    private function row(string $table, array $values): void
    {
        $this->pdo->prepare('INSERT INTO shop_' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
    }

    private function receive(int $id, string $at, int $who, int $item, int $units, int $location = 1, int $supplier = 20): void
    {
        $this->row('receivings', ['receiving_id' => $id, 'receiving_time' => $at, 'supplier_id' => $supplier, 'employee_id' => $who, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $this->row('receivings_items', ['receiving_id' => $id, 'item_id' => $item, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => $units * 1000, 'item_cost_price' => 100,
            'item_unit_price' => 200, 'discount' => 0, 'discount_type' => 0, 'item_location' => $location, 'receiving_quantity' => 1000]);
    }

    private function add_back(string $at, int $item, int $units, string $comment, int $location = 1): void
    {
        $this->row('inventory', ['trans_items' => $item, 'trans_user' => 2, 'trans_date' => $at, 'trans_comment' => $comment, 'trans_location' => $location, 'trans_inventory' => $units * 1000]);
    }

    /** a DR (a draft): its lines [item, DR units, pieces per DR unit, price per DR unit in centavos] */
    private function dr(int $id, string $status, string $no, string $day, array $lines, int $location = 1): void
    {
        $this->row('rpos_receiving_drafts', ['draft_id' => $id, 'status' => $status, 'location_id' => $location, 'supplier_id' => 20, 'dr_no' => $no, 'ref_key' => $no, 'dr_date' => $day]);
        foreach ($lines as $n => [$item, $units, $pack, $price]) {
            $this->row('rpos_receiving_draft_lines', ['line_id' => $id * 100 + $n + 1, 'draft_id' => $id, 'page' => 1, 'line' => $n + 1, 'dr_text' => 'LINE ' . ($n + 1), 'dr_qty' => max($units, 0) * 1000,
                'item_id' => $item, 'pack_factor' => $pack * 1000, 'qty_here' => $units * 1000, 'qty_other' => $units === 0 ? 1000 : 0, 'price' => $price, 'amount' => $units * $price]);
        }
    }

    private function seed(): void
    {
        foreach ([2 => ['Ana', 'Lim'], 3 => ['Kim', 'Cruz'], 4 => ['Lea', 'Reyes'], 20 => ['Norte', 'Sales']] as $id => [$first, $last]) {
            $this->row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
            if ($id < 20) {
                $this->row('employees', ['username' => 'u' . $id, 'password' => 'x', 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2]);
            }
        }
        $this->row('suppliers', ['person_id' => 20, 'company_name' => 'Norte Pharma Corp', 'agency_name' => '', 'account_number' => null, 'deleted' => 0, 'category' => 0]);
        $this->row('stock_locations', ['location_id' => 1, 'location_name' => 'Main', 'deleted' => 0]);
        $this->row('stock_locations', ['location_id' => 2, 'location_name' => 'Annex', 'deleted' => 0]);
        foreach (range(10, 19) as $item) {
            $this->row('items', ['item_id' => $item, 'name' => 'Item ' . $item, 'category' => 'MED', 'description' => '', 'cost_price' => 100, 'unit_price' => 200, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
        }
        // DR-9001 of May 4 (a past DR): a box of 10 at 100.00 for item 10, and so on
        $this->dr(1, 'historical', 'DR-9001', '2026-05-04', [[10, 2, 10, 10000], [11, 1, 10, 5000], [12, 1, 10, 8000], [13, 1, 12, 6000], [14, 2, 10, 3000], [15, 1, 10, 4000], [16, 1, 10, 2000], [0, 1, 1, 1000], [17, 0, 10, 1000]]);
        // DR-9002 of May 5 (approved): item 10 again
        $this->dr(2, 'approved', 'DR-9002', '2026-05-05', [[10, 2, 10, 10000]]);
        // a draft still being typed, and a DR for the Annex
        $this->dr(3, 'draft', 'DR-9003', '2026-05-04', [[15, 1, 10, 4000]]);
        $this->dr(4, 'historical', 'DR-9004', '2026-05-04', [[11, 1, 10, 5000]], 2);
        // item 10: kim the day after (DR-9001 takes it, being older); lea three weeks after (for DR-9002)
        $this->receive(701, '2026-05-05 09:00:00', 3, 10, 20);
        $this->receive(705, '2026-05-25 10:00:00', 4, 10, 20);
        // item 11: lea 16 days after; at the Main branch, not the Annex's
        $this->receive(702, '2026-05-20 10:00:00', 4, 11, 10);
        // item 12: kim 4 of 10 after 6 days; the owner adds the 6 back naming the delivery
        $this->receive(703, '2026-05-10 10:00:00', 3, 12, 4);
        $this->add_back('2026-06-01 09:00:00', 12, 6, 'Not yet stockin from norte delivered on May 4');
        // item 13: never received; added back in Filipino, naming the day
        $this->add_back('2026-05-15 09:00:00', 13, 12, 'Hindi pa na-stock in, DR ng Mayo 4');
        // item 14: lea 8 of 20 two days after; kim's receiving 3 days before the DR is not it
        $this->receive(704, '2026-05-06 10:00:00', 4, 14, 8);
        $this->receive(708, '2026-05-01 10:00:00', 3, 14, 12);
        // item 15: received 98 days after: too late to be this DR's
        $this->receive(707, '2026-08-10 10:00:00', 4, 15, 10);
        // item 16: never received; the owner adds 10 later, naming no day
        $this->add_back('2026-06-10 09:00:00', 16, 10, 'Norte deliver kulang');
        // an add-back naming another day is not this DR's
        $this->add_back('2026-05-20 09:00:00', 15, 10, 'not yet stock in, delivered June 20');
    }

    private function checks(?int $location = null, ?int $person = null): Investigation_checks
    {
        return new Investigation_checks($this->db, '1970-01-01 00:00:00', '9999-12-31 00:00:00', $location, $person);
    }

    /** @return array<string, array> the rows by item */
    private static function by_item(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['dr_no'] . '/' . $r['item_id']] = $r;
        }

        return $out;
    }

    public function test_each_class_of_a_dr_line(): void
    {
        $r = $this->checks()->dr_lines();
        $this->assertSame(['on_time' => 1, 'late' => 2, 'late_added_back' => 1, 'added_back' => 1, 'partial' => 1, 'never' => 3, 'unmatched' => 1], $r['counts']);
        $this->assertSame(9, $r['lines'], 'the matched lines with a quantity for their branch; not the draft being typed');
        $this->assertSame(8, $r['total'], 'every line but the one on time');
        $rows = self::by_item($r['rows']);
        $this->assertArrayNotHasKey('DR-9001/10', $rows, 'on time: received the day after');
        $this->assertArrayNotHasKey('DR-9003/15', $rows, 'a draft is not a DR yet');

        $this->assertSame(['late', 20, '705', 'Lea Reyes'], [$rows['DR-9002/10']['class'], $rows['DR-9002/10']['days'], $rows['DR-9002/10']['receivings'], $rows['DR-9002/10']['who']],
            "the older DR took kim's receiving of the 5th: this one is lea's three weeks later");
        $this->assertSame(['late', 16, 10000], [$rows['DR-9001/11']['class'], $rows['DR-9001/11']['days'], $rows['DR-9001/11']['received']]);
        $this->assertSame(['late_added_back', 6, 4000, 6000, 0], [$rows['DR-9001/12']['class'], $rows['DR-9001/12']['days'], $rows['DR-9001/12']['received'], $rows['DR-9001/12']['added_back'], $rows['DR-9001/12']['missing']]);
        $this->assertSame(['added_back', null, 0, 12000, ''], [$rows['DR-9001/13']['class'], $rows['DR-9001/13']['days'], $rows['DR-9001/13']['received'], $rows['DR-9001/13']['added_back'], $rows['DR-9001/13']['who']], 'named in Filipino: "Mayo 4"');
        $this->assertSame(['partial', 8000, 12000, 3600, '704'], [$rows['DR-9001/14']['class'], $rows['DR-9001/14']['received'], $rows['DR-9001/14']['missing'], $rows['DR-9001/14']['value_missing'], $rows['DR-9001/14']['receivings']],
            '12 of 20 missing at 30.00 a box of 10; the receiving 3 days before is not it');
        $this->assertSame(['never', 4000, 0], [$rows['DR-9001/15']['class'], $rows['DR-9001/15']['value_missing'], $rows['DR-9001/15']['later']], '98 days later is not it, nor an add-back naming June 20');
        $this->assertSame(['never', 10000], [$rows['DR-9001/16']['class'], $rows['DR-9001/16']['later']], 'the owner added 10 later, naming no day');
        $this->assertSame(['never', 5000], [$rows['DR-9004/11']['class'], $rows['DR-9004/11']['value_missing']], "the Annex's DR: the Main branch's receiving is not it");
        $this->assertSame(14600, $r['missing'], 'never stocked in, at the DR price: 36.00 + 40.00 + 20.00 + 50.00');
        // the largest not stocked in first, then the latest
        $this->assertSame(['DR-9004/11', 'DR-9001/15', 'DR-9001/14', 'DR-9001/16', 'DR-9002/10', 'DR-9001/11', 'DR-9001/12', 'DR-9001/13'], array_keys($rows));

        // who keyed what: lea's 3 lines (2 late, 250.00 of them), kim's 2 (1 late, the 4 of item 12)
        $people = array_column($r['people'], null, 'person_id');
        $this->assertSame(['lines' => 3, 'late' => 2, 'value' => 27400, 'late_value' => 25000, 'median' => 16.0, 'longest' => 20], array_intersect_key($people[4], array_flip(['lines', 'late', 'value', 'late_value', 'median', 'longest'])));
        $this->assertSame(['lines' => 2, 'late' => 1, 'value' => 23200, 'late_value' => 3200, 'median' => 3.5, 'longest' => 6], array_intersect_key($people[3], array_flip(['lines', 'late', 'value', 'late_value', 'median', 'longest'])));
        $this->assertSame(4, $r['people'][0]['person_id'], 'the most late value first');
    }

    public function test_one_person_one_branch_and_a_range(): void
    {
        $lea = $this->checks(null, 4)->dr_lines();
        $this->assertSame(['DR-9001/14', 'DR-9002/10', 'DR-9001/11'], array_keys(self::by_item($lea['rows'])), 'the lines lea keyed a receiving for');
        $this->assertSame(['qty' => 20000, 'ids' => [705], 'days' => 20, 'value' => 20000], self::by_item($lea['rows'])['DR-9002/10']['mine']);
        $this->assertSame([4], array_column($lea['people'], 'person_id'));
        $kim = $this->checks(null, 3)->dr_lines();
        $this->assertSame(['DR-9001/12'], array_keys(self::by_item($kim['rows'])), "kim's on-time line is not one to review");
        $this->assertSame(0, $kim['counts']['unmatched'], 'a line with no item is no one\'s');

        $annex = $this->checks(2)->dr_lines();
        $this->assertSame(['DR-9004/11'], array_keys(self::by_item($annex['rows'])));
        // a range from May 5: DR-9001 is read for what it took, not listed
        $may5 = (new Investigation_checks($this->db, '2026-05-05 00:00:00', '2026-06-01 00:00:00'))->dr_lines();
        $this->assertSame(['DR-9002/10'], array_keys(self::by_item($may5['rows'])));
        $this->assertSame(20, $may5['rows'][0]['days'], 'still late: the older DR took the receiving of the 5th');
        $this->assertSame(0, (new Investigation_checks($this->db, '2025-01-01 00:00:00', '2025-02-01 00:00:00'))->dr_lines()['lines']);
    }

    /**
     * #205: a receiving linked to its DR (rpos_receiving_dr_links) answers that DR first, whatever the window, and never
     * another DR's line; a DR attached to a receiving made by hand is read like a historical one
     */
    public function test_a_receiving_linked_to_its_dr_answers_that_dr_first_and_no_other(): void
    {
        foreach (['rpos_receiving_dr_links', 'rpos_receiving_draft_lines', 'rpos_receiving_drafts', 'receivings_items', 'receivings', 'inventory'] as $table) {
            $this->pdo->exec('DELETE FROM shop_' . $table);
        }
        $this->dr(50, 'historical', 'DR-A', '2026-06-01', [[18, 2, 1, 1000]]);
        $this->dr(51, 'attached', 'DR-B', '2026-06-03', [[18, 2, 1, 1000]]);
        $this->receive(600, '2026-06-04 10:00:00', 3, 18, 2);
        $classes = function (): array {
            $r = $this->checks()->dr_lines();
            $out = array_column($r['rows'], 'class', 'dr_no');
            ksort($out);

            return [$out, $r['counts']['on_time']];
        };
        // no link: the older DR takes the receiving (late), the newer one never came
        $this->assertSame([['DR-A' => 'late', 'DR-B' => 'never'], 0], $classes());
        // the receiving carries DR-B: it answers DR-B (on time), never DR-A
        $this->row('rpos_receiving_dr_links', ['receiving_id' => 600, 'draft_id' => 51, 'how' => 'attached', 'linked_by' => 2, 'linked_at' => '2026-06-04 11:00:00']);
        $this->assertSame([['DR-A' => 'never'], 1], $classes());
        // one keyed months later, linked to DR-A: it answers DR-A, outside the window
        $this->receive(601, '2026-10-15 09:00:00', 4, 18, 2);
        $this->assertSame([['DR-A' => 'never'], 1], $classes(), 'not linked: too late to be its');
        $this->row('rpos_receiving_dr_links', ['receiving_id' => 601, 'draft_id' => 50, 'how' => 'historical', 'linked_by' => 2, 'linked_at' => '2026-11-01 08:00:00']);
        $rows = $this->checks()->dr_lines()['rows'];
        $this->assertSame([['DR-A', 'late', 136, '601', 'Lea Reyes']], array_map(static fn (array $r): array => [$r['dr_no'], $r['class'], $r['days'], $r['receivings'], $r['who']], $rows));
    }

    public function test_split_runs_one_sitting_over_the_day_or_over_days(): void
    {
        // lea: three in an hour; kim: three over eight hours; ana: three on the 5th and two on the 6th
        foreach ([[801, '2026-04-01 08:00:00', 4], [802, '2026-04-01 08:30:00', 4], [803, '2026-04-01 09:00:00', 4], [811, '2026-04-02 08:00:00', 3], [812, '2026-04-02 12:00:00', 3], [813, '2026-04-02 16:00:00', 3],
            [821, '2026-04-05 08:00:00', 2], [822, '2026-04-05 08:10:00', 2], [823, '2026-04-05 08:20:00', 2], [824, '2026-04-06 08:00:00', 2], [825, '2026-04-06 09:00:00', 2]] as [$id, $at, $who]) {
            $this->receive($id, $at, $who, 18, 1);
        }
        $runs = [];
        foreach ($this->checks()->split_receivings()['rows'] as $row) {
            $runs[$row['day']] = [$row['sitting'], $row['span_minutes'], $row['run_days']];
        }
        ksort($runs);
        $this->assertSame(['2026-04-01' => ['one', 60, 1], '2026-04-02' => ['hours', 480, 1], '2026-04-05' => ['days', 20, 2]], array_intersect_key($runs, array_flip(['2026-04-01', '2026-04-02', '2026-04-05'])));
        $this->assertSame(['one' => 1, 'hours' => 1, 'days' => 1], $this->checks()->split_receivings()['sittings']);
    }

    public function test_the_notice_to_explain_writes_the_new_checks(): void
    {
        $this->assertSame(['dr_lines', 'supplier_papers', 'unpapered_receivings'], array_values(array_intersect(Nte_document::CHECKS, ['dr_lines', 'supplier_papers', 'unpapered_receivings'])));
        foreach (Nte_document::CHECKS as $check) {
            $this->assertContains($check, Investigation_checks::CHECKS, $check . ' is an Investigation check');
        }
        $day = static fn (string $d): string => date('F j, Y', (int) strtotime($d));
        $when = static fn (string $at): string => date('F j, Y, g:i A', (int) strtotime($at));
        $money = static fn (int $c): string => '₱' . number_format($c / 100, 2);
        $qty = static fn (int $q): string => (string) ($q / 1000);
        $fact = static fn (string $lang, string $check, array $row): string => Nte_document::fact($lang, $check, $row, $when, $day, $money, $qty, static fn (string $a): string => $a);

        $kim = self::by_item($this->checks(null, 3)->dr_lines()['rows'])['DR-9001/12'];
        $this->assertSame('dr_lines:' . $kim['line_id'], Nte_document::key('dr_lines', $kim));
        $this->assertSame('DR DR-9001 of Norte Pharma Corp, dated May 4, 2026, lists Item 12 (10) for the branch; you stocked in 4 of it in RECV 703, 6 days after the DR date, and the owner later added the rest (6) back by hand, naming that delivery.',
            $fact('en', 'dr_lines', $kim));
        $this->assertSame('Nakalista sa DR DR-9001 ng Norte Pharma Corp, na may petsang May 4, 2026, ang Item 12 (10) para sa branch; 4 nito ang na-stock-in mo sa RECV 703, 6 araw matapos ang petsa ng DR, at ang natitira (6) ay idinagdag ng may-ari nang mano-mano kalaunan, na binabanggit ang delivery na iyon.',
            $fact('tl', 'dr_lines', $kim));
        $partial = self::by_item($this->checks(null, 4)->dr_lines()['rows'])['DR-9001/14'];
        $this->assertStringEndsWith('2 days after the DR date; 12 of it (₱36.00 at the DR price) was never stocked in.', $fact('en', 'dr_lines', $partial));
        $this->assertStringEndsWith('2 araw matapos ang petsa ng DR; ang 12 nito (₱36.00 sa presyo ng DR) ay hindi kailanman na-stock-in.', $fact('tl', 'dr_lines', $partial));

        // the suppliers' papers: the person's receivings that no paper shows are the facts, not the papers
        $papers = ['rows' => [['paper_id' => 1]], 'receivings' => [['receiving_id' => 703, 'receiving_time' => '2026-05-10 10:00:00', 'supplier' => 'Norte Pharma Corp', 'reference' => '', 'total' => 40000, 'employee_id' => 3, 'who' => 'Kim Cruz']]];
        $rows = Nte_document::rows('supplier_papers', $papers);
        $this->assertSame([703], array_column($rows, 'receiving_id'));
        $this->assertSame('supplier_papers:703', Nte_document::key('supplier_papers', $rows[0]));
        $this->assertSame('On May 10, 2026, 10:00 AM, you saved RECV 703, worth ₱400.00 at cost, from Norte Pharma Corp, with no DR / invoice number; no supplier paper the owner filed (DR or statement) shows this delivery.', $fact('en', 'supplier_papers', $rows[0]));
        $this->assertSame('Noong May 10, 2026, 10:00 AM, nag-save ka ng RECV 703 na nagkakahalaga ng ₱400.00 sa cost, mula sa Norte Pharma Corp, nang walang numero ng DR / invoice; walang papel ng supplier na na-file ng may-ari (DR o statement) ang nagpapakita ng delivery na ito.', $fact('tl', 'supplier_papers', $rows[0]));
        $this->assertSame([['paper_id' => 1]], Nte_document::rows('voids', $papers), 'any other check: its rows');

        $month = ['m' => '2026-05', 'employee_id' => 3, 'n' => 3, 'no_supplier' => 1, 'no_reference' => 3];
        $this->assertSame('unpapered_receivings:2026-05', Nte_document::key('unpapered_receivings', $month));
        $this->assertSame('In May 2026, of your 3 receivings, 1 named no supplier and 3 had no DR / invoice number.', $fact('en', 'unpapered_receivings', $month));
        $this->assertSame('Noong Mayo 2026, sa 3 mong receiving, 1 ang walang nakapangalang supplier at 3 ang walang numero ng DR / invoice.', $fact('tl', 'unpapered_receivings', $month));

        $split = ['day' => '2026-04-01', 'receivings' => 3, 'ids' => '801,802,803', 'items' => 'Item 18', 'cost' => 300, 'sitting' => 'one', 'span_minutes' => 60, 'run_days' => 1];
        $this->assertStringEndsWith('with a total cost of ₱3.00, in one sitting (from the first to the last: 60 min).', $fact('en', 'split_receivings', $split));
        $this->assertStringEndsWith('na may kabuuang cost na ₱3.00, sa isang upuan (mula una hanggang huli: 60 min).', $fact('tl', 'split_receivings', $split));
        $this->assertStringEndsWith('with a total cost of ₱3.00, spread over 8 hours of that day.', $fact('en', 'split_receivings', ['sitting' => 'hours', 'span_minutes' => 480] + $split));
        $this->assertSame('In May 2026, of your 2 receivings, 2 had no DR / invoice number.', $fact('en', 'unpapered_receivings', ['n' => 2, 'no_supplier' => 0, 'no_reference' => 2] + $month));
        $this->assertSame('Noong Mayo 2026, sa 2 mong receiving, 2 ang walang nakapangalang supplier.', $fact('tl', 'unpapered_receivings', ['n' => 2, 'no_supplier' => 2, 'no_reference' => 0] + $month));
        $this->assertStringContainsString('you stocked in 4 of it in RECV 703, 1 day after the DR date,', $fact('en', 'dr_lines', ['mine' => ['days' => 1] + $kim['mine']] + $kim));
        $this->assertStringContainsString('you stocked in 4 of it in RECV 703, by the DR date,', $fact('en', 'dr_lines', ['mine' => ['days' => -1] + $kim['mine']] + $kim));
        $this->assertStringEndsWith('na may kabuuang cost na ₱3.00; ganito ka nag-receive mula sa supplier na iyon nang 2 magkakasunod na araw.', $fact('tl', 'split_receivings', ['sitting' => 'days', 'run_days' => 2] + $split));
    }
}
