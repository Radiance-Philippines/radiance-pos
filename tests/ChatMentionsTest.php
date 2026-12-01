<?php
use PHPUnit\Framework\TestCase;

/*
 * Chat mentions (#52), the chat retention (#50) and the retired texting module (#51) on the people test shop:
 * - a mention is searched and sent only for a kind the writer may open, and only for a record that is there;
 * - its card keeps the label of when it was sent; a message may be only a mention;
 * - the retention removes old messages with their files and mentions, and moves the conversation's last message;
 * - the Messages module is off every menu;
 * - people mentions (#69): only the conversation's people, only while the text names them, marked in the text.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_files.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_mentions.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_view.php';
if (!class_exists('Trongate')) {
    require_once __DIR__ . '/../engine/Trongate.php';
}
require_once __DIR__ . '/../modules/guard/Guard.php';
require_once __DIR__ . '/../tools/live-prune.php';

final class ChatMentionsTest extends TestCase
{
    private Db $db;
    private string $file;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('chat_mentions');
        $db = $this->db;
        foreach ([[1, 'BIOGESIC 500MG TAB', '4800123', 650, 0], [2, 'BIOFLU TAB', '', 900, 0], [3, 'BIOGESIC OLD', '', 500, 1]] as [$id, $name, $number, $price, $deleted]) {
            $db->insert('items', ['item_id' => $id, 'name' => $name, 'item_number' => $number !== '' ? $number : null, 'category' => 'MED', 'description' => '', 'cost_price' => 300, 'unit_price' => $price,
                'reorder_level' => 0, 'deleted' => $deleted, 'stock_type' => 0, 'allow_alt_description' => 0, 'is_serialized' => 0]);
        }
        $db->insert('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 120000]);
        $db->insert('sales', ['sale_id' => 1088, 'sale_time' => '2026-10-20 10:00:00', 'customer_id' => 7, 'employee_id' => 4, 'comment' => '', 'sale_status' => 0, 'sale_type' => 0]);
        $db->insert('sales_payments', ['sale_id' => 1088, 'payment_type' => 'Cash', 'payment_amount' => 45000, 'cash_refund' => 0, 'employee_id' => 4, 'payment_time' => '2026-10-20 10:00:00', 'reference_code' => '']);
        $db->insert('receivings', ['receiving_id' => 364, 'receiving_time' => '2026-10-19 08:00:00', 'employee_id' => 1, 'supplier_id' => 11]);
        $db->insert('modules', ['name_lang_key' => 'module_receivings', 'desc_lang_key' => 'module_receivings_desc', 'sort' => 60, 'module_id' => 'receivings']);
        $db->insert('permissions', ['permission_id' => 'receivings', 'module_id' => 'receivings']);
        $db->insert('grants', ['permission_id' => 'receivings', 'person_id' => 1, 'menu_group' => 'home']);
        $db->insert('modules', ['name_lang_key' => 'module_messages', 'desc_lang_key' => 'module_messages_desc', 'sort' => 98, 'module_id' => 'messages']);
        $db->insert('permissions', ['permission_id' => 'messages', 'module_id' => 'messages']);
        $db->insert('grants', ['permission_id' => 'messages', 'person_id' => 1, 'menu_group' => 'home']);
        Radiance\AppConfig::load($db);
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    public function testOnlyWhatThePersonMayOpenIsFound(): void
    {
        $m = new Chat_mentions($this->db);
        $this->assertSame(['item' => true, 'sale' => true, 'receiving' => true], $m->can(1));
        $this->assertSame(['item' => true, 'sale' => true, 'receiving' => false], $m->can(1, true), 'Receivings is Radiance Store\'s in linked mode');
        $this->assertSame(['item' => false, 'sale' => true, 'receiving' => false], $m->can(4), 'the cashier: sales only');
        // names starting with it, by name (an exact barcode first); a deleted item is not found
        $this->assertSame(['item:2', 'item:1'], array_column($m->search('bio', $m->can(1)), 'key'));
        $this->assertSame(['item:1'], array_column($m->search('4800123', $m->can(1)), 'key'));
        $found = $m->search('POS 1088', $m->can(1));
        $this->assertSame(['sale:1088'], array_column($found, 'key'));
        $this->assertStringContainsString('Rosemarie Saba', $found[0]['sub']);
        $this->assertSame(['receiving:364'], array_column($m->search('recv 364', $m->can(1)), 'key'));
        $this->assertSame([], $m->search('bio', $m->can(4)), 'no Items access, no items');
        $this->assertSame([], $m->search('364', $m->can(4)));
        $this->assertSame([], $m->search('  ', $m->can(1)));
    }

    public function testSendingChecksEveryMentionAndKeepsItsLabel(): void
    {
        $m = new Chat_mentions($this->db);
        $this->assertSame('rpos_chat_mention_refused', $m->resolve(['receiving:364'], $m->can(4)), 'a kind they may not open');
        $this->assertSame('rpos_chat_mention_refused', $m->resolve(['item:3'], $m->can(1)), 'a deleted item');
        $this->assertSame('rpos_chat_mention_refused', $m->resolve(['sale:99999'], $m->can(1)), 'no such sale');
        $this->assertSame('rpos_chat_mention_refused', $m->resolve(['customer:7'], $m->can(1)), 'not a kind');
        $this->assertSame('rpos_chat_mention_refused', $m->resolve(array_map(static fn (int $i): string => 'item:' . $i, range(1, 6)), $m->can(1)));
        $ok = $m->resolve(['item:1', 'sale:1088', 'item:1'], $m->can(1));
        $this->assertSame([['item', 1], ['sale', 1088]], array_map(static fn (array $x): array => [$x['kind'], $x['ref_id']], $ok));
        $chat = new Chat_store($this->db);
        $thread = $chat->branch(1, 1, '2026-10-24 08:00:00');
        $sent = $chat->send($thread, 1, '', '2026-10-24 08:01:00', [], $ok);
        $this->assertIsArray($sent, 'a mention alone is a message');
        // the item is renamed afterwards: the card keeps what was sent
        $this->db->exec("UPDATE {items} SET name = 'RENAMED' WHERE item_id = 1");
        $msg = $chat->messages((int) $thread['thread_id'])[0];
        $this->assertSame(['BIOGESIC 500MG TAB', 'POS 1088'], array_column($msg['mentions'], 'label'));
        $this->assertStringStartsWith('🔗 BIOGESIC 500MG TAB', $chat->list(1)[0]['last_body']);
        $this->assertSame(rpos_url('sales/receipt/1088'), Chat_mentions::url('sale', 1088, 'POS 1088'));
    }

    public function testTheRetentionRemovesOldMessagesWithTheirFilesAndMentions(): void
    {
        $dir = dirname($this->file) . '/' . basename($this->file, '.sqlite') . '-shop';
        mkdir($dir . '/chat_files/2026/01', 0700, true);
        file_put_contents($dir . '/chat_files/2026/01/old.pdf', '%PDF-1.4');
        file_put_contents($dir . '/chat_files/2026/01/old_t.jpg', 'x');
        $chat = new Chat_store($this->db);
        $thread = $chat->direct(1, 4, '2026-01-01 08:00:00');
        $old = $chat->send($thread, 1, 'Luma na ito', '2026-01-05 08:00:00', [['kind' => 'document', 'name' => 'old.pdf', 'path' => '2026/01/old.pdf', 'thumb' => '2026/01/old_t.jpg', 'mime' => 'application/pdf', 'size' => 8, 'width' => null, 'height' => null]],
            (new Chat_mentions($this->db))->resolve(['item:1'], ['item' => true]));
        $kept = $chat->send($thread, 4, 'Bago ito', '2026-10-20 08:00:00');
        $this->db->insert('app_config', ['key' => 'rpos_chat_retention_months', 'value' => '6']);
        $lines = rpos_live_prune($this->db, $dir, (int) strtotime('2026-10-24 03:00:00'));
        $this->assertContains('chat messages older than 6 months: 1 deleted', $lines);
        $this->assertSame(['Bago ito'], array_column($chat->messages((int) $thread['thread_id']), 'body'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_chat_files}'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_chat_mentions} WHERE message_id = :id', ['id' => $old['message_id']]));
        $this->assertFileDoesNotExist($dir . '/chat_files/2026/01/old.pdf');
        $this->assertFileDoesNotExist($dir . '/chat_files/2026/01/old_t.jpg');
        // the last one goes too: the conversation points at nothing, and the list leaves it out
        $this->db->exec("UPDATE {app_config} SET value = '1' WHERE key = 'rpos_chat_retention_months'");
        rpos_live_prune($this->db, $dir, (int) strtotime('2027-01-01 03:00:00'));
        $this->assertSame(0, (int) $this->db->value('SELECT last_message_id FROM {rpos_chat_threads} WHERE thread_id = :id', ['id' => $thread['thread_id']]));
        $this->assertSame([], array_column(array_filter($chat->list(1), static fn (array $c): bool => $c['kind'] === 'direct'), 'key'));
        $this->assertSame(6, Chat_store::retention_months(''));
        $this->assertSame(24, Chat_store::retention_months('99'));
        $this->assertSame(1, Chat_store::retention_months('0'));
        $this->assertNotEmpty($kept);
        array_map('rmdir', array_reverse([$dir, $dir . '/chat_files', $dir . '/chat_files/2026', $dir . '/chat_files/2026/01']));
    }

    public function testPeopleMentionsNameCoWorkersOfTheConversationOnly(): void
    {
        $at = static fn (string $time): string => date('Y-m-d', time() - 3600) . ' ' . $time; // recent: the list counts the last Badges::CHAT_DAYS days
        // #69: "@" finds the conversation's other people; a message keeps those its text names, and tells them
        $chat = new Chat_store($this->db);
        $thread = $chat->branch(1, 1, $at('08:00:00'));
        $here = $chat->mentionable($thread, 1);
        $this->assertSame([2 => 'Company Admin', 4 => 'Johanna Maquirang', 3 => 'Rosemarie Saba'], $here, 'the branch\'s people but the writer, by first name');
        $this->assertSame([4 => 'Johanna Maquirang'], $chat->mentionable($chat->direct(1, 4, $at('08:00:00')), 1), 'a direct conversation: the other one');
        // named in the text, of this conversation; each once
        $this->assertSame([4 => 'Johanna Maquirang'], Chat_store::mentioned('Hi @Johanna Maquirang, paki-check', [4, 3, 99, 4], $here));
        $this->assertSame([4 => 'Johanna Maquirang'], Chat_store::mentioned('@johanna maquirang', [4], $here), 'any letter case');
        $this->assertSame([], Chat_store::mentioned('ana@Johanna Maquirang', [4], $here), 'an email address is not a mention');
        $this->assertSame([], Chat_store::mentioned('@Johanna Maquirangan', [4], $here), 'a longer word is not the name');
        $this->assertSame([], Chat_store::mentioned('Hi Johanna', [4], $here), 'picked, then the "@Name" was deleted');
        // sent: kept with the name of then, in the live event of the conversation's people
        $sent = $chat->send($thread, 1, '<b>@Johanna Maquirang</b> at @Rosemarie Saba, bilang tayo', $at('08:01:00'), [], [], [4, 3, 2, 99]);
        $this->assertIsArray($sent);
        $this->assertSame([3 => 'Rosemarie Saba', 4 => 'Johanna Maquirang'], $chat->messages((int) $thread['thread_id'])[0]['people']);
        $payload = json_decode((string) $this->db->value("SELECT payload FROM {rpos_events} WHERE person_id = 4 AND type = 'chat' ORDER BY event_id DESC LIMIT 1"), true);
        $this->assertSame([4, 3], $payload['mentioned'], 'in the order picked');
        // the list marks the conversation for the one named, until they read it
        $branch = static fn (array $list): array => array_values(array_filter($list, static fn (array $c): bool => $c['key'] === 'b1'))[0];
        $this->assertTrue($branch($chat->list(4))['mentioned']);
        $this->assertFalse($branch($chat->list(2))['mentioned'], 'Company Admin was not named');
        $chat->read_up_to((int) $thread['thread_id'], 4, $sent['message_id']);
        $this->assertFalse($branch($chat->list(4))['mentioned']);
        // the text: escaped, the names marked (the reader's own stronger), each a name with a card (#73)
        $html = Chat_view::body('<b>@Johanna Maquirang</b> at @Rosemarie Saba', [3 => 'Rosemarie Saba', 4 => 'Johanna Maquirang'], 4);
        $this->assertSame('&lt;b&gt;<span class="rpos-chat-at is-me" data-rpos-person="4">@Johanna Maquirang</span>&lt;/b&gt; at <span class="rpos-chat-at" data-rpos-person="3">@Rosemarie Saba</span>', $html);
        $this->assertSame('@Ana', Chat_view::body('@Ana', []));
        // an employee deleted is no one's to mention; the retention takes the mentions with their message
        $this->db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 3');
        $this->assertArrayNotHasKey(3, $chat->mentionable($thread, 1));
        $this->assertSame(1, $chat->expire(date('Y-m-d H:i:s', strtotime('+1 year')), new Chat_files(sys_get_temp_dir() . '/rpos-none'), 0));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_chat_people}'));
    }

    public function testAPhoneAlertGoesToTheOtherOfADirectOneAndToTheMentionedInABranch(): void
    {
        // #175 (owner, 2026-10-31): a message or @mention to them, the name and the first line
        foreach ([3, 4] as $person) {
            $this->db->exec("INSERT INTO {rpos_phones} (person_id, public_key, linked_at, push_token) VALUES ($person, 'k', '2026-10-25 08:00:00', 'fcm-$person:" . str_repeat('A', 40) . "')");
        }
        $sender = (string) $this->db->value("SELECT TRIM(first_name || ' ' || last_name) FROM {people} WHERE person_id = 1");
        $chat = new Chat_store($this->db);
        $thread = $chat->branch(1, 1, '2026-10-25 08:00:00');
        $branch = (string) $this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = 1');
        $chat->send($thread, 1, 'Bilang tayo mamaya', '2026-10-25 08:01:00');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_push_queue}'), 'a branch\'s message without a mention: no alert');
        $chat->send($thread, 1, "@Johanna Maquirang paki-check\nang Biogesic", '2026-10-25 08:02:00', [], [], [4]);
        $row = $this->db->row('SELECT person_id, kind, title, body, tag FROM {rpos_push_queue} ORDER BY push_id DESC LIMIT 1');
        $this->assertSame([4, 'chat', '@Johanna Maquirang paki-check', 'chat-' . (int) $thread['thread_id']], [(int) $row['person_id'], $row['kind'], $row['body'], $row['tag']]);
        $this->assertStringStartsWith($sender . ' ', $row['title']);
        $this->assertStringEndsWith(' ' . $branch, $row['title']);
        $direct = $chat->direct(1, 3, '2026-10-25 08:00:00');
        $chat->send($direct, 1, "Wala na tayong Biogesic sa Lacson\nPaki-order", '2026-10-25 08:03:00');
        $row = $this->db->row('SELECT person_id, title, body FROM {rpos_push_queue} ORDER BY push_id DESC LIMIT 1');
        $this->assertSame([3, $sender, 'Wala na tayong Biogesic sa Lacson'], [(int) $row['person_id'], $row['title'], $row['body']]);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_push_queue}'), 'never to the writer');
    }

    public function testEveryoneInABranchChannelMentionsAllItsPeople(): void
    {
        $at = static fn (string $time): string => date('Y-m-d', time() - 3600) . ' ' . $time; // recent: the list counts the last Badges::CHAT_DAYS days
        // owner, 2026-10-25: "wheres the mention to everyone???": "@everyone" picked in a branch's channel names all
        $chat = new Chat_store($this->db);
        $thread = $chat->branch(1, 1, $at('08:00:00'));
        $here = $chat->mentionable($thread, 1);
        $all = [Chat_store::EVERYONE => 'everyone'] + $here;
        $this->assertSame($all, Chat_store::mentioned('@everyone bilang tayo mamaya', [0], $here, true));
        $this->assertSame($all, Chat_store::mentioned('Paalala @Everyone!', [0, 4], $here, true), 'any letter case, each person once');
        $this->assertSame([], Chat_store::mentioned('@everyone', [0], $here, false), 'not in a direct conversation');
        $this->assertSame([], Chat_store::mentioned('everyone, bilang tayo', [0], $here, true), 'picked, then the "@everyone" was deleted');
        $this->assertSame([], Chat_store::mentioned('@everyones', [0], $here, true));
        $sent = $chat->send($thread, 1, '@everyone bilang tayo', $at('08:05:00'), [], [], [0]);
        $this->assertIsArray($sent);
        $kept = $chat->messages((int) $thread['thread_id'])[0]['people'];
        $sorted = $all;
        ksort($kept);
        ksort($sorted);
        $this->assertSame($sorted, $kept);
        $payload = json_decode((string) $this->db->value("SELECT payload FROM {rpos_events} WHERE person_id = 3 AND type = 'chat' ORDER BY event_id DESC LIMIT 1"), true);
        $this->assertSame([2, 4, 3], $payload['mentioned'], 'every person of the branch, no person 0');
        $branch = static fn (array $list): array => array_values(array_filter($list, static fn (array $c): bool => $c['key'] === 'b1'))[0];
        foreach ([2, 3, 4] as $person) {
            $this->assertTrue($branch($chat->list($person))['mentioned'], "person $person");
        }
        // a direct conversation does not name anyone with it
        $direct = $chat->direct(1, 4, $at('08:00:00'));
        $chat->send($direct, 1, '@everyone hello', $at('08:06:00'), [], [], [0]);
        $this->assertSame([], $chat->messages((int) $direct['thread_id'])[0]['people']);
        // marked for everyone who reads it, without a person card
        $this->assertSame('<span class="rpos-chat-at is-me is-everyone">@everyone</span> bilang tayo', Chat_view::body('@everyone bilang tayo', $all, 3));
        // the picker offers it first in a branch's channel only, found as "@lahat" too
        $view = (string) file_get_contents(dirname(__DIR__) . '/modules/chat/views/thread.php');
        $this->assertStringContainsString("\$thread['kind'] === 'location' && !empty(\$mentionable) ? [['id' => Chat_store::EVERYONE, 'name' => Chat_store::EVERYONE_NAME, 'alias' => 'lahat'", $view);
    }

    public function testTheTextingModuleIsOffEveryMenu(): void
    {
        $this->assertContains('messages', array_column(Radiance\Grants::menu($this->db, 1, 'home'), 'module_id'), 'the grant is still there (the shop data unchanged)');
        $this->assertNotContains('messages', array_column(Guard::menu_without_locked(Radiance\Grants::menu_with_home($this->db, 1, 'home'), []), 'module_id'));
        $this->assertContains('messages', Guard::RETIRED);
    }
}
