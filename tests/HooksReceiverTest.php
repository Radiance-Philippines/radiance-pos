<?php
use PHPUnit\Framework\TestCase;
use Radiance\Hooks\Actions;
use Radiance\Hooks\Hooks;
use Radiance\Hooks\Receiver;

/*
 * A webhook's address answered without a server (#382, core/Hooks/Receiver, Hooks; migration 0061, with the tests' shop_ prefix): the
 * signature (HMAC-SHA256 of "<timestamp>.<body>", header X-Radiance-Signature: sha256=<hex>) right, wrong, and expired; a bearer
 * token; a nonce used once; 404 for a hook that is not there and for one that is off (the same answer); 413, 405, 429; what is
 * stored (the body, a few headers, never Authorization, the signature cut short; a wrong signature without its body); a mapping
 * that cannot be used stored as failed with its reason; the staging copy that keeps and takes no action; the secret sealed; and
 * the nightly clean-up. The actions on a real shop's tables are in HooksHttpTest.
 */
final class HooksReceiverTest extends TestCase
{
    private const NOW = 1790000000;
    private string $file = '';
    private ?Db $db = null;
    private array $env = [];
    private int $seq = 0;

    protected function setUp(): void
    {
        $this->env = $GLOBALS['rpos_env'] ?? [];
        $GLOBALS['rpos_env'] = ['ENCRYPTION_KEY' => 'test-key-0123456789abcdef0123456789abcdef'];
        date_default_timezone_set('Asia/Manila');
        $this->file = sys_get_temp_dir() . '/rpos-hooks-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('hookstest', ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $this->db->pdo()->exec(str_replace('"rpos_', '"shop_rpos_', (string) file_get_contents(__DIR__ . '/../migrations/0061_shop_webhooks.sql')));
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_hooks');
    }

    protected function tearDown(): void
    {
        $GLOBALS['rpos_env'] = $this->env;
        $this->db = null;
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $f) {
            @unlink($f);
        }
    }

    /** @return array{0: string, 1: string} hook id, secret */
    private function hook(string $auth = 'hmac', string $action = 'notice', array $mapping = ['title' => 'event', 'message' => 'text']): array
    {
        $made = Hooks::create($this->db, ['name' => 'Test hook', 'auth_mode' => $auth, 'action' => $action, 'mapping' => $mapping], 2, self::NOW);

        return [$made['hook_id'], $made['secret']];
    }

    private function signed(string $secret, string $body, ?int $time = null, string $nonce = 'n-1', array $more = []): array
    {
        // by default every call has its own timestamp (inside the 5 minutes), so its own signature: the signature is what makes a call "the same call"
        $time ??= self::NOW - 140 + (++$this->seq % 280);

        return ['method' => 'POST', 'body' => $body, 'ip' => '203.0.113.5', 'headers' => ['content-type' => 'application/json', 'x-radiance-timestamp' => (string) $time,
            'x-radiance-nonce' => $nonce, 'x-radiance-signature' => 'sha256=' . Receiver::sign($secret, $time, $body), 'user-agent' => 'Shop/1'] + $more];
    }

    private function delivery(int $id): array
    {
        return $this->db->row('SELECT * FROM {rpos_hook_deliveries} WHERE delivery_id = :id', ['id' => $id]);
    }

    public function test_a_signed_call_is_stored_and_answered_202(): void
    {
        [$id, $secret] = $this->hook();
        $body = '{"event":"Order A-1","text":"Two items"}';
        $r = Receiver::handle($this->db, $id, $this->signed($secret, $body), self::NOW);
        $this->assertSame(202, $r['status']);
        $this->assertTrue($r['body']['ok']);
        $d = $this->delivery($r['body']['id']);
        $this->assertSame([$id, 1, $body, '203.0.113.5', 'failed'], [$d['hook_id'], (int) $d['signature_ok'], $d['body'], $d['ip'], $d['status']], 'stored; failed here only because this scratch shop has no employees to notify');
        $this->assertSame(date('Y-m-d H:i:s', self::NOW), (string) $this->db->value('SELECT last_delivery_at FROM {rpos_hooks} WHERE hook_id = :id', ['id' => $id]));
        // the headers kept: a few, the signature cut short, never the bearer
        $headers = json_decode($d['headers'], true);
        $this->assertSame('Shop/1', $headers['user-agent']);
        $this->assertStringEndsWith('…', $headers['x-radiance-signature']);
        $this->assertLessThan(20, mb_strlen($headers['x-radiance-signature']));
    }

    public function test_a_wrong_signature_is_401_and_stores_only_a_note_without_a_body(): void
    {
        [$id, $secret] = $this->hook();
        $body = '{"event":"x"}';
        $req = $this->signed($secret, $body);
        $req['headers']['x-radiance-signature'] = 'sha256=' . str_repeat('0', 64);
        $r = Receiver::handle($this->db, $id, $req, self::NOW);
        $this->assertSame([401, 'unauthorized'], [$r['status'], $r['body']['error']]);
        $row = $this->db->row('SELECT body, signature_ok, status, result FROM {rpos_hook_deliveries} WHERE hook_id = :id', ['id' => $id]);
        $this->assertSame(['', 0, 'ignored'], [$row['body'], (int) $row['signature_ok'], $row['status']]);
        $this->assertSame('Refused: the message does not match the secret, so it may not come from the other system.', Actions::words($row['result']));
        // the body signed with another secret, the body changed after signing, no signature, a signature not sha256=
        $other = Receiver::handle($this->db, $id, $this->signed('another-secret', $body, null, 'n-2'), self::NOW);
        $changed = $this->signed($secret, $body, null, 'n-3');
        $changed['body'] = '{"event":"y"}';
        $none = $this->signed($secret, $body, null, 'n-4');
        unset($none['headers']['x-radiance-signature']);
        $md5 = $this->signed($secret, $body, null, 'n-5');
        $md5['headers']['x-radiance-signature'] = 'md5=' . md5($body);
        foreach ([$other, Receiver::handle($this->db, $id, $changed, self::NOW), Receiver::handle($this->db, $id, $none, self::NOW), Receiver::handle($this->db, $id, $md5, self::NOW)] as $answer) {
            $this->assertSame(401, $answer['status']);
        }
        // a flood of wrong signatures is noted at most 5 a minute
        for ($i = 0; $i < 12; $i++) {
            Receiver::handle($this->db, $id, $req, self::NOW);
        }
        $this->assertLessThanOrEqual(Receiver::BAD_PER_MINUTE, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries} WHERE hook_id = :id', ['id' => $id]));
    }

    public function test_a_timestamp_more_than_five_minutes_off_is_refused_either_way(): void
    {
        [$id, $secret] = $this->hook();
        $body = '{"event":"x"}';
        foreach ([-301, 301, -86400] as $skew) {
            $r = Receiver::handle($this->db, $id, $this->signed($secret, $body, self::NOW + $skew, 'late' . $skew), self::NOW);
            $this->assertSame(401, $r['status'], (string) $skew);
        }
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $body, self::NOW - 299, 'edge-a'), self::NOW)['status']);
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $body, self::NOW + 299, 'edge-b'), self::NOW)['status']);
        $this->assertSame('Refused: the message is more than 5 minutes off this server\'s clock.', Actions::words((string) $this->db->value("SELECT result FROM {rpos_hook_deliveries} WHERE signature_ok = 0 ORDER BY delivery_id LIMIT 1")));
        // no timestamp, or one that is not a number
        $req = $this->signed($secret, $body, null, 'nots');
        unset($req['headers']['x-radiance-timestamp']);
        $this->assertSame(401, Receiver::handle($this->db, $id, $req, self::NOW)['status']);
        $req['headers']['x-radiance-timestamp'] = 'yesterday';
        $this->assertSame(401, Receiver::handle($this->db, $id, $req, self::NOW)['status']);
    }

    public function test_a_replay_is_refused_whatever_nonce_is_put_on_it(): void
    {
        [$id, $secret] = $this->hook();
        $body = '{"event":"x"}';
        $req = $this->signed($secret, $body, self::NOW, 'n-1');
        $this->assertSame(202, Receiver::handle($this->db, $id, $req, self::NOW)['status']);
        // the very same request: 409, and not stored again
        $again = Receiver::handle($this->db, $id, $req, self::NOW + 30);
        $this->assertSame([409, 'replay'], [$again['status'], $again['body']['error']]);
        // the signature covers only the timestamp and the body: a captured request with a FRESH nonce, a delivery id, or none is the same call
        foreach (['n-2', 'n-3', ''] as $nonce) {
            $fresh = $req;
            $fresh['headers']['x-radiance-nonce'] = $nonce;
            $this->assertSame(409, Receiver::handle($this->db, $id, $fresh, self::NOW + 31)['status'], 'nonce "' . $nonce . '"');
        }
        $with_delivery = $req;
        unset($with_delivery['headers']['x-radiance-nonce']);
        $with_delivery['headers']['x-radiance-delivery'] = 'brand-new';
        $this->assertSame(409, Receiver::handle($this->db, $id, $with_delivery, self::NOW + 31)['status']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries} WHERE signature_ok = 1'), 'nothing was stored again');
        // another timestamp or body is another signature: a new call
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $body, self::NOW + 1, 'n-9'), self::NOW + 31)['status'], 'a new timestamp and a new nonce is a new call');
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, '{"event":"y"}', self::NOW, 'n-10'), self::NOW + 31)['status']);
        // a provider's own delivery id is used IN ADDITION: the same id on a call signed again (new timestamp) is a resend, refused
        $one = $this->signed($secret, '{"event":"d"}', self::NOW + 2, '', ['x-radiance-delivery' => 'del-7']);
        unset($one['headers']['x-radiance-nonce']);
        $this->assertSame(202, Receiver::handle($this->db, $id, $one, self::NOW + 31)['status']);
        $resent = $this->signed($secret, '{"event":"d"}', self::NOW + 3, '', ['x-radiance-delivery' => 'del-7']);
        unset($resent['headers']['x-radiance-nonce']);
        $this->assertSame(409, Receiver::handle($this->db, $id, $resent, self::NOW + 31)['status'], 'the same delivery id, signed again');
        // a key is per hook
        [$id2, $secret2] = $this->hook();
        $this->assertSame(202, Receiver::handle($this->db, $id2, $this->signed($secret2, $body, self::NOW, 'n-1'), self::NOW)['status']);
        // a call refused for its signature burns nothing: the real one with the same headers still goes through
        [$id3, $secret3] = $this->hook();
        $bad = $this->signed('wrong', $body, self::NOW, 'burn');
        $this->assertSame(401, Receiver::handle($this->db, $id3, $bad, self::NOW)['status']);
        $this->assertSame(202, Receiver::handle($this->db, $id3, $this->signed($secret3, $body, self::NOW, 'burn'), self::NOW)['status']);
        // the keys are kept a day, not minutes
        $this->assertSame(409, Receiver::handle($this->db, $id, $req, self::NOW + 280)['status']);
    }

    public function test_a_secret_token_hook_takes_the_same_body_once_in_24_hours(): void
    {
        [$id, $secret] = $this->hook('bearer');
        $call = static fn (string $body, string $nonce): array => ['method' => 'POST', 'body' => $body, 'ip' => '203.0.113.5',
            'headers' => ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $secret, 'x-radiance-nonce' => $nonce]];
        $this->assertSame(202, Receiver::handle($this->db, $id, $call('{"event":"x"}', 'a'), self::NOW)['status']);
        $this->assertSame(409, Receiver::handle($this->db, $id, $call('{"event":"x"}', 'a'), self::NOW + 10)['status'], 'the same call');
        $this->assertSame(409, Receiver::handle($this->db, $id, $call('{"event":"x"}', 'another-nonce'), self::NOW + 10)['status'], 'the same body with a fresh nonce');
        $nothing = $call('{"event":"x"}', '');
        unset($nothing['headers']['x-radiance-nonce']);
        $this->assertSame(409, Receiver::handle($this->db, $id, $nothing, self::NOW + 10)['status'], 'and with no nonce at all');
        $this->assertSame(202, Receiver::handle($this->db, $id, $call('{"event":"y"}', 'y1'), self::NOW + 10)['status'], 'another body is another call');
        $this->assertSame(409, Receiver::handle($this->db, $id, $call('{"event":"x"}', 'b'), self::NOW + 23 * 3600)['status'], 'still refused after 23 hours');
        $this->assertSame(202, Receiver::handle($this->db, $id, $call('{"event":"x"}', 'c'), self::NOW + 25 * 3600)['status'], 'a new call after the day');
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries} WHERE body = :b', ['b' => '{"event":"x"}']));
    }

    public function test_the_body_is_not_read_for_a_hook_that_is_not_there_or_is_off(): void
    {
        [$id, $secret] = $this->hook();
        $reads = 0;
        $lazy = function () use (&$reads, $secret): array {
            $req = $this->signed($secret, '{"event":"x"}');
            $req['body'] = static function () use (&$reads): string {
                $reads++;

                return '{"event":"x"}';
            };

            return $req;
        };
        Receiver::handle($this->db, str_repeat('b', 24), $lazy(), self::NOW);
        $this->assertSame(0, $reads, 'unknown');
        Hooks::set_enabled($this->db, $id, false);
        Receiver::handle($this->db, $id, $lazy(), self::NOW);
        $this->assertSame(0, $reads, 'off');
        Hooks::set_enabled($this->db, $id, true);
        $get = $lazy();
        $get['method'] = 'GET';
        Receiver::handle($this->db, $id, $get, self::NOW);
        $this->assertSame(0, $reads, 'not a POST');
        $big = $lazy();
        $big['length'] = Receiver::MAX_BODY + 1;
        $this->assertSame(413, Receiver::handle($this->db, $id, $big, self::NOW)['status']);
        $this->assertSame(0, $reads, 'declared too big');
        Receiver::handle($this->db, $id, $lazy(), self::NOW);
        $this->assertSame(1, $reads, 'read once, for a hook that is there');
    }

    public function test_a_refused_replay_counts_against_the_hooks_limit_and_the_limit_holds_at_the_edge(): void
    {
        [$id, $secret] = $this->hook();
        $req = $this->signed($secret, '{"event":"x"}', self::NOW, 'n');
        $this->assertSame(202, Receiver::handle($this->db, $id, $req, self::NOW)['status']);
        for ($i = 1; $i < Receiver::LIMIT_PER_MINUTE; $i++) {
            $this->assertSame(409, Receiver::handle($this->db, $id, $req, self::NOW)['status'], 'replay ' . $i);
        }
        $this->assertSame(Receiver::LIMIT_PER_MINUTE, (int) $this->db->value("SELECT hits FROM {rpos_hook_rate} WHERE hook_id = :h AND kind = 'ok'", ['h' => $id]), 'every answered call, replays too, is counted');
        $this->assertSame(429, Receiver::handle($this->db, $id, $req, self::NOW)['status'], 'the next one is over the limit, even a replay');
        $this->assertSame(Receiver::LIMIT_PER_MINUTE, (int) $this->db->value("SELECT hits FROM {rpos_hook_rate} WHERE hook_id = :h AND kind = 'ok'", ['h' => $id]), 'the count never goes past the limit');
    }

    public function test_an_unknown_hook_and_a_switched_off_hook_answer_the_same(): void
    {
        [$id, $secret] = $this->hook();
        $req = $this->signed($secret, '{"event":"x"}');
        Hooks::set_enabled($this->db, $id, false);
        $off = Receiver::handle($this->db, $id, $req, self::NOW);
        $unknown = Receiver::handle($this->db, str_repeat('a', 24), $req, self::NOW);
        $malformed = Receiver::handle($this->db, "x' OR 1=1 --", $req, self::NOW);
        $this->assertSame($off, $unknown, 'the same status and body');
        $this->assertSame($off, $malformed);
        $this->assertSame([404, 'not_found'], [$off['status'], $off['body']['error']]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries}'), 'nothing is stored for either');
        Hooks::set_enabled($this->db, $id, true);
        $this->assertSame(202, Receiver::handle($this->db, $id, $req, self::NOW)['status']);
        // a bad signature to an off hook is not a 401 (that would say the hook is there)
        Hooks::set_enabled($this->db, $id, false);
        $bad = $this->signed('wrong', '{"event":"x"}', null, 'x');
        $this->assertSame(404, Receiver::handle($this->db, $id, $bad, self::NOW)['status']);
    }

    public function test_a_body_over_a_megabyte_is_413_and_a_get_is_405(): void
    {
        [$id, $secret] = $this->hook();
        $big = '{"event":"' . str_repeat('x', Receiver::MAX_BODY) . '"}';
        $r = Receiver::handle($this->db, $id, $this->signed($secret, $big), self::NOW);
        $this->assertSame([413, 'too_big'], [$r['status'], $r['body']['error']]);
        $declared = $this->signed($secret, '{}');
        $declared['length'] = Receiver::MAX_BODY + 1;
        $this->assertSame(413, Receiver::handle($this->db, $id, $declared, self::NOW)['status'], 'a length declared too big is refused before the body is read');
        $exact = '{"event":"' . str_repeat('x', Receiver::MAX_BODY - 12) . '"}';
        $this->assertSame(Receiver::MAX_BODY, strlen($exact));
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $exact, null, 'exact'), self::NOW)['status'], 'exactly 1 MB is fine');
        $get = $this->signed($secret, '');
        $get['method'] = 'GET';
        $r = Receiver::handle($this->db, $id, $get, self::NOW);
        $this->assertSame(405, $r['status']);
        $this->assertSame(['Allow: POST'], $r['headers']);
    }

    public function test_a_hook_answers_60_calls_a_minute_then_429_with_retry_after(): void
    {
        [$id, $secret] = $this->hook();
        $body = '{"event":"x"}';
        for ($i = 1; $i <= Receiver::LIMIT_PER_MINUTE; $i++) {
            $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $body, null, 'r' . $i), self::NOW)['status'], 'call ' . $i);
        }
        $r = Receiver::handle($this->db, $id, $this->signed($secret, $body, null, 'r-over'), self::NOW);
        $this->assertSame([429, 'limited'], [$r['status'], $r['body']['error']]);
        $this->assertSame(['Retry-After: ' . (60 - self::NOW % 60)], $r['headers']);
        // a limited call is not stored and its nonce is not used up: it goes through in the next minute
        $this->assertSame(Receiver::LIMIT_PER_MINUTE, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries}'));
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($secret, $body, self::NOW + 60, 'r-over'), self::NOW + 60)['status']);
        // the limit is the hook's own, and an unauthenticated stranger cannot use it up
        [$id2, $secret2] = $this->hook();
        $this->assertSame(202, Receiver::handle($this->db, $id2, $this->signed($secret2, $body, null, 'other'), self::NOW)['status']);
        [$id3, $secret3] = $this->hook();
        for ($i = 0; $i < 100; $i++) {
            Receiver::handle($this->db, $id3, $this->signed('wrong', $body, null, 'w' . $i), self::NOW);
        }
        $this->assertSame(202, Receiver::handle($this->db, $id3, $this->signed($secret3, $body, null, 'real'), self::NOW)['status']);
    }

    public function test_a_bearer_hook_takes_the_token_and_nothing_else(): void
    {
        [$id, $secret] = $this->hook('bearer');
        $req = ['method' => 'POST', 'body' => '{"event":"x"}', 'ip' => '203.0.113.5', 'headers' => ['content-type' => 'application/json', 'authorization' => 'Bearer ' . $secret, 'x-radiance-nonce' => 'b-1']];
        $r = Receiver::handle($this->db, $id, $req, self::NOW);
        $this->assertSame(202, $r['status']);
        $kept = json_decode($this->delivery($r['body']['id'])['headers'], true);
        $this->assertSame(Radiance\Hooks\Path::MASK, $kept['authorization'], 'the token is never kept');
        $this->assertStringNotContainsString($secret, $this->delivery($r['body']['id'])['headers']);
        $this->assertSame(409, Receiver::handle($this->db, $id, $req, self::NOW)['status'], 'a nonce is used once here too');
        $wrong = $req;
        $wrong['headers']['authorization'] = 'Bearer ' . $secret . 'x';
        $wrong['headers']['x-radiance-nonce'] = 'b-2';
        $this->assertSame(401, Receiver::handle($this->db, $id, $wrong, self::NOW)['status']);
        $none = $req;
        unset($none['headers']['authorization']);
        $none['headers']['x-radiance-nonce'] = 'b-3';
        $this->assertSame(401, Receiver::handle($this->db, $id, $none, self::NOW)['status']);
        // a signed call to a bearer hook, and a bearer call to a signed hook, are not accepted
        $signed = $this->signed($secret, '{"event":"x"}', null, 'b-4');
        $this->assertSame(401, Receiver::handle($this->db, $id, $signed, self::NOW)['status']);
        [$hid, $hsecret] = $this->hook('hmac');
        $as_bearer = $req;
        $as_bearer['headers']['authorization'] = 'Bearer ' . $hsecret;
        $this->assertSame(401, Receiver::handle($this->db, $hid, $as_bearer, self::NOW)['status']);
    }

    public function test_a_mapping_that_cannot_be_used_is_stored_failed_with_its_reason(): void
    {
        [$id, $secret] = $this->hook('hmac', 'notice', ['title' => 'event', 'message' => 'text']);
        $r = Receiver::handle($this->db, $id, $this->signed($secret, '{"event":"Order A-1"}'), self::NOW);
        $this->assertSame([202, 'failed'], [$r['status'], $r['body']['status']], 'the call is stored and answered; its action did not happen');
        $d = $this->delivery($r['body']['id']);
        $this->assertSame('failed', $d['status']);
        $this->assertSame('Nothing at text in the message for the message.', Actions::words($d['result']));
        $this->assertSame('', $d['action_ref']);
        // not JSON at all
        $r = Receiver::handle($this->db, $id, $this->signed($secret, 'hello, not data', null, 'n-x'), self::NOW);
        $this->assertSame('failed', $this->delivery($r['body']['id'])['status']);
        $this->assertSame("The message isn't in a form we can read (JSON or a form), so nothing could be read from it.", Actions::words($this->delivery($r['body']['id'])['result']));
        // a form body is read
        $req = $this->signed($secret, 'event=Hi&text=There', null, 'n-form');
        $req['headers']['content-type'] = 'application/x-www-form-urlencoded';
        $r = Receiver::handle($this->db, $id, $req, self::NOW);
        $this->assertNotSame("The message isn't in a form we can read (JSON or a form), so nothing could be read from it.", Actions::words($this->delivery($r['body']['id'])['result']));
    }

    public function test_the_staging_copy_keeps_the_call_and_takes_no_action(): void
    {
        [$id, $secret] = $this->hook('hmac', 'notice', ['title' => 'event', 'message' => 'text']);
        $GLOBALS['rpos_env']['RPOS_STAGING'] = '1';
        $r = Receiver::handle($this->db, $id, $this->signed($secret, '{"event":"A","text":"B"}'), self::NOW);
        $this->assertSame([202, 'ignored'], [$r['status'], $r['body']['status']]);
        $d = $this->delivery($r['body']['id']);
        $this->assertSame(['ignored', '{"event":"A","text":"B"}', ''], [$d['status'], $d['body'], $d['action_ref']]);
        $this->assertSame('Kept only: this is a staging copy and takes no action.', Actions::words($d['result']));
    }

    public function test_the_secret_is_sealed_and_a_new_one_stops_the_old(): void
    {
        [$id, $secret] = $this->hook();
        $stored = (string) $this->db->value('SELECT secret FROM {rpos_hooks} WHERE hook_id = :id', ['id' => $id]);
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame($secret, Hooks::secret(Hooks::find($this->db, $id)));
        $this->assertMatchesRegularExpression('/^rpwh_[a-f0-9]{48}$/', $secret);
        $this->assertMatchesRegularExpression(Receiver::ID, $id);
        $body = '{"event":"x"}';
        $new = Hooks::rotate($this->db, $id, self::NOW);
        $this->assertNotSame($secret, $new);
        $this->assertSame(401, Receiver::handle($this->db, $id, $this->signed($secret, $body, null, 'old'), self::NOW)['status'], 'the old secret stops at once');
        $this->assertSame(202, Receiver::handle($this->db, $id, $this->signed($new, $body, null, 'new'), self::NOW)['status']);
        // another key cannot open it: refused (not an error page), and a shop with no key cannot make a hook
        $GLOBALS['rpos_env']['ENCRYPTION_KEY'] = 'a-different-key-0123456789abcdef0123456789';
        $this->assertNull(Hooks::secret(Hooks::find($this->db, $id)));
        $this->assertSame(401, Receiver::handle($this->db, $id, $this->signed($new, $body, null, 'k'), self::NOW)['status']);
        $GLOBALS['rpos_env']['ENCRYPTION_KEY'] = '';
        $this->expectException(\RuntimeException::class);
        Hooks::create($this->db, ['name' => 'x', 'auth_mode' => 'hmac', 'action' => 'notice', 'mapping' => []], 2);
    }

    public function test_the_form_is_checked(): void
    {
        $employee = static fn (int $id): bool => $id === 3;
        $ok = Hooks::check(['name' => ' Online store ', 'auth_mode' => 'hmac', 'action' => 'order', 'map_items' => 'order.lines', 'map_item' => 'sku', 'map_qty' => '', 'map_assign_to' => '3', 'map_title' => 'ignored: another action'], $employee);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['name' => 'Online store', 'auth_mode' => 'hmac', 'action' => 'order', 'mapping' => ['items' => 'order.lines', 'item' => 'sku', 'assign_to' => 3]], $ok['values'], 'only the chosen action\'s fields, only those filled');
        $bad = Hooks::check(['name' => '', 'auth_mode' => 'basic', 'action' => 'order', 'map_items' => 'order..lines', 'map_assign_to' => '9'], $employee);
        $this->assertSame(['name', 'auth_mode', 'map_items', 'map_item', 'map_assign_to'], array_keys($bad['errors']));
        $this->assertSame(['rpos_hooks_map_not_employee', []], $bad['errors']['map_assign_to']);
        $this->assertArrayHasKey('action', Hooks::check(['name' => 'x', 'auth_mode' => 'hmac', 'action' => 'delete_everything'], $employee)['errors']);
        $this->assertArrayHasKey('name', Hooks::check(['name' => str_repeat('n', 81), 'auth_mode' => 'hmac', 'action' => 'notice', 'map_title' => 'a', 'map_message' => 'b'], $employee)['errors']);
        $notice = Hooks::check(['name' => 'N', 'auth_mode' => 'bearer', 'action' => 'notice', 'map_title' => 'Order {order.id}', 'map_message' => 'text'], $employee);
        $this->assertSame([], $notice['errors']);
    }

    public function test_the_nightly_clean_up_keeps_30_days_and_drops_what_nothing_needs(): void
    {
        [$id, $secret] = $this->hook();
        $row = static fn (string $at): array => ['hook_id' => $id, 'received_at' => $at, 'body' => '{}', 'signature_ok' => 1, 'status' => 'done'];
        $this->db->insert('rpos_hook_deliveries', $row(date('Y-m-d H:i:s', self::NOW - 31 * 86400)));
        $this->db->insert('rpos_hook_deliveries', $row(date('Y-m-d H:i:s', self::NOW - 29 * 86400)));
        $this->db->insert('rpos_hook_deliveries', $row(date('Y-m-d H:i:s', self::NOW)));
        $this->db->exec('INSERT INTO {rpos_hook_nonces} (hook_id, nonce_hash, at) VALUES (:h, :n, :at)', ['h' => $id, 'n' => 'old', 'at' => self::NOW - 2 * 86400]);
        $this->db->exec('INSERT INTO {rpos_hook_nonces} (hook_id, nonce_hash, at) VALUES (:h, :n, :at)', ['h' => $id, 'n' => 'new', 'at' => self::NOW]);
        $this->db->exec("INSERT INTO {rpos_hook_rate} (hook_id, minute, kind, hits) VALUES (:h, :m, 'ok', 1)", ['h' => $id, 'm' => intdiv(self::NOW, 60) - 600]);
        $this->assertSame(1, Hooks::prune($this->db, self::NOW));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_deliveries}'));
        $this->assertSame(['new'], array_column($this->db->select('SELECT nonce_hash FROM {rpos_hook_nonces}'), 'nonce_hash'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_hook_rate}'));
        // deleting a hook takes its calls, nonces and counts with it
        Hooks::delete($this->db, $id);
        foreach (['rpos_hooks', 'rpos_hook_deliveries', 'rpos_hook_nonces', 'rpos_hook_rate'] as $table) {
            $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {' . $table . '}'), $table);
        }
    }
}
