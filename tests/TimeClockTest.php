<?php
use PHPUnit\Framework\TestCase;
use Radiance\TimeClock;

/*
 * The time clock (#173, core/TimeClock, migration 0028): the branch QR good for its window and the one before only;
 * the time-clock PC's cookie; a punch refused for each way of cheating (a phone that can't prove itself, an old or
 * forged QR, a fake or old or weak location, away from the shop, no spot set), each refusal kept; a punch chained,
 * never changed or deleted; fixes; the timesheet's hours. On a scratch file, prefixed as the tests' shop is, its
 * time clock switched on (#210: no value is off); the switch itself last.
 */
final class TimeClockTest extends TestCase
{
    private const KEY = 'a-test-key-not-the-shops';
    private const SLUG = 'pgt';
    private const SPOT = [13.9411, 121.1631]; // Lipa

    private string $file = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-clock-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('clocktest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        foreach (['0028_time_clock.sql', '0036_clock_wifi.sql'] as $migration) {
            $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $migration)));
        }
        // the shop's settings, its time clock on (#210, Settings > Time clock)
        $this->db->pdo()->exec('CREATE TABLE shop_app_config ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL)');
        $this->db->pdo()->exec("INSERT INTO shop_app_config (\"key\", \"value\") VALUES ('rpos_time_clock', '1')");
        // the branches: a punch is taken at an open one only
        $this->db->pdo()->exec('CREATE TABLE shop_stock_locations (location_id INTEGER PRIMARY KEY, location_name TEXT NOT NULL, deleted INTEGER NOT NULL DEFAULT 0)');
        $this->db->pdo()->exec("INSERT INTO shop_stock_locations (location_id, location_name) VALUES (1, 'Lipa'), (2, 'Batangas'), (3, 'Tanauan')");
        TimeClock::set_spot($this->db, 1, self::SPOT[0], self::SPOT[1], 100, 2, '2026-10-31 08:00:00');
        TimeClock::set_device($this->db, 1, 'Front counter PC', 2, '2026-10-31 08:00:00');
    }

    protected function tearDown(): void
    {
        $this->db = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    private static function phone(string $attested = 'tee'): array
    {
        return ['phone_id' => 5, 'person_id' => 3, 'attested' => $attested];
    }

    private static function body(int $now, array $over = []): array
    {
        return $over + ['qr' => TimeClock::qr(self::SLUG, 1, TimeClock::window($now), self::KEY), 'lat' => self::SPOT[0] + 0.0002, 'lng' => self::SPOT[1], 'accuracy' => 12.0, 'age' => 3, 'mock' => false];
    }

    public function test_the_qr_lasts_its_window_and_the_one_before(): void
    {
        $now = 1793430015;
        $w = TimeClock::window($now);
        $qr = TimeClock::qr(self::SLUG, 1, $w, self::KEY);
        $this->assertMatchesRegularExpression('/^rposclock:1:pgt:1:\d+:[A-Za-z0-9_-]{22}$/', $qr);
        $this->assertSame(['ok' => true, 'location_id' => 1, 'window' => $w], TimeClock::check_qr($qr, self::SLUG, $now, self::KEY));
        $this->assertTrue(TimeClock::check_qr($qr, self::SLUG, $now + 30, self::KEY)['ok'], 'the next window still takes it');
        $this->assertSame('qr_expired', TimeClock::check_qr($qr, self::SLUG, $now + 60, self::KEY)['error'], 'a photo of it is old after two windows');
        $this->assertSame('qr_expired', TimeClock::check_qr(TimeClock::qr(self::SLUG, 1, $w + 1, self::KEY), self::SLUG, $now, self::KEY)['error'], 'not one from the future');
        $this->assertSame('qr', TimeClock::check_qr($qr, 'kxp', $now, self::KEY)['error'], 'another shop');
        $this->assertSame('qr', TimeClock::check_qr($qr, self::SLUG, $now, 'another-key')['error'], 'forged');
        $this->assertSame('qr', TimeClock::check_qr(str_replace(':1:' . $w, ':2:' . $w, $qr), self::SLUG, $now, self::KEY)['error'], 'another branch with the same mark');
        $this->assertSame('qr', TimeClock::check_qr($qr, self::SLUG, $now, '')['error'], 'no key: no clock');
        $this->assertSame('', TimeClock::key(''));
        $this->assertSame(64, strlen(bin2hex(TimeClock::key('x'))));
    }

    public function test_the_time_clock_pc_is_only_the_one_set(): void
    {
        $cookie = TimeClock::set_device($this->db, 2, 'Branch 2 PC', 2, '2026-10-31 09:00:00');
        $this->assertSame(2, TimeClock::device($this->db, $cookie)['location_id']);
        $this->assertNull(TimeClock::device($this->db, explode('.', $cookie)[0] . '.' . str_repeat('0', 48)));
        $this->assertNull(TimeClock::device($this->db, 'nonsense'));
        $second = TimeClock::set_device($this->db, 2, 'New PC', 2, '2026-10-31 10:00:00');
        $this->assertNull(TimeClock::device($this->db, $cookie), 'setting another PC ends the first');
        $this->assertSame('New PC', TimeClock::device($this->db, $second)['name']);
    }

    public function test_a_true_punch_is_kept_and_chained(): void
    {
        $now = strtotime('2026-10-31 08:58:10');
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame('in', $r['kind']);
        $this->assertSame('2026-10-31 08:58:10', $r['at'], 'the server\'s time');
        $this->assertLessThan(30, $r['distance']);
        $r2 = TimeClock::punch($this->db, self::SLUG, self::phone('strongbox'), self::body($now + 9 * 3600), $now + 9 * 3600, self::KEY);
        $this->assertSame('out', $r2['kind'], 'after an in today, out');
        $this->assertNull(TimeClock::broken($this->db));
        $this->assertSame('in', TimeClock::next_kind($this->db, 3, $now + 86400), 'the next day starts with in');
    }

    /** Aikido: an archived branch takes no punch, its QR and its PC's network notwithstanding */
    public function test_an_archived_branch_takes_no_punch(): void
    {
        $now = strtotime('2026-10-31 08:58:10');
        TimeClock::seen($this->db, 1, '203.0.113.7', $now - 40);
        $this->db->exec('UPDATE {stock_locations} SET deleted = 1 WHERE location_id = 1');
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY);
        $this->assertFalse($r['ok']);
        $this->assertSame('qr', $r['error']);
        $this->assertFalse(TimeClock::has_pc($this->db, 1, $now));
        $this->assertFalse(TimeClock::on_pc_network($this->db, 1, '203.0.113.7', $now));
        $this->assertNull(TimeClock::spot($this->db, 1));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_punches}'));
        $this->db->exec('UPDATE {stock_locations} SET deleted = 0 WHERE location_id = 1');
        $this->assertTrue(TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY)['ok'], 'open again');
    }

    public function test_each_way_of_cheating_is_refused_and_kept(): void
    {
        $now = strtotime('2026-10-31 08:58:10');
        $cases = [
            'not_proven' => [self::phone(''), self::body($now)],
            'qr_expired' => [self::phone(), self::body($now, ['qr' => TimeClock::qr(self::SLUG, 1, TimeClock::window($now) - 2, self::KEY)])],
            'qr' => [self::phone(), self::body($now, ['qr' => 'rposclock:1:pgt:1:' . TimeClock::window($now) . ':' . str_repeat('A', 22)])],
            'mock' => [self::phone(), self::body($now, ['mock' => true])],
            'no_location' => [self::phone(), self::body($now, ['lat' => null])],
            'stale_location' => [self::phone(), self::body($now, ['age' => 600])],
            'weak_location' => [self::phone(), self::body($now, ['accuracy' => 800])],
            'far' => [self::phone(), self::body($now, ['lat' => self::SPOT[0] + 0.01])], // about 1.1 km
        ];
        foreach ($cases as $error => [$phone, $body]) {
            $r = TimeClock::punch($this->db, self::SLUG, $phone, $body, $now, self::KEY);
            $this->assertFalse($r['ok'], $error);
            $this->assertSame($error, $r['error']);
        }
        $this->assertGreaterThan(1000, TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['lat' => self::SPOT[0] + 0.01]), $now, self::KEY)['distance']);
        // a branch with no spot, or no time-clock PC
        $qr2 = TimeClock::qr(self::SLUG, 2, TimeClock::window($now), self::KEY);
        $this->assertSame('qr', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $qr2]), $now, self::KEY)['error'], 'branch 2 has no PC set');
        TimeClock::set_device($this->db, 2, 'PC', 2, '2026-10-31 08:00:00');
        $this->assertSame('no_spot', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $qr2]), $now, self::KEY)['error']);

        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_punches}'));
        $reasons = array_column($this->db->select('SELECT reason FROM {rpos_punch_refusals} ORDER BY refusal_id'), 'reason');
        $this->assertSame([...array_keys($cases), 'far', 'qr', 'no_spot'], $reasons);
    }

    public function test_a_punch_is_never_changed_and_a_change_behind_the_apps_back_shows(): void
    {
        $now = strtotime('2026-10-31 08:58:10');
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY);
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now + 3600), $now + 3600, self::KEY);
        foreach (['UPDATE shop_rpos_punches SET at = \'2026-10-31 08:00:00\'', 'DELETE FROM shop_rpos_punches'] as $sql) {
            try {
                $this->db->pdo()->exec($sql);
                $this->fail('allowed: ' . $sql);
            } catch (PDOException $e) {
                $this->assertStringContainsString('never', $e->getMessage());
            }
        }
        // someone who drops the trigger and edits the file: the chain shows where
        $pdo = $this->db->pdo();
        $pdo->exec('DROP TRIGGER shop_rpos_punches__no_update');
        $pdo->exec("UPDATE shop_rpos_punches SET at = '2026-10-31 07:30:00' WHERE punch_id = 1");
        $this->assertSame(['table' => 'punches', 'id' => 1], TimeClock::broken($this->db));
    }

    public function test_fixes_and_the_timesheet(): void
    {
        $day = '2026-10-31';
        $in = strtotime("$day 08:00:00");
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($in), $in, self::KEY);
        $wrong = strtotime("$day 08:05:00");
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($wrong, ['kind' => 'out']), $wrong, self::KEY);
        // the out at 08:05 was a mistake; the real out (17:00) was missed
        $this->assertNull(TimeClock::fix($this->db, null, 3, 1, 'void', "$day 08:05:00", 'x', 2, "$day 18:00:00"), 'a void needs its punch');
        $this->assertNull(TimeClock::fix($this->db, $r['punch_id'], 3, 1, 'void', "$day 08:05:00", '  ', 2, "$day 18:00:00"), 'and a reason');
        $this->assertNotNull(TimeClock::fix($this->db, $r['punch_id'], 3, 1, 'void', "$day 08:05:00", 'Tapped out by mistake', 2, "$day 18:00:00"));
        $this->assertNotNull(TimeClock::fix($this->db, null, 3, 1, 'out', "$day 17:00:00", 'Phone battery died', 2, "$day 18:01:00"));
        $sheet = TimeClock::timesheet($this->db, $day, $day);
        $d = $sheet[3][$day];
        $this->assertSame(540, $d['minutes'], '08:00 to 17:00');
        $this->assertFalse($d['open']);
        $this->assertSame(['in', 'out', 'out'], array_column($d['punches'], 'kind'));
        $this->assertSame('Tapped out by mistake', $d['punches'][1]['void']);
        $this->assertSame('Phone battery died', $d['punches'][2]['fix']);
        $this->assertNull(TimeClock::broken($this->db));
        // an in with no out yet
        $next = strtotime('2026-11-01 08:10:00');
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($next), $next, self::KEY);
        $this->assertTrue(TimeClock::timesheet($this->db, '2026-11-01', '2026-11-01')[3]['2026-11-01']['open']);
        $this->assertSame([], TimeClock::timesheet($this->db, $day, $day, 2), 'another branch');
    }

    public function test_distance_is_in_metres(): void
    {
        $this->assertEqualsWithDelta(111195, TimeClock::distance(0, 0, 1, 0), 50);
        $this->assertEqualsWithDelta(22, TimeClock::distance(self::SPOT[0], self::SPOT[1], self::SPOT[0] + 0.0002, self::SPOT[1]), 1);
    }

    public function test_a_distance_reads_in_metres_up_close_and_km_farther(): void
    {
        // owner, 2026-11-01: the app said "485543 m from the shop"
        $this->assertSame(['85 m', '999 m', '1.0 km', '2.2 km', '99.9 km', '486 km', '1,250 km'],
            array_map([\Radiance\TimeClock::class, 'far'], [85, 999, 1000, 2224, 99940, 485543, 1250000]));
    }

    // ---- the shop's Wi-Fi as the proof when the phone has no usable location (#203) ----

    private const PC_NET = '203.0.113.7';

    public function test_without_a_usable_location_the_shop_wifi_proves_it(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        foreach (['location off' => ['lat' => null, 'lng' => null, 'accuracy' => null, 'age' => null], 'an old fix' => ['age' => 600], 'too rough' => ['accuracy' => 800]] as $why => $over) {
            TimeClock::seen($this->db, 1, self::PC_NET, $now - 40);
            $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, $over), $now, self::KEY, self::PC_NET);
            $this->assertTrue($r['ok'], $why . ': ' . json_encode($r));
            $this->assertSame(['wifi', -1], [$r['proof'], $r['distance']], $why);
            $now += 3600;
        }
        $row = $this->db->row('SELECT proof, lat, lng, accuracy, distance FROM {rpos_punches} ORDER BY punch_id LIMIT 1');
        $this->assertSame(['wifi', 0.0, 0.0, 0.0, -1], [$row['proof'], (float) $row['lat'], (float) $row['lng'], (float) $row['accuracy'], (int) $row['distance']], 'no location is kept for a Wi-Fi punch');
        // a usable location at the branch is still the proof, on the shop's network or not
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY, self::PC_NET);
        $this->assertSame('location', $r['proof']);
        $this->assertNull(TimeClock::broken($this->db), 'Wi-Fi and location punches chain together');
        $this->assertSame(['wifi', 'wifi', 'wifi', 'location'], array_column($this->db->select('SELECT proof FROM {rpos_punches} ORDER BY punch_id'), 'proof'));
    }

    public function test_the_wifi_proof_needs_the_pcs_own_network_lately(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        $off = ['lat' => null, 'lng' => null, 'accuracy' => null, 'age' => null];
        TimeClock::seen($this->db, 1, self::PC_NET, $now - 40);
        $this->assertSame('no_location', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, $off), $now, self::KEY, '198.51.100.9')['error'], 'another network');
        $this->assertSame('no_location', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, $off), $now, self::KEY, '')['error'], 'no address');
        $this->assertSame('weak_location', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['accuracy' => 800]), $now, self::KEY, '198.51.100.9')['error']);
        $later = $now + TimeClock::SEEN + 60;
        $this->assertSame('no_location', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($later, $off), $later, self::KEY, self::PC_NET)['error'], 'the PC not seen for over 5 minutes');
        // another branch's PC on that network proves nothing for branch 1
        TimeClock::seen($this->db, 2, '192.0.2.44', $now);
        $this->assertSame('no_location', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, $off), $now, self::KEY, '192.0.2.44')['error']);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_punches}'));
    }

    public function test_a_location_that_says_far_or_fake_is_refused_on_the_shop_wifi_too(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        TimeClock::seen($this->db, 1, self::PC_NET, $now);
        $far = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['lat' => self::SPOT[0] + 0.01]), $now, self::KEY, self::PC_NET);
        $this->assertSame('far', $far['error'], 'a usable location decides');
        $this->assertSame('mock', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['mock' => true, 'lat' => null]), $now, self::KEY, self::PC_NET)['error']);
        $this->assertSame('not_proven', TimeClock::punch($this->db, self::SLUG, self::phone(''), self::body($now, ['lat' => null]), $now, self::KEY, self::PC_NET)['error']);
        $old = TimeClock::qr(self::SLUG, 1, TimeClock::window($now) - 2, self::KEY);
        $this->assertSame('qr_expired', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $old, 'lat' => null]), $now, self::KEY, self::PC_NET)['error']);
    }

    public function test_a_branch_pc_that_asked_lately_counts_and_a_branch_with_no_spot_takes_the_wifi(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        // branch 3: no PC the owner set, no spot; its PC (the one the owner set) asked for the QR from the shop's network
        $qr3 = TimeClock::qr(self::SLUG, 3, TimeClock::window($now), self::KEY);
        $this->assertSame('qr', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $qr3]), $now, self::KEY, self::PC_NET)['error'], 'no PC shows its QR');
        TimeClock::seen($this->db, 3, self::PC_NET, $now - 10);
        $this->assertTrue(TimeClock::has_pc($this->db, 3, $now));
        $this->assertFalse(TimeClock::has_pc($this->db, 3, $now + TimeClock::SEEN + 1));
        $this->assertSame('no_spot', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $qr3]), $now, self::KEY, '198.51.100.9')['error'], 'no spot, another network');
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['qr' => $qr3]), $now, self::KEY, self::PC_NET);
        $this->assertSame([true, 'wifi'], [$r['ok'], $r['proof']], 'no spot yet: the shop\'s Wi-Fi proves it');
    }

    public function test_the_pcs_address_is_written_at_most_once_a_minute(): void
    {
        $now = strtotime('2026-11-01 08:00:00');
        TimeClock::seen($this->db, 1, self::PC_NET, $now);
        TimeClock::seen($this->db, 1, self::PC_NET, $now + 30);
        $this->assertSame($now, (int) $this->db->value('SELECT seen_at FROM {rpos_clock_seen} WHERE location_id = 1'));
        TimeClock::seen($this->db, 1, self::PC_NET, $now + 61);
        $this->assertSame($now + 61, (int) $this->db->value('SELECT seen_at FROM {rpos_clock_seen} WHERE location_id = 1'));
        TimeClock::seen($this->db, 1, '', $now + 200);
        TimeClock::seen($this->db, 0, self::PC_NET, $now + 200);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_clock_seen}'));
    }

    public function test_a_proof_changed_behind_the_apps_back_shows(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        TimeClock::seen($this->db, 1, self::PC_NET, $now);
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['lat' => null]), $now, self::KEY, self::PC_NET);
        TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now + 3600), $now + 3600, self::KEY, self::PC_NET);
        $this->assertNull(TimeClock::broken($this->db));
        $pdo = $this->db->pdo();
        $pdo->exec('DROP TRIGGER shop_rpos_punches__no_update');
        $pdo->exec("UPDATE shop_rpos_punches SET proof = 'location' WHERE punch_id = 1");
        $this->assertSame(['table' => 'punches', 'id' => 1], TimeClock::broken($this->db), 'a Wi-Fi punch passed off as a location one');
    }

    public function test_ipv6_matches_by_its_64_ipv4_exactly_and_families_never_mix(): void
    {
        // the coordinator, 2026-11-01: on IPv6 each device on the shop's Wi-Fi has its own address, sharing the /64
        $this->assertSame(['203.0.113.7', '203.0.113.7', '2405:8d40:4c81:d5cd::/64', '2405:8d40:4c81:d5cd::/64', '', ''], array_map([TimeClock::class, 'network'],
            ['203.0.113.7', '::ffff:203.0.113.7', '2405:8d40:4c81:d5cd:e8c:6285:7739:770b', '2405:8D40:4C81:D5CD::1', 'nonsense', '']));
        $now = strtotime('2026-11-01 08:58:10');
        $off = ['lat' => null, 'lng' => null, 'accuracy' => null, 'age' => null];
        $try = fn (string $phone): array => TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, $off), $now, self::KEY, $phone);
        // the PC seen over IPv6 only
        TimeClock::seen($this->db, 1, '2405:8d40:4c81:d5cd:e8c:6285:7739:770b', $now - 20);
        $this->assertSame('wifi', $try('2405:8d40:4c81:d5cd:1111:2222:3333:4444')['proof'] ?? null, 'another device in the same /64');
        $this->assertSame('no_location', $try('2405:8d40:4c81:d5ce::1')['error'] ?? null, 'another /64');
        $this->assertSame('no_location', $try('203.0.113.7')['error'] ?? null, 'an IPv4 phone, the PC seen only over IPv6');
        // the PC seen over IPv4 too (as an IPv4-mapped address): a phone on either family matches
        TimeClock::seen($this->db, 1, '::ffff:203.0.113.7', $now - 10);
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_clock_seen} WHERE location_id = 1'), 'one row for each network');
        $this->assertSame('wifi', $try('203.0.113.7')['proof'] ?? null, 'IPv4-mapped counts as IPv4');
        $this->assertSame('wifi', $try('::ffff:203.0.113.7')['proof'] ?? null);
        $this->assertSame('wifi', $try('2405:8d40:4c81:d5cd::99')['proof'] ?? null);
        $this->assertSame('no_location', $try('203.0.113.8')['error'] ?? null, 'IPv4 exactly: a neighbour address is another network');
    }

    public function test_an_ipv6_phone_and_a_pc_seen_only_over_ipv4_dont_match(): void
    {
        $now = strtotime('2026-11-01 08:58:10');
        TimeClock::seen($this->db, 1, '203.0.113.7', $now - 20);
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now, ['lat' => null]), $now, self::KEY, '2405:8d40:4c81:d5cd::5');
        $this->assertSame('no_location', $r['error']);
    }
    public function test_the_shop_s_switch_off_takes_no_punch_and_changes_nothing_kept(): void
    {
        // #210 (owner, 2026-11-02: "only show if the time clock feature is enabled"): no value is off, as every shop starts
        $now = strtotime('2026-11-02 08:00:00');
        $this->assertTrue(TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now), $now, self::KEY)['ok']);
        $this->db->exec("DELETE FROM shop_app_config WHERE \"key\" = 'rpos_time_clock'");
        $this->assertFalse(TimeClock::on($this->db), 'no value: off');
        $kept = fn (): array => [
            $this->db->pdo()->query('SELECT COUNT(*), MAX(hash) FROM shop_rpos_punches')->fetch(PDO::FETCH_NUM),
            (int) $this->db->value('SELECT COUNT(*) FROM {rpos_punch_refusals}'),
            $this->db->pdo()->query('SELECT location_id, lat, lng, radius FROM shop_rpos_clock_spots')->fetchAll(PDO::FETCH_NUM),
            $this->db->pdo()->query('SELECT device_id, revoked_at FROM shop_rpos_clock_devices')->fetchAll(PDO::FETCH_NUM),
        ];
        $before = $kept();
        $r = TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now + 3600), $now + 3600, self::KEY);
        $this->assertSame(['ok' => false, 'error' => 'clock_off', 'location_id' => 0], $r);
        $this->assertSame($before, $kept(), 'nothing written: no punch, no refusal; the spot and the PC as they were');
        // no PC is a time clock while off (the sign-in page and the top bar as a shop without one): over HTTP, with the
        // shop's own key, in TimeClockHttpTest
        foreach (['0', '', 'yes', 'true'] as $value) {
            $this->db->exec("INSERT OR REPLACE INTO shop_app_config (\"key\", \"value\") VALUES ('rpos_time_clock', '$value')");
            $this->assertFalse(TimeClock::on($this->db), $value . ': only 1 is on');
        }
        $this->db->exec("UPDATE shop_app_config SET \"value\" = '1' WHERE \"key\" = 'rpos_time_clock'");
        $this->assertTrue(TimeClock::on($this->db));
        $this->assertSame('out', TimeClock::punch($this->db, self::SLUG, self::phone(), self::body($now + 3600), $now + 3600, self::KEY)['kind'], 'on again: as before');
        $this->assertNull(TimeClock::broken($this->db), 'the chain whole');
    }
}
