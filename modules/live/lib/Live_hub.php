<?php
/**
 * The live hub (radiance-hub, https://hub.radianceph.com, app "pos"; before 2026-12-07 live-hub/server.mjs on the VPS; owner,
 * 2026-10-24: "Build it, trial on demo first"): one Node.js process holds
 * every shop's live lines, so they cost the shops' website no PHP worker. posv3 only signs each screen's ticket: its
 * shop and person and an expiry, with the secret the hub shares. The hub sends that person their own events of that
 * shop, nothing else.
 *
 * - On for a shop when the account's hub file is there (<home>/radiance-pos/run/live-hub.json: {"url": "https://hub.radianceph.com", "secret"}; the hub reads the same file's secret) and
 *   the shop's .env says LIVE_HUB=on (demo first, then every shop); otherwise the screens use modules/live itself.
 * - A ticket lasts TTL; a screen whose ticket ran out asks live/ticket for a new one (rpos-live.js).
 * Unit-tested: tests/LiveHubTest.php (and the hub's own live-hub/test.mjs checks the same tickets).
 */
final class Live_hub
{
    public const TTL = 43200;

    /** @return array{url: string, secret: string}|null the account's hub, or null when there is none (or it is not right) */
    public static function config(?string $file = null): ?array
    {
        $file ??= defined('RPOS_TENANT_DIR') ? dirname(RPOS_TENANT_DIR, 2) . '/run/live-hub.json' : '';
        if ($file === '' || !is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        $url = is_array($data) ? rtrim((string) ($data['url'] ?? ''), '/') : '';
        $secret = is_array($data) ? (string) ($data['secret'] ?? '') : '';
        if (!preg_match('#^https?://[a-z0-9.:-]+$#i', $url) || strlen($secret) < 32) {
            return null;
        }

        return ['url' => $url, 'secret' => $secret];
    }

    /** The shop's screens use the hub: there is one, and the shop's .env turns it on (LIVE_HUB=on) */
    public static function enabled(?array $env = null): bool
    {
        $env ??= $GLOBALS['rpos_env'] ?? [];

        return strtolower((string) ($env['LIVE_HUB'] ?? '')) === 'on' && self::config() !== null;
    }

    /**
     * What the page's rpos-live meta gets of the hub (ts/rpos-live.ts): with LIVE_HUB=on the hub's line (radiance-hub's SSE
     * stream) and where a new ticket comes from; [] for a shop that does not use it (the screen then uses GET live, as before).
     * The WebSocket line to Radiance Flow (LIVE_TRANSPORT=ws) is gone: Flow is not a live path any more (2026-12-07).
     * @param callable(string): string $url an address of the shop (rpos_url)
     * @param callable(string): string $asset unused; kept so the callers' signature does not change
     * @param array<string, string>|null $env the shop's .env
     * @return array<string, string>
     */
    public static function page(string $shop, int $person_id, callable $url, callable $asset, ?array $env = null, ?string $file = null): array
    {
        $env ??= $GLOBALS['rpos_env'] ?? [];
        $config = self::config($file);
        if ($config === null || strtolower((string) ($env['LIVE_HUB'] ?? '')) !== 'on') {
            return [];
        }

        return ['hub' => self::stream_url($config, $shop, $person_id), 'ticket' => $url('live/ticket')];
    }

    /** A screen's ticket: base64url(JSON {s, p, e}) . "." . base64url(HMAC-SHA256) */
    public static function ticket(string $shop, int $person_id, string $secret, ?int $now = null): string
    {
        $body = self::b64(json_encode(['s' => $shop, 'p' => $person_id, 'e' => ($now ?? time()) + self::TTL], JSON_UNESCAPED_SLASHES));

        return $body . '.' . self::b64(hash_hmac('sha256', $body, $secret, true));
    }

    /**
     * A ticket's shop and person when it is ours and has not run out (the hub's own check, for the JSON poll, #362)
     * @return array{s: string, p: int, e: int}|null
     */
    public static function verify(string $ticket, string $secret, ?int $now = null): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || !hash_equals(self::b64(hash_hmac('sha256', $parts[0], $secret, true)), $parts[1])) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || !is_string($data['s'] ?? null) || !is_int($data['p'] ?? null) || !is_int($data['e'] ?? null)
            || $data['p'] <= 0 || $data['e'] < ($now ?? time())) {
            return null;
        }

        return ['s' => $data['s'], 'p' => $data['p'], 'e' => $data['e']];
    }

    /** The screen's live line on the hub */
    public static function stream_url(array $config, string $shop, int $person_id): string
    {
        return $config['url'] . '/stream?t=' . rawurlencode(self::ticket($shop, $person_id, $config['secret']));
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
