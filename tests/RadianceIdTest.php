<?php
use PHPUnit\Framework\TestCase;
use Radiance\RadianceId;

/*
 * Radiance ID's client (radiance-pos #321; core/RadianceId; radianceph docs/IAM.md §API 2, 3 and 7, branch iam-p1):
 * the doc's test vector byte for byte, the request's signature and the answer's; the same without the sodium extension
 * (Hostinger's PHP, #178); an answer trusted only when the answer key signed it over our own nonce; the seal opens only
 * with the intake key; nothing is set up while the keys aren't in the code; every §7 error mapped to what the caller
 * does; never a body, a sealed value or a password in an answer, a message or the log. The host key: tools/iam-keys.php.
 */
final class RadianceIdTest extends TestCase
{
    private const BODY = '{"v":1,"shop":"mercury","username":"ana","result":"ok","hash_version":2,"password_sealed":"c2VhbGVk","address":"203.0.113.7","at":1794787200}';
    private const NONCE = '00112233445566778899aabbccddeeff';
    private const SIGNATURE = 'u958ebqkRV0sNjM5WNBFTs9uUvoPeYu-UqUqyBj9Y8yMu__OVTrS4W64mXDnOxRvjPJLZ_vDxIwdYPQ2eiYbCg';
    private const ANSWER_BODY = '{"ok":true,"recorded":1,"outcome":"match"}';
    private const ANSWER_SIGNATURE = 'HD23nYMVbPGv6PKDMeaLhDwi8hJhAloJlRXY2piNMhmGbtQfWGFbGrJklpSG7qNgf9A91Uk1u29R45qYkV2fBw';

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        RadianceId::forget();
        foreach ($this->paths as $path) {
            is_dir($path) ? exec('rm -rf ' . escapeshellarg($path)) : @unlink($path);
        }
    }

    private static function host(): string
    {
        return sodium_crypto_sign_seed_keypair(str_repeat("\x2a", 32));
    }

    private static function answer(): string
    {
        return sodium_crypto_sign_seed_keypair(str_repeat("\x2b", 32));
    }

    public function test_the_docs_test_vector_byte_for_byte(): void
    {
        $pair = self::host();
        $public = sodium_crypto_sign_publickey($pair);
        $this->assertSame('GX9rI+FshTLGq8g4+s1ep4m+DHaykgM0A5v6iz02jWE=', base64_encode($public));
        $this->assertSame('b600306cfa76723f', RadianceId::key_id($public));
        $this->assertSame('67de46560964e632031e8da2c33e6b42969f5205f001a0cb2a9c500a4bf58ee7', hash('sha256', self::BODY));
        $this->assertSame("rid-request-v1\nPOST\n/iam/shadow/compare\n1794787200\n" . self::NONCE . "\n67de46560964e632031e8da2c33e6b42969f5205f001a0cb2a9c500a4bf58ee7",
            RadianceId::request_message('POST', RadianceId::PATHS['compare'], 1794787200, self::NONCE, self::BODY), 'six lines, no newline at the end');
        $this->assertSame(self::SIGNATURE, RadianceId::sign(RadianceId::request_message('post', '/iam/shadow/compare', 1794787200, self::NONCE, self::BODY), sodium_crypto_sign_secretkey($pair)));
        // the four headers as sent
        $this->assertSame(['X-Rid-Key' => 'b600306cfa76723f', 'X-Rid-Time' => '1794787200', 'X-Rid-Nonce' => self::NONCE, 'X-Rid-Signature' => self::SIGNATURE],
            RadianceId::headers('/iam/shadow/compare', self::BODY, sodium_crypto_sign_secretkey($pair), 1794787200, self::NONCE));

        // the answer, as Radiance ID signs it and as POS v3 checks it
        $answer = self::answer();
        $this->assertSame('RQigeqlBcH8+stuUyIl6gLLBGXR2tt4hOsJz332GxP8=', base64_encode(sodium_crypto_sign_publickey($answer)));
        $message = RadianceId::answer_message(self::NONCE, 200, 1794787201, self::ANSWER_BODY);
        $this->assertSame(self::ANSWER_SIGNATURE, RadianceId::sign($message, sodium_crypto_sign_secretkey($answer)));
        $this->assertTrue(RadianceId::verify(self::ANSWER_SIGNATURE, $message, sodium_crypto_sign_publickey($answer)));
        $keys = [RadianceId::key_id(sodium_crypto_sign_publickey($answer)) => sodium_crypto_sign_publickey($answer)];
        $headers = ['x-rid-key' => RadianceId::key_id(sodium_crypto_sign_publickey($answer)), 'x-rid-time' => '1794787201', 'x-rid-signature' => self::ANSWER_SIGNATURE];
        $this->assertTrue(RadianceId::trusted($headers, self::ANSWER_BODY, self::NONCE, 200, $keys));
        // bound to our nonce, the status, the time and the body; signed by the answer key, not another
        $this->assertFalse(RadianceId::trusted($headers, self::ANSWER_BODY, str_repeat('0', 32), 200, $keys), 'another request\'s answer');
        $this->assertFalse(RadianceId::trusted($headers, self::ANSWER_BODY, self::NONCE, 409, $keys));
        $this->assertFalse(RadianceId::trusted(['x-rid-time' => '1794787202'] + $headers, self::ANSWER_BODY, self::NONCE, 200, $keys));
        $this->assertFalse(RadianceId::trusted($headers, str_replace('match', 'mismatch', self::ANSWER_BODY), self::NONCE, 200, $keys));
        $this->assertFalse(RadianceId::trusted($headers, self::ANSWER_BODY, self::NONCE, 200, [RadianceId::key_id(sodium_crypto_sign_publickey(self::host())) => sodium_crypto_sign_publickey(self::host())]));
        $this->assertFalse(RadianceId::trusted(['x-rid-signature' => ''] + $headers, self::ANSWER_BODY, self::NONCE, 200, $keys));
        $this->assertFalse(RadianceId::trusted(['x-rid-signature' => self::SIGNATURE] + $headers, self::ANSWER_BODY, self::NONCE, 200, $keys), 'the request\'s signature is not the answer\'s');
    }

    /** iam/check's fixed vector (the admin's CheckTest pins it; the PM's contract, 2026-11-16): the same keys and nonce */
    public function test_the_check_vector_byte_for_byte(): void
    {
        $body = '{"v":1,"shop":"lmt","username":"maria","password_sealed":"c2VhbGVk","epoch":"6f1c0e2a9b7d4c3e8a5f2b1d0c9e7a64","outbox_seq":1234,"hash_version":2,"address":"203.0.113.7","device":"web","at":1794787200}';
        $signature = 'i52urbUOqaBAkX1Hb3xXt3oLlIy8pNiQtASL8tGO661-fIX9vMcXS6RcOf2AhcAQvm9qPlPozbO4KFF1YQkzAA';
        $answer_body = '{"ok":true,"step":"decide","answer":"yes","current":true,"recorded":5120}';
        $answer_signature = 'rzPbl5kHWnq_BJsjQSrOWk4MVXf5kd2CyQFoOKU49XWgSMyQm67MHluYdwwNcuLDHThs1TpglP1b77r5QdvsDA';
        $this->assertSame('/iam/check', RadianceId::PATHS['check']);
        $this->assertSame('83cac21b5e1271c4ed32b16ec1804a632de76c6eb9398f1e5991a7959db8fe49', hash('sha256', $body));
        $pair = self::host();
        $this->assertSame($signature, RadianceId::sign(RadianceId::request_message('POST', RadianceId::PATHS['check'], 1794787200, self::NONCE, $body), sodium_crypto_sign_secretkey($pair)));
        $answer = self::answer();
        $message = RadianceId::answer_message(self::NONCE, 200, 1794787201, $answer_body);
        $this->assertSame($answer_signature, RadianceId::sign($message, sodium_crypto_sign_secretkey($answer)));
        $keys = [RadianceId::key_id(sodium_crypto_sign_publickey($answer)) => sodium_crypto_sign_publickey($answer)];
        $headers = ['x-rid-key' => RadianceId::key_id(sodium_crypto_sign_publickey($answer)), 'x-rid-time' => '1794787201', 'x-rid-signature' => $answer_signature];
        $this->assertTrue(RadianceId::trusted($headers, $answer_body, self::NONCE, 200, $keys));
        $this->assertFalse(RadianceId::trusted($headers, str_replace('"yes"', '"no"', $answer_body), self::NONCE, 200, $keys), 'a changed answer is not trusted');
        // the client takes the answer through post(): its fields come back, the 3 s cap is the check's
        $this->assertSame(3, RadianceId::TIMEOUTS['check']);
        RadianceId::use(['intake' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())), 'answer' => [base64_encode(sodium_crypto_sign_publickey($answer))],
            'secret' => sodium_crypto_sign_secretkey($pair),
            'transport' => function (string $url, array $headers_sent, string $sent, float|int $timeout) use ($answer, $answer_body): array {
                $nonce = $headers_sent['X-Rid-Nonce'];
                $time = 1794787201;
                $signed = RadianceId::sign(RadianceId::answer_message($nonce, 200, $time, $answer_body), sodium_crypto_sign_secretkey($answer));

                return [200, ['X-Rid-Key' => RadianceId::key_id(sodium_crypto_sign_publickey($answer)), 'X-Rid-Time' => (string) $time, 'X-Rid-Signature' => $signed], $answer_body];
            }]);
        try {
            $reply = RadianceId::post('check', $body, 1794787200);
        } finally {
            RadianceId::forget();
        }
        $this->assertTrue($reply['ok']);
        $this->assertSame(['ok' => true, 'step' => 'decide', 'answer' => 'yes', 'current' => true, 'recorded' => 5120], $reply['answer']);
    }

    /**
     * #178: Hostinger's PHP has no sodium extension; core/lib's sodium_compat gives the same bytes (php -n, every module
     * this PHP loads but sodium)
     */
    public function test_the_vector_without_the_sodium_extension(): void
    {
        $modules = '';
        foreach (get_loaded_extensions() as $ext) {
            if (strtolower($ext) !== 'sodium' && is_file(ini_get('extension_dir') . '/' . strtolower($ext) . '.so')) {
                $modules .= ' -d extension=' . escapeshellarg(strtolower($ext));
            }
        }
        $intake = sodium_crypto_box_keypair();
        $code = 'if (extension_loaded("sodium")) { echo "{\"skip\":true}"; exit; }'
            . 'require ' . var_export(dirname(__DIR__) . '/core/autoload.php', true) . ';'
            . 'Radiance\SupportPass::sodium();'
            . 'Radiance\RadianceId::use(["intake" => ' . var_export(base64_encode(sodium_crypto_box_publickey($intake)), true) . ']);'
            . '$s = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x2a", 32)));'
            . 'echo json_encode(["sig" => Radiance\RadianceId::sign(Radiance\RadianceId::request_message("POST", "/iam/shadow/compare", 1794787200, ' . var_export(self::NONCE, true) . ', ' . var_export(self::BODY, true) . '), $s),'
            . '"answer" => Radiance\RadianceId::trusted(["x-rid-key" => ' . var_export(RadianceId::key_id(sodium_crypto_sign_publickey(self::answer())), true) . ', "x-rid-time" => "1794787201", "x-rid-signature" => ' . var_export(self::ANSWER_SIGNATURE, true) . '], '
            . var_export(self::ANSWER_BODY, true) . ', ' . var_export(self::NONCE, true) . ', 200, [' . var_export(RadianceId::key_id(sodium_crypto_sign_publickey(self::answer())), true) . ' => base64_decode(' . var_export(base64_encode(sodium_crypto_sign_publickey(self::answer())), true) . ')]),'
            . '"sealed" => Radiance\RadianceId::seal("a-made-up-hash")]);';
        exec(escapeshellarg(PHP_BINARY) . ' -n' . $modules . ' -d error_reporting=-1 -d display_errors=stderr -d error_log=/dev/null -r ' . escapeshellarg($code) . ' 2>/dev/null', $lines, $exit);
        $got = json_decode((string) end($lines), true);
        if (($got['skip'] ?? false) === true) {
            $this->markTestSkipped('this PHP has sodium built in, so php -n still loads it');
        }
        $this->assertSame(0, $exit);
        $this->assertSame(self::SIGNATURE, $got['sig'] ?? null);
        $this->assertTrue($got['answer'] ?? false);
        $this->assertSame('a-made-up-hash', sodium_crypto_box_seal_open((string) base64_decode((string) ($got['sealed'] ?? ''), true), $intake), 'sealed there, opened here');
    }

    public function test_the_seal_opens_only_with_the_intake_key(): void
    {
        $intake = sodium_crypto_box_keypair();
        RadianceId::use(['intake' => base64_encode(sodium_crypto_box_publickey($intake))]);
        $hash = password_hash('a password', PASSWORD_BCRYPT, ['cost' => 4]);
        $sealed = RadianceId::seal($hash);
        $this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]+={0,2}$#D', $sealed, 'standard base64 with padding');
        $this->assertSame(0, strlen($sealed) % 4);
        $this->assertLessThanOrEqual(RadianceId::MAX_SEALED, strlen($sealed));
        $this->assertStringNotContainsString($hash, $sealed);
        $this->assertSame($hash, sodium_crypto_box_seal_open((string) base64_decode($sealed, true), $intake));
        $this->assertNotSame($sealed, RadianceId::seal($hash), 'a new seal every time');
        $this->assertFalse(@sodium_crypto_box_seal_open((string) base64_decode($sealed, true), sodium_crypto_box_keypair()), 'another key opens nothing');
        // a value too long for Radiance ID is refused, without the value in the message
        try {
            RadianceId::seal(str_repeat('s', 800));
            $this->fail('too long');
        } catch (LengthException $e) {
            $this->assertStringNotContainsString('sss', $e->getMessage());
        }
    }

    public function test_the_keys_in_the_code_and_nothing_without_them(): void
    {
        // Radiance ID's public halves (iam:keys on the admin's host, 2026-11-11), each with the key id the PM gave
        $this->assertSame('5137b58a45e76d8a', substr(hash('sha256', (string) base64_decode(RadianceId::INTAKE_KEY, true)), 0, 16));
        $this->assertCount(1, RadianceId::ANSWER_KEYS);
        $this->assertSame('0573a6eaaddb3461', substr(hash('sha256', (string) base64_decode(RadianceId::ANSWER_KEYS[0], true)), 0, 16));
        // without them (as before the keys were made), nothing is set up
        RadianceId::use(['intake' => '', 'answer' => []]);
        $this->assertNull(RadianceId::intake());
        $this->assertSame([], RadianceId::answer_keys());
        // a home with no key file
        $home = $this->paths[] = sys_get_temp_dir() . '/rpos-rid-home-' . bin2hex(random_bytes(4));
        RadianceId::use(['intake' => '', 'answer' => [], 'home' => $home, 'transport' => function (): array {
            $this->fail('nothing is sent while not set up');
        }]);
        $this->assertFalse(RadianceId::ready());
        $this->assertSame(['ok' => false, 'status' => 0, 'error' => 'not_set_up', 'next' => RadianceId::LATER, 'answer' => []], RadianceId::post('changes', '{}'));
        try {
            RadianceId::seal('x');
            $this->fail('no seal without the intake key');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not set up', $e->getMessage());
        }
        // the keys in the code but no host key yet: still nothing
        RadianceId::use(['home' => $home, 'intake' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())), 'answer' => [base64_encode(sodium_crypto_sign_publickey(self::answer()))],
            'transport' => function (): array {
                $this->fail('nothing is sent without the host key');
            }]);
        $this->assertSame('not_set_up', RadianceId::post('import', '{}')['error']);
    }

    public function test_the_host_key_is_read_only_when_closed_to_others(): void
    {
        $home = $this->paths[] = sys_get_temp_dir() . '/rpos-rid-home-' . bin2hex(random_bytes(4));
        mkdir($home . '/run/keys', 0700, true);
        $secret = sodium_crypto_sign_secretkey(self::host());
        file_put_contents($home . '/run/keys/iam-host', base64_encode($secret) . "\n");
        $this->assertSame($home . '/run/keys/iam-host', RadianceId::key_path($home));
        chmod($home . '/run/keys/iam-host', 0644);
        RadianceId::use(['home' => $home]);
        $this->assertNull(RadianceId::secret(), 'readable by others: not used');
        chmod($home . '/run/keys/iam-host', 0600);
        RadianceId::use(['home' => $home]);
        $this->assertSame($secret, RadianceId::secret());
        file_put_contents($home . '/run/keys/iam-host', base64_encode(substr($secret, 0, 32)) . "\n");
        RadianceId::use(['home' => $home]);
        $this->assertNull(RadianceId::secret(), 'not one key');
    }

    /** A transport that answers as Radiance ID would (signed with the answer key over the request's nonce) */
    private function answers(int $status, array $json, array &$sent, ?string $sign_with = null, bool $signed = true): Closure
    {
        $answer = sodium_crypto_sign_secretkey(self::answer());

        return static function (string $url, array $headers, string $body, int $timeout) use ($status, $json, &$sent, $sign_with, $answer, $signed): array {
            $sent[] = ['url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout];
            $raw = (string) json_encode($json);
            if (!$signed) {
                return [$status, ['Content-Type' => 'application/json'], $raw];
            }
            $secret = $sign_with ?? $answer;
            $time = time();

            return [$status, ['X-Rid-Key' => RadianceId::key_id(sodium_crypto_sign_publickey_from_secretkey($secret)), 'X-Rid-Time' => (string) $time,
                'X-Rid-Signature' => RadianceId::sign(RadianceId::answer_message($headers['X-Rid-Nonce'], $status, $time, $raw), $secret)], $raw];
        };
    }

    private function set_up_keys(Closure $transport): void
    {
        RadianceId::use(['url' => 'https://id.example.test', 'intake' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())),
            'answer' => [base64_encode(sodium_crypto_sign_publickey(self::answer()))], 'secret' => sodium_crypto_sign_secretkey(self::host()), 'transport' => $transport]);
    }

    public function test_a_request_is_signed_and_a_trusted_answer_is_done(): void
    {
        $sent = [];
        $this->set_up_keys($this->answers(200, ['ok' => true, 'shop' => 'lmt', 'acked_through' => 45, 'applied' => 5, 'repeated' => 0, 'skipped' => 0], $sent));
        $this->assertTrue(RadianceId::ready());
        $body = '{"v":1,"shop":"lmt","changes":[]}';
        $r = RadianceId::post('changes', $body, 1794787200);
        $this->assertSame(['ok' => true, 'status' => 200, 'error' => null, 'next' => RadianceId::DONE], array_diff_key($r, ['answer' => 1]));
        $this->assertSame(45, $r['answer']['acked_through']);
        $this->assertSame('https://id.example.test/iam/shadow/changes', $sent[0]['url']);
        $this->assertSame(30, $sent[0]['timeout']);
        $this->assertSame($body, $sent[0]['body'], 'the exact bytes signed are the bytes sent');
        $h = $sent[0]['headers'];
        $this->assertSame(['X-Rid-Key', 'X-Rid-Time', 'X-Rid-Nonce', 'X-Rid-Signature'], array_keys($h));
        $this->assertSame('b600306cfa76723f', $h['X-Rid-Key']);
        $this->assertSame('1794787200', $h['X-Rid-Time']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $h['X-Rid-Nonce']);
        $this->assertTrue(RadianceId::verify($h['X-Rid-Signature'], RadianceId::request_message('POST', '/iam/shadow/changes', 1794787200, $h['X-Rid-Nonce'], $body), sodium_crypto_sign_publickey(self::host())));
        // a new nonce every request; the compare's 3 seconds, import's 30
        RadianceId::post('compare', $body);
        RadianceId::post('import', $body);
        $this->assertNotSame($sent[0]['headers']['X-Rid-Nonce'], $sent[1]['headers']['X-Rid-Nonce']);
        $this->assertSame([3, 30], [$sent[1]['timeout'], $sent[2]['timeout']]);
        $this->assertSame(['https://id.example.test/iam/shadow/compare', 'https://id.example.test/iam/shadow/import'], [$sent[1]['url'], $sent[2]['url']]);
    }

    public function test_every_error_is_mapped_to_what_the_caller_does(): void
    {
        foreach (RadianceId::ERRORS as $error => [$status, $next]) {
            $sent = [];
            $this->set_up_keys($this->answers($status, ['ok' => false, 'error' => $error] + ($error === 'gap' ? ['expected' => 41] : []), $sent));
            $r = RadianceId::post('changes', '{}');
            $this->assertSame([false, $status, $error, $next], [$r['ok'], $r['status'], $r['error'], $r['next']], $error);
        }
        $this->assertSame([401, RadianceId::FIX], RadianceId::ERRORS['signature']);
        $this->assertSame([409, RadianceId::GAP], RadianceId::ERRORS['gap']);
        $this->assertSame([409, RadianceId::NOT_IMPORTED], RadianceId::ERRORS['not_imported']);
        $this->assertSame([503, RadianceId::LATER], RadianceId::ERRORS['not_set_up']);
        $this->assertSame([429, RadianceId::LATER], RadianceId::ERRORS['rate_limited']);
        // the gap says where to send from
        $sent = [];
        $this->set_up_keys($this->answers(409, ['ok' => false, 'error' => 'gap', 'expected' => 41], $sent));
        $this->assertSame(41, RadianceId::post('changes', '{}')['answer']['expected']);
        // a code §7 doesn't name: a person looks (a server error: later)
        $this->set_up_keys($this->answers(422, ['ok' => false, 'error' => 'something_new'], $sent));
        $this->assertSame(['unknown', RadianceId::FIX], array_values(array_intersect_key(RadianceId::post('changes', '{}'), ['error' => 1, 'next' => 1])));
        $this->set_up_keys($this->answers(500, ['ok' => false], $sent));
        $this->assertSame(['unknown', RadianceId::LATER], array_values(array_intersect_key(RadianceId::post('changes', '{}'), ['error' => 1, 'next' => 1])));
        // a 200 that doesn't say ok is not done
        $this->set_up_keys($this->answers(200, ['ok' => false, 'error' => 'invalid'], $sent));
        $this->assertFalse(RadianceId::post('changes', '{}')['ok']);
    }

    public function test_an_answer_not_signed_by_the_answer_key_is_never_acted_on(): void
    {
        $sent = [];
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        foreach ([
            'another key' => $this->answers(200, ['ok' => true, 'acked_through' => 999], $sent, $other),
            'unsigned' => $this->answers(200, ['ok' => true, 'acked_through' => 999], $sent, null, false),
            'a forged gap' => $this->answers(409, ['ok' => false, 'error' => 'gap', 'expected' => 1], $sent, $other),
            'unsigned not_set_up' => $this->answers(503, ['ok' => false, 'error' => 'not_set_up'], $sent, null, false),
        ] as $case => $transport) {
            $this->set_up_keys($transport);
            $this->assertSame(['ok' => false, 'error' => 'untrusted', 'next' => RadianceId::LATER, 'answer' => []], array_diff_key(RadianceId::post('changes', '{}'), ['status' => 1]), $case);
        }
        // an answer signed for another request (its nonce) is not ours
        $answer = sodium_crypto_sign_secretkey(self::answer());
        $this->set_up_keys(static function (string $url, array $headers, string $body) use ($answer): array {
            $raw = '{"ok":true,"acked_through":999}';

            return [200, ['X-Rid-Key' => RadianceId::key_id(sodium_crypto_sign_publickey_from_secretkey($answer)), 'X-Rid-Time' => (string) time(),
                'X-Rid-Signature' => RadianceId::sign(RadianceId::answer_message(str_repeat('ab', 16), 200, time(), $raw), $answer)], $raw];
        });
        $this->assertSame('untrusted', RadianceId::post('changes', '{}')['error']);
        // no answer in time
        $this->set_up_keys(static fn (): array => [0, [], '']);
        $this->assertSame(['ok' => false, 'status' => 0, 'error' => 'unreachable', 'next' => RadianceId::LATER, 'answer' => []], RadianceId::post('compare', '{}'));
    }

    public function test_never_a_body_a_seal_or_a_hash_in_a_message_or_the_log(): void
    {
        $log = $this->paths[] = sys_get_temp_dir() . '/rpos-rid-log-' . bin2hex(random_bytes(4));
        $was = ini_set('error_log', $log);
        try {
            $hash = password_hash('seeded password', PASSWORD_BCRYPT, ['cost' => 4]);
            $sent = [];
            $this->set_up_keys($this->answers(422, ['ok' => false, 'error' => 'seal', 'field' => 'changes.0.hash_sealed'], $sent));
            $sealed = RadianceId::seal($hash);
            $body = (string) json_encode(['v' => 1, 'shop' => 'lmt', 'changes' => [['seq' => 1, 'at' => 1, 'type' => 'password_set', 'person' => 2, 'hash_version' => 2, 'hash_sealed' => $sealed]]]);
            $r = RadianceId::post('changes', $body);
            $this->assertSame('seal', $r['error']);
            $text = json_encode($r);
            foreach ([$hash, $sealed, 'seeded password'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $text);
            }
            foreach (['nope', 'changes', 'compare'] as $endpoint) {
                try {
                    RadianceId::post($endpoint === 'nope' ? 'nope' : $endpoint, $body);
                } catch (InvalidArgumentException $e) {
                    $this->assertStringNotContainsString($sealed, $e->getMessage());
                }
            }
        } finally {
            ini_set('error_log', (string) $was);
        }
        $logged = is_file($log) ? (string) file_get_contents($log) : '';
        $this->assertStringNotContainsString($hash, $logged);
        $this->assertStringNotContainsString($sealed, $logged);
        $this->assertStringNotContainsString('seeded password', $logged);
    }
}
