<?php
use PHPUnit\Framework\TestCase;
use Radiance\TimeClock;

/*
 * The time clock (#173, core/TimeClock, migration 0028): the branch QR good for its window and the one before only;
 * the time-clock PC's cookie; a punch refused for each way of cheating (a phone that can't prove itself, an old or
 * forged QR, a fake or old or weak location, away from the shop, no spot set), each refusal kept; a punch chained,
 * never changed or deleted; fixes; the timesheet's hours. On a scratch file, prefixed as the tests' shop is.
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
        $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/0028_time_clock.sql')));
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

    public function test_a_pc_keeps_its_branch_signed_for_its_own_shop_only(): void
    {
        // #202: the branch the register was opened at, in a cookie only this shop's key signs
        $key = TimeClock::key('x');
        $value = TimeClock::pc_value('pgt', 2, $key);
        $this->assertMatchesRegularExpression('/^1\.2\.[A-Za-z0-9_-]{22}$/', $value);
        $this->assertSame(2, TimeClock::pc_location($value, 'pgt', $key));
        $this->assertNull(TimeClock::pc_location($value, 'lmt', $key), 'another shop');
        $this->assertNull(TimeClock::pc_location($value, 'pgt', TimeClock::key('y')), 'another key');
        $this->assertNull(TimeClock::pc_location(str_replace('1.2.', '1.3.', $value), 'pgt', $key), 'another branch');
        $this->assertNull(TimeClock::pc_location($value, 'pgt', ''), 'no key: no time clock');
        $this->assertNull(TimeClock::pc_location('garbage', 'pgt', $key));
    }
}
