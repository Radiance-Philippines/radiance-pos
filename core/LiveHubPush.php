<?php
namespace Radiance;

/**
 * The POS's side of the live hub (radiance-hub, https://hub.radianceph.com; owner, 2026-12-07: "ikonekta sa hub ang mga apps
 * naten na dating gumagamit ng flow"): where the shop's live events are posted, and how. One place for both senders,
 * core/LivePublish (after the response) and tools/live-forward.php (the sweep).
 *
 * - The address and the secret are the account's hub file, <home>/run/live-hub.json: {"url": "https://hub.radianceph.com",
 *   "secret": "<32+ chars>", "push": optional full address, "publish_on_write": true}. The secret is the one the hub's app "pos"
 *   reads from that same file (secret_file), so tickets and pushes agree. Nothing here is in the repo.
 * - The push address is "push" when the file has one, else "<url>/pos/push" (the hub's per-app route; /push is the same app).
 * - A push is one signed POST: {"shops": {"<slug>": [{"id", "person", "type", "payload"}, ...]}}, headers X-Live-Time and
 *   X-Live-Signature = HMAC-SHA256 of "<time>.<body>" (the hub's verifyPush). The hub drops an id at or below its newest of
 *   that shop, so a row sent by both senders shows once.
 * Unit-tested: tests/LiveHubPushTest.php.
 */
final class LiveHubPush
{
    /** @return array{push: string, secret: string}|null the hub to push to, or null when the file is missing or not right */
    public static function config(string $home): ?array
    {
        $data = json_decode((string) @file_get_contents(rtrim($home, '/') . '/run/live-hub.json'), true);

        return is_array($data) ? self::fromArray($data) : null;
    }

    /**
     * @param array<string, mixed> $data the decoded hub file
     * @return array{push: string, secret: string}|null
     */
    public static function fromArray(array $data): ?array
    {
        $secret = (string) ($data['secret'] ?? '');
        $push = (string) ($data['push'] ?? '');
        if ($push === '') {
            $url = rtrim((string) ($data['url'] ?? ''), '/');
            $push = preg_match('#^https?://[a-z0-9.:\[\]-]+$#i', $url) === 1 ? $url . '/pos/push' : '';
        }
        // the shop's events go in the body: HTTPS, or plain HTTP to this machine only (SecureUrl)
        if (preg_match('#^https?://[a-z0-9.:\[\]-]+(/[A-Za-z0-9._~/-]*)?$#i', $push) !== 1 || !SecureUrl::ok($push) || strlen($secret) < 32) {
            return null;
        }

        return ['push' => $push, 'secret' => $secret];
    }

    /**
     * The push body of a batch
     * @param array<string, list<array{id: int, person: int, type: string, payload: mixed}>> $batch shop => rows
     */
    public static function body(array $batch): string
    {
        return (string) json_encode(['shops' => $batch], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @return array{X-Live-Time: string, X-Live-Signature: string} */
    public static function sign(string $body, string $secret, ?int $now = null): array
    {
        $time = (string) ($now ?? time());

        return ['X-Live-Time' => $time, 'X-Live-Signature' => hash_hmac('sha256', $time . '.' . $body, $secret)];
    }

    /**
     * Rows of rpos_events (event_id, person_id, type, payload JSON text) as one shop's rows of a push, in the order given
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, person: int, type: string, payload: object}>
     */
    public static function rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            // decoded as objects, so {} stays {} on the way (an empty array would become [])
            $payload = json_decode((string) $r['payload']);
            $out[] = ['id' => (int) $r['event_id'], 'person' => (int) $r['person_id'], 'type' => (string) $r['type'], 'payload' => is_object($payload) ? $payload : new \stdClass()];
        }

        return $out;
    }

    /**
     * One signed POST to the hub
     * @param array{push: string, secret: string} $config
     * @param callable(string, string, list<string>, int): array{0: int, 1: string|false}|null $transport a stand-in (tests): url, body,
     *     header lines, timeout => [status (0: no answer), answer]
     * @return int the HTTP status, 0 when the hub did not answer
     */
    public static function post(array $config, string $body, int $timeout = 3, ?callable $transport = null, ?int $now = null): int
    {
        $lines = ['Content-Type: application/json'];
        foreach (self::sign($body, $config['secret'], $now) as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        [$status] = ($transport ?? [self::class, 'send'])($config['push'], $body, $lines, $timeout);

        return $status;
    }

    /** @return array{0: int, 1: string|false} */
    public static function send(string $url, string $body, array $headers, int $timeout): array
    {
        if (Staging::refuse('live hub ' . $url)) { // fail closed: a staging copy never posts to the live hub
            return [0, false];
        }
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true]]);
        $answer = @file_get_contents($url, false, $ctx);
        $status = isset($http_response_header[0]) && preg_match('#\s(\d{3})(\s|$)#', $http_response_header[0], $m) ? (int) $m[1] : 0;

        return [$answer === false ? 0 : $status, $answer];
    }
}
