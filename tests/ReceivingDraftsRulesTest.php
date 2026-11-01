<?php
use PHPUnit\Framework\TestCase;

/*
 * The receiving drafts' plain rules (#195, #196, modules/receiving_drafts/lib/Draft_rules, Draft_match): a line's DR
 * unit, pack and shop units worked out from its printed quantity and the supplier's remembered factor; the shop's units
 * to the thousandth; the page and running-total checks; who may approve; the expiry as printed; the item suggestions
 * (the brand agrees, no variant or size conflicts, a cost far off is marked). #205: what an attached DR may leave
 * open, who made a receiving attaching its DR in its first 24 hours, and the wording of the receiving's DR in both
 * languages (the same keys, in the same order). Synthetic items and figures only.
 */
require_once __DIR__ . '/../modules/receiving_drafts/lib/Draft_rules.php';
require_once __DIR__ . '/../modules/receiving_drafts/lib/Draft_match.php';

final class ReceivingDraftsRulesTest extends TestCase
{
    public function test_a_line_takes_its_box_from_its_own_quantity_and_the_alias_factor_per_piece(): void
    {
        // "1 X100" priced per box: 1 DR unit (a box of 100), 100 shop units
        $box = Draft_rules::line(['dr_qty_text' => '1 X100', 'price' => 62475, 'amount' => 62475]);
        $this->assertSame([1000, 'X100', 100, 100000, 1000, 0, 100000, 625], [$box['dr_qty'], $box['dr_unit'], $box['unit_size'], $box['pack_factor'], $box['qty_here'], $box['qty_other'], $box['units_here'], $box['cost']]);
        // the same wording as "50 CAP" priced per capsule: 50 DR units of 1
        $caps = Draft_rules::line(['dr_qty_text' => '50 CAP', 'price' => 625, 'amount' => 31250]);
        $this->assertSame([50000, 'CAP', 1, 1000, 50000, 625], [$caps['dr_qty'], $caps['dr_unit'], $caps['unit_size'], $caps['pack_factor'], $caps['units_here'], $caps['cost']]);
        // a factor of 10 shop units per DR piece (a box the shop sells by the strip)
        $strips = Draft_rules::line(['dr_qty_text' => '10 BOX', 'price' => 4092, 'amount' => 40920, 'factor' => 10000]);
        $this->assertSame([10000, 10000, 100000, 409], [$strips['dr_qty'], $strips['pack_factor'], $strips['units_here'], $strips['cost']]);
        // a box with a remainder: 1 X 30 — 20 TAB is 1.667 boxes of 30, 50 tablets exactly
        $rest = Draft_rules::line(['dr_qty_text' => '1 X 30 — 20 TAB', 'price' => 38845, 'amount' => 64745]);
        $this->assertSame([1667, 30000, 50000], [$rest['dr_qty'], $rest['pack_factor'], $rest['units_here']]);
        $this->assertSame(['no_item'], $rest['flags'], 'it adds up; only its item is still to pick');
    }

    public function test_the_branches_split_and_the_flags(): void
    {
        $split = Draft_rules::line(['dr_qty_text' => '2 X 12', 'price' => 33712, 'amount' => 67424, 'qty_here' => 1000, 'qty_other' => null, 'item_id' => 5, 'item_cost' => 2800]);
        $this->assertSame([1000, 1000, 12000, []], [$split['qty_here'], $split['qty_other'], $split['units_here'], $split['flags']]);
        $wrong = Draft_rules::line(['dr_qty_text' => '2 X 12', 'price' => 33712, 'amount' => 67424, 'qty_here' => 1000, 'qty_other' => 2000, 'item_id' => 5, 'item_cost' => 2800]);
        $this->assertSame(['split'], $wrong['flags']);
        $this->assertSame(['arith', 'no_item'], Draft_rules::line(['dr_qty_text' => '5 BOT', 'price' => 1000, 'amount' => 4321])['flags']);
        $this->assertSame(['no_price', 'no_item'], Draft_rules::line(['dr_qty_text' => '5 BOT', 'price' => 0, 'amount' => 5000])['flags']);
        // a cost per shop unit far from the item's cost is only marked ("1 X 12" must not quietly be one piece)
        $far = Draft_rules::line(['dr_qty_text' => '1 X 12', 'price' => 39312, 'amount' => 39312, 'item_id' => 5, 'item_cost' => 39312]);
        $this->assertSame(['price'], $far['flags']);
        $this->assertNotContains('price', Draft_rules::BLOCKING);
        // nothing here (all for the other branches): no item needed
        $this->assertSame([], Draft_rules::line(['dr_qty_text' => '3 BOT', 'price' => 1000, 'amount' => 3000, 'qty_here' => 0, 'qty_other' => 3000])['flags']);
    }

    public function test_shop_units_to_the_thousandth_with_a_box_kept_to_three_decimals(): void
    {
        $this->assertSame(50000, Draft_rules::shop_units(1667, 30000), '1.667 boxes of 30 are 50, not 50.01');
        $this->assertSame(24000, Draft_rules::shop_units(2000, 12000));
        $this->assertSame(1500, Draft_rules::shop_units(1500, 1000), 'a half really typed stays a half');
        $this->assertSame(600000, Draft_rules::shop_units(1200, 500000));
    }

    public function test_the_pages_add_up_and_chain_and_what_keeps_a_draft_from_going(): void
    {
        $draft = ['supplier_id' => 3, 'location_id' => 1, 'dr_no' => '1068780', 'dr_date' => '2026-03-18'];
        $pages = [['page' => 1, 'page_total' => 3000, 'running_total' => 3000], ['page' => 2, 'page_total' => 2000, 'running_total' => 5000]];
        $lines = [['page' => 1, 'line' => 1, 'amount' => 1000, 'dr_text' => 'A', 'flags' => []], ['page' => 1, 'line' => 2, 'amount' => 2000, 'dr_text' => 'B', 'flags' => []],
            ['page' => 2, 'line' => 1, 'amount' => 2000, 'dr_text' => 'C', 'flags' => ['price']]];
        $c = Draft_rules::checks($draft, $pages, $lines);
        $this->assertSame([], $c['problems']);
        $this->assertSame(5000, $c['total']);
        $this->assertSame([true, true], [$c['pages'][2]['sum_ok'], $c['pages'][2]['chain_ok']]);
        // a line read wrong on page 2: its sum, the chain no more (its own running total), the line's flag
        $lines[2]['amount'] = 1900;
        $lines[2]['flags'] = ['arith'];
        $pages[1]['running_total'] = 5100;
        $keys = array_column(Draft_rules::checks($draft + ['dr_no' => ''], $pages, $lines)['problems'], 'key');
        $this->assertSame(['rpos_drafts_problem_arith', 'rpos_drafts_problem_page_sum', 'rpos_drafts_problem_chain'], $keys);
        $none = array_column(Draft_rules::checks(['supplier_id' => 0, 'location_id' => 1, 'dr_no' => '', 'dr_date' => ''], [], [])['problems'], 'key');
        $this->assertSame(['rpos_drafts_problem_no_lines', 'rpos_drafts_problem_supplier', 'rpos_drafts_problem_dr_no', 'rpos_drafts_problem_date'], $none);
    }

    public function test_the_approver_is_never_the_uploader_the_last_editor_or_the_submitter(): void
    {
        $d = ['status' => 'submitted', 'created_by' => 5, 'updated_by' => 6, 'submitted_by' => 7];
        foreach ([5, 6, 7, 0] as $who) {
            $this->assertSame('rpos_drafts_refused_self', Draft_rules::approval_refusal($d, $who), (string) $who);
        }
        $this->assertNull(Draft_rules::approval_refusal($d, 2));
        $this->assertSame('rpos_drafts_refused_not_submitted', Draft_rules::approval_refusal(['status' => 'draft'] + $d, 2));
        $this->assertSame('rpos_drafts_refused_not_submitted', Draft_rules::approval_refusal(['status' => 'approved'] + $d, 2));
    }

    public function test_when_a_waiting_draft_tells_the_owner_and_the_expiry_as_printed(): void
    {
        $this->assertSame('2026-03-20 00:00:00', Draft_rules::overdue_at(['dr_date' => '2026-03-18', 'created_at' => '2026-03-18 09:00:00']), '24 hours after the DR\'s day');
        $this->assertSame('2026-03-19 09:00:00', Draft_rules::overdue_at(['dr_date' => '', 'created_at' => '2026-03-18 09:00:00']));
        $this->assertSame('2027-11-30', Draft_rules::expiry('2027/11'));
        $this->assertSame('2028-02-29', Draft_rules::expiry('02/2028'));
        $this->assertSame('', Draft_rules::expiry('/'));
        $this->assertSame('2027/11', Draft_rules::expiry_input('2027-11-30'));
        $this->assertSame('2027-11-15', Draft_rules::expiry_input('2027-11-15'));
        $this->assertSame('RM AMOXICILLIN 500MG CAP', Draft_rules::dr_key('  rm  amoxicillin 500mg   cap '));
        $this->assertSame('1.667', Draft_rules::qty_text(1667));
        $this->assertSame('2', Draft_rules::qty_text(2000));
    }

    public function test_item_suggestions_need_the_brand_and_no_conflict(): void
    {
        $items = [
            ['item_id' => 1, 'name' => 'SAMPLEGESIC 500MG TABLET', 'cost' => 450],
            ['item_id' => 2, 'name' => 'SAMPLEGESIC 250MG SYRUP 60ML', 'cost' => 9000],
            ['item_id' => 3, 'name' => 'OTHERBRAND PARACETAMOL 500MG TABLET', 'cost' => 300],
            ['item_id' => 4, 'name' => 'SAMPLEGESIC 120MG SYRUP 60ML', 'cost' => 8000],
            ['item_id' => 5, 'name' => 'AMOXICILLIN 500MG CAPSULE RITEMED', 'cost' => 600],
            ['item_id' => 6, 'name' => 'SAMPLEVAPO STICK', 'cost' => 5000],
            ['item_id' => 7, 'name' => 'SAMPLEVAPO INHALER', 'cost' => 5000],
        ];
        $s = Draft_match::suggest('SAMPLEGESIC 250MG 60ML ORANGE', $items, 9100.0);
        $this->assertSame([2], array_column($s, 'item_id'), 'the 120MG syrup and the tablets conflict; another brand never counts');
        $this->assertTrue($s[0]['first']);
        // RM X: RITEMED and the item has X
        $this->assertSame([5], array_column(Draft_match::suggest('RM AMOXICILLIN 500MG CAP', $items, 625.0), 'item_id'));
        // STICK vs INHALER
        $this->assertSame([7], array_column(Draft_match::suggest('SAMPLEVAPO INHALER', $items, null), 'item_id'));
        // the cost far off: marked, never the first offered
        $off = Draft_match::suggest('SAMPLEGESIC 250MG 60ML ORANGE', $items, 900.0);
        $this->assertTrue($off[0]['price_off']);
        $this->assertFalse($off[0]['first']);
        $this->assertSame('variant', Draft_match::conflict(Draft_match::tokens('SAMPLE ALCOHOL ISOPROPYL 500ML'), Draft_match::tokens('SAMPLE ALCOHOL ETHYL 500ML')));
        $this->assertSame('strength', Draft_match::conflict(Draft_match::tokens('X 500MG'), Draft_match::tokens('X 250MG')));
        $this->assertSame(['RITEMED', 'AMOXICILLIN', '500MG', 'CAPSULE'], Draft_match::tokens('RM AMOXICILLIN 500 MG CAP'));
        $this->assertTrue(Draft_match::price_ok(1300.0, 1000));
        $this->assertFalse(Draft_match::price_ok(1500.0, 1000));
    }

    public function test_an_attached_dr_needs_its_number_and_date_and_lines_that_add_up(): void
    {
        $checks = Draft_rules::checks(['supplier_id' => 0, 'location_id' => 0, 'dr_no' => '', 'dr_date' => ''], [], []);
        $this->assertSame(['rpos_drafts_problem_dr_no', 'rpos_drafts_problem_date'], array_column(Draft_rules::attach_problems($checks['problems']), 'key'), 'no lines, no supplier, no branch: still fine');
        $line = ['line_id' => 1, 'page' => 1, 'line' => 1, 'dr_text' => 'X', 'amount' => 1000, 'flags' => ['arith', 'no_item']];
        $checks = Draft_rules::checks(['supplier_id' => 4, 'location_id' => 1, 'dr_no' => '3001', 'dr_date' => '2026-03-01'], [['page' => 1, 'page_total' => 2000, 'running_total' => 0]], [$line]);
        $this->assertSame(['rpos_drafts_problem_arith', 'rpos_drafts_problem_page_sum'], array_column(Draft_rules::attach_problems($checks['problems']), 'key'), 'a line typed must read as the DR does');
    }

    public function test_the_person_who_made_a_receiving_attaches_its_dr_in_its_first_24_hours(): void
    {
        $now = new DateTimeImmutable('2026-03-19 09:00:00');
        $this->assertTrue(Draft_rules::attach_own(3, '2026-03-18 09:00:00', 3, $now), 'exactly 24 hours');
        $this->assertFalse(Draft_rules::attach_own(3, '2026-03-18 08:59:59', 3, $now));
        $this->assertFalse(Draft_rules::attach_own(3, '2026-03-19 08:00:00', 4, $now), 'someone else');
        $this->assertFalse(Draft_rules::attach_own(0, '2026-03-19 08:00:00', 0, $now), 'no one');
        $this->assertFalse(Draft_rules::attach_own(3, 'not a time', 3, $now));
    }

    public function test_the_receivings_dr_is_worded_in_both_languages(): void
    {
        foreach (['rpos_drafts', 'rpos_papers', 'rpos_receivings'] as $file) {
            $keys = [];
            foreach (['en-US', 'tl-PH'] as $locale) {
                $lang = [];
                require __DIR__ . '/../language/' . $locale . '/' . $file . '_lang.php';
                $keys[$locale] = array_keys($lang);
                foreach ($lang as $key => $text) {
                    $this->assertNotSame('', trim((string) $text), $locale . ' ' . $key);
                }
            }
            $this->assertSame($keys['en-US'], $keys['tl-PH'], $file . ': the same keys in the same order');
            if ($file === 'rpos_drafts') {
                foreach (Draft_rules::STATUSES as $status) {
                    foreach (['rpos_drafts_status_', 'rpos_drafts_status_help_', 'rpos_drafts_tab_'] as $prefix) {
                        $this->assertContains($prefix . $status, $keys['en-US'], 'every status is worded');
                    }
                }
                foreach (['approved', 'attached', 'historical'] as $how) {
                    $this->assertContains('rpos_drafts_panel_how_' . $how, $keys['en-US']);
                }
            }
        }
    }
}
