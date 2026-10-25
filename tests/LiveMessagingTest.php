<?php
use PHPUnit\Framework\TestCase;

/*
 * Live notices and staff chat (#27, #28, #31, #32) on a real test shop file (rpos_people_test_shop, migration 0003):
 * core/Events (one row per person, after / latest / prune, never in the way of the change it follows), core/Badges
 * (the Notice and Chat counts), modules/chat/lib/Chat_store (who is in a conversation, sending, reading, the list)
 * and the notice writers' live events. People: 1 super and 2 admin (every grant), 3 manager and 4 cashier (the
 * stock location's sales permission), 7 a customer.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/notices/lib/Notice_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';

final class LiveMessagingTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('live_messaging');
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    /** @return list<array{person: int, type: string, data: array<string, mixed>}> */
    private function events(): array
    {
        return array_map(static fn (array $r): array => ['person' => (int) $r['person_id'], 'type' => (string) $r['type'], 'data' => json_decode((string) $r['payload'], true)],
            $this->db->select('SELECT person_id, type, payload FROM {rpos_events} ORDER BY event_id'));
    }

    public function testEventsAreOneRowPerPersonReadInOrderAfterAnId(): void
    {
        $this->assertSame(3, Radiance\Events::emit($this->db, [3, 4, 4, 0, '3', 9], 'notice', ['notice_id' => 5, 'title' => 'Bagong <b>presyo</b>'], '2026-10-24 08:00:00'));
        $this->assertSame(0, Radiance\Events::emit($this->db, [3], 'Bad-Type', [], '2026-10-24 08:00:00'));
        $this->assertSame(0, Radiance\Events::emit($this->db, [], 'notice', [], '2026-10-24 08:00:00'));
        Radiance\Events::emit($this->db, [4], 'chat', ['thread_id' => 1], '2026-10-24 08:01:00');
        $for4 = Radiance\Events::after($this->db, 4, 0);
        $this->assertSame(['notice', 'chat'], array_column($for4, 'type'));
        $this->assertSame(['notice_id' => 5, 'title' => 'Bagong <b>presyo</b>'], $for4[0]['data']);
        $this->assertSame([], Radiance\Events::after($this->db, 4, $for4[1]['id']));
        $this->assertSame(['chat'], array_column(Radiance\Events::after($this->db, 4, $for4[0]['id']), 'type'));
        $this->assertSame($for4[1]['id'], Radiance\Events::latest($this->db, 4));
        $this->assertSame(0, Radiance\Events::latest($this->db, 1));
        // only the person's own
        $this->assertSame(['notice'], array_column(Radiance\Events::after($this->db, 3, 0), 'type'));
        // the nightly prune; ids never come back
        $this->assertSame(3, Radiance\Events::prune($this->db, '2026-10-24 08:00:30'));
        Radiance\Events::emit($this->db, [4], 'chat', [], '2026-10-24 09:00:00');
        $this->assertGreaterThan($for4[1]['id'], Radiance\Events::latest($this->db, 4));
        $this->assertSame('Bagong presyo', Radiance\Events::plain('Bagong <b>presyo</b>'));
        $this->assertSame('RECV 364 SRP & UPDATES', Radiance\Events::plain("<span class='badge'>RECV 364</span>  SRP &amp; UPDATES"));
    }

    public function testAnEventNeverStopsTheChangeItFollows(): void
    {
        $this->db->exec('DROP TABLE {rpos_events}');
        $log = ini_set('error_log', '/dev/null');
        $saved = $this->db->transaction(function (object $db): bool {
            $db->insert('stock_locations', ['location_id' => 2, 'location_name' => 'branch', 'deleted' => 0]);
            Radiance\Events::emit($db, [3], 'notice', [], '2026-10-24 08:00:00');

            return true;
        });
        ini_set('error_log', (string) $log);
        $this->assertTrue($saved);
        $this->assertSame('branch', $this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = 2'));
        $this->assertSame(0, Radiance\Events::latest($this->db, 3));
    }

    public function testTheNoticeBadgeCountsOnlyWhatCameAfterTheBoardWasSeen(): void
    {
        $store = new Notice_store($this->db);
        $store->save(null, ['category' => 'MEMO', 'title' => 'Old one', 'message' => 'x', 'stock_location' => -1], [3, 4], 1, '2026-10-24 07:00:00');
        // the first time: everything so far counts as seen
        $this->assertSame(0, Radiance\Badges::notices($this->db, 4));
        $store->save(null, ['category' => 'MEMO', 'title' => 'Bago', 'message' => 'y', 'stock_location' => -1], [3, 4], 1, '2026-10-24 08:00:00');
        $store->save(null, ['category' => 'EMPLOYEE', 'title' => 'Para kay 4', 'message' => 'z', 'stock_location' => Notice_store::TARGET_EMPLOYEES], [4], 1, '2026-10-24 08:05:00');
        $this->assertSame(2, Radiance\Badges::notices($this->db, 4));
        Radiance\Badges::seen_notices($this->db, 4);
        $this->assertSame(0, Radiance\Badges::notices($this->db, 4));
        // the events carry each person's own numbers
        $last = array_values(array_filter($this->events(), static fn (array $e): bool => $e['type'] === 'notice' && $e['person'] === 4));
        $this->assertSame(['notice' => 2, 'chat' => 0], end($last)['data']['badge']);
        $this->assertTrue(end($last)['data']['new']);
        $this->assertSame('Para kay 4', end($last)['data']['title']);
    }

    public function testEveryNoticeWriteTellsTheRightPeople(): void
    {
        $store = new Notice_store($this->db);
        $id = $store->save(null, ['category' => 'EMPLOYEE', 'title' => 'Memo', 'message' => 'x', 'stock_location' => Notice_store::TARGET_EMPLOYEES], [3, 4], 1, '2026-10-24 08:00:00');
        $this->assertSame([[3, true], [4, true]], array_map(static fn (array $e): array => [$e['person'], $e['data']['new']], $this->events()));
        $this->db->exec('DELETE FROM {rpos_events}');
        // edited: 4 stays (refresh), 3 is taken off (it goes), 2 is added (new)
        $store->save($id, ['category' => 'EMPLOYEE', 'title' => 'Memo 2', 'message' => 'x', 'stock_location' => Notice_store::TARGET_EMPLOYEES], [4, 2], 1, '2026-10-24 08:10:00');
        $got = [];
        foreach ($this->events() as $e) {
            $got[$e['person']] = !empty($e['data']['removed']) ? 'removed' : ($e['data']['new'] ? 'new' : 'changed');
        }
        ksort($got);
        $this->assertSame([2 => 'new', 3 => 'removed', 4 => 'changed'], $got);
        $this->db->exec('DELETE FROM {rpos_events}');
        $store->delete([$id]);
        $this->assertSame([[2, true], [4, true]], array_map(static fn (array $e): array => [$e['person'], $e['data']['removed']], $this->events()));
    }

    public function testWhoIsInAConversation(): void
    {
        $chat = new Chat_store($this->db);
        $now = '2026-10-24 08:00:00';
        $this->assertSame([1 => 'stock'], $chat->locations(4));
        // not Radiance support (#124): it holds every branch but is not one of the shop's people
        $this->assertSame([2, 3, 4], $chat->location_people(1));
        $this->assertNull($chat->direct(4, 4, $now));
        $this->assertNull($chat->direct(4, 1, $now), 'no conversation with Radiance support');
        $this->assertNull($chat->direct(4, 7, $now), 'a customer is not someone to chat with');
        $direct = $chat->direct(4, 3, $now);
        $this->assertSame([3, 4], [(int) $direct['person_low'], (int) $direct['person_high']]);
        $this->assertSame($direct['thread_id'], $chat->direct(3, 4, $now)['thread_id'], 'one conversation for the two of them');
        $this->assertFalse($chat->is_member($direct, 1));
        $branch = $chat->branch(4, 1, $now);
        $this->assertSame($branch['thread_id'], $chat->branch(3, 1, $now)['thread_id']);
        $this->assertNull($chat->branch(4, 99, $now));
        // the cashier loses the location's permission: out of the branch channel
        $this->db->exec("DELETE FROM {grants} WHERE person_id = 4 AND permission_id = 'sales_stock'");
        $this->assertFalse($chat->is_member($branch, 4));
        $this->assertSame('not_member', $chat->send($branch, 4, 'hello', $now));
        // a deleted employee is in no one's list
        $this->db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 3');
        $this->assertArrayNotHasKey(3, $chat->people(4));
        $this->assertNotContains(3, $chat->location_people(1));
    }

    public function testSendingReadingAndTheChatBadge(): void
    {
        $chat = new Chat_store($this->db);
        $branch = $chat->branch(4, 1, '2026-10-24 08:00:00');
        $this->assertSame('empty', $chat->send($branch, 4, " \n\t ", '2026-10-24 08:01:00'));
        $this->assertSame('too_long', $chat->send($branch, 4, str_repeat('a', Chat_store::MAX_LENGTH + 1), '2026-10-24 08:01:00'));
        $now = date('Y-m-d H:i:s');
        $sent = $chat->send($branch, 4, "Ubos na ang Biogesic\r\nPaki-order 👨‍👩‍👧", $now);
        $this->assertIsArray($sent);
        $row = $this->db->row('SELECT body FROM {rpos_chat_messages} WHERE message_id = :id', ['id' => $sent['message_id']]);
        $this->assertSame("Ubos na ang Biogesic\nPaki-order 👨‍👩‍👧", $row['body'], 'line ends made \n, the emoji joiners kept');
        // everyone of the branch hears of it, the writer too (their other tabs); the others' Chat badge counts it
        $chat_events = array_values(array_filter($this->events(), static fn (array $e): bool => $e['type'] === 'chat'));
        $this->assertSame([2, 3, 4], array_column($chat_events, 'person'), 'not Radiance support (#124)');
        $this->assertSame(['notice' => 0, 'chat' => 1], $chat_events[1]['data']['badge']);
        $this->assertSame(['notice' => 0, 'chat' => 0], $chat_events[2]['data']['badge']);
        $this->assertSame(['Johanna Maquirang', 'stock', 'location'], [$chat_events[0]['data']['name'], $chat_events[0]['data']['branch'], $chat_events[0]['data']['kind']]);
        $this->assertSame(1, Radiance\Badges::chat($this->db, 3));
        $direct = $chat->direct(3, 4, $now);
        $chat->send($direct, 4, 'Sir, pa-check po', $now);
        $this->assertSame(2, Radiance\Badges::chat($this->db, 3));
        $this->assertSame(1, Radiance\Badges::chat($this->db, 1), 'the direct message is not theirs');
        // the list: the branch first, then the direct one, with the last messages and the unread numbers
        $list = $chat->list(3);
        $this->assertSame(['b1', 'd4'], array_column($list, 'key'));
        $this->assertSame([1, 1], array_column($list, 'unread'));
        $this->assertSame(['stock', 'Johanna Maquirang'], array_column($list, 'title'));
        $this->assertSame('Sir, pa-check po', $list[1]['last_body']);
        // read: never moves back
        $this->assertTrue($chat->read_up_to((int) $branch['thread_id'], 3, $sent['message_id']));
        $this->assertFalse($chat->read_up_to((int) $branch['thread_id'], 3, $sent['message_id'] - 1));
        $this->assertSame(1, Radiance\Badges::chat($this->db, 3));
        $this->assertSame([0, 1], array_column($chat->list(3), 'unread'));
    }

    public function testMessagesComeInPagesOldestFirst(): void
    {
        $chat = new Chat_store($this->db);
        $thread = $chat->direct(1, 2, '2026-10-24 08:00:00');
        $ids = [];
        for ($i = 1; $i <= Chat_store::PAGE + 5; $i++) {
            $ids[] = $chat->send($thread, $i % 2 ? 1 : 2, 'm' . $i, '2026-10-24 08:' . sprintf('%02d', $i % 60) . ':00')['message_id'];
        }
        $page = $chat->messages((int) $thread['thread_id']);
        $this->assertCount(Chat_store::PAGE, $page);
        $this->assertSame('m6', $page[0]['body']);
        $this->assertSame('m35', end($page)['body']);
        $this->assertTrue($chat->has_before((int) $thread['thread_id'], $page[0]['message_id']));
        $this->assertSame(['m1', 'm2', 'm3', 'm4', 'm5'], array_column($chat->messages((int) $thread['thread_id'], $page[0]['message_id']), 'body'));
        $this->assertSame(['m34', 'm35'], array_column($chat->messages((int) $thread['thread_id'], null, $ids[32]), 'body'));
        $this->assertSame($ids[33], $chat->one_before((int) $thread['thread_id'], $ids[34])['message_id']);
        $this->assertNull($chat->one_before((int) $thread['thread_id'], $ids[0]));
    }
}
