<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/notices: the notice form's rules (Notice_rules) and the notices on a real SQLite shop file (Notice_store):
 * who a notice goes to (C-036, C-046), the board's pages (20 at a time, newest first, title search, category), the
 * delete, the acknowledgement of a receiving notice (C-049) and its fixes; no new EMPLOYEE notice, the ones sent kept
 * (#107); the nightly retention of UPDATE notices only, in chunks (#107). The people test shop has the super user
 * (1), an admin (2), a manager (3, items + sales at location 1) and a cashier (4, sales at location 1).
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_rules.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../tools/live-prune.php';

final class NoticesStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Notice_store $store;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('notices_store');
        $this->store = new Notice_store($this->db);
        // a second location that only the admin holds, and an employee who was deleted
        $this->db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'warehouse', 'deleted' => 0]);
        $this->db->insert('permissions', ['permission_id' => 'items_warehouse', 'module_id' => 'items', 'location_id' => 2]);
        $this->db->insert('grants', ['permission_id' => 'items_warehouse', 'person_id' => 2, 'menu_group' => '--']);
        $this->db->insert('people', ['person_id' => 5, 'first_name' => 'Gone', 'last_name' => 'Away', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'gone', 'password' => 'x', 'person_id' => 5, 'hash_version' => 2, 'deleted' => 1, 'language' => '', 'language_code' => '']);
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    private function parse(array $post, int $author = 3, ?string $stored = null): array
    {
        return Notice_rules::parse($post, $this->store->allowed_locations($author), $this->store->employees(), $stored);
    }

    public function testTheFormsRulesOnTheServer(): void
    {
        $ok = ['title' => 'Closing early', 'category' => 'MEMO', 'message' => "Line 1\r\nLine 2", 'stock_location' => '1'];
        $parsed = $this->parse($ok);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['category' => 'MEMO', 'title' => 'Closing early', 'message' => "Line 1\r\nLine 2", 'stock_location' => 1], $parsed['notice']);

        $this->assertSame(['title', 'category', 'message'], array_keys($this->parse(['title' => ' ', 'category' => '', 'message' => ''])['errors']));
        $this->assertSame(['notices_category_required', []], $this->parse(['category' => 'BOGUS'] + $ok)['errors']['category']);
        $this->assertSame(['notices_stock_location_required', []], $this->parse(['stock_location' => ''] + $ok)['errors']['stock_location']);
        // the manager (3) holds only location 1: the warehouse (2) is not on their list
        $this->assertSame(['rpos_home_notice_not_your_location', []], $this->parse(['stock_location' => '2'] + $ok)['errors']['stock_location']);
        $this->assertSame([], $this->parse(['stock_location' => '2'] + $ok, 2)['errors']);
        $this->assertSame(-1, $this->parse(['stock_location' => '-1'] + $ok)['notice']['stock_location']);
        // SYSTEM is everyone whatever is posted
        $system = $this->parse(['category' => 'SYSTEM', 'stock_location' => '2'] + $ok);
        $this->assertSame([], $system['errors']);
        $this->assertSame(-1, $system['notice']['stock_location']);
        // EMPLOYEE (a notice already sent as one, #107): at least one employee, and only employees who are not deleted
        $this->assertSame(['notices_employee_required', []], $this->parse(['category' => 'EMPLOYEE'] + $ok, 3, 'EMPLOYEE')['errors']['employee']);
        $this->assertSame(['rpos_home_notice_not_employee', []], $this->parse(['category' => 'EMPLOYEE', 'employee' => ['3', '7']] + $ok, 3, 'EMPLOYEE')['errors']['employee']);
        $this->assertSame(['rpos_home_notice_not_employee', []], $this->parse(['category' => 'EMPLOYEE', 'employee' => ['5']] + $ok, 3, 'EMPLOYEE')['errors']['employee']);
        $employee = $this->parse(['category' => 'EMPLOYEE', 'employee' => ['3', '4', '3']] + $ok, 3, 'employee');
        $this->assertSame([], $employee['errors']);
        $this->assertSame([3, 4], $employee['picked']);
        $this->assertSame(-2, $employee['notice']['stock_location']);
        // over-long: refused, never cut
        $this->assertSame(['rpos_home_too_long', ['notices_title', '255']], $this->parse(['title' => str_repeat('é', 256)] + $ok)['errors']['title']);
        $this->assertSame([], $this->parse(['title' => str_repeat('é', 255)] + $ok)['errors']);
        $this->assertSame(['rpos_home_text_too_long', ['notices_message']], $this->parse(['message' => str_repeat('a', 65536)] + $ok)['errors']['message']);
    }

    public function testWhoANoticeGoesTo(): void
    {
        // a location: whoever holds a sales or items permission on it (C-036); deleted employees have no grants; never
        // Radiance support ("super", person 1: #124, not one of the shop's people)
        $this->assertSame([2, 3, 4], $this->store->recipients_for('MEMO', 1, []));
        $this->assertSame([2], $this->store->recipients_for('WARNING', 2, []));
        // "All" and SYSTEM: every employee not deleted (Employee::get_all), by last name
        $this->assertSame([2, 4, 3], $this->store->recipients_for('UPDATE', -1, []));
        $this->assertSame([2, 4, 3], $this->store->recipients_for('SYSTEM', 1, []));
        $this->assertSame([3, 4], $this->store->recipients_for('EMPLOYEE', -2, [3, 4, 3]));
        $this->assertSame([], $this->store->recipients_for('MEMO', 9, []));
        $this->assertSame([1 => 'stock'], $this->store->allowed_locations(3));
        $this->assertSame([1 => 'stock', 2 => 'warehouse'], $this->store->allowed_locations(2));
        $this->assertSame([], $this->store->allowed_locations(4)); // a cashier holds no items permission
    }

    public function testSaveAndEditKeepRecipientsExact(): void
    {
        $id = $this->store->save(null, ['category' => 'MEMO', 'title' => 'T', 'message' => 'M', 'stock_location' => 1], [1, 2, 3, 4], 3, '2026-10-22 09:00:00');
        $row = $this->store->notice($id);
        $this->assertSame(['MEMO', 'T', 'M', 1, 3, '2026-10-22 09:00:00', '2026-10-22 09:00:00', 'stock'], [$row['category'], $row['title'], $row['message'], $row['stock_location'], $row['author_id'], $row['created_at'], $row['updated_at'], $row['location_name']]);
        $this->assertSame([1, 2, 3, 4], $this->store->recipients($id));
        // edited by someone else: the author follows (as RadOSPOS), the recipients become exactly the new ones
        $this->store->save($id, ['category' => 'WARNING', 'title' => 'T2', 'message' => 'M2', 'stock_location' => 2], [2], 2, '2026-10-22 10:00:00');
        $row = $this->store->notice($id);
        $this->assertSame(['WARNING', 2, 2, '2026-10-22 09:00:00', '2026-10-22 10:00:00'], [$row['category'], $row['stock_location'], $row['author_id'], $row['created_at'], $row['updated_at']]);
        $this->assertSame([2], $this->store->recipients($id));
        // and none at all when there is nobody (RadOSPOS kept the old ones)
        $this->store->save($id, ['category' => 'WARNING', 'title' => 'T2', 'message' => 'M2', 'stock_location' => 9], [], 2, '2026-10-22 11:00:00');
        $this->assertSame([], $this->store->recipients($id));
        // an id that is no notice adds one
        $other = $this->store->save(999, ['category' => 'MEMO', 'title' => 'N', 'message' => 'N', 'stock_location' => -1], [1], 1, '2026-10-22 12:00:00');
        $this->assertNotSame(999, $other);
        $this->assertNull($this->store->notice(999));
    }

    public function testAnAutomaticNoticeKeepsItsAcknowledgementFieldsWhenEdited(): void
    {
        $id = $this->receiving_notice(7);
        $this->store->save($id, ['category' => 'UPDATE', 'title' => 'Edited', 'message' => 'M', 'stock_location' => 1], [1, 2, 3, 4], 1, '2026-10-22 13:00:00');
        $row = $this->store->notice($id);
        $this->assertSame([1, 0, 'RECEIVING'], [$row['acknowledgeable'], $row['isAcknowledged'], $row['acknowledgement_type']]);
    }

    public function testTheBoardPages(): void
    {
        for ($i = 1; $i <= 45; $i++) {
            $this->store->save(null, ['category' => $i % 3 === 0 ? 'WARNING' : 'UPDATE', 'title' => sprintf('ITEM %02d_x 50%% OFF', $i), 'message' => 'm', 'stock_location' => 1], [3], 1, sprintf('2026-10-%02d 08:00:00', 1 + intdiv($i, 2)));
        }
        $first = $this->store->board(3, '', '', 0);
        $this->assertCount(20, $first);
        $this->assertSame(45, $this->store->board_count(3, '', ''));
        // newest first; the same time: the higher id first
        $this->assertSame(['ITEM 45_x 50% OFF', 'ITEM 44_x 50% OFF', 'ITEM 43_x 50% OFF'], array_slice(array_column($first, 'title'), 0, 3));
        $this->assertCount(5, $this->store->board(3, '', '', 40));
        $this->assertSame([], $this->store->board(3, '', '', 60));
        $this->assertSame(15, $this->store->board_count(3, '', 'WARNING'));
        $this->assertSame(0, $this->store->board_count(4, '', ''));     // not addressed to the cashier
        // LIKE as CodeIgniter writes it: % and _ are literal, case does not matter
        $this->assertSame(45, $this->store->board_count(3, '50%', ''));
        $this->assertSame(0, $this->store->board_count(3, '5_%', ''));
        $this->assertSame(1, $this->store->board_count(3, 'item 07', ''));
        $this->assertSame(3, $this->store->board_count(3, 'item 0', 'WARNING'));   // ITEM 03, 06, 09
    }

    public function testDeleteIsForGood(): void
    {
        $a = $this->store->save(null, ['category' => 'MEMO', 'title' => 'A', 'message' => 'a', 'stock_location' => 1], [1, 3], 1, '2026-10-22 09:00:00');
        $b = $this->store->save(null, ['category' => 'MEMO', 'title' => 'B', 'message' => 'b', 'stock_location' => 1], [1, 3], 1, '2026-10-22 09:00:00');
        $this->assertSame(1, $this->store->delete([$a, 0, -4, 777]));
        $this->assertNull($this->store->notice($a));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {notice_persons} WHERE notice_id = :id', ['id' => $a]));
        $this->assertNotNull($this->store->notice($b));
        $this->assertSame(0, $this->store->delete([]));
    }

    public function testAcknowledgingAReceivingNotice(): void
    {
        $this->db->insert('receivings', ['receiving_id' => 7, 'receiving_time' => '2026-10-22 08:00:00', 'employee_id' => 1, 'comment' => 'From Trigeia', 'payment_type' => 'Cash', 'reference' => '']);
        $this->db->insert('receivings', ['receiving_id' => 8, 'receiving_time' => '2026-10-22 08:00:00', 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $id = $this->receiving_notice(7);

        $this->assertSame('not_yours', $this->store->acknowledge($id, 2, '2026-10-22 14:00:00'));
        $this->assertSame('ok', $this->store->acknowledge($id, 3, '2026-10-22 14:00:00'));
        $row = $this->store->notice($id);
        $this->assertSame([1, 3, '2026-10-22 14:00:00'], [$row['isAcknowledged'], $row['acknowledged_by'], $row['acknowledged_at']]);
        $this->assertSame("1 | <b>PARACETAMOL</b> | Received quantity [5] on [stock]\n\n<b>Acknowledged by:</b> <span class='badge'>Rosemarie, Saba</span>", $row['message']);
        // the receiving is the one the title links to (7), not any other
        $this->assertSame("From Trigeia\nAcknowledged by: Rosemarie, Saba", $this->db->value('SELECT comment FROM {receivings} WHERE receiving_id = 7'));
        $this->assertSame('', $this->db->value('SELECT comment FROM {receivings} WHERE receiving_id = 8'));
        // once only (RadOSPOS added a second line)
        $this->assertSame('not_possible', $this->store->acknowledge($id, 4, '2026-10-22 15:00:00'));
        $this->assertSame("From Trigeia\nAcknowledged by: Rosemarie, Saba", $this->db->value('SELECT comment FROM {receivings} WHERE receiving_id = 7'));
        // a notice that is no receiving notice, and one that does not exist
        $memo = $this->store->save(null, ['category' => 'MEMO', 'title' => 'x', 'message' => 'x', 'stock_location' => 1], [3], 1, '2026-10-22 09:00:00');
        $this->assertSame('not_possible', $this->store->acknowledge($memo, 3, '2026-10-22 15:00:00'));
        $this->assertSame('not_possible', $this->store->acknowledge(4242, 3, '2026-10-22 15:00:00'));
        // an empty comment gets the line alone; a title without a receiving id changes no receiving
        $this->assertSame('ok', $this->store->acknowledge($this->receiving_notice(8), 3, '2026-10-22 16:00:00'));
        $this->assertSame('Acknowledged by: Rosemarie, Saba', $this->db->value('SELECT comment FROM {receivings} WHERE receiving_id = 8'));
        $this->assertSame(0, Notice_store::receiving_id('RECV 9 INVENTORY UPDATES'));
        $this->assertSame(12, Notice_store::receiving_id('<a href="x" data-receiving-id="12">RECV 12</a>'));
    }

    public function testANewNoticeIsNeverToPickedPeopleTheOnesSentStay(): void
    {
        // #107: "remove the user announcement we alkready have internal chat."
        $this->assertSame(['MEMO', 'SYSTEM', 'UPDATE', 'WARNING'], Notice_store::offered(null));
        $this->assertSame(['MEMO', 'SYSTEM', 'UPDATE', 'WARNING'], Notice_store::offered('MEMO'));
        $this->assertSame(['EMPLOYEE', 'MEMO', 'SYSTEM', 'UPDATE', 'WARNING'], Notice_store::offered('EMPLOYEE'));
        $this->assertSame(['EMPLOYEE', 'MEMO', 'SYSTEM', 'UPDATE', 'WARNING'], Notice_store::offered('employee'));

        // the server refuses a new one, and a notice of another category turned into one; only the category is said
        $post = ['title' => 'Para kay Johanna', 'category' => 'EMPLOYEE', 'message' => 'x', 'employee' => ['4']];
        $this->assertSame(['category' => ['rpos_home_notice_use_chat', []]], $this->parse($post)['errors']);
        $this->assertSame(['category' => ['rpos_home_notice_use_chat', []]], $this->parse($post, 3, 'MEMO')['errors']);
        $this->assertSame(['category' => ['rpos_home_notice_use_chat', []]], $this->parse(['employee' => []] + $post)['errors']);
        // one already sent as EMPLOYEE is edited as it is, or moved to another category
        $kept = $this->parse($post, 3, 'EMPLOYEE');
        $this->assertSame([], $kept['errors']);
        $this->assertSame([4], $kept['picked']);
        $this->assertSame(-2, $kept['notice']['stock_location']);
        $this->assertSame([], $this->parse(['category' => 'MEMO', 'stock_location' => '1'] + $post, 3, 'EMPLOYEE')['errors']);

        // the form: a new notice has no EMPLOYEE and no picker, and says where to go; an old EMPLOYEE notice keeps both
        $new = $this->form(null, ['category' => '', 'title' => '', 'message' => '', 'stock_location' => ''], []);
        $this->assertStringNotContainsString('value="EMPLOYEE"', $new);
        $this->assertStringNotContainsString('id="employee_input_group"', $new);
        $this->assertStringContainsString('value="MEMO"', $new);
        $this->assertStringContainsString('aria-describedby="category_chat"', $new);
        $this->assertMatchesRegularExpression('#<p class="rpos-notice-chat" id="category_chat"><a href="[^"]*chat"[^>]* data-rpos-dialog-width="980" data-rpos-dialog hx-get="[^"]*chat"#', $new);
        $this->assertStringContainsString(Radiance\Lang::line('rpos_home_notice_chat_hint'), $new);
        $id = $this->store->save(null, ['category' => 'EMPLOYEE', 'title' => 'Old', 'message' => 'x', 'stock_location' => Notice_store::TARGET_EMPLOYEES], [3, 4], 1, '2026-10-01 09:00:00');
        $old = $this->form($id, ['category' => 'EMPLOYEE', 'title' => 'Old', 'message' => 'x', 'stock_location' => '-2'], ['3', '4']);
        $this->assertStringContainsString('<option value="EMPLOYEE" selected="selected">', $old);
        $this->assertStringContainsString('id="employee_input_group"', $old);
        $this->assertMatchesRegularExpression('#name="employee\[\]" value="4" checked#', $old);
        // a MEMO being edited is offered no EMPLOYEE either
        $this->assertStringNotContainsString('value="EMPLOYEE"', $this->form($id, ['category' => 'MEMO', 'title' => 'm', 'message' => 'x', 'stock_location' => '1'], [], 'MEMO'));
    }

    public function testOnlyUpdateNoticesOlderThanTheSettingGoWithTheirRows(): void
    {
        // every category, old (March) and recent (October), each for the manager and the cashier
        $made = [];
        foreach (['2026-03-01 08:00:00', '2026-10-20 08:00:00'] as $when) {
            foreach (Notice_store::CATEGORIES as $category) {
                $location = $category === 'EMPLOYEE' ? Notice_store::TARGET_EMPLOYEES : 1;
                $made[$category][$when] = $this->store->save(null, ['category' => $category, 'title' => $category . ' ' . $when, 'message' => 'm', 'stock_location' => $location], [3, 4], 1, $when);
            }
        }
        // an old receiving notice, acknowledged: its acknowledgement goes with it, the receiving keeps its line
        $this->db->insert('receivings', ['receiving_id' => 7, 'receiving_time' => '2026-03-01 08:00:00', 'employee_id' => 1, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '']);
        $received = $this->receiving_notice(7);
        $this->db->exec("UPDATE {notices} SET created_at = '2026-03-02 08:00:00' WHERE notice_id = :id", ['id' => $received]);
        $this->assertSame('ok', $this->store->acknowledge($received, 3, '2026-03-02 09:00:00'));
        // an UPDATE notice without a real date (a MySQL zero date): its age is not known, it stays
        $undated = $this->store->save(null, ['category' => 'UPDATE', 'title' => 'undated', 'message' => 'm', 'stock_location' => 1], [3], 1, '0000-00-00 00:00:00');
        $this->db->insert('app_config', ['key' => 'rpos_notice_update_months', 'value' => '6']);

        $lines = rpos_live_prune($this->db, sys_get_temp_dir() . '/rpos-none', (int) strtotime('2026-10-25 03:00:00'));
        $this->assertContains('update notices older than 6 months: 2 deleted', $lines);
        foreach ([$made['UPDATE']['2026-03-01 08:00:00'], $received] as $gone) {
            $this->assertNull($this->store->notice($gone));
            $this->assertSame([], $this->store->recipients($gone));
        }
        $this->assertSame('Acknowledged by: Rosemarie, Saba', $this->db->value('SELECT comment FROM {receivings} WHERE receiving_id = 7'));
        // SYSTEM, MEMO, WARNING and EMPLOYEE never, however old; a recent UPDATE stays; nothing else of the board moves
        foreach ($made as $category => $by_date) {
            foreach ($by_date as $when => $id) {
                if ($category === 'UPDATE' && $when === '2026-03-01 08:00:00') {
                    continue;
                }
                $this->assertNotNull($this->store->notice($id), "$category $when");
                $this->assertSame([3, 4], $this->store->recipients($id), "$category $when");
            }
        }
        $this->assertNotNull($this->store->notice($undated));
        $this->assertSame(9, $this->store->board_count(4, '', ''));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {notice_persons} np WHERE NOT EXISTS (SELECT 1 FROM {notices} n WHERE n.notice_id = np.notice_id)'));

        // a shorter setting reaches the recent ones too; never more than 24 months, never less than 1
        $this->db->exec("UPDATE {app_config} SET value = '1' WHERE key = 'rpos_notice_update_months'");
        $this->assertContains('update notices older than 1 months: 1 deleted', rpos_live_prune($this->db, sys_get_temp_dir() . '/rpos-none', (int) strtotime('2026-12-01 03:00:00')));
        $this->assertNull($this->store->notice($made['UPDATE']['2026-10-20 08:00:00']));
        $this->assertSame(8, $this->store->board_count(4, '', ''));
        $this->assertSame(6, Notice_store::update_retention_months(''));
        $this->assertSame(6, Notice_store::update_retention_months(null));
        $this->assertSame(6, Notice_store::update_retention_months('1.5'));
        $this->assertSame(24, Notice_store::update_retention_months('99'));
        $this->assertSame(1, Notice_store::update_retention_months('0'));
        $this->assertSame(12, Notice_store::update_retention_months('12'));
    }

    public function testTheRetentionGoesInChunksEachItsOwnTransaction(): void
    {
        $old = [];
        for ($i = 1; $i <= 5; $i++) {
            $old[] = $this->store->save(null, ['category' => 'UPDATE', 'title' => "old $i", 'message' => 'm', 'stock_location' => 1], [1, 3, 4], 1, sprintf('2026-01-%02d 08:00:00', $i));
        }
        $memo = $this->store->save(null, ['category' => 'MEMO', 'title' => 'memo', 'message' => 'm', 'stock_location' => 1], [3], 1, '2026-01-01 08:00:00');
        // one chunk: the oldest two, committed on their own (the write lock is free again after it)
        $this->assertSame(2, $this->store->expire_chunk('2026-04-01 00:00:00', 2));
        $this->assertSame([null, null], [$this->store->notice($old[0]), $this->store->notice($old[1])]);
        $this->assertNotNull($this->store->notice($old[2]));
        $this->assertFalse($this->db->pdo()->inTransaction());
        $this->assertSame(9, (int) $this->db->value('SELECT COUNT(*) FROM {notice_persons} WHERE notice_id IN (' . implode(',', array_slice($old, 2)) . ')'));
        // the rest, two at a time, until none is left; then nothing to do
        $this->assertSame(3, $this->store->expire_updates('2026-04-01 00:00:00', 2, 0));
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM {notices} WHERE category = 'UPDATE'"));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {notice_persons} WHERE notice_id IN (' . implode(',', $old) . ')'));
        $this->assertSame(0, $this->store->expire_updates('2026-04-01 00:00:00', 2, 0));
        $this->assertNotNull($this->store->notice($memo));
        // a failed chunk leaves its notices as they were (one transaction: all of it or nothing)
        $again = $this->store->save(null, ['category' => 'UPDATE', 'title' => 'again', 'message' => 'm', 'stock_location' => 1], [3], 1, '2026-01-09 08:00:00');
        $this->db->pdo()->exec("CREATE TEMP TRIGGER rpos_test_no_delete BEFORE DELETE ON ospos_notices BEGIN SELECT RAISE(ABORT, 'refused'); END");
        try {
            $this->store->expire_chunk('2026-04-01 00:00:00');
            $this->fail('the chunk should have failed');
        } catch (PDOException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }
        $this->db->pdo()->exec('DROP TRIGGER rpos_test_no_delete');
        $this->assertSame([3], $this->store->recipients($again));
        $this->assertNotNull($this->store->notice($again));
    }

    /** The notice form (modules/notices/views/form.php) as Notices::form draws it */
    private function form(?int $notice_id, array $values, array $picked, ?string $stored = null): string
    {
        Radiance\Lang::use('en-US');
        foreach (['common', 'notices', 'radiance', 'rpos_home', 'rpos_chat', 'rpos_table'] as $file) {
            Radiance\Lang::load($file);
        }
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        $categories = Notice_store::offered($stored ?? ($notice_id !== null ? (string) $this->store->notice($notice_id)['category'] : null));
        $author = 'Rosemarie Saba';
        $employees = $this->store->employees();
        $locations = $this->store->allowed_locations(3);
        $errors = [];
        ob_start();
        require __DIR__ . '/../modules/notices/views/form.php';

        return (string) ob_get_clean();
    }

    /** A notice shaped as RadOSPOS's Receiving::save writes it (C-048), for everyone at location 1 */
    private function receiving_notice(int $receiving_id): int
    {
        $id = $this->db->insert('notices', [
            'category' => 'UPDATE',
            'title' => '<a href="https://shop.test/receivings/receipt/' . $receiving_id . '" target="_blank" rel="noopener noreferrer" data-receiving-id="' . $receiving_id . '">RECV ' . $receiving_id . ' INVENTORY UPDATES</a>',
            'message' => '1 | <b>PARACETAMOL</b> | Received quantity [5] on [stock]',
            'stock_location' => 1,
            'author_id' => null,
            'acknowledgeable' => 1,
            'isAcknowledged' => 0,
            'acknowledgement_type' => 'RECEIVING',
            'created_at' => '2026-10-22 08:00:00',
            'updated_at' => '2026-10-22 08:00:00',
        ]);
        foreach ([1, 3, 4] as $person) {
            $this->db->insert('notice_persons', ['notice_id' => $id, 'person_id' => $person]);
        }

        return $id;
    }
}
