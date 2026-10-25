<?php
use PHPUnit\Framework\TestCase;
use Radiance\AppConfig;
use Radiance\Lang;

/*
 * Who is online in the staff chat (#105; modules/chat/lib/Chat_presence, migration 0017) on a real test shop file
 * (rpos_people_test_shop): the heartbeat writes at most once a minute (and takes no write lock inside it, so it never
 * waits for a sale nor makes one wait), never for "super", a deleted employee or someone who is not an employee; the
 * words at their edges (Online < 2 min, Active N min, Active N hr today, Last seen yesterday / <date>, nothing); who may
 * see whom (the chat's own rule, "super" left out for everyone); the branch's online count; the circle and words the
 * views draw; and the wording in en-US and tl-PH. People: 1 super, 2 admin, 3 manager, 4 cashier, 7 a customer.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_store.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_presence.php';
require_once __DIR__ . '/../modules/chat/lib/Chat_view.php';

final class ChatPresenceTest extends TestCase
{
    private Db $db;
    private string $file;
    private ?array $config = null;
    /** Lang as the other tests left it, put back afterwards */
    private array $kept = [];

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('chat_presence');
        $this->config = (new ReflectionProperty(AppConfig::class, 'values'))->getValue();
        AppConfig::set_all(['dateformat' => 'm/d/Y', 'rpos_live' => '1']);
        foreach (['lines', 'loaded', 'code'] as $prop) {
            $this->kept[$prop] = (new ReflectionProperty(Lang::class, $prop))->getValue();
        }
        self::language('en-US');
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(AppConfig::class, 'values'))->setValue(null, $this->config);
        foreach ($this->kept as $prop => $value) {
            (new ReflectionProperty(Lang::class, $prop))->setValue(null, $value);
        }
        rpos_people_test_drop($this->file);
    }

    private static function language(string $code): void
    {
        (new ReflectionProperty(Lang::class, 'lines'))->setValue(null, []);
        (new ReflectionProperty(Lang::class, 'loaded'))->setValue(null, []);
        Lang::use($code);
        Lang::load('rpos_chat');
    }

    private function seen(int $person): ?string
    {
        $v = $this->db->value('SELECT last_seen FROM {rpos_presence} WHERE person_id = :id', ['id' => $person]);

        return $v === null ? null : (string) $v;
    }

    private function changes(): int
    {
        return (int) $this->db->pdo()->query('SELECT total_changes()')->fetchColumn();
    }

    public function testTheHeartbeatWritesAtMostOncePerMinute(): void
    {
        $presence = new Chat_presence($this->db);
        $this->assertTrue($presence->touch(3, '2026-10-25 08:00:00'), 'the first beat');
        $this->assertSame('2026-10-25 08:00:00', $this->seen(3));
        $before = $this->changes();
        foreach (['2026-10-25 08:00:00', '2026-10-25 08:00:30', '2026-10-25 08:00:59'] as $now) {
            $this->assertFalse($presence->touch(3, $now), "no second write at $now");
        }
        $this->assertSame($before, $this->changes(), 'nothing written inside the minute');
        $this->assertSame('2026-10-25 08:00:00', $this->seen(3));
        $this->assertTrue($presence->touch(3, '2026-10-25 08:01:00'), 'a minute later');
        $this->assertSame('2026-10-25 08:01:00', $this->seen(3));
        $this->assertSame($before + 1, $this->changes());
        // each person has their own minute
        $this->assertTrue($presence->touch(4, '2026-10-25 08:01:10'));
        $this->assertFalse($presence->touch(3, '2026-10-25 08:01:10'));
        // a row from the future (the clock was put back) is written over at once
        $this->db->exec("UPDATE {rpos_presence} SET last_seen = '2026-10-25 09:00:00' WHERE person_id = 3");
        $this->assertTrue($presence->touch(3, '2026-10-25 08:02:00'));
        $this->assertSame('2026-10-25 08:02:00', $this->seen(3));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_presence}'), 'one row per person');
    }

    public function testABeatNeverWaitsForASaleNorStopsOne(): void
    {
        $presence = new Chat_presence($this->db);
        $presence->touch(3, '2026-10-25 08:00:00');
        // a cashier's sale holds the write lock (another connection, BEGIN IMMEDIATE)
        $sale = new PDO('sqlite:' . $this->file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sale->exec('PRAGMA busy_timeout = 0');
        $sale->exec('BEGIN IMMEDIATE');
        $sale->exec("INSERT INTO ospos_stock_locations (location_id, location_name, deleted) VALUES (5, 'during the sale', 0)");
        $this->db->pdo()->exec('PRAGMA busy_timeout = 0');
        // inside the minute it only reads: no lock wanted, no wait
        $t = microtime(true);
        $this->assertFalse($presence->touch(3, '2026-10-25 08:00:40'));
        $this->assertLessThan(0.05, microtime(true) - $t);
        // past it the file is busy: the beat is skipped (logged), never thrown, and the next one writes
        $log = ini_set('error_log', '/dev/null');
        $this->assertFalse($presence->touch(3, '2026-10-25 08:01:30'));
        ini_set('error_log', (string) $log);
        $sale->exec('COMMIT');
        $this->assertSame('during the sale', $this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = 5'), 'the sale was saved');
        $this->assertSame('2026-10-25 08:00:00', $this->seen(3));
        $this->assertTrue($presence->touch(3, '2026-10-25 08:02:30'));
        // a shop file without the table yet (a release on its way): no presence, no error
        $this->db->exec('DROP TABLE {rpos_presence}');
        $log = ini_set('error_log', '/dev/null');
        $this->assertFalse($presence->touch(3, '2026-10-25 08:05:00'));
        ini_set('error_log', (string) $log);
        $this->assertSame([], $presence->visible(3, '2026-10-25 08:05:00'));
    }

    public function testNeverForSuperADeletedEmployeeOrSomeoneWhoIsNotOne(): void
    {
        $presence = new Chat_presence($this->db);
        $this->assertFalse($presence->touch(1, '2026-10-25 08:00:00'), 'super');
        $this->assertFalse($presence->touch(7, '2026-10-25 08:00:00'), 'a customer');
        $this->assertFalse($presence->touch(0, '2026-10-25 08:00:00'));
        $this->db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 4');
        $this->assertFalse($presence->touch(4, '2026-10-25 08:00:00'), 'deleted');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_presence}'));
    }

    public function testTheWordsAtTheirEdges(): void
    {
        $at = static fn (string $seen, string $now): ?array => Chat_presence::state($seen, $now);
        $this->assertSame(['state' => 'on', 'text' => 'Online'], $at('2026-10-25 08:00:00', '2026-10-25 08:00:00'));
        $this->assertSame(['state' => 'on', 'text' => 'Online'], $at('2026-10-25 08:00:00', '2026-10-25 08:01:59'));
        $this->assertSame(['state' => 'away', 'text' => 'Active 2 min ago'], $at('2026-10-25 08:00:00', '2026-10-25 08:02:00'));
        $this->assertSame(['state' => 'away', 'text' => 'Active 5 min ago'], $at('2026-10-25 08:00:00', '2026-10-25 08:05:59'));
        $this->assertSame(['state' => 'away', 'text' => 'Active 59 min ago'], $at('2026-10-25 08:00:00', '2026-10-25 08:59:59'));
        $this->assertSame(['state' => 'away', 'text' => 'Active 1 hr ago'], $at('2026-10-25 08:00:00', '2026-10-25 09:00:00'));
        $this->assertSame(['state' => 'away', 'text' => 'Active 15 hr ago'], $at('2026-10-25 08:00:00', '2026-10-25 23:59:59'));
        // minutes for the first hour, past midnight too; then the day
        $this->assertSame(['state' => 'away', 'text' => 'Active 30 min ago'], $at('2026-10-24 23:50:00', '2026-10-25 00:20:00'));
        $this->assertSame(['state' => 'seen', 'text' => 'Last seen yesterday'], $at('2026-10-24 23:00:00', '2026-10-25 00:00:00'));
        $this->assertSame(['state' => 'seen', 'text' => 'Last seen yesterday'], $at('2026-10-24 00:00:00', '2026-10-25 23:59:59'));
        $this->assertSame(['state' => 'seen', 'text' => 'Last seen 10/23/2026'], $at('2026-10-23 23:59:59', '2026-10-25 08:00:00'));
        AppConfig::set_all(['dateformat' => 'd/m/Y', 'rpos_live' => '1']);
        $this->assertSame('Last seen 01/09/2026', $at('2026-09-01 10:00:00', '2026-10-25 08:00:00')['text'], "the shop's date format");
        // a clock a little behind: online; never seen: nothing
        $this->assertSame('on', $at('2026-10-25 08:00:30', '2026-10-25 08:00:00')['state']);
        $this->assertNull(Chat_presence::state(null, '2026-10-25 08:00:00'));
        $this->assertNull(Chat_presence::state('', '2026-10-25 08:00:00'));

        self::language('tl-PH');
        $this->assertSame('Online', $at('2026-10-25 08:00:00', '2026-10-25 08:01:00')['text']);
        $this->assertSame('Aktibo 5 min na ang nakalipas', $at('2026-10-25 08:00:00', '2026-10-25 08:05:00')['text']);
        $this->assertSame('Aktibo 3 oras na ang nakalipas', $at('2026-10-25 08:00:00', '2026-10-25 11:00:00')['text']);
        $this->assertSame('Huling nakita kahapon', $at('2026-10-24 08:00:00', '2026-10-25 11:00:00')['text']);
        $this->assertSame('Huling nakita noong 01/09/2026', $at('2026-09-01 10:00:00', '2026-10-25 08:00:00')['text']);
    }

    public function testWhoMaySeeWhomAndSuperIsNeverShown(): void
    {
        $presence = new Chat_presence($this->db);
        $now = '2026-10-25 09:00:00';
        $presence->touch(2, '2026-10-25 08:59:30');
        $presence->touch(4, '2026-10-25 08:55:00');
        // a row of super's (written by hand, or before this rule): still never shown
        $this->db->insert('rpos_presence', ['person_id' => 1, 'last_seen' => '2026-10-25 08:59:50']);
        // a row of someone who is not an employee
        $this->db->insert('rpos_presence', ['person_id' => 7, 'last_seen' => '2026-10-25 08:59:50']);

        $seen = $presence->visible(3, $now);
        $this->assertSame([2, 3, 4], array_keys(self::sorted($seen)), 'the co-workers with a heartbeat, the person themself; not super, not a customer');
        $this->assertSame(['state' => 'on', 'text' => 'Online'], $seen[2]);
        $this->assertSame(['state' => 'away', 'text' => 'Active 5 min ago'], $seen[4]);
        $this->assertSame('on', $seen[3]['state'], 'the person looking is online');
        // the chat's own rule decides: only who Chat_store::people lets the person see
        $this->assertSame([3], array_keys($presence->visible(3, $now, [5 => 'Somebody Else'])));
        $this->assertSame([2, 4], array_keys((new Chat_store($this->db))->people(3)), 'everyone but the person (by first name) and Radiance support (#124)');

        // super sees the staff, and is never in anyone's list, not even their own
        $super = $presence->visible(1, $now);
        $this->assertSame([2, 4], array_keys(self::sorted($super)), 'the staff with a heartbeat; super not even to themself');
        foreach ([2, 3, 4] as $viewer) {
            $this->assertArrayNotHasKey(1, $presence->visible($viewer, $now), "super for $viewer");
        }
        // a deleted employee: no presence, for anyone, and sees none
        $this->db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = 4');
        $this->assertArrayNotHasKey(4, $presence->visible(3, $now));
        $this->assertSame([], $presence->visible(4, $now));
        $this->assertSame([], $presence->visible(7, $now), 'a customer sees no one');
        // live updates off for the shop: no presence at all
        AppConfig::set_all(['dateformat' => 'm/d/Y', 'rpos_live' => '0']);
        $this->assertSame([], $presence->visible(3, $now));
    }

    public function testTheBranchCountsWhoIsOnline(): void
    {
        $presence = new Chat_presence($this->db);
        $store = new Chat_store($this->db);
        $now = '2026-10-25 09:00:00';
        $presence->touch(2, '2026-10-25 08:59:00');
        $presence->touch(4, '2026-10-25 08:40:00');
        $members = $store->location_people(1);
        $this->assertSame([2, 3, 4], $members, 'not Radiance support (#124)');
        // 3 people: the admin and the manager looking at it are online; the cashier was 20 min ago; super never counts
        $this->assertSame(2, Chat_presence::online_count($members, $presence->visible(3, $now)));
        $this->assertSame(1, Chat_presence::online_count($members, $presence->visible(1, $now)), 'super looking: only the admin');
        $this->assertSame(0, Chat_presence::online_count([], $presence->visible(3, $now)));
        $this->assertSame(['2' => ['on', 'Online'], '3' => ['on', 'Online'], '4' => ['away', 'Active 20 min ago']], self::sorted(Chat_presence::wire($presence->visible(3, $now))));
    }

    public function testTheCircleAndTheWordsAsTheViewsDrawThem(): void
    {
        $online = ['state' => 'on', 'text' => 'Online'];
        $away = ['state' => 'away', 'text' => 'Active 5 min ago'];
        $this->assertSame('<span class="rpos-chat-avatar is-online" style="--rpos-hue: 141" data-rpos-presence="3" aria-hidden="true">RS</span>', Chat_view::avatar(3, 'Rosemarie Saba', $online));
        $this->assertSame('<span class="rpos-chat-avatar" style="--rpos-hue: 188" data-rpos-presence="4" aria-hidden="true">JM</span>', Chat_view::avatar(4, 'Johanna Maquirang', $away));
        $this->assertSame('<span class="rpos-chat-avatar" style="--rpos-hue: 47" data-rpos-presence="1" aria-hidden="true">BJ</span>', Chat_view::avatar(1, 'Bassan Jr. Saba'));
        $this->assertSame('<small class="rpos-chat-presence is-online" data-rpos-presence-text="3">Online</small>', Chat_view::presence_text(3, $online, '', 'small'));
        $this->assertSame('<span class="rpos-chat-presence tw-sr-only" data-rpos-presence-text="4">Active 5 min ago</span>', Chat_view::presence_text(4, $away, 'tw-sr-only'));
        // never seen: nothing shown; a direct conversation's head says "Direct message" instead
        $this->assertSame('<span class="rpos-chat-presence" data-rpos-presence-text="9" hidden></span>', Chat_view::presence_text(9, null));
        $this->assertSame('<span class="rpos-chat-presence" data-rpos-presence-text="9" data-rpos-presence-none="Direct message">Direct message</span>', Chat_view::presence_text(9, null, '', 'span', 'Direct message'));
        // what the views pass on: the "@" list's people carry their dot and words, the branch's head its members
        $thread = (string) file_get_contents(dirname(__DIR__) . '/modules/chat/views/thread.php');
        $this->assertStringContainsString("['on' => \$presence[\$id]['state'] === Chat_presence::ON, 'seen' => \$presence[\$id]['text']]", $thread);
        $this->assertStringContainsString('data-rpos-presence-count data-members=', $thread);
        $this->assertStringContainsString('Chat_view::avatar((int) $person[\'id\'], $person[\'name\'], $presence)', (string) file_get_contents(dirname(__DIR__) . '/modules/chat/views/person.php'));
        $list = (string) file_get_contents(dirname(__DIR__) . '/modules/chat/views/list.php');
        $this->assertStringContainsString('role="combobox"', $list);
        $this->assertStringContainsString('Chat_view::avatar($c[\'other_id\'], $c[\'title\'], $presence[$c[\'other_id\']] ?? null)', $list);
    }

    public function testTheWordingIsInBothLanguagesInTheSameOrder(): void
    {
        $pairs = static function (string $code): array {
            $out = [];
            foreach (file(dirname(__DIR__) . '/language/' . $code . '/rpos_chat_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                    $out[] = [$m[1], stripcslashes($m[2])];
                }
            }

            return $out;
        };
        $en = $pairs('en-US');
        $tl = $pairs('tl-PH');
        $this->assertSame(array_column($en, 0), array_column($tl, 0), 'the same keys in the same order');
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%\d/', $value, $a);
            preg_match_all('/%\d/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
        }
        $mine = ['rpos_chat_online', 'rpos_chat_active_min', 'rpos_chat_active_hr', 'rpos_chat_seen_yesterday', 'rpos_chat_seen_date', 'rpos_chat_online_count'];
        $en = array_column($en, 1, 0);
        $tl = array_column($tl, 1, 0);
        foreach ($mine as $key) {
            $this->assertArrayHasKey($key, $en);
            $this->assertNotSame('', $tl[$key], $key);
            // RadOSPOS's Taglish checker's words never; "online" is kept as it is (as the shops say it)
            $this->assertDoesNotMatchRegularExpression('/\b(staff|cashier|kawani|datos|puwede|total)\b/iu', $tl[$key], $key);
            if ($en[$key] === $tl[$key]) {
                $this->assertContains($en[$key], ['Online', '%1 online'], $key . ' is still English');
            }
        }
        // the code uses every one of them
        $code = implode("\n", array_map('file_get_contents', [dirname(__DIR__) . '/modules/chat/lib/Chat_presence.php', dirname(__DIR__) . '/modules/chat/views/thread.php']));
        foreach ($mine as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key);
        }
    }

    /** @template T @param array<int|string, T> $a @return array<int|string, T> */
    private static function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }
}
