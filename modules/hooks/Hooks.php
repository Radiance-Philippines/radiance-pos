<?php
use Radiance\AppConfig;
use Radiance\Hooks\Receiver;
use Radiance\Lang;

/**
 * Incoming webhooks (#382, phase 1): POST /<shop>/hooks/<hook id>, which config/custom_routing.php sends to hooks/receive/<id>.
 * No session, no CSRF token and no sign-in (modules/guard lets "hooks" through): the hook's own secret is the key, checked in
 * core/Hooks/Receiver before anything is written. A browser's own session on this shop is only let go unwritten, never
 * destroyed, so a link to a hook's address never signs a cashier out (as modules/api).
 *
 *   X-Radiance-Timestamp   unix seconds, within 5 minutes of the shop's clock
 *   X-Radiance-Signature   sha256=<hex of HMAC-SHA256("<timestamp>.<raw body>", the hook's secret)>
 *   X-Radiance-Nonce       (or X-Radiance-Delivery) used once per hook
 *   Authorization          Bearer <secret>, for a hook made with the bearer mode instead
 * Answers: 202 {"ok":true,"id":<delivery>,"status":"done|failed|ignored"}; {"ok":false,"error":"<word>"} with 401, 404 (a hook
 * that is not there or is off: the same), 405, 409 (seen before), 413 (over 1 MB), 429 (Retry-After), 503 (the shop is closed
 * or in maintenance). JSON or an urlencoded form, up to 1 MB. Before anything else, 120 calls a minute from one address (429). The shop's mode applies as it does to the phone app.
 */
class Hooks extends Trongate
{
    public function receive(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $sent = $_COOKIE[session_name()] ?? null;
            if (is_string($sent) && $sent === session_id()) {
                session_abort();
            } else {
                session_destroy();
            }
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        // the cheap limit first (core/Hooks/IpLimit): before any database work or body read, and every call counts, replays too
        if (\Radiance\Hooks\IpLimit::over(defined('RPOS_TENANT') ? (string) RPOS_TENANT : '', (string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            header('Retry-After: ' . (60 - time() % 60));
            $this->reply(429, ['ok' => false, 'error' => 'limited']);
        }
        $db = new Db();
        if ($db->driver() !== 'sqlite') {
            $this->reply(404, ['ok' => false, 'error' => 'not_found']);
        }
        AppConfig::load($db);
        date_default_timezone_set(AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        Lang::use(\Guard::language_code($db, 0));
        foreach (['common', 'rpos_hooks'] as $file) {
            Lang::load($file);
        }
        $stop = \Radiance\ShopMode::stop(\Radiance\ShopMode::current());
        if ($stop !== null) {
            $this->reply(503, ['ok' => false, 'error' => 'shop_' . $stop]);
        }
        // a shop file that has not had migration 0061 yet has no hooks: the same answer as a hook that is not there
        if ((int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_hooks'), '`')]) !== 1) {
            $this->reply(404, ['ok' => false, 'error' => 'not_found']);
        }
        $id = strtolower(explode('?', (string) (SEGMENTS[3] ?? ''))[0]);
        $length = isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string) $_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : null;
        // read only once the hook is found and on (Receiver::handle calls it): an address that is not a hook never costs a body read
        $body = static fn (): string => (string) stream_get_contents(fopen('php://input', 'rb'), Receiver::MAX_BODY + 1);
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && (str_starts_with((string) $key, 'HTTP_') || $key === 'CONTENT_TYPE')) {
                $headers[strtolower(str_replace('_', '-', str_starts_with((string) $key, 'HTTP_') ? substr((string) $key, 5) : (string) $key))] = $value;
            }
        }
        $r = Receiver::handle($db, $id, [
            'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'body' => $body,
            'headers' => $headers,
            'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'length' => $length,
        ]);
        foreach ($r['headers'] ?? [] as $header) {
            header($header);
        }
        $this->reply($r['status'], $r['body']);
    }

    /** @param array<string, mixed> $body */
    private function reply(int $status, array $body): never
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
