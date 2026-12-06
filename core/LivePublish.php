<?php
namespace Radiance;

/**
 * Publish on write ("push based, no polling"; owner, 2026-11-17: "push based tayo"; moved from Radiance Flow to radiance-hub,
 * owner 2026-12-07: "ikonekta sa hub ang mga apps naten na dating gumagamit ng flow"): the live events of a request go to the
 * live hub (core/LiveHubPush, POST <hub>/pos/push) as soon as the response is out, instead of waiting for
 * tools/live-forward.php to find them. live-forward stays as the slower safety net: its cursor and the hub's newest id per shop
 * are the same number (rpos_events.event_id) and the hub drops an id at or below its newest, so nothing is shown twice.
 *
 * - Events::emit() calls wrote() after each row it inserts (the shop's file and the new event id). Nothing else
 *   happens in the request.
 * - flush() runs once, as a shutdown function (the pattern of Push::soon): it lets the response go first (litespeed or
 *   fastcgi finish request), reads exactly those ids back from the shop's file on a connection of its own, so a row of a
 *   rolled-back transaction is not there and publishes nothing, and posts them in live-forward's mapping, in event_id
 *   order, at most BATCH to a call. Best effort: it never throws into the request, never waits long on a hub that is down
 *   (one short try; after a failure the rest of the request's calls are skipped); a failed call logs one line and the rest is
 *   left to live-forward, and the screens fall back to their refresh.
 * - On only when run/live-hub.json is valid and says "publish_on_write": true (off by editing that file).
 * Unit-tested: tests/LivePublishTest.php.
 */
final class LivePublish
{
    /** at most this many events to one push (the same as tools/live-forward.php's round) */
    public const BATCH = 500;
    /** seconds one push may take: after the response is out, and short so a hub that is down costs nothing */
    public const TIMEOUT = 2;

    /** @var array<string, array{slug: string, ids: list<int>}> the shop's file => what this request wrote */
    private static array $pending = [];
    private static bool $registered = false;
    /** @var array{slug: string, hub: array{push: string, secret: string}, transport: ?callable}|false|null this request's setting: null not read yet, false off */
    private static array|false|null $setup = null;
    private static ?string $table = null;

    /**
     * An event row was just inserted through $db (in the caller's transaction, which may still roll back): remember its id
     * @param object $db modules/db Db of the shop
     */
    public static function wrote(object $db): void
    {
        $setup = self::setup();
        if ($setup === false || !method_exists($db, 'pdo') || !method_exists($db, 'driver')) {
            return;
        }
        try {
            if ($db->driver() !== 'sqlite') {
                return;
            }
            $pdo = $db->pdo();
            $id = (int) $pdo->lastInsertId();
            $file = '';
            foreach ($pdo->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                if (($row['name'] ?? '') === 'main') {
                    $file = (string) $row['file'];
                }
            }
            if ($id <= 0 || $file === '') {
                return;
            }
            self::$pending[$file] ??= ['slug' => $setup['slug'], 'ids' => []];
            self::$pending[$file]['ids'][] = $id;
            self::$table ??= class_exists(\Db::class, false) ? \Db::sql('{rpos_events}') : 'rpos_events';
            if (!self::$registered) {
                self::$registered = true;
                register_shutdown_function([self::class, 'flush']);
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos live publish: not remembered: ' . $e->getMessage());
        }
    }

    /**
     * Publish what the request wrote; returns how many events were sent (0 when nothing, or when it failed)
     */
    public static function flush(): int
    {
        $pending = self::$pending;
        self::$pending = [];
        $setup = self::setup();
        if ($setup === false || $pending === []) {
            return 0;
        }
        self::let_go();
        $sent = 0;
        foreach ($pending as $file => $one) {
            try {
                $rows = self::read($file, $one['ids']);
                foreach (array_chunk(LiveHubPush::rows($rows), self::BATCH) as $chunk) {
                    $status = LiveHubPush::post($setup['hub'], LiveHubPush::body([$one['slug'] => $chunk]), self::TIMEOUT, $setup['transport']);
                    if ($status !== 200) {
                        // the hub is down or refused: no more tries in this request; live-forward picks the rest up
                        error_log('radiance-pos live publish: ' . $one['slug'] . ' not published (hub ' . ($status === 0 ? 'did not answer' : 'answered ' . $status) . '), live-forward will');
                        break 2;
                    }
                    $sent += count($chunk);
                }
            } catch (\Throwable $e) {
                // live-forward picks the rest up (it starts from its own cursor)
                error_log('radiance-pos live publish: ' . $one['slug'] . ' not published, live-forward will: ' . $e->getMessage());
            }
        }

        return $sent;
    }

    /** The response is out before the push starts (the sale never waits for the hub) */
    private static function let_go(): void
    {
        try {
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        } catch (\Throwable) {
        }
    }

    /**
     * The rows of those event ids, as a read-only connection of its own sees them (a rolled-back row is not there)
     * @param list<int> $ids
     * @return list<array<string, mixed>> event_id order
     */
    private static function read(string $file, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
        $rows = [];
        foreach (array_chunk($ids, 500) as $part) {
            $st = $pdo->prepare('SELECT event_id, person_id, type, payload FROM ' . (self::$table ?? 'rpos_events') . ' WHERE event_id IN (' . implode(',', array_fill(0, count($part), '?')) . ') ORDER BY event_id');
            $st->execute($part);
            array_push($rows, ...$st->fetchAll(\PDO::FETCH_ASSOC));
        }

        return $rows;
    }

    /** Whether run/live-hub.json of the account home asks for it ("publish_on_write": true) */
    public static function switched_on(string $home): bool
    {
        $data = json_decode((string) @file_get_contents(rtrim($home, '/') . '/run/live-hub.json'), true);

        return is_array($data) && ($data['publish_on_write'] ?? false) === true;
    }

    /** @return array{slug: string, hub: array{push: string, secret: string}, transport: ?callable}|false */
    private static function setup(): array|false
    {
        if (self::$setup !== null) {
            return self::$setup;
        }
        self::$setup = false;
        if (defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR')) {
            $home = ShopMode::home(RPOS_TENANT_DIR);
            if (self::switched_on($home) && ($hub = LiveHubPush::config($home)) !== null) {
                self::$setup = ['slug' => (string) RPOS_TENANT, 'hub' => $hub, 'transport' => null];
            }
        }

        return self::$setup;
    }

    /**
     * The tests' own setting instead of the account's files: a shop slug, the hub and a stand-in transport (LiveHubPush::post's);
     * no hub means off; a null slug clears the setting (read from the files again)
     * @param array{push: string, secret: string}|null $hub
     */
    public static function use_for_tests(?string $slug, ?array $hub = null, ?callable $transport = null): void
    {
        self::$pending = [];
        self::$table = null;
        self::$setup = $slug === null ? null : ($hub === null ? false : ['slug' => $slug, 'hub' => $hub, 'transport' => $transport]);
    }
}
