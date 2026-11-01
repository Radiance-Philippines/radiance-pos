<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\Push;

/*
 * The phone alerts (#175, core/Push, migration 0029; docs/android/DESIGN.md section 5): a token per phone, moved off a
 * phone it leaves; an alert queued only for people whose phone takes alerts, in each one's own language; the money
 * ones only to the Reports grant, never to the one who did it or to Radiance support; the queue written out as the
 * admin's file (url on the shop's address), emptied, alerts older than an hour dropped; the tokens the admin found gone
 * cleared; the phones listed for Radiance's own notices (never Radiance support's). On a scratch file with migrations 0027 and 0029 (prefixed, as
 * the tests' shop is) and a scratch run/ folder.
 */
final class PushTest extends TestCase
{
    private const NOW = '2026-10-31 16:40:00';
    private const BASE = 'https://posv3.radianceph.com/lmt/';

    private string $file = '';
    private string $home = '';
    private ?Db $db = null;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-push-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->home = sys_get_temp_dir() . '/rpos-push-home-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/run', 0700, true);
        $this->db = Db::connect('pushtest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $pdo = $this->db->pdo();
        $pdo->exec('CREATE TABLE shop_people (person_id INTEGER PRIMARY KEY AUTOINCREMENT, first_name TEXT, last_name TEXT)');
        $pdo->exec("CREATE TABLE shop_employees (person_id INTEGER PRIMARY KEY, username TEXT, deleted INTEGER NOT NULL DEFAULT 0, language_code TEXT NOT NULL DEFAULT '')");
        $pdo->exec('CREATE TABLE shop_permissions (permission_id TEXT PRIMARY KEY, module_id TEXT, location_id INTEGER)');
        $pdo->exec('CREATE TABLE shop_grants (permission_id TEXT, person_id INTEGER, menu_group TEXT)');
        $pdo->exec('CREATE TABLE shop_stock_locations (location_id INTEGER PRIMARY KEY, location_name TEXT, deleted INTEGER NOT NULL DEFAULT 0)');
        foreach (['0027_phones.sql', '0029_push.sql', '0034_phone_approval.sql'] as $m) {
            $pdo->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/' . $m)));
        }
        $pdo->exec("INSERT INTO shop_permissions VALUES ('reports', 'reports', NULL), ('employees', 'employees', NULL), ('sales', 'sales', NULL)");
        // the owner (Reports, Taglish), the manager (Reports), a cashier (Sales), Radiance support (every grant)
        foreach ([['Olivia', 'owner', 'tl-PH', ['reports', 'employees']], ['Mark', 'mark', '', ['reports']], ['Ana', 'ana', '', ['sales']], ['Super', 'super', '', ['reports', 'employees', 'sales']]] as [$name, $user, $lang, $grants]) {
            $pdo->exec("INSERT INTO shop_people (first_name, last_name) VALUES ('" . $name . "', '')");
            $id = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO shop_employees (person_id, username, language_code) VALUES ($id, '$user', '$lang')");
            foreach ($grants as $g) {
                $pdo->exec("INSERT INTO shop_grants VALUES ('$g', $id, 'home')");
            }
            $pdo->exec("INSERT INTO shop_rpos_phones (person_id, public_key, linked_at, push_token) VALUES ($id, 'k', '" . self::NOW . "', '" . self::token($user) . "')");
        }
        \Radiance\Support::forget();
        \Radiance\AppConfig::set_all(['language_code' => 'en-US', 'currency_symbol' => '₱']);
    }

    protected function tearDown(): void
    {
        $this->db = null;
        \Radiance\Support::forget();
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    private static function token(string $who): string
    {
        return 'fcm-' . $who . ':' . str_repeat('A', 140);
    }

    private function id(string $user): int
    {
        return (int) $this->db->value('SELECT person_id FROM {employees} WHERE username = :u', ['u' => $user]);
    }

    private function phone(string $user): int
    {
        return (int) $this->db->value('SELECT phone_id FROM {rpos_phones} WHERE person_id = :p', ['p' => $this->id($user)]);
    }

    private static function text(): \Closure
    {
        return static fn (string $l): array => [Lang::in($l, 'rpos_push', 'rpos_push_void_title', '₱540.00'), Lang::in($l, 'rpos_push', 'rpos_push_void_body', '1234', 'Ana', 'Wrong price')];
    }

    /** @return list<array<string, mixed>> the out files' messages, oldest file first */
    private function out(): array
    {
        $files = glob($this->home . '/run/push/out/lmt/*.json') ?: [];
        sort($files);
        $messages = [];
        foreach ($files as $f) {
            $this->assertMatchesRegularExpression('/^\d{8}T\d{6}-[0-9a-f]{8}\.json$/D', basename($f));
            $this->assertSame('0600', substr(sprintf('%o', fileperms($f)), -4));
            $data = json_decode((string) file_get_contents($f), true);
            $this->assertSame(1, $data['v']);
            $this->assertSame('lmt', $data['shop']);
            $messages = array_merge($messages, $data['messages']);
        }

        return $messages;
    }

    public function test_a_token_is_set_cleared_and_moves_off_a_phone_it_left(): void
    {
        $this->assertFalse(Push::token($this->db, $this->phone('ana'), 'not a token!'));
        $this->assertTrue(Push::token($this->db, $this->phone('ana'), self::token('mark')));
        $this->assertSame(self::token('mark'), $this->db->value('SELECT push_token FROM {rpos_phones} WHERE phone_id = :id', ['id' => $this->phone('ana')]));
        $this->assertSame('', $this->db->value('SELECT push_token FROM {rpos_phones} WHERE phone_id = :id', ['id' => $this->phone('mark')]));
        $this->assertTrue(Push::token($this->db, $this->phone('ana'), ''));
        $this->assertSame('', $this->db->value('SELECT push_token FROM {rpos_phones} WHERE phone_id = :id', ['id' => $this->phone('ana')]));
    }

    public function test_the_money_alerts_go_to_reports_only_not_the_doer_nor_support(): void
    {
        $to = Push::with_grant($this->db, 'reports', [$this->id('mark')]);
        $this->assertSame([$this->id('owner')], $to);
        $this->assertEqualsCanonicalizing([$this->id('owner'), $this->id('mark')], Push::with_grant($this->db, 'reports'));
        // a phone without a token, a revoked one, a deleted employee: no alerts
        $this->db->exec("UPDATE {rpos_phones} SET push_token = '' WHERE person_id = :p", ['p' => $this->id('mark')]);
        $this->assertSame([$this->id('owner')], Push::with_grant($this->db, 'reports'));
        $this->db->exec('UPDATE {rpos_phones} SET revoked_at = :at WHERE person_id = :p', ['at' => self::NOW, 'p' => $this->id('owner')]);
        $this->assertSame([], Push::with_grant($this->db, 'reports'));
    }

    public function test_each_alert_is_in_its_persons_language_and_only_for_phones_with_alerts(): void
    {
        $this->db->exec("UPDATE {rpos_phones} SET push_token = '' WHERE person_id = :p", ['p' => $this->id('ana')]);
        $n = Push::add($this->db, [$this->id('owner'), $this->id('mark'), $this->id('ana'), 0, 999], 'sale_voided', self::text(), 'sales/receipt/1234', 'sale_voided-1234', self::NOW);
        $this->assertSame(2, $n);
        $rows = $this->db->select('SELECT person_id, title, body, path, tag FROM {rpos_push_queue} ORDER BY push_id');
        $this->assertSame([
            ['person_id' => $this->id('owner'), 'title' => 'Na-void ang benta · ₱540.00', 'body' => 'POS 1234, ni Ana · Wrong price', 'path' => 'sales/receipt/1234', 'tag' => 'sale_voided-1234'],
            ['person_id' => $this->id('mark'), 'title' => 'Sale voided · ₱540.00', 'body' => 'POS 1234, by Ana · Wrong price', 'path' => 'sales/receipt/1234', 'tag' => 'sale_voided-1234'],
        ], array_map(static fn (array $r): array => ['person_id' => (int) $r['person_id']] + array_slice($r, 1), $rows));
        // the page's own language is left as it was
        $this->assertSame('en-US', Lang::code());
        $this->assertSame(0, Push::add($this->db, [$this->id('owner')], 'no_such_kind', self::text(), '', '', self::NOW));
    }

    public function test_long_text_is_cut_for_the_lock_screen(): void
    {
        Push::add($this->db, [$this->id('mark')], 'chat', static fn (string $l): array => [str_repeat('t', 300), str_repeat("b\n", 300)], '', 'chat-1', self::NOW);
        $row = $this->db->row('SELECT title, body FROM {rpos_push_queue}');
        $this->assertSame(Push::TITLE_MAX, mb_strlen($row['title']));
        $this->assertStringEndsWith('…', $row['title']);
        $this->assertSame(Push::BODY_MAX, mb_strlen($row['body']));
        $this->assertStringNotContainsString("\n", $row['body']);
    }

    public function test_flush_writes_the_admins_file_empties_the_queue_and_drops_old_alerts(): void
    {
        Push::add($this->db, [$this->id('owner'), $this->id('mark')], 'sale_voided', self::text(), 'sales/receipt/1234', 'sale_voided-1234', self::NOW);
        Push::add($this->db, [$this->id('mark')], 'day_closed', static fn (string $l): array => ['Old', 'from two hours ago'], 'reports', 'day_closed-1', '2026-10-31 14:40:00');
        $this->assertSame(2, Push::flush($this->db, $this->home, 'lmt', self::BASE, self::NOW));
        $messages = $this->out();
        $this->assertCount(2, $messages);
        $this->assertSame(['id', 'token', 'kind', 'title', 'body', 'url', 'tag'], array_keys($messages[0]));
        $this->assertSame(self::token('owner'), $messages[0]['token']);
        $this->assertSame('sale_voided', $messages[0]['kind']);
        $this->assertSame(self::BASE . 'sales/receipt/1234', $messages[1]['url']);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_push_queue}'));
        // nothing queued: no file
        $this->assertSame(0, Push::flush($this->db, $this->home, 'lmt', self::BASE, self::NOW));
        $this->assertCount(1, glob($this->home . '/run/push/out/lmt/*.json'));
        // a bad slug, a home without run/: nothing written
        $this->assertSame(0, Push::flush($this->db, $this->home, '../etc', self::BASE, self::NOW));
        $this->assertSame(0, Push::flush($this->db, $this->home . '/nowhere', 'lmt', self::BASE, self::NOW));
    }

    public function test_an_alert_whose_phone_was_unlinked_is_not_sent(): void
    {
        Push::add($this->db, [$this->id('mark')], 'cash_short', static fn (string $l): array => ['Lacson closing: short ₱120.00', 'Shift 1, counted by Ana'], 'cashups', 'cash_short-3', self::NOW);
        $this->db->exec('UPDATE {rpos_phones} SET revoked_at = :at WHERE person_id = :p', ['at' => self::NOW, 'p' => $this->id('mark')]);
        $this->assertSame(0, Push::flush($this->db, $this->home, 'lmt', self::BASE, self::NOW));
        $this->assertSame([], glob($this->home . '/run/push/out/lmt/*.json'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_push_queue}'));
    }

    public function test_the_tokens_the_admin_found_gone_are_cleared_and_the_phones_listed(): void
    {
        mkdir($this->home . '/run/push/dead', 0700, true);
        file_put_contents($this->home . '/run/push/dead/lmt.json', json_encode(['at' => '2026-10-31T16:00:00+08:00', 'tokens' => [self::token('mark'), 'junk!']]));
        Push::add($this->db, [$this->id('owner'), $this->id('mark')], 'sale_voided', self::text(), '', 'x', self::NOW);
        $this->assertSame(1, Push::flush($this->db, $this->home, 'lmt', self::BASE, self::NOW));
        $this->assertSame([self::token('owner')], array_column($this->out(), 'token'));
        $this->assertSame('', $this->db->value('SELECT push_token FROM {rpos_phones} WHERE person_id = :p', ['p' => $this->id('mark')]));
        $tokens = json_decode((string) file_get_contents($this->home . '/run/push/tokens/lmt.json'), true);
        $this->assertSame('lmt', $tokens['shop']);
        $this->assertSame([
            ['token' => self::token('owner'), 'lang' => 'tl-PH'],
            ['token' => self::token('ana'), 'lang' => 'en-US'],
        ], $tokens['phones']);
    }

    public function test_the_words_are_the_same_keys_in_every_language(): void
    {
        $keys = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_push_lang.php';

            return array_keys($lang);
        };
        $this->assertSame($keys('en-US'), $keys('tl-PH'));
        $lang = [];
        include __DIR__ . '/../language/tl-PH/rpos_push_lang.php';
        foreach ($lang as $key => $line) {
            $this->assertDoesNotMatchRegularExpression('/\b(inventory|cashier|staff|puwede|kaha|telepono|rows|kawani|kustomer)\b/i', $line, $key);
        }
    }
}
