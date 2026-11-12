#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/migrate.php: bring a shop's SQLite file up to the migrations this release ships (migrations/NNNN_*.sql).
 *
 *   php tools/migrate.php <pos.sqlite> [--dry-run]
 *
 * migrations/0001 is the schema the shop file was built from (tools/import-mysql.php records it); every later
 * file is additive (new tables, indexes, triggers; IF NOT EXISTS) and is applied once, in number order, each in its
 * own BEGIN IMMEDIATE transaction recorded in rpos_migrations, so a cashier's sale waits at most for one migration
 * and a failed one leaves nothing behind. deploy/activate.sh runs it for every shop when a release goes live.
 * The sync's triggers (#330, batch 2; migrations/0052): from 0052 on, each migration's transaction ends with the
 * triggers settled by the shop's paired devices (core/Sync/Triggers::settle): none on a shop without a paired device
 * (a later migration's own CREATE TRIGGER taken out again), every one on a shop with one; the log is not touched. The
 * migration's line says what changed.
 * Exit 0 up to date (or done), 1 a migration failed, 2 not a radiance-pos shop file.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require_once dirname(__DIR__) . '/core/autoload.php';

/** @return array<int, string> version => file, every migrations/NNNN_name.sql in number order */
function rpos_migration_files(string $dir): array
{
    $files = [];
    foreach (glob($dir . '/[0-9][0-9][0-9][0-9]_*.sql') ?: [] as $file) {
        $files[(int) substr(basename($file), 0, 4)] = $file;
    }
    ksort($files);

    return $files;
}

/** @return list<string> one line per migration applied (or that would be, with $dry_run) */
function rpos_migrate(PDO $db, string $dir, bool $dry_run = false): array
{
    $has_ledger = (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rpos_migrations'")->fetchColumn() === 1;
    if (!$has_ledger) {
        throw new DomainException('no rpos_migrations table: not a radiance-pos shop file (build it with tools/import-mysql.php)');
    }
    $applied = array_map('intval', $db->query('SELECT version FROM rpos_migrations')->fetchAll(PDO::FETCH_COLUMN));
    if (!in_array(1, $applied, true)) {
        throw new DomainException('migration 0001 is not recorded: not a radiance-pos shop file');
    }
    $lines = [];
    foreach (rpos_migration_files($dir) as $version => $file) {
        if (in_array($version, $applied, true)) {
            continue;
        }
        $name = basename($file, '.sql');
        if ($dry_run) {
            $lines[] = "would apply $name";
            continue;
        }
        $started = hrtime(true);
        $db->exec('BEGIN IMMEDIATE');
        $settled = null;
        try {
            $db->exec((string) file_get_contents($file));
            // a migration may record itself (0002 does, so it can also be applied by hand); OR IGNORE keeps that row
            $db->prepare('INSERT OR IGNORE INTO rpos_migrations (version, name, applied_at) VALUES (?, ?, ?)')->execute([$version, $name, gmdate('Y-m-d H:i:s')]);
            // the sync's triggers as the paired devices want them (#330), once the file has their state (0052): a shop
            // file never has a table prefix
            if (\Radiance\Sync\Triggers::state($db) !== null) {
                $settled = \Radiance\Sync\Triggers::settle($db, '');
            }
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw new RuntimeException("$name failed (nothing of it was kept): " . $e->getMessage(), 0, $e);
        }
        $lines[] = sprintf('applied %s (%.0f ms%s)', $name, (hrtime(true) - $started) / 1e6, match ($settled) {
            'dropped' => '; sync triggers dropped: no paired device',
            'made' => '; sync triggers made: a device is paired',
            default => '',
        });
    }

    return $lines;
}

function rpos_migrate_main(array $argv): int
{
    $file = $argv[1] ?? '';
    if ($file === '' || !is_file($file)) {
        fwrite(STDERR, "usage: php tools/migrate.php <pos.sqlite> [--dry-run]\n");

        return 2;
    }
    try {
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // the owner's settings on every connection (DECISIONS.md: SQLite)
        foreach (['journal_mode = WAL', 'synchronous = FULL', 'busy_timeout = 5000', 'foreign_keys = ON', 'wal_autocheckpoint = 1000'] as $pragma) {
            $db->exec("PRAGMA $pragma");
        }
        $lines = rpos_migrate($db, dirname(__DIR__) . '/migrations', in_array('--dry-run', $argv, true));
        echo $lines ? implode('; ', $lines) : 'up to date', "\n";

        return 0;
    } catch (DomainException $e) {
        fwrite(STDERR, 'migrate: ' . $e->getMessage() . "\n");

        return 2;
    } catch (Throwable $e) {
        fwrite(STDERR, 'migrate: ' . $e->getMessage() . "\n");

        return 1;
    }
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_migrate_main($_SERVER['argv']));
}
