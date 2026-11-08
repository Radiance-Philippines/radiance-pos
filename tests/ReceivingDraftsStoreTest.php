<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;

/*
 * Receiving drafts on a real SQLite shop file (migrations/0001 + 0031 + 0032, the tests' shop_ prefix;
 * modules/receiving_drafts/lib/Draft_store): a DR read off its text, checked, submitted and approved by someone else;
 * no stock moves before the approval, and then only through the receiving engine (core/Pos/Receiving) with the
 * supplier, the DR number as the reference and a comment naming the uploader and the approver; self-approval is
 * refused (the uploader, the last editor, the submitter); a rejected draft moves nothing; the activity rows; the
 * supplier's wording learned and used on the next DR; a historical DR; the owner told of a draft waiting too long.
 * #205 (migrations/0035): the receiving an approval made is linked to its DR; a DR attached to a receiving made by hand
 * is linked and moves no stock, never goes for approval, and who may attach one; tools/attach-historical-drs.php
 * (a dry run, a run, the same run again).
 * A made-up supplier, made-up items, made-up figures.
 */
require_once __DIR__ . '/../modules/receiving_drafts/lib/Draft_store.php';

final class ReceivingDraftsStoreTest extends TestCase
{
    private const DR = [
        'SAMPLE DISTRIBUTION INC', 'Order No.: 1068780', 'Date: 03/18/2026', 'Instruction: PO 3 - SEPARATE', 'Page 1 of 1',
        'QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT', 'Fourth Floor',
        '100 TAB SAMPLEGESIC 500MG TAB L0001 2027/11 4.50 450.00',
        '2 X 6 SAMPLE BALM 10G B0002 2027/09 216.00 432.00',
        '3 BOT SAMPLE SYRUP 60ML - / 10.00 30.00',
        'Page Total: 912.00', 'VAT Inclusive Running Total (PhP): 912.00',
    ];
    private const OWNER = 1;
    private const CLERK = 2;
    private const ADMIN = 3;
    private const SUPPLIER = 4;
    private const NOW = '2026-03-18 15:00:00';

    private Db $db;
    private string $file;
    private Draft_store $store;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        Lang::use('en-US');
        $this->file = sys_get_temp_dir() . '/rpos-drafts-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('receiving_drafts', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec(preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"shop_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_schema.sql')));
        rpos_test_live_tables($db);
        $person = static fn (string $first, string $last): array => ['first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => ''];
        foreach ([['Olivia', 'Owner'], ['Carlo', 'Clerk'], ['Ana', 'Admin'], ['Sample', 'Distribution']] as [$first, $last]) {
            $db->insert('people', $person($first, $last));
        }
        foreach ([self::OWNER => 'owner', self::CLERK => 'clerk', self::ADMIN => 'admin'] as $id => $user) {
            $db->insert('employees', ['username' => $user, 'password' => 'x', 'person_id' => $id]);
        }
        $db->insert('suppliers', ['person_id' => self::SUPPLIER, 'company_name' => 'SAMPLE DISTRIBUTION INC', 'agency_name' => '', 'category' => 0]);
        $db->insert('stock_locations', ['location_name' => 'main', 'deleted' => 0]);
        foreach (['receivings', 'config'] as $sort => $module) {
            $db->insert('modules', ['name_lang_key' => 'module_' . $module, 'desc_lang_key' => 'module_' . $module . '_desc', 'sort' => $sort + 1, 'module_id' => $module]);
            $db->insert('permissions', ['permission_id' => $module, 'module_id' => $module]);
        }
        $db->insert('permissions', ['permission_id' => 'receivings_main', 'module_id' => 'receivings', 'location_id' => 1]);
        $db->insert('permissions', ['permission_id' => 'receivings_approve', 'module_id' => 'receivings']);
        foreach ([[self::OWNER, 'config'], [self::OWNER, 'receivings'], [self::OWNER, 'receivings_main'], [self::OWNER, 'receivings_approve'],
                  [self::CLERK, 'receivings'], [self::CLERK, 'receivings_main'], [self::ADMIN, 'receivings_approve'], [self::ADMIN, 'receivings']] as [$id, $permission]) {
            $db->insert('grants', ['permission_id' => $permission, 'person_id' => $id, 'menu_group' => 'home']);
        }
        $item = static fn (string $name, int $cost, int $srp): array => ['name' => $name, 'description' => '', 'category' => 'MEDICINE', 'item_type' => 0, 'stock_type' => 0,
            'supplier_id' => self::SUPPLIER, 'item_number' => null, 'cost_price' => $cost, 'unit_price' => $srp, 'reorder_level' => 0, 'receiving_quantity' => 1000,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'deleted' => 0, 'hsn_code' => '', 'qty_per_pack' => 1000, 'pack_name' => 'Each', 'low_sell_item_id' => 0];
        $db->insert('items', $item('SAMPLEGESIC 500MG TABLET', 450, 600));
        $db->insert('items', $item('SAMPLE BALM 10G', 3600, 4500));
        $db->insert('items', $item('SAMPLE SYRUP 60ML', 1000, 1400));
        $db->insert('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 5000]);
        foreach (['currency_symbol' => '₱', 'currency_decimals' => '2', 'tax_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1',
                  'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A', 'default_receivings_discount' => '0', 'default_receivings_discount_type' => '0'] as $key => $value) {
            $db->insert('app_config', ['key' => $key, 'value' => $value]);
        }
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'quantity_decimals' => '0', 'thousands_separator' => '1']);
        $this->db = $db;
        $this->store = new Draft_store($db);
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
    }

    /** the clerk uploads the DR, reads it, picks each line's item (unless remembered) and $submitter submits it */
    private function submitted(int $submitter = self::CLERK, array $text = self::DR): int
    {
        $id = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW);
        $this->store->add_page($id, null, self::CLERK, self::NOW);
        $read = $this->store->read_page($id, 1, $text, self::CLERK, self::NOW);
        $this->assertSame(3, $read['lines']);
        $this->pick($id, self::CLERK);
        $this->assertNull($this->store->submit($id, $submitter, self::NOW));

        return $id;
    }

    /** each line's item picked as the check step posts it */
    private function pick(int $id, int $who): void
    {
        $items = ['SAMPLEGESIC 500MG TAB' => 1, 'SAMPLE BALM 10G' => 2, 'SAMPLE SYRUP 60ML' => 3];
        $posted = [];
        foreach ($this->store->lines($id) as $l) {
            $posted[(int) $l['line_id']] = ['dr_qty_text' => (string) $l['dr_qty_text'], 'dr_text' => (string) $l['dr_text'], 'lot' => (string) $l['lot'], 'expiry' => (string) $l['expiry'],
                'price' => (int) $l['price'], 'amount' => (int) $l['amount'], 'item_id' => (int) $l['item_id'] ?: $items[(string) $l['dr_text']], 'factor' => 1000, 'qty_here' => null, 'qty_other' => null];
        }
        $this->store->save_lines($id, $posted, [1 => ['page_total' => 91200, 'running_total' => 91200]], $who, self::NOW);
    }

    private function stock(int $item): int
    {
        return (int) $this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :i AND location_id = 1', ['i' => $item]);
    }

    private function actions(): array
    {
        return array_column($this->db->select('SELECT action FROM {rpos_activity} ORDER BY activity_id'), 'action');
    }

    private function approve(int $id, int $who): array
    {
        return $this->store->approve($id, $who, '2026-03-18 16:00:00', static fn (int $r): string => 'http://shop/receivings/receipt/' . $r);
    }

    public function test_the_dr_is_read_into_the_draft_with_its_header_and_page_totals(): void
    {
        $id = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW);
        $this->store->add_page($id, null, self::CLERK, self::NOW);
        $this->store->read_page($id, 1, self::DR, self::CLERK, self::NOW);
        $d = $this->store->draft($id);
        $this->assertSame(['1068780', '1068780', '2026-03-18', 'PO 3 - SEPARATE', 'draft'], [$d['dr_no'], $d['ref_key'], $d['dr_date'], $d['instruction'], $d['status']]);
        $page = $this->store->pages($id)[0];
        $this->assertSame([91200, 91200], [(int) $page['page_total'], (int) $page['running_total']]);
        $balm = $this->db->row("SELECT * FROM {rpos_receiving_draft_lines} WHERE dr_text = 'SAMPLE BALM 10G'");
        $this->assertSame(['2 X 6', 2000, 'X6', 6000, 2000, 0, '2027-09-30', 'B0002', 'Fourth Floor', 3600, 'no_item'],
            [$balm['dr_qty_text'], (int) $balm['dr_qty'], $balm['dr_unit'], (int) $balm['pack_factor'], (int) $balm['qty_here'], (int) $balm['qty_other'], $balm['expiry'], $balm['lot'], $balm['section'], (int) $balm['cost'], $balm['flag']]);
        $w = $this->store->worked_out($d);
        $this->assertSame(91200, $w['checks']['total']);
        $this->assertSame(['rpos_drafts_problem_no_item', 'rpos_drafts_problem_no_item', 'rpos_drafts_problem_no_item'], array_column($w['checks']['problems'], 'key'));
        // the suggestions offered for a line not matched yet (same brand, the same size)
        $balm_line = array_values(array_filter($w['lines'], static fn (array $l): bool => $l['dr_text'] === 'SAMPLE BALM 10G'))[0];
        $this->assertSame([2], array_column($this->store->suggestions($balm_line), 'item_id'));
    }

    public function test_no_stock_moves_until_someone_else_approves_then_the_engine_receives_it(): void
    {
        $id = $this->submitted();
        $this->assertSame('submitted', $this->store->draft($id)['status']);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'), 'a submitted draft is no receiving');
        $this->assertSame([5000, 0, 0], [$this->stock(1), $this->stock(2), $this->stock(3)]);

        $done = $this->approve($id, self::OWNER);
        $this->assertArrayHasKey('receiving_id', $done);
        $r = $this->db->row('SELECT * FROM {receivings} WHERE receiving_id = :id', ['id' => $done['receiving_id']]);
        $this->assertSame([self::SUPPLIER, '1068780', self::CLERK, 'Due'], [(int) $r['supplier_id'], $r['reference'], (int) $r['employee_id'], $r['payment_type']]);
        $this->assertSame('Upload DR 1068780 (draft ' . $id . '): received by Carlo Clerk, approved by Olivia Owner', $r['comment']);
        // 100 tablets, 2 boxes of 6, 3 bottles, each at its DR cost per shop unit
        $this->assertSame([105000, 12000, 3000], [$this->stock(1), $this->stock(2), $this->stock(3)]);
        $lines = $this->db->select('SELECT item_id, quantity_purchased, receiving_quantity, item_cost_price, expiration FROM {receivings_items} WHERE receiving_id = :id ORDER BY item_id', ['id' => $done['receiving_id']]);
        $this->assertSame([[1, 100000, 1000, 450, '2027-11-30'], [2, 2000, 6000, 3600, '2027-09-30'], [3, 3000, 1000, 1000, null]],
            array_map(static fn (array $l): array => [(int) $l['item_id'], (int) $l['quantity_purchased'], (int) $l['receiving_quantity'], (int) $l['item_cost_price'], $l['expiration']], $lines));
        $d = $this->store->draft($id);
        $this->assertSame(['approved', self::OWNER, (int) $done['receiving_id'], 91200], [$d['status'], (int) $d['approved_by'], (int) $d['receiving_id'], (int) $d['total']]);
        // the receiving module's own rows came with it (its inventory movements, its notice, its activity row)
        $this->assertSame(3, (int) $this->db->value("SELECT COUNT(*) FROM {inventory} WHERE trans_comment = :c", ['c' => 'RECV ' . $done['receiving_id']]));
        $actions = $this->actions();
        foreach (['receiving.draft.created', 'receiving.draft.edited', 'receiving.draft.submitted', 'receiving.completed', 'receiving.draft.approved'] as $action) {
            $this->assertContains($action, $actions, $action);
        }
        // approved twice: refused, nothing more moves
        $this->assertSame(['refused' => 'rpos_drafts_refused_not_submitted'], $this->approve($id, self::ADMIN));
        $this->assertSame(105000, $this->stock(1));
    }

    public function test_the_uploader_the_last_editor_and_the_submitter_never_approve(): void
    {
        // the clerk uploads and submits: the clerk is refused
        $id = $this->submitted();
        $this->assertSame(['refused' => 'rpos_drafts_refused_self'], $this->approve($id, self::CLERK));
        // the owner changed it (took it back, picked the items again) and the clerk submitted it: the owner is refused too
        $this->assertTrue($this->store->reopen($id, self::OWNER, self::NOW));
        $this->pick($id, self::OWNER);
        $this->assertNull($this->store->submit($id, self::CLERK, self::NOW));
        $this->assertSame(['refused' => 'rpos_drafts_refused_self'], $this->approve($id, self::OWNER));
        $this->assertSame('rpos_drafts_refused_self', $this->store->reject($id, self::OWNER, 'no', self::NOW));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));
        // the admin did none of it: approved
        $this->assertArrayHasKey('receiving_id', $this->approve($id, self::ADMIN));
        // the submitter of another DR (the owner) cannot approve it either
        $other = $this->submitted(self::OWNER);
        $this->assertSame(['refused' => 'rpos_drafts_refused_self'], $this->approve($other, self::OWNER));
    }

    public function test_a_rejected_draft_moves_nothing(): void
    {
        $id = $this->submitted();
        $this->assertNull($this->store->reject($id, self::OWNER, 'Line 2 is 1 box on the photo', '2026-03-18 16:00:00'));
        $d = $this->store->draft($id);
        $this->assertSame(['rejected', 'Line 2 is 1 box on the photo', self::OWNER, 0], [$d['status'], $d['reason'], (int) $d['approved_by'], (int) $d['receiving_id']]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));
        $this->assertSame([5000, 0, 0], [$this->stock(1), $this->stock(2), $this->stock(3)]);
        $this->assertSame(['refused' => 'rpos_drafts_refused_not_submitted'], $this->approve($id, self::ADMIN), 'a rejected draft is never approved as it is');
        $this->assertContains('receiving.draft.rejected', $this->actions());
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_supplier_item_aliases}'), 'nothing learned from a rejected DR');
        // opened again, it is a draft to correct
        $this->assertTrue($this->store->reopen($id, self::CLERK, self::NOW));
        $this->assertSame('draft', $this->store->draft($id)['status']);
    }

    public function test_a_draft_that_does_not_add_up_cannot_be_submitted(): void
    {
        $text = self::DR;
        $text[8] = '2 X 6 SAMPLE BALM 10G B0002 2027/09 216.00 423.00';
        $id = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW);
        $this->store->add_page($id, null, self::CLERK, self::NOW);
        $this->store->read_page($id, 1, $text, self::CLERK, self::NOW);
        $this->pick($id, self::CLERK);
        $problems = $this->store->submit($id, self::CLERK, self::NOW);
        $this->assertSame(['rpos_drafts_problem_arith', 'rpos_drafts_problem_page_sum'], array_column((array) $problems, 'key'));
        $this->assertSame('draft', $this->store->draft($id)['status']);
        // no supplier: not submitted either
        $text[8] = self::DR[8];
        $plain = $this->store->create(1, 0, self::CLERK, self::NOW);
        $this->store->add_page($plain, null, self::CLERK, self::NOW);
        $this->store->read_page($plain, 1, $text, self::CLERK, self::NOW);
        $this->pick($plain, self::CLERK);
        $this->assertContains('rpos_drafts_problem_supplier', array_column((array) $this->store->submit($plain, self::CLERK, self::NOW), 'key'));
    }

    public function test_the_suppliers_wording_is_learned_on_approval_and_used_on_the_next_dr(): void
    {
        $this->approve($this->submitted(), self::OWNER);
        $aliases = $this->db->select('SELECT supplier_id, dr_key, item_id, pack_factor, uses FROM {rpos_supplier_item_aliases} ORDER BY item_id');
        $this->assertSame([[self::SUPPLIER, 'SAMPLEGESIC 500MG TAB', 1, 1000, 1], [self::SUPPLIER, 'SAMPLE BALM 10G', 2, 1000, 1], [self::SUPPLIER, 'SAMPLE SYRUP 60ML', 3, 1000, 1]],
            array_map(static fn (array $a): array => [(int) $a['supplier_id'], $a['dr_key'], (int) $a['item_id'], (int) $a['pack_factor'], (int) $a['uses']], $aliases));
        // the next DR from the supplier: each line comes matched (the balm now as single pieces: the factor is per piece)
        $next = self::DR;
        $next[8] = '12 PCS SAMPLE BALM 10G B0003 2027/12 36.00 432.00';
        $id = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW);
        $this->store->add_page($id, null, self::CLERK, self::NOW);
        $this->store->read_page($id, 1, $next, self::CLERK, self::NOW);
        $lines = $this->store->lines($id);
        $this->assertSame([1, 2, 3], array_map('intval', array_column($lines, 'item_id')));
        $this->assertSame(['alias', 'alias', 'alias'], array_column($lines, 'matched'));
        $this->assertSame(12000, (int) $lines[1]['qty_here'] * (int) $lines[1]['pack_factor'] / 1000);
        $this->assertNull($this->store->submit($id, self::CLERK, self::NOW));
        $this->approve($id, self::ADMIN);
        $this->assertSame([2, 2, 2], array_map('intval', array_column($this->db->select('SELECT uses FROM {rpos_supplier_item_aliases} ORDER BY item_id'), 'uses')));
        $this->assertSame(24000, $this->stock(2));
        // another supplier's same wording is not this one's
        $this->assertNull($this->store->alias(99, 'SAMPLE BALM 10G'));
    }

    public function test_a_historical_dr_never_moves_stock_and_is_never_approved(): void
    {
        $id = $this->store->create(1, self::SUPPLIER, self::OWNER, self::NOW);
        $this->store->add_page($id, null, self::OWNER, self::NOW);
        $this->store->read_page($id, 1, self::DR, self::OWNER, self::NOW);
        // its items may stay unmatched
        $this->assertNull($this->store->historical($id, self::OWNER, self::NOW));
        $d = $this->store->draft($id);
        $this->assertSame(['historical', 91200], [$d['status'], (int) $d['total']]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'));
        $this->assertSame(['refused' => 'rpos_drafts_refused_not_submitted'], $this->approve($id, self::ADMIN));
        $this->assertContains('receiving.draft.historical', $this->actions());
    }

    public function test_a_draft_still_waiting_a_day_after_its_dr_tells_the_owner_and_admin_once(): void
    {
        $id = $this->submitted();
        $url = static fn (int $d): string => 'http://shop/receiving_drafts/show/' . $d;
        $this->assertSame(0, $this->store->notify_overdue('2026-03-19 20:00:00', $url), 'not yet: the DR\'s day and 24 hours after it');
        $this->assertSame(1, $this->store->notify_overdue('2026-03-20 08:00:00', $url));
        $notice = $this->db->row('SELECT * FROM {notices} ORDER BY notice_id DESC LIMIT 1');
        $this->assertSame('WARNING', $notice['category']);
        $this->assertStringContainsString('DR 1068780 (SAMPLE DISTRIBUTION INC) still waits for approval', html_entity_decode((string) $notice['title']));
        $this->assertStringContainsString('receiving_drafts/show/' . $id, (string) $notice['title']);
        $this->assertSame(['receiving_drafts/show', $id], [$notice['target_route'], $notice['target_id']], 'its place (#207): the board\'s button opens this DR');
        $this->assertSame([self::OWNER, self::ADMIN], array_map('intval', array_column($this->db->select('SELECT person_id FROM {notice_persons} WHERE notice_id = :n ORDER BY person_id', ['n' => (int) $notice['notice_id']]), 'person_id')));
        $this->assertSame(0, $this->store->notify_overdue('2026-03-21 08:00:00', $url), 'once');
        $this->assertSame('2026-03-20 08:00:00', $this->store->draft($id)['notified_at']);
        // an approved one is never told about
        $this->approve($this->submitted(), self::OWNER);
        $this->assertSame(0, $this->store->notify_overdue('2026-04-30 08:00:00', $url));
    }

    public function test_the_alias_seed_is_additive(): void
    {
        $rows = [['dr_text' => 'SAMPLE BALM 10G', 'item_id' => 2, 'pack_factor' => 1000], ['dr_text' => 'SAMPLE SYRUP  60ML', 'item_id' => 3, 'pack_factor' => 1000], ['dr_text' => 'NO SUCH', 'item_id' => 99, 'pack_factor' => 1000]];
        $this->assertSame(2, $this->store->seed_aliases(self::SUPPLIER, $rows, self::OWNER, self::NOW));
        $this->assertSame(0, $this->store->seed_aliases(self::SUPPLIER, [['dr_text' => 'sample balm 10g', 'item_id' => 1, 'pack_factor' => 5000]], self::OWNER, self::NOW), 'a wording the shop has stays');
        $this->assertSame(2, (int) $this->store->alias(self::SUPPLIER, 'sample balm 10g')['item_id']);
        $this->assertSame(3, (int) $this->store->alias(self::SUPPLIER, 'SAMPLE SYRUP 60ML')['item_id']);
        $this->assertContains('receiving.aliases.seeded', $this->actions());
    }

    public function test_the_seed_tool_reads_its_csv_and_adds_what_is_new(): void
    {
        require_once __DIR__ . '/../tools/seed-dr-aliases.php';
        $csv = sys_get_temp_dir() . '/rpos-aliases-' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($csv, "dr_description,item_id,pack_factor\nSAMPLE BALM 10G,2,1000\n\"SAMPLEGESIC 500MG TAB\",1,\nNO ITEM,abc,1000\nGONE ITEM,99,1000\n");
        try {
            $this->assertSame(['read' => 3, 'bad' => 1, 'added' => 2, 'kept' => 1], rpos_seed_aliases($this->db, $csv, self::SUPPLIER, self::OWNER, true), 'a dry run writes nothing');
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_supplier_item_aliases}'));
            $this->assertSame(['read' => 3, 'bad' => 1, 'added' => 2, 'kept' => 1], rpos_seed_aliases($this->db, $csv, self::SUPPLIER, self::OWNER, false));
            $this->assertSame(1000, (int) $this->store->alias(self::SUPPLIER, 'SAMPLEGESIC 500MG TAB')['pack_factor'], 'no factor: 1 shop unit a piece');
            $this->assertSame(0, rpos_seed_aliases($this->db, $csv, self::SUPPLIER, self::OWNER, false)['added'], 'again: nothing new');
            $this->expectException(RuntimeException::class);
            rpos_seed_aliases($this->db, $csv, 77, self::OWNER, false);
        } finally {
            @unlink($csv);
        }
    }

    // =================================================================================================================
    // #205: the DR belongs to its receiving
    // =================================================================================================================

    /** a receiving made by hand at the shop's branch: 10 tablets, its stock row by $who at $at */
    /**
     * With the shop's sync on (radiance-pos-apps#6; core/Sync/Ids), the drafts' own hand-written INSERTs (the wording
     * seed's INSERT ... SELECT, the learned wordings' upsert, a receiving's link to its DR) give their new rows ids below
     * the devices' blocks, as Db::insert does, even with a device's rows already in those tables
     */
    public function test_with_the_sync_on_the_drafts_own_inserts_stay_below_the_devices_blocks(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE shop_rpos_sync_self (id INTEGER PRIMARY KEY CHECK (id = 1), node INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec('INSERT INTO shop_rpos_sync_self (id, node, enabled) VALUES (1, 0, 1)');
        $pdo->exec('CREATE TABLE shop_rpos_sync_ids (tbl TEXT PRIMARY KEY, last INTEGER NOT NULL)');
        \Radiance\Sync\Ids::forget();
        try {
            // a device's rows already there, in its block
            $pdo->exec("INSERT INTO shop_rpos_supplier_item_aliases (alias_id, supplier_id, dr_key, dr_text, item_id, pack_factor, uses, last_at, added_by) VALUES (10000000005, 99, 'DEVICE', 'device', 1, 1000, 1, '" . self::NOW . "', 1)");
            $pdo->exec("INSERT INTO shop_rpos_receiving_dr_links (link_id, receiving_id, draft_id, how, linked_by, linked_at) VALUES (10000000005, 10000000001, 10000000001, 'approved', 1, '" . self::NOW . "')");
            $this->assertSame(1, $this->store->seed_aliases(self::SUPPLIER, [['dr_text' => 'SAMPLE BALM 10G', 'item_id' => 2, 'pack_factor' => 1000]], self::OWNER, self::NOW));
            // an approval learns the wordings and links the receiving it made to its DR
            $this->approve($this->submitted(), self::OWNER);
            $aliases = array_map('intval', array_column($this->db->select('SELECT alias_id FROM {rpos_supplier_item_aliases} WHERE alias_id <> 10000000005'), 'alias_id'));
            $links = array_map('intval', array_column($this->db->select('SELECT link_id FROM {rpos_receiving_dr_links} WHERE link_id <> 10000000005'), 'link_id'));
            $this->assertCount(3, $aliases, 'the seeded wording and the two learned');
            $this->assertCount(1, $links);
            foreach (array_merge($aliases, $links) as $id) {
                $this->assertLessThan(\Radiance\Sync\Tables::BLOCK, $id, 'a new id of the server stays below the devices\' blocks');
            }
            $this->assertSame(max($aliases), (int) $this->db->value("SELECT last FROM shop_rpos_sync_ids WHERE tbl = 'shop_rpos_supplier_item_aliases'"), 'the last id given is kept');
        } finally {
            \Radiance\Sync\Ids::forget();
        }
    }

    private function hand_receiving(int $id, int $who, string $at, string $reference = '2045777'): void
    {
        $this->db->insert('receivings', ['receiving_id' => $id, 'receiving_time' => $at, 'supplier_id' => self::SUPPLIER, 'employee_id' => $who, 'comment' => '', 'payment_type' => 'Cash', 'reference' => $reference]);
        $this->db->insert('receivings_items', ['receiving_id' => $id, 'item_id' => 1, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 10000, 'item_cost_price' => 450,
            'item_unit_price' => 600, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        $this->db->insert('inventory', ['trans_items' => 1, 'trans_user' => $who, 'trans_date' => $at, 'trans_comment' => 'RECV ' . $id, 'trans_location' => 1, 'trans_inventory' => 10000]);
    }

    /** @return list<array{0: int, 1: int, 2: string, 3: int}> the links: receiving, draft, how, by whom */
    private function links(): array
    {
        return array_map(static fn (array $r): array => [(int) $r['receiving_id'], (int) $r['draft_id'], (string) $r['how'], (int) $r['linked_by']],
            $this->db->select('SELECT * FROM {rpos_receiving_dr_links} ORDER BY link_id'));
    }

    public function test_approving_a_draft_links_the_receiving_it_made_to_its_dr(): void
    {
        $id = $this->submitted();
        $this->assertSame([], $this->links(), 'no link before the approval');
        $recv = (int) $this->approve($id, self::OWNER)['receiving_id'];
        $this->assertGreaterThan(0, $recv);
        $this->assertSame([[$recv, $id, 'approved', self::OWNER]], $this->links());
        $this->assertSame('2026-03-18 16:00:00', (string) $this->db->value('SELECT linked_at FROM {rpos_receiving_dr_links}'));
        $links = new Dr_links($this->db);
        $panel = $links->for_receiving($recv);
        $this->assertCount(1, $panel);
        $this->assertSame(['1068780', 'approved', 'SAMPLE DISTRIBUTION INC', 3, 1, []], [$panel[0]['dr_no'], $panel[0]['how'], $panel[0]['supplier_name'], count($panel[0]['lines']), count($panel[0]['pages']), $panel[0]['others']]);
        $this->assertSame([$recv], $links->receivings_of($id));
        $this->assertSame([$recv => [['draft_id' => $id, 'dr_no' => '1068780']]], $links->numbers([$recv, 999]));
        $this->assertSame([], $links->for_receiving(999), 'a receiving with no DR');
        // the DR's pages are its receiving's now: nothing filed in Supplier papers
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_supplier_papers}'));
        // a rejected draft links nothing
        $other = $this->submitted();
        $this->assertNull($this->store->reject($other, self::OWNER, 'wrong supplier', self::NOW));
        $this->assertCount(1, $this->links());
    }

    public function test_a_dr_attached_to_a_receiving_made_by_hand_is_linked_and_moves_no_stock(): void
    {
        $this->hand_receiving(7, self::CLERK, self::NOW);
        $links = new Dr_links($this->db);
        $r = $links->receiving(7);
        $this->assertSame([7, self::SUPPLIER, '2045777', 1, self::CLERK, self::NOW], [$r['receiving_id'], $r['supplier_id'], $r['reference'], $r['location_id'], $r['made_by'], $r['made_at']]);
        $this->assertNull($links->receiving(70));
        $before = [$this->stock(1), (int) $this->db->value('SELECT COUNT(*) FROM {inventory}'), (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'), (int) $this->db->value('SELECT COUNT(*) FROM {receivings_items}')];

        // started from the receiving: its branch, supplier, reference and day
        $id = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW, 7, ['dr_no' => '2045777', 'dr_date' => '2026-03-18']);
        $d = $this->store->draft($id);
        $this->assertSame(['draft', 7, '2045777', '2045777', '2026-03-18'], [$d['status'], (int) $d['attach_to'], $d['dr_no'], $d['ref_key'], $d['dr_date']]);
        $this->assertSame($id, $this->store->attaching(7));
        $this->assertNull($this->store->attaching(8));
        $this->store->add_page($id, null, self::CLERK, self::NOW);
        // it never goes for approval: that would receive its goods twice
        $this->assertSame('rpos_drafts_refused_attach_mode', $this->store->submit($id, self::CLERK, self::NOW)[0]['key']);
        $this->assertSame('rpos_drafts_refused_attach_mode', $this->store->historical($id, self::OWNER, self::NOW)[0]['key']);
        // its number and date are needed (its lines are not)
        $this->store->save_header($id, ['supplier_id' => self::SUPPLIER, 'location_id' => 1, 'dr_no' => '2045777', 'dr_date' => '', 'instruction' => ''], self::CLERK, self::NOW);
        $this->assertSame(['rpos_drafts_problem_date'], array_column($this->store->attach($id, self::CLERK, self::NOW), 'key'));
        $this->store->save_header($id, ['supplier_id' => self::SUPPLIER, 'location_id' => 1, 'dr_no' => '2045777', 'dr_date' => '2026-03-18', 'instruction' => ''], self::CLERK, self::NOW);
        // its lines read off the photo: kept as the DR has them, their items may stay unmatched
        $this->assertSame(3, $this->store->read_page($id, 1, self::DR, self::CLERK, self::NOW)['lines']);
        $this->assertNull($this->store->attach($id, self::CLERK, '2026-03-18 15:30:00'));

        $d = $this->store->draft($id);
        $this->assertSame(['attached', self::CLERK, 0, 91200], [$d['status'], (int) $d['submitted_by'], (int) $d['receiving_id'], (int) $d['total']]);
        $this->assertSame([[7, $id, 'attached', self::CLERK]], $this->links());
        $this->assertSame($before, [$this->stock(1), (int) $this->db->value('SELECT COUNT(*) FROM {inventory}'), (int) $this->db->value('SELECT COUNT(*) FROM {receivings}'), (int) $this->db->value('SELECT COUNT(*) FROM {receivings_items}')], 'no stock moved, no receiving made');
        $this->assertContains('receiving.draft.attached', $this->actions());
        $panel = $links->for_receiving(7);
        $this->assertSame(['2045777', 'attached', 3, 1], [$panel[0]['dr_no'], $panel[0]['how'], count($panel[0]['lines']), count($panel[0]['pages'])]);
        $this->assertNull($this->store->attaching(7));
        // done: attached again or approved, refused; nothing more moves
        $this->assertSame('rpos_drafts_refused_not_draft', $this->store->attach($id, self::CLERK, self::NOW)[0]['key']);
        $this->assertSame(['refused' => 'rpos_drafts_refused_not_submitted'], $this->approve($id, self::OWNER));
        $this->assertSame($before[0], $this->stock(1));
        // a DR being attached waits for no approval: the owner is never told it is overdue
        $this->store->create(1, self::SUPPLIER, self::CLERK, '2026-03-01 08:00:00', 7);
        $this->assertSame(0, $this->store->notify_overdue('2026-04-30 00:00:00', static fn (int $i): string => 'http://shop/receiving_drafts/show/' . $i));
        // the receiving gone: nothing to attach to
        $gone = $this->store->create(1, self::SUPPLIER, self::CLERK, self::NOW, 9, ['dr_no' => 'X1', 'dr_date' => '2026-03-18']);
        $this->assertSame('rpos_drafts_attach_gone', $this->store->attach($gone, self::CLERK, self::NOW)[0]['key']);
    }

    public function test_who_may_attach_a_dr_to_a_receiving(): void
    {
        $this->hand_receiving(8, self::CLERK, '2026-03-18 09:00:00');
        $this->db->insert('people', ['first_name' => 'Rita', 'last_name' => 'Receiver', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'rita', 'password' => 'x', 'person_id' => 5]);
        foreach (['receivings', 'receivings_main'] as $permission) {
            $this->db->insert('grants', ['permission_id' => $permission, 'person_id' => 5, 'menu_group' => 'home']);
        }
        $links = new Dr_links($this->db);
        $r = $links->receiving(8);
        $at = static fn (string $t): DateTimeImmutable => new DateTimeImmutable($t);
        $this->assertTrue($links->may_attach(self::CLERK, $r, $at('2026-03-19 08:59:00')), 'the one who made it, in its first 24 hours');
        $this->assertFalse($links->may_attach(self::CLERK, $r, $at('2026-03-19 09:00:01')), 'not after');
        $this->assertFalse($links->may_attach(5, $r, $at('2026-03-18 10:00:00')), 'another receiver never');
        $this->assertTrue($links->may_attach(self::OWNER, $r, $at('2026-06-01 10:00:00')), 'the owner (Settings), any time');
        $this->assertFalse($links->may_attach(self::ADMIN, $r, $at('2026-06-01 10:00:00')), 'Approve receivings alone is not changing receivings');
        $this->db->insert('permissions', ['permission_id' => 'receivings_edit', 'module_id' => 'receivings']);
        $this->db->insert('grants', ['permission_id' => 'receivings_edit', 'person_id' => self::ADMIN, 'menu_group' => '--']);
        $this->assertTrue($links->may_attach(self::ADMIN, $r, $at('2026-06-01 10:00:00')), 'Change or delete receivings, any time');
        $this->assertFalse($links->may_attach(0, $r, $at('2026-03-18 10:00:00')));
    }

    public function test_the_historical_drs_tool_dry_run_then_run_then_the_same_run_again(): void
    {
        require_once __DIR__ . '/../tools/attach-historical-drs.php';
        $base = sys_get_temp_dir() . '/rpos-hist-' . bin2hex(random_bytes(4));
        mkdir($base . '/photos', 0700, true);
        mkdir($base . '/tenant', 0700, true);
        foreach (['p1.png', 'p2.png', 'p3.png'] as $n => $name) {
            $img = imagecreatetruecolor(60, 40);
            imagefill($img, 0, 0, (int) imagecolorallocate($img, 200 + $n * 10, 220, 210));
            imagepng($img, $base . '/photos/' . $name);
        }
        $this->hand_receiving(11, self::CLERK, '2026-03-02 10:00:00', '');
        $this->hand_receiving(12, self::CLERK, '2026-03-02 10:05:00', '');
        $this->hand_receiving(13, self::CLERK, '2026-03-09 11:00:00', '');
        $line = static fn (int $line, string $text, int $item, int $qty, int $price): array => ['page' => 1, 'line' => $line, 'dr_text' => $text, 'dr_qty_text' => ($qty / 1000) . ' PC',
            'dr_qty' => $qty, 'dr_unit' => 'PC', 'price' => $price, 'amount' => intdiv($qty * $price, 1000), 'lot' => 'L' . $line, 'expiry' => '2027-11-30', 'item_id' => $item,
            'pack_factor' => 1000, 'qty_here' => $qty, 'qty_other' => 0, 'cost' => $price];
        file_put_contents($base . '/drs.json', json_encode(['supplier_name' => 'sample distribution inc', 'drs' => [
            ['dr_no' => '3001', 'dr_date' => '2026-03-01', 'instruction' => 'PO 7', 'total' => 9000, 'pages' => [['page' => 1, 'photo' => 'p1.png'], ['page' => 2, 'photo' => 'p2.png']],
                'lines' => [$line(1, 'SAMPLEGESIC 500MG TAB', 1, 10000, 450), $line(2, 'SAMPLE THING', 99, 1000, 4500)]],
            ['dr_no' => '3002', 'dr_date' => '2026-03-08', 'instruction' => '', 'total' => 4500, 'pages' => [['page' => 1, 'photo' => 'p3.png']], 'lines' => [$line(1, 'SAMPLEGESIC 500MG TAB', 1, 10000, 450)]],
        ]]));
        // one DR behind two receivings (one item each); a receiving the shop does not have; a DR the JSON does not have; a row that does not read
        file_put_contents($base . '/links.csv', "receiving_id,dr_no\n11,3001\n12,3001\n13,3002\n77,3002\n13,9999\nabc,3001\n");
        $said = [];
        $say = static function (string $l) use (&$said): void {
            $said[] = $l;
        };
        try {
            $json = rpos_historical_read_json($base . '/drs.json', $base . '/photos');
            $csv = rpos_historical_read_links($base . '/links.csv');
            $this->assertSame([5, 1], [count($csv['rows']), $csv['bad']], 'the rows that read');
            // the dry run: what it would do, nothing written
            $dry = rpos_attach_historical($this->db, $json, $base . '/photos', $csv, self::OWNER, $base . '/tenant', true, $say);
            $this->assertSame(['loaded' => 2, 'skipped' => 0, 'lines' => 3, 'pages' => 3, 'linked' => 3, 'link_kept' => 0, 'no_receiving' => 1, 'no_dr' => 1, 'bad_links' => 1, 'supplier_id' => self::SUPPLIER, 'items_unknown' => 1], $dry);
            $this->assertContains('would load DR 3001 (2026-03-01): 2 lines, 2 pages, branch 1, 1 items not in the shop (kept unmatched)', $said);
            $this->assertContains('would link RECV 12 · DR 3001 (2026-03-01)', $said);
            $this->assertContains('skip link RECV 77 · DR 3002: no such receiving', $said);
            $this->assertSame([0, 0], [(int) $this->db->value('SELECT COUNT(*) FROM {rpos_receiving_drafts}'), (int) $this->db->value('SELECT COUNT(*) FROM {rpos_receiving_dr_links}')]);
            $this->assertFalse(is_dir($base . '/tenant/supplier_papers'), 'no photo kept');

            // the run
            $stock = $this->stock(1);
            $done = rpos_attach_historical($this->db, $json, $base . '/photos', $csv, self::OWNER, $base . '/tenant', false, $say);
            $this->assertSame($dry, $done);
            $drafts = $this->db->select('SELECT * FROM {rpos_receiving_drafts} ORDER BY draft_id');
            $this->assertSame([['historical', '3001', '2026-03-01', self::SUPPLIER, 1, 9000, self::OWNER], ['historical', '3002', '2026-03-08', self::SUPPLIER, 1, 4500, self::OWNER]],
                array_map(static fn (array $d): array => [$d['status'], $d['dr_no'], $d['dr_date'], (int) $d['supplier_id'], (int) $d['location_id'], (int) $d['total'], (int) $d['submitted_by']], $drafts));
            [$a, $b] = [(int) $drafts[0]['draft_id'], (int) $drafts[1]['draft_id']];
            $this->assertSame([[11, $a, 'historical', self::OWNER], [12, $a, 'historical', self::OWNER], [13, $b, 'historical', self::OWNER]], $this->links());
            $lines = $this->db->select('SELECT * FROM {rpos_receiving_draft_lines} WHERE draft_id = :d ORDER BY line', ['d' => $a]);
            $this->assertSame([[1, 10000, 450, 4500, '2027-11-30', 'picked'], [0, 1000, 4500, 4500, '2027-11-30', '']],
                array_map(static fn (array $l): array => [(int) $l['item_id'], (int) $l['qty_here'], (int) $l['price'], (int) $l['amount'], $l['expiry'], $l['matched']], $lines), 'an item the shop does not have: unmatched');
            // the photos kept as the wizard keeps a page's: under the tenant's supplier_papers folder, with their small copy
            $pages = $this->store->pages($a);
            $this->assertSame([1, 2], array_map('intval', array_column($pages, 'page')));
            $files = new Chat_files($base . '/tenant/supplier_papers');
            $this->assertNotNull($files->absolute((string) $pages[0]['file']));
            $this->assertNotNull($files->absolute((string) preg_replace('/(\.[a-z]+)$/', '_t$1', (string) $pages[0]['file'])));
            $this->assertSame(['image/png', 'p1.png'], [$pages[0]['file_type'], $pages[0]['file_name']]);
            $this->assertSame($stock, $this->stock(1), 'historical: no stock moves');
            $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'receiving.draft.historical' AND person_id = :p", ['p' => self::OWNER]));
            $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM {rpos_activity} WHERE action = 'receiving.dr.linked' AND person_id = :p", ['p' => self::OWNER]));
            // the receiving shows its DR, and the other receiving that DR stands behind
            $panel = (new Dr_links($this->db))->for_receiving(11);
            $this->assertSame(['3001', 'historical', [12], 2, 2], [$panel[0]['dr_no'], $panel[0]['how'], $panel[0]['others'], count($panel[0]['pages']), count($panel[0]['lines'])]);

            // the same run again: nothing new
            $said = [];
            $again = rpos_attach_historical($this->db, $json, $base . '/photos', $csv, self::OWNER, $base . '/tenant', false, $say);
            $this->assertSame(['loaded' => 0, 'skipped' => 2, 'lines' => 0, 'pages' => 0, 'linked' => 0, 'link_kept' => 3], array_intersect_key($again, array_flip(['loaded', 'skipped', 'lines', 'pages', 'linked', 'link_kept'])));
            $this->assertContains('skip DR 3001 (2026-03-01): already in the shop as historical draft ' . $a, $said);
            $this->assertSame([2, 3], [(int) $this->db->value('SELECT COUNT(*) FROM {rpos_receiving_drafts}'), (int) $this->db->value('SELECT COUNT(*) FROM {rpos_receiving_dr_links}')]);
            // a JSON that does not read: nothing written
            file_put_contents($base . '/bad.json', json_encode(['drs' => [['dr_no' => '3003', 'dr_date' => '03/09/2026']]]));
            try {
                rpos_historical_read_json($base . '/bad.json', $base . '/photos');
                $this->fail('a date that is not Y-m-d is refused');
            } catch (RuntimeException $e) {
                $this->assertSame('DR 3003: dr_date is not Y-m-d', $e->getMessage());
            }
            file_put_contents($base . '/bad.json', json_encode(['drs' => [['dr_no' => '3003', 'dr_date' => '2026-03-09', 'pages' => [['page' => 1, 'photo' => '../p1.png']]]]]));
            $this->expectException(RuntimeException::class);
            rpos_historical_read_json($base . '/bad.json', $base . '/photos');
        } finally {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($base);
        }
    }
}
