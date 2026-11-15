<?php
/**
 * A shop file's epoch for Radiance ID (radiance-pos #354; core/RadianceIdEpoch, migrations/0056; radianceph
 * docs/IAM.md §4.5, §API 4 and 5), on the POS v3 host:
 *   php tools/iam-epoch.php <slug>          shows it; makes it when the file has none; a new one when the file looks
 *                                           restored (its account changes' numbers went back, or it isn't the file
 *                                           this host saw last: run/iam/<slug>.json)
 *   php tools/iam-epoch.php <slug> --new    a new one: run it right after putting a backup in place as the shop file
 *                                           (RPOS_HOME: another radiance-pos home)
 * Migration 0056 already gave every migrated shop file its epoch, so this is for a check, a file the host can't tell was
 * restored (a whole-host restore), or a file whose row went missing. The export (tools/iam-export.php) reads the epoch
 * and never writes, so it names this tool when it refuses a file.
 * Each new epoch is written in one transaction with its row in the shop's activity log (iam.epoch); Radiance ID then
 * answers the shop's next changes 409 epoch_changed and tools/iam-send.php sends it a full re-copy with the new epoch.
 * Prints the epoch's first 8 characters only. Never the demo shop (it stays local). Exit 0 kept or made, 1 the file
 * could not be read or written, 2 usage, no shop file, or not migrated yet.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';

/** The tool: [slug, --new?] → one line on $out; 0 when the file has its epoch */
function rpos_iam_epoch_main(array $argv, $out, $err, ?int $now = null): int
{
    $args = array_slice($argv, 1);
    $new = in_array('--new', $args, true);
    $args = array_values(array_diff($args, ['--new']));
    $slug = (string) ($args[0] ?? '');
    if (count($args) !== 1 || preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1) {
        fwrite($err, "usage: php tools/iam-epoch.php <slug> [--new]\n");

        return 2;
    }
    if ($slug === 'demo') {
        fwrite($err, "iam-epoch: demo: never the demo shop: it stays local\n");

        return 2;
    }
    $home = getenv('HOME') ?: '';
    $root = rtrim((string) (getenv('RPOS_HOME') ?: $home . '/radiance-pos'), '/');
    $file = $root . '/tenants/' . $slug . '/pos.sqlite';
    if (!is_file($file)) {
        fwrite($err, 'iam-epoch: no shop file for ' . $slug . "\n");

        return 2;
    }
    try {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        if (!\Radiance\RadianceIdEpoch::has_table($pdo)) {
            fwrite($err, 'iam-epoch: ' . $slug . ': the shop file has no Radiance ID epoch table yet (migration 0056): php tools/migrate.php ' . $file . " first\n");

            return 2;
        }
        $r = \Radiance\RadianceIdEpoch::check($pdo, $root, $slug, $now ?? time(), $new);
        $pdo = null;
    } catch (Throwable $e) {
        // our own words, or SQLite's (never a row)
        fwrite($err, 'iam-epoch: ' . $slug . ': ' . ($e instanceof RuntimeException ? $e->getMessage() : 'the shop file could not be read or written') . "\n");

        return 1;
    }
    $was = $r['before'] !== null ? ', it was ' . \Radiance\RadianceIdEpoch::short($r['before']) : '';
    $what = match ($r['renewed']) {
        null => 'kept',
        'first' => 'made',
        'by_hand' => 'new (said restored' . $was . ')',
        default => 'new (the shop file looks restored' . $was . ')',
    };
    fwrite($out, sprintf("iam-epoch: %s: epoch %s %s, outbox_seq %d%s\n", $slug, \Radiance\RadianceIdEpoch::short($r['epoch']), $what, $r['seq'],
        in_array($r['renewed'], ['restored', 'by_hand'], true) ? '; Radiance ID gets a full re-copy with it (tools/iam-send.php on epoch_changed, or tools/iam-export.php)' : ''));

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_iam_epoch_main($_SERVER['argv'], STDOUT, STDERR));
}
