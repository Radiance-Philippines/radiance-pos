<?php
namespace Radiance;

/**
 * The shop file's epoch for Radiance ID, phase 1, Shadow (radiance-pos #354, #321; migrations/0056; radianceph
 * docs/IAM.md §4.5, §API 4 and 5; the admin's ShadowImport::EPOCH). Each shop file has its own random id, made once and
 * kept in the file (rpos_iam_epoch, one row), sent with every copy (tools/iam-export.php) and every batch of changes
 * (tools/iam-send.php). Radiance ID takes a copy with a new epoch whatever its outbox_seq, and refuses changes from
 * another epoch than its last copy's (409 epoch_changed) until that copy comes.
 *
 * - Made once: migration 0056 makes it for every shop file (deploy/activate.sh's tools/migrate.php at the release,
 *   tools/new-shop.php for a new shop), so the read-only export never meets a file without one. check() makes it too
 *   when the row is missing.
 * - A restored file makes a new one (§4.5: "a shop file restored from a backup gets a new epoch: its numbers start
 *   again"). The doc names the effect, not how it is seen; POS v3 sees it as exactly that, its outbox's numbers going
 *   back, which a file can't hide:
 *     - the host remembers, outside the shop file, the epoch and the outbox's highest number it has seen in each shop
 *       file, and whether Radiance ID has taken that epoch yet (run/iam/<slug>.json, 0600, in a 0700 folder: an id, a
 *       number and a yes or no, never a change, a hash or a name).
 *       check() (tools/iam-send.php every run, tools/iam-epoch.php) finds the file's counter (sqlite_sequence) below
 *       that number, or another epoch than the one it saw: the file is a restored one, and gets a new epoch (`restored`);
 *     - Radiance ID acknowledging numbers the file never gave (acked_through above its counter) says the same when the
 *       host's own memory went back with it (a whole-host restore): tools/iam-send.php makes a new one (`answer`);
 *     - whoever restores a shop file by hand runs `php tools/iam-epoch.php <slug> --new` (`by_hand`).
 *   The read-only export only reads: it refuses a file that looks restored and names the tool. Until Radiance ID has
 *   taken a new epoch (an answer to a batch with it, or a re-copy), tools/iam-send.php asks it at once, even with
 *   nothing waiting, so its epoch_changed and the re-copy come now, not at the shop's next account change.
 * - Every new epoch is written in one transaction with a row in the shop's activity log (iam.epoch), and said on the
 *   tool's output. Only the first 8 characters of an epoch are ever printed or logged.
 * Tests: tests/RadianceIdExportTest.php, tests/RadianceIdSendTest.php.
 */
final class RadianceIdEpoch
{
    public const TABLE = 'rpos_iam_epoch';
    /** Radiance ID's pattern (admin/app/Support/Iam/ShadowImport.php EPOCH) */
    public const PATTERN = '/^[A-Za-z0-9_-]{16,64}$/D';
    /** Why a new epoch was made (migrations/0056's CHECK) */
    public const WHY = ['first', 'restored', 'answer', 'by_hand'];
    /** What the host has seen of each shop file: run/iam/<slug>.json of the radiance-pos home */
    public const SEEN_DIR = 'run/iam';

    /** A new epoch: bin2hex(random_bytes(16)), as §API 4 says */
    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether the shop file has migration 0056's table */
    public static function has_table(\PDO $pdo, string $prefix = ''): bool
    {
        return (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . $prefix . self::TABLE . "'")->fetchColumn() === 1;
    }

    /** The shop file's epoch, or null: no table (not migrated), no row, or not Radiance ID's pattern */
    public static function read(\PDO $pdo, string $prefix = ''): ?string
    {
        if (!self::has_table($pdo, $prefix)) {
            return null;
        }
        $epoch = $pdo->query('SELECT epoch FROM "' . $prefix . self::TABLE . '" WHERE id = 1')->fetchColumn();

        return is_string($epoch) && preg_match(self::PATTERN, $epoch) === 1 ? $epoch : null;
    }

    /** An epoch as it is printed or logged: its first 8 characters */
    public static function short(string $epoch): string
    {
        return substr($epoch, 0, 8) . '…';
    }

    /** The host's memory of a shop file: run/iam/<slug>.json */
    public static function seen_file(string $home, string $slug): string
    {
        return rtrim($home, '/') . '/' . self::SEEN_DIR . '/' . $slug . '.json';
    }

    /**
     * What the host last saw of the shop file: its epoch, the outbox's highest number in it, and whether Radiance ID has
     * taken that epoch (told); null when nothing yet
     * @return array{epoch: string, seq: int, told: bool}|null
     */
    public static function seen(string $home, string $slug): ?array
    {
        $text = @file_get_contents(self::seen_file($home, $slug));
        $data = is_string($text) ? json_decode($text, true) : null;
        if (!is_array($data) || !is_string($data['epoch'] ?? null) || preg_match(self::PATTERN, $data['epoch']) !== 1 || !is_int($data['seq'] ?? null) || $data['seq'] < 0) {
            return null;
        }

        return ['epoch' => $data['epoch'], 'seq' => $data['seq'], 'told' => ($data['told'] ?? false) === true];
    }

    /**
     * Whether the shop file is not the one the host last saw: another epoch, none, or its outbox's counter below a number
     * the host saw given in this epoch (the numbers went back: a restored file)
     * @param array{epoch: string, seq: int, told?: bool}|null $seen
     */
    public static function restored(?array $seen, ?string $epoch, int $seq): bool
    {
        return $seen !== null && ($epoch === null || !hash_equals($seen['epoch'], $epoch) || $seq < $seen['seq']);
    }

    /**
     * The shop file's epoch, made or made again when it has to be, and the host's memory of the file brought up to date.
     * $pdo: the shop file, writable. $new: a person says the file was restored (tools/iam-epoch.php --new). Throws
     * RuntimeException (safe to print) when the file has no migration 0056 yet
     * @return array{epoch: string, seq: int, renewed: ?string, before: ?string, told: bool} renewed: why a new epoch was
     *   made now; told: Radiance ID has taken this epoch, as far as this host knows
     */
    public static function check(\PDO $pdo, string $home, string $slug, int $now, bool $new = false): array
    {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (!self::has_table($pdo)) {
                throw new \RuntimeException('the shop file has no Radiance ID epoch table yet (migration 0056): php tools/migrate.php tenants/' . $slug . '/pos.sqlite first');
            }
            $before = self::read($pdo);
            $seq = RadianceIdOutbox::last_seq($pdo);
            $seen = self::seen($home, $slug);
            $why = match (true) {
                $new => 'by_hand',
                self::restored($seen, $before, $seq) => 'restored',
                $before === null => 'first',
                default => null,
            };
            $epoch = $why === null ? (string) $before : self::write($pdo, $why, $before, $now);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\PDOException) {
                // no transaction left to roll back
            }
            throw $e;
        }
        $told = $why === null && $seen !== null && hash_equals($seen['epoch'], $epoch) && $seen['told'];
        self::remember($home, $slug, $epoch, $seq, $told);

        return ['epoch' => $epoch, 'seq' => $seq, 'renewed' => $why, 'before' => $before, 'told' => $told];
    }

    /**
     * A new epoch for the file, inside the caller's transaction, with its row in the activity log; the host's memory is
     * the caller's (check(), or remember() after it)
     */
    public static function write(\PDO $pdo, string $why, ?string $before, int $now): string
    {
        if (!in_array($why, self::WHY, true)) {
            throw new \InvalidArgumentException('radiance-pos: not a reason for a new epoch: ' . $why);
        }
        $epoch = self::make();
        $pdo->prepare('INSERT INTO ' . self::TABLE . ' (id, epoch, made_at, why) VALUES (1, :e, :t, :w)
            ON CONFLICT (id) DO UPDATE SET epoch = excluded.epoch, made_at = excluded.made_at, why = excluded.why')->execute(['e' => $epoch, 't' => $now, 'w' => $why]);
        self::log($pdo, $why, $before, $epoch, $now);

        return $epoch;
    }

    /**
     * The host's memory of the shop file, written whole (a new file renamed over the old), 0600 in a 0700 folder. $told:
     * Radiance ID has taken this epoch (tools/iam-send.php, on its answer)
     */
    public static function remember(string $home, string $slug, string $epoch, int $seq, bool $told = false): bool
    {
        $file = self::seen_file($home, $slug);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $dir . '/.' . $slug . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $body = json_encode(['epoch' => $epoch, 'seq' => $seq, 'told' => $told, 'at' => time()], JSON_UNESCAPED_SLASHES) . "\n";
        if (@file_put_contents($tmp, $body) !== strlen($body)) {
            @unlink($tmp);

            return false;
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** The activity log's row (migration 0014's rpos_activity, when the file has it), the shop's local time */
    private static function log(\PDO $pdo, string $why, ?string $before, string $epoch, int $now): void
    {
        if ((int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_activity'")->fetchColumn() !== 1) {
            return;
        }
        $zone = (string) ($pdo->query("SELECT value FROM app_config WHERE key = 'timezone'")->fetchColumn() ?: '');
        $zone = in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila';
        $at = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s');
        $words = [
            'first' => 'made',
            'restored' => 'new: the shop file was restored (its account changes\' numbers went back, or it is not the file the host saw last)',
            'answer' => 'new: the shop file was restored (Radiance ID has account changes this file never numbered)',
            'by_hand' => 'new: the shop file was restored (said on the host, tools/iam-epoch.php --new)',
        ][$why];
        $summary = 'Radiance ID: this shop file\'s epoch ' . $words . ($why === 'first' ? '' : '; a full re-copy of its people follows');
        $pdo->prepare("INSERT INTO rpos_activity (at, person_id, action, what_table, what_id, summary, before_json, after_json, ip, device)
            VALUES (:at, 0, 'iam.epoch', :t, '1', :s, :b, :a, '', 'cli')")->execute([
            'at' => $at,
            't' => self::TABLE,
            's' => $summary,
            'b' => $before === null ? null : json_encode(['epoch' => self::short($before)], JSON_UNESCAPED_UNICODE),
            'a' => json_encode(['epoch' => self::short($epoch), 'why' => $why], JSON_UNESCAPED_UNICODE),
        ]);
    }
}
