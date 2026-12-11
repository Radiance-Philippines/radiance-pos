<?php
require_once __DIR__ . '/Sync_auth.php';
require_once __DIR__ . '/Sync_export.php';

/**
 * The Radiance Store bridge (C-077, C-107): a signed, read-only export of this
 * shop, so Radiance Store imports it over HTTPS (Radiance Store's importer pages it into a phpMyAdmin-shaped
 * zip and reads that unchanged). Off unless the shop's .env has RADIANCE_SYNC_ENABLED=true and a
 * RADIANCE_SYNC_SECRET of 32+ characters (404 otherwise). Who may call it: Sync_auth. What it sends:
 * Sync_export. modules/guard lets it through before CSRF, sign-in and the shop's settings: the signature is its only
 * key, and an unsigned caller is refused before any database work.
 *
 *   GET radiance_sync/manifest                               tables, row counts and high-water marks (JSON)
 *   GET radiance_sync/table?name=&after=&until=&limit=        one page of a table as phpMyAdmin-style CSV;
 *       X-Radiance-Table, X-Radiance-Next-After (where the next page starts), X-Radiance-Done: 1 on the last page
 *
 * The only write is the nonce (stops a replay). No session, no cookie: a machine endpoint.
 */
class Radiance_sync extends Trongate
{
    /** The longest request body read (bytes): the bridge's requests are small signed JSON */
    public const MAX_BODY = 1048576;

    /** GET radiance_sync: nothing here (404 once signed) */
    public function index(): void
    {
        $this->open();
        $this->json(404, ['error' => 'not_found']);
    }

    public function manifest(): void
    {
        $db = $this->open();
        $export = new Sync_export($db);
        $this->json(200, $export->manifest(self::tenant(), self::database_name(), time()));
    }

    public function table(): void
    {
        $db = $this->open();
        $export = new Sync_export($db);
        $page = $export->page($_GET);
        if ($page['status'] !== 200) {
            $this->json($page['status'], ['error' => $page['error']]);
        }

        $this->discard_output();
        header('Content-Type: text/csv; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Radiance-Table: ' . $page['table']);
        header('X-Radiance-Next-After: ' . $page['next']);
        header('X-Radiance-Done: ' . ($page['done'] ? '1' : '0'));
        $buffer = '';
        foreach ($page['lines'] as $line) {
            $buffer .= $line;
            if (strlen($buffer) > 65536) {
                echo $buffer;
                $buffer = '';
            }
        }
        echo $buffer;
        exit;
    }

    /**
     * Before any endpoint, in the order Radiance Store's importer expects: the checks that need no database (Sync_auth::check), then the database
     * (a shop still on MySQL is tried three times: Hostinger refuses a new connection for a moment now and then), then
     * the nonce, after which the connection can only read
     */
    private function open(): Db
    {
        ob_start();
        self::no_session();

        // a request body is read only up to MAX_BODY, and one that says it is longer is refused unread (Aikido:
        // Uncontrolled Resource Consumption: nothing large is buffered before the caller is known)
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        $input = $length > self::MAX_BODY ? false : fopen('php://input', 'rb');
        $body = $input === false ? false : stream_get_contents($input, self::MAX_BODY + 1);
        if ($body === false || strlen($body) > self::MAX_BODY) {
            $this->json(413, ['error' => 'too_large']);
        }
        $auth = Sync_auth::check($GLOBALS['rpos_env'] ?? [], $_SERVER, $body, time());
        if (!$auth['ok']) {
            if ($auth['reason'] !== 'disabled') {
                self::log('Radiance sync refused (' . $auth['reason'] . ') from ' . Sync_auth::ip_address($_SERVER));
            }
            $this->json($auth['status'], ['error' => $auth['error']]);
        }

        $db = new Db();
        $connected = false;
        for ($try = 0; $try <= 3 && !$connected; $try++) {
            if ($try > 0) {
                if ($db->driver() !== 'mysql') {
                    break;
                }
                usleep(300000 * $try);
            }
            try {
                $db->pdo();
                $connected = true;
            } catch (Throwable) {
                $connected = false;
            }
        }
        if (!$connected) {
            self::log('Radiance sync: the database is unavailable');
            $this->json(503, ['error' => 'database_unavailable']);
        }

        if (!Sync_auth::remember_nonce($db, $auth['nonce'], time())) {
            self::log('Radiance sync refused (replayed) from ' . Sync_auth::ip_address($_SERVER));
            $this->json(401, ['error' => 'unauthorized']);
        }
        (new Sync_export($db))->lock_read_only();

        return $db;
    }

    /** The shop's slug (the tenant constant, else the first folder of the script's path) */
    private static function tenant(): string
    {
        if (defined('RPOS_TENANT')) {
            return RPOS_TENANT;
        }
        $first = strtok(trim((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/'), '/');

        return $first === false ? '' : $first;
    }

    /** The shop's MySQL database name, which its .env keeps after the move (MYSQL_DB_NAME); else the shop file's name */
    private static function database_name(): string
    {
        $env = $GLOBALS['rpos_env'] ?? [];
        $config = $GLOBALS['databases']['default'] ?? [];
        if (($config['driver'] ?? '') === 'mysql') {
            return (string) ($config['database'] ?? '');
        }
        if (!empty($env['MYSQL_DB_NAME'])) {
            return (string) $env['MYSQL_DB_NAME'];
        }

        return basename((string) ($config['path'] ?? ''));
    }

    /**
     * A machine endpoint: no session file is kept and no cookie goes out. ignition.php already started the session; a
     * new one is destroyed, a browser's existing one is left as it was (never signed out by a bridge call)
     */
    private static function no_session(): void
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
    }

    private static function log(string $line): void
    {
        error_log($line);
    }

    private function discard_output(): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
    }

    private function json(int $status, array $data): never
    {
        $this->discard_output();
        http_response_code($status);
        header('Cache-Control: no-store');
        header('Content-Type: application/json', true, $status);
        echo json_encode($data);
        exit;
    }
}
