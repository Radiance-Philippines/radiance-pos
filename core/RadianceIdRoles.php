<?php
namespace Radiance;

/**
 * The shop's roles and permissions as Radiance ID reads them (radiance-pos #386, task T33; radianceph docs/IAM.md §P5.4 and
 * §P5.9, radianceph#167): what tools/iam-roles-send.php sends (the one-time import, the compare) and the hook Employees'
 * save calls. READ-ONLY toward the shop's access: nothing here, nor in the tool, ever writes a `grants` row, a `permissions`
 * row or anything else a check reads. The shop's own `grants` keep deciding every request (§P5.1 ruling 6).
 *
 * - snapshot(): the shop's `permissions`, `stock_locations` (the branches) and each person's `grants` ids, as §P5.9 1 lists
 *   them: never a password or a hash; Radiance support (core/Support) and an access key's person (core/AccessKey) are left out,
 *   as the sign-in export leaves them out.
 * - fingerprint(): §P5.9 2's `fp`, "sha-256 hex of the sorted effective keys and branches" (to confirm with the admin's
 *   T32, radianceph#171): the lines `posv3.<permission_id>` (the key, §P5.1 ruling 7: the id keeps its name after the
 *   platform prefix), with `@<location_id>` after it for a branch permission (`permissions.location_id`), sorted bytewise
 *   and joined by "\n". A person with no grants is the SHA-256 of the empty string. Archived branches are NOT dropped: the
 *   set is compared as the shop's `grants` hold it (§P5.4 2).
 * - after_save(): the Employees save hook. After the save's answer is out (the connection closed, as
 *   core/RadianceIdOutbox::send_soon), each saved person's compare is sent; best effort: it never waits for Radiance ID
 *   before the answer, never throws, never fails or blocks the save. A host that can't close the connection sends nothing
 *   from the request, and the nightly run of tools/iam-roles-send.php compares everyone. No queue table, so no migration.
 * - Only while the shop's .env says RADIANCE_ID=shadow, decide or retired (RadianceIdOutbox::switched_on, which is false
 *   under Staging), never the demo shop.
 * Tests: tests/RadianceIdRolesTest.php.
 */
final class RadianceIdRoles
{
    /** The platform prefix of POS v3's permission keys (§P5.1 ruling 7) */
    public const PREFIX = 'posv3.';
    /** The most people in one compare call (the body stays well under Radiance ID's limit) */
    public const COMPARE_BATCH = 500;

    /** @var array<int, true> people waiting for the request's after-answer compare */
    private static array $pending = [];
    /** @var bool a shutdown function is registered already */
    private static bool $registered = false;

    /** Whether this request's shop may send roles: the switch on, not the demo, not staging */
    public static function on(): bool
    {
        return RadianceIdOutbox::switched_on() && !Demo::on() && !Staging::on();
    }

    /**
     * The shop's roles data as §P5.9 1 sends it, read from any open connection (the tool opens the file read-only)
     * @return array{permissions: list<array<string, mixed>>, branches: list<array<string, mixed>>, people: list<array<string, mixed>>, counts: array{people: int, grants: int, permissions: int}}
     */
    public static function snapshot(\PDO $pdo): array
    {
        $permissions = [];
        foreach ($pdo->query('SELECT permission_id, module_id, location_id FROM permissions ORDER BY permission_id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $permissions[] = ['id' => (string) $row['permission_id'], 'module' => (string) $row['module_id'], 'location' => $row['location_id'] === null ? null : (int) $row['location_id']];
        }
        $branches = [];
        foreach ($pdo->query('SELECT location_id, location_name, deleted FROM stock_locations ORDER BY location_id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $branches[] = ['id' => (int) $row['location_id'], 'name' => (string) ($row['location_name'] ?? ''), 'deleted' => (int) $row['deleted'] !== 0 ? 1 : 0];
        }
        $grants = [];
        foreach ($pdo->query('SELECT person_id, permission_id FROM grants ORDER BY person_id, permission_id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $grants[(int) $row['person_id']][] = (string) $row['permission_id'];
        }
        $people = [];
        $rows = 0;
        foreach ($pdo->query('SELECT person_id, username, deleted FROM employees ORDER BY person_id')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $username = (string) $row['username'];
            if (Support::is_name($username) || AccessKey::is_name($username)) {
                continue;
            }
            $ids = $grants[(int) $row['person_id']] ?? [];
            $rows += count($ids);
            $people[] = ['person' => (int) $row['person_id'], 'grants' => $ids, 'deleted' => (int) $row['deleted'] !== 0 ? 1 : 0];
        }

        return ['permissions' => $permissions, 'branches' => $branches, 'people' => $people,
            'counts' => ['people' => count($people), 'grants' => $rows, 'permissions' => count($permissions)]];
    }

    /**
     * The §P5.9 2 fingerprint of one person's effective keys and branches
     * @param list<string> $ids the person's grant ids
     * @param array<string, int|null> $locations permission id => its branch (null: not a branch permission)
     */
    public static function fingerprint(array $ids, array $locations): string
    {
        $lines = [];
        foreach ($ids as $id) {
            $location = $locations[$id] ?? null;
            $lines[] = self::PREFIX . $id . ($location !== null ? '@' . $location : '');
        }
        sort($lines, SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /**
     * Each person's fingerprint, from a snapshot: person id => fp (people not deleted; $only: just these)
     * @param array<string, mixed> $snapshot
     * @param list<int>|null $only
     * @return array<int, string>
     */
    public static function fingerprints(array $snapshot, ?array $only = null): array
    {
        $locations = [];
        foreach ($snapshot['permissions'] as $permission) {
            $locations[$permission['id']] = $permission['location'];
        }
        $out = [];
        foreach ($snapshot['people'] as $person) {
            if ($person['deleted'] === 1 || ($only !== null && !in_array($person['person'], $only, true))) {
                continue;
            }
            $out[$person['person']] = self::fingerprint($person['grants'], $locations);
        }

        return $out;
    }

    /**
     * The Employees save hook: a person's compare goes after the response. Best effort: never throws, never waits, never
     * changes the save. Called by Employee_store::save once its transaction committed
     */
    public static function after_save(object $db, int $person_id): void
    {
        try {
            if ($person_id <= 0 || !self::on() || !method_exists($db, 'driver') || $db->driver() !== 'sqlite') {
                return;
            }
            $slug = RadianceIdCompare::shop();
            if ($slug === null || $slug === 'demo' || !RadianceIdCompare::can_finish() || !RadianceId::ready()) {
                return;
            }
            $file = (string) $db->pdo()->query("SELECT file FROM pragma_database_list WHERE name = 'main'")->fetchColumn();
            $home = RadianceId::home();
            if ($file === '' || $home === null) {
                return;
            }
            self::$pending[$person_id] = true;
            if (self::$registered) {
                return;
            }
            self::$registered = true;
            register_shutdown_function(static function () use ($slug, $file, $home): void {
                try {
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();
                    }
                    if (!RadianceIdCompare::close_connection()) {
                        return;
                    }
                    if (PHP_SAPI !== 'cli') {
                        @set_time_limit(20);
                    }
                    ignore_user_abort(true);
                    self::flush($slug, $file, $home);
                } catch (\Throwable $e) {
                    error_log('radiance-pos: Radiance ID roles compare not sent (' . get_class($e) . ')');
                }
            });
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID roles compare not queued (' . get_class($e) . ')');
        }
    }

    /**
     * The people waiting for the after-answer compare (for the tests)
     * @return list<int>
     */
    public static function pending(): array
    {
        return array_keys(self::$pending);
    }

    /** Sends what waits, through the tool (its lock, its rules); never throws. Public so a test can run it without a shutdown */
    public static function flush(string $slug, string $file, string $home): void
    {
        $people = array_keys(self::$pending);
        self::$pending = [];
        if ($people === []) {
            return;
        }
        try {
            if (!defined('RPOS_IAM_SEND_FROM_APP')) {
                define('RPOS_IAM_SEND_FROM_APP', true);
            }
            require_once dirname(__DIR__) . '/tools/iam-roles-send.php';
            rpos_iam_roles_compare_now($slug, $file, $home, $people);
        } catch (\Throwable $e) {
            error_log('radiance-pos: Radiance ID roles compare not sent (' . get_class($e) . ')');
        }
    }

    /** For the tests: nothing waiting, and no shutdown registered */
    public static function forget(): void
    {
        self::$pending = [];
        self::$registered = false;
    }
}
