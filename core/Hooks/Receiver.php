<?php
namespace Radiance\Hooks;

use Radiance\Staging;

/**
 * POST <shop>/hooks/<hook id>: one incoming webhook (#382, modules/hooks). No session, no sign-in, no CSRF: the hook's
 * own secret is the key, checked before anything is written. HTTP-free (the controller gives it the request), so every
 * answer is tested without a server (tests/HooksReceiverTest.php).
 *
 * Answers, in the order they are decided:
 *   404  the hook is not there or is switched off (the same answer, so ids cannot be probed; a malformed id too)
 *   405  not a POST
 *   413  the body is over 1 MB
 *   401  the signature (hmac: HMAC-SHA256 of "<X-Radiance-Timestamp>.<raw body>" with the secret, header
 *        X-Radiance-Signature: sha256=<hex>) or the bearer token is wrong, or the timestamp is more than 5 minutes off
 *   429  the hook has had its limit of calls this minute (Retry-After)
 *   409  the call was seen before (replay_keys: the signature, or for a secret-token hook the body's hash, within 24 hours; a
 *        nonce or delivery id the sender sends counts too, in addition)
 *   202  stored: the delivery is on the list, and its action has been tried (done / failed with the reason) or, on the
 *        staging copy, left alone (ignored: it never acts, never calls out)
 * Nothing unauthenticated is stored but a small note of a wrong signature (no body), at most 5 a minute per hook, so a
 * provider's mistake shows on the list and a flood cannot fill the file.
 */
final class Receiver
{
    public const MAX_BODY = 1048576;
    /** The calls a hook answers in one minute */
    public const LIMIT_PER_MINUTE = 60;
    /** How far the timestamp may be from this server's clock, seconds */
    public const SKEW = 300;
    /** How long a replay key is remembered, seconds: a day (a secret-token hook has no timestamp, so its body hash needs it; a signed one fails on its timestamp after 5 minutes anyway) */
    public const NONCE_KEEP = 86400;
    /** The notes of a wrong signature kept a minute per hook */
    public const BAD_PER_MINUTE = 5;
    public const ID = '/^[a-f0-9]{24}$/';

    /**
     * @param array{method: string, body: string, headers: array<string, string>, ip: string, length?: ?int} $req headers with lower-case names
     * @return array{status: int, body: array<string, mixed>, headers?: list<string>}
     */
    public static function handle(object $db, string $hook_id, array $req, ?int $now = null): array
    {
        $now ??= time();
        $hook = preg_match(self::ID, $hook_id) === 1 ? Hooks::find($db, $hook_id) : null;
        if ($hook === null || (int) $hook['enabled'] !== 1) {
            return self::answer(404, 'not_found');
        }
        if (strtoupper($req['method']) !== 'POST') {
            return self::answer(405, 'method', ['Allow: POST']);
        }
        // a length declared too big is refused before anything is read; the body itself is read only now, for a hook that is there
        // and on (a closure from the controller: php://input is never touched for an address that is not a hook)
        if (($req['length'] ?? 0) > self::MAX_BODY) {
            return self::answer(413, 'too_big');
        }
        $body = $req['body'] instanceof \Closure ? (string) ($req['body'])() : (string) $req['body'];
        if (strlen($body) > self::MAX_BODY) {
            return self::answer(413, 'too_big');
        }
        $req['body'] = $body;
        $headers = $req['headers'];
        $why = self::authenticate($hook, $headers, $body, $now);
        if ($why !== null) {
            self::note_bad($db, $hook, $req, $why, $now);

            return self::answer(401, 'unauthorized');
        }
        $minute = intdiv($now, 60);
        $keys = self::replay_keys($hook, $headers, $body);
        // one transaction (the write lock first): the minute's count goes up only while there is room (an UPSERT with a condition,
        // so two calls at the limit cannot both get in), THEN the replay keys are looked up; a refused replay is counted too
        $id = $db->transaction(static function (object $db) use ($hook, $req, $headers, $keys, $now, $minute, $body): int|string {
            $db->exec('DELETE FROM {rpos_hook_nonces} WHERE at < :old', ['old' => $now - self::NONCE_KEEP]);
            $room = $db->exec("INSERT INTO {rpos_hook_rate} (hook_id, minute, kind, hits) VALUES (:h, :m, 'ok', 1) ON CONFLICT (hook_id, minute, kind) DO UPDATE SET hits = hits + 1 WHERE hits < :limit",
                ['h' => $hook['hook_id'], 'm' => $minute, 'limit' => self::LIMIT_PER_MINUTE]);
            if ($room === 0) {
                return 'limited';
            }
            $db->exec('DELETE FROM {rpos_hook_rate} WHERE minute < :old', ['old' => $minute - 60]);
            foreach ($keys as $key) {
                if ($db->value('SELECT 1 FROM {rpos_hook_nonces} WHERE hook_id = :h AND nonce_hash = :n', ['h' => $hook['hook_id'], 'n' => hash('sha256', $key)]) !== null) {
                    return 'replay';
                }
            }
            foreach ($keys as $key) {
                $db->exec('INSERT INTO {rpos_hook_nonces} (hook_id, nonce_hash, at) VALUES (:h, :n, :at)', ['h' => $hook['hook_id'], 'n' => hash('sha256', $key), 'at' => $now]);
            }
            $at = date('Y-m-d H:i:s', $now);
            $db->exec('UPDATE {rpos_hooks} SET last_delivery_at = :at WHERE hook_id = :id', ['at' => $at, 'id' => $hook['hook_id']]);

            return $db->insert('rpos_hook_deliveries', [
                'hook_id' => $hook['hook_id'],
                'received_at' => $at,
                'ip' => mb_substr($req['ip'], 0, 64),
                'headers' => self::headers_kept($headers),
                'body' => $body,
                'signature_ok' => 1,
                'status' => 'stored',
            ]);
        });
        if ($id === 'limited') {
            return self::answer(429, 'limited', ['Retry-After: ' . (60 - $now % 60)]);
        }
        if ($id === 'replay') {
            return self::answer(409, 'replay');
        }
        $status = self::process($db, $hook, (int) $id, $body, $headers['content-type'] ?? '');

        return ['status' => 202, 'body' => ['ok' => true, 'id' => (int) $id, 'status' => $status]];
    }

    /**
     * What makes a call "the same call", whatever headers the sender puts on it (the signature covers only the timestamp and the
     * body, so a nonce header could be changed by anyone holding a captured request):
     *   signed hooks: the signature itself, always (a captured request resent with another nonce is the same signature);
     *   secret-token hooks: the body's own hash, for 24 hours (nothing else in the call is the sender's own).
     * A delivery id or nonce the sender sends is a second key IN ADDITION: seen before, it is a replay too (a resend of the same
     * delivery that was signed again).
     * @param array<string, mixed> $hook
     * @param array<string, string> $headers
     * @return list<string>
     */
    public static function replay_keys(array $hook, array $headers, string $body): array
    {
        $keys = [(string) $hook['auth_mode'] === 'hmac' ? 'sig:' . strtolower(substr(trim($headers['x-radiance-signature'] ?? ''), 7)) : 'body:' . hash('sha256', $body)];
        $own = trim($headers['x-radiance-nonce'] ?? '') ?: trim($headers['x-radiance-delivery'] ?? '');
        if ($own !== '') {
            $keys[] = 'id:' . $own;
        }

        return $keys;
    }

    /**
     * Runs a stored delivery's action and writes down what became of it (also Replay, with $replay_by); the staging copy
     * takes no action. Returns the status written.
     * @param array<string, mixed> $hook
     */
    public static function process(object $db, array $hook, int $delivery_id, string $body, string $content_type, ?int $replay_by = null): string
    {
        if (Staging::on()) {
            self::finish($db, $delivery_id, 'ignored', Actions::code('rpos_hooks_r_staging'), '', $replay_by);

            return 'ignored';
        }
        $data = Path::parse($body, $content_type);
        if ($data === null) {
            self::finish($db, $delivery_id, 'failed', Actions::code('rpos_hooks_why_not_data'), '', $replay_by);

            return 'failed';
        }
        try {
            $r = Actions::run($db, $hook, $data);
        } catch (\Throwable $e) {
            error_log('radiance-pos hooks: delivery ' . $delivery_id . ' of hook ' . $hook['hook_id'] . ' failed: ' . $e->getMessage());
            $r = ['ok' => false, 'result' => Actions::code('rpos_hooks_why_error'), 'ref' => '', 'reference' => null];
        }
        $status = $r['ok'] ? 'done' : 'failed';
        self::finish($db, $delivery_id, $status, $r['result'], $r['ref'], $replay_by, $r['reference'] ?? null);

        return $status;
    }

    private static function finish(object $db, int $id, string $status, string $result, string $ref, ?int $replay_by, ?string $reference = null): void
    {
        $row = ['status' => $status, 'result' => mb_substr($result, 0, 1000), 'action_ref' => mb_substr($ref, 0, 100)];
        if ($reference !== null) {
            $row['reference'] = mb_substr($reference, 0, 100);
        }
        if ($replay_by !== null) {
            $row += ['replayed_at' => date('Y-m-d H:i:s'), 'replayed_by' => $replay_by];
        }
        $db->update('rpos_hook_deliveries', $row, 'delivery_id = :id', ['id' => $id]);
    }

    /**
     * Why the request is not from the hook's provider, or null when it is
     * @param array<string, mixed> $hook
     * @param array<string, string> $headers
     */
    public static function authenticate(array $hook, array $headers, string $body, int $now): ?string
    {
        $secret = Hooks::secret($hook);
        if ($secret === null) {
            return 'no_secret';
        }
        if ((string) $hook['auth_mode'] === 'bearer') {
            $given = trim($headers['authorization'] ?? '');
            if (stripos($given, 'Bearer ') !== 0) {
                return 'no_token';
            }

            return hash_equals($secret, trim(substr($given, 7))) ? null : 'bad_token';
        }
        $stamp = trim($headers['x-radiance-timestamp'] ?? '');
        if (preg_match('/^\d{9,12}$/', $stamp) !== 1) {
            return 'no_timestamp';
        }
        if (abs($now - (int) $stamp) > self::SKEW) {
            return 'expired';
        }
        $given = trim($headers['x-radiance-signature'] ?? '');
        if (stripos($given, 'sha256=') !== 0) {
            return 'no_signature';
        }

        return hash_equals(self::sign($secret, $stamp, $body), strtolower(substr($given, 7))) ? null : 'bad_signature';
    }

    /** The signature a provider sends: hex HMAC-SHA256 of "<timestamp>.<raw body>" */
    public static function sign(string $secret, string|int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** A wrong signature on the list (no body), at most BAD_PER_MINUTE a minute for the hook */
    private static function note_bad(object $db, array $hook, array $req, string $why, int $now): void
    {
        $minute = intdiv($now, 60);
        if (self::hits($db, (string) $hook['hook_id'], $minute, 'bad') >= self::BAD_PER_MINUTE) {
            return;
        }
        $db->transaction(static function (object $db) use ($hook, $req, $why, $now, $minute): void {
            self::count($db, (string) $hook['hook_id'], $minute, 'bad');
            $db->insert('rpos_hook_deliveries', [
                'hook_id' => $hook['hook_id'],
                'received_at' => date('Y-m-d H:i:s', $now),
                'ip' => mb_substr($req['ip'], 0, 64),
                'headers' => self::headers_kept($req['headers']),
                'body' => '',
                'signature_ok' => 0,
                'status' => 'ignored',
                'result' => Actions::code('rpos_hooks_r_' . $why),
            ]);
        });
    }

    private static function hits(object $db, string $hook_id, int $minute, string $kind): int
    {
        return (int) $db->value('SELECT hits FROM {rpos_hook_rate} WHERE hook_id = :h AND minute = :m AND kind = :k', ['h' => $hook_id, 'm' => $minute, 'k' => $kind]);
    }

    private static function count(object $db, string $hook_id, int $minute, string $kind): void
    {
        $db->exec('INSERT INTO {rpos_hook_rate} (hook_id, minute, kind, hits) VALUES (:h, :m, :k, 1) ON CONFLICT (hook_id, minute, kind) DO UPDATE SET hits = hits + 1',
            ['h' => $hook_id, 'm' => $minute, 'k' => $kind]);
    }

    /**
     * The few headers worth keeping, as JSON: never Authorization or a cookie, and the signature cut short
     * @param array<string, string> $headers
     */
    private static function headers_kept(array $headers): string
    {
        $keep = [];
        foreach (['content-type', 'user-agent', 'x-radiance-timestamp', 'x-radiance-nonce', 'x-radiance-delivery', 'x-request-id'] as $name) {
            if (isset($headers[$name]) && $headers[$name] !== '') {
                $keep[$name] = mb_substr($headers[$name], 0, 200);
            }
        }
        if (!empty($headers['x-radiance-signature'])) {
            $keep['x-radiance-signature'] = mb_substr($headers['x-radiance-signature'], 0, 15) . '…';
        }
        if (!empty($headers['authorization'])) {
            $keep['authorization'] = Path::MASK;
        }

        return (string) json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: array<string, mixed>, headers?: list<string>}
     */
    private static function answer(int $status, string $error, array $headers = []): array
    {
        return ['status' => $status, 'body' => ['ok' => false, 'error' => $error]] + ($headers !== [] ? ['headers' => $headers] : []);
    }
}
