<?php
namespace Radiance;

/**
 * Publish on write (radiance-flow#15, "push based, no polling"; owner, 2026-11-17: "push based tayo"): the live events
 * of a request go to Radiance Flow (Events/PublishBatch) as soon as the response is out, instead of waiting for
 * tools/live-forward.php to find them. live-forward stays as the slower safety net: its cursor and Flow's offsets are the
 * same number (rpos_events.event_id) and Flow drops an offset at or below the last, so nothing is shown twice.
 *
 * - Events::emit() calls wrote() after each row it inserts (the shop's file and the new event id). Nothing else
 *   happens in the request.
 * - flush() runs once, as a shutdown function (the pattern of Push::soon): it reads exactly those ids back from the shop's
 *   file on a connection of its own, so a row of a rolled-back transaction is not there and publishes nothing, and sends them
 *   in the mapping of live-forward (events()), in event_id order, at most BATCH to a call. Best effort: it never throws
 *   into the request; a failed call logs one line and the rest is left to live-forward.
 * - On only when run/flow.json is valid and run/live-hub.json says "publish_on_write": true (off by editing that file).
 * Unit-tested: tests/LivePublishTest.php.
 */
final class LivePublish
{
    /** at most this many events to one PublishBatch call (the same as tools/live-forward.php's round) */
    public const BATCH = 500;
    public const TOPIC = 'pos.live';

    /** @var array<string, array{slug: string, ids: list<int>}> the shop's file => what this request wrote */
    private static array $pending = [];
    private static bool $registered = false;
    /** @var array{slug: string, client: Flow\Client}|false|null this request's setting: null not read yet, false off */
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
        $sent = 0;
        foreach ($pending as $file => $one) {
            try {
                $rows = self::read($file, $one['ids']);
                foreach (array_chunk(self::events($one['slug'], $rows), self::BATCH) as $chunk) {
                    $setup['client']->publishBatch($chunk);
                    $sent += count($chunk);
                }
            } catch (\Throwable $e) {
                // live-forward picks the rest up (it starts from its own cursor)
                error_log('radiance-pos live publish: ' . $one['slug'] . ' not published, live-forward will: ' . $e->getMessage());
            }
        }

        return $sent;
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

    /**
     * Rows as Flow's events: the same mapping as tools/live-forward.php (Events/PublishBatch, PROTOCOL section 1): the key is
     * the shop, the offset its own event id, the audience the person (a string), the payload the row's JSON text
     * @param list<array<string, mixed>> $rows event_id, person_id, type, payload
     * @return list<array{topic: string, key: string, offset: int, type: string, audience: string, payload: string}>
     */
    public static function events(string $slug, array $rows): array
    {
        $events = [];
        foreach ($rows as $r) {
            // decoded as objects, so {} stays {} on the way (an empty array would become [])
            $payload = json_decode((string) $r['payload']);
            $events[] = [
                'topic' => self::TOPIC,
                'key' => $slug,
                'offset' => (int) $r['event_id'],
                'type' => (string) $r['type'],
                'audience' => (string) (int) $r['person_id'],
                'payload' => (string) json_encode(is_object($payload) ? $payload : new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ];
        }

        return $events;
    }

    /** Whether run/live-hub.json of the account home asks for it ("publish_on_write": true) */
    public static function switched_on(string $home): bool
    {
        $data = json_decode((string) @file_get_contents(rtrim($home, '/') . '/run/live-hub.json'), true);

        return is_array($data) && ($data['publish_on_write'] ?? false) === true;
    }

    /** @return array{slug: string, client: Flow\Client}|false */
    private static function setup(): array|false
    {
        if (self::$setup !== null) {
            return self::$setup;
        }
        self::$setup = false;
        if (defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR')) {
            $home = ShopMode::home(RPOS_TENANT_DIR);
            if (self::switched_on($home) && ($config = Flow\Config::load($home)) !== null) {
                self::$setup = ['slug' => (string) RPOS_TENANT, 'client' => $config->client()];
            }
        }

        return self::$setup;
    }

    /**
     * The tests' own setting instead of the account's files: a shop slug and a client; no client means off; null clears
     * the setting (read from the files again)
     */
    public static function use_for_tests(?string $slug, ?Flow\Client $client = null): void
    {
        self::$pending = [];
        self::$table = null;
        self::$setup = $slug === null ? null : ($client === null ? false : ['slug' => $slug, 'client' => $client]);
    }
}
