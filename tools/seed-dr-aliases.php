#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/seed-dr-aliases.php: a supplier's DR wording -> the shop's items, added to the shop's alias memory
 * (rpos_supplier_item_aliases, migrations/0031; #196), so Upload DR matches those lines at once. For checked matches
 * made off the shop (the JVM investigation's settled DR lines); the shop learns the rest on each approval.
 *
 *   php tools/seed-dr-aliases.php <tenant pos.sqlite> <aliases.csv> --supplier <person_id> [--by <person_id>] [--dry-run]
 *
 * The CSV has a header and the columns dr_description, item_id, pack_factor: the DR's wording as printed, the shop's
 * item, and the shop's units in ONE DR piece x1000 (1000 = 1; a box's size comes from each DR line's own quantity).
 * Additive: a wording the supplier already has in the shop stays as it is; a row whose item is not in the shop, or
 * that does not read, is skipped and counted. Written 200 rows a transaction with a 20 ms pause between (a cashier's
 * sale never waits long), each batch in the activity log (receiving.aliases.seeded). --by: whose name the log carries
 * (0 = the tool). Exit 0 done, 1 an error, 2 the arguments.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/core/autoload.php';
require_once $root . '/modules/db/Db.php';
require_once $root . '/modules/receiving_drafts/lib/Draft_store.php';

/**
 * The CSV's rows that read, and how many did not
 * @return array{rows: list<array{dr_text: string, item_id: int, pack_factor: int}>, bad: int}
 */
function rpos_seed_aliases_read(string $csv): array
{
    $h = fopen($csv, 'r');
    if ($h === false) {
        throw new RuntimeException('cannot read ' . $csv);
    }
    $head = array_map(static fn ($c): string => strtolower(trim((string) $c, " \t\u{FEFF}")), (array) fgetcsv($h, null, ',', '"', ''));
    $col = array_flip($head);
    foreach (['dr_description', 'item_id', 'pack_factor'] as $need) {
        if (!isset($col[$need])) {
            throw new RuntimeException('the CSV needs the column ' . $need);
        }
    }
    $rows = [];
    $bad = 0;
    while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
        $text = trim((string) ($r[$col['dr_description']] ?? ''));
        $item = trim((string) ($r[$col['item_id']] ?? ''));
        $factor = trim((string) ($r[$col['pack_factor']] ?? ''));
        if ($text === '' && $item === '') {
            continue;
        }
        if ($text === '' || !ctype_digit($item) || (int) $item <= 0 || ($factor !== '' && (!ctype_digit($factor) || (int) $factor <= 0))) {
            $bad++;
            continue;
        }
        $rows[] = ['dr_text' => $text, 'item_id' => (int) $item, 'pack_factor' => $factor === '' ? 1000 : (int) $factor];
    }
    fclose($h);

    return ['rows' => $rows, 'bad' => $bad];
}

/** @return array{read: int, bad: int, added: int, kept: int} */
function rpos_seed_aliases(Db $db, string $csv, int $supplier, int $by, bool $dry_run): array
{
    if ((int) $db->value('SELECT COUNT(*) FROM sqlite_master WHERE type = \'table\' AND name = :t', ['t' => trim(Db::table('rpos_supplier_item_aliases'), '`')]) !== 1) {
        throw new RuntimeException('the shop has no alias memory yet: run tools/migrate.php first');
    }
    if ($db->value('SELECT 1 FROM {suppliers} WHERE person_id = :id', ['id' => $supplier]) === null) {
        throw new RuntimeException('no supplier ' . $supplier . ' in this shop');
    }
    $read = rpos_seed_aliases_read($csv);
    if ($dry_run) {
        $new = 0;
        foreach ($read['rows'] as $r) {
            $new += (int) ($db->value('SELECT 1 FROM {items} WHERE item_id = :i', ['i' => $r['item_id']]) !== null
                && $db->value('SELECT 1 FROM {rpos_supplier_item_aliases} WHERE supplier_id = :s AND dr_key = :k', ['s' => $supplier, 'k' => Draft_rules::dr_key($r['dr_text'])]) === null);
        }

        return ['read' => count($read['rows']), 'bad' => $read['bad'], 'added' => $new, 'kept' => count($read['rows']) - $new];
    }
    $added = (new Draft_store($db))->seed_aliases($supplier, $read['rows'], $by, date('Y-m-d H:i:s'));

    return ['read' => count($read['rows']), 'bad' => $read['bad'], 'added' => $added, 'kept' => count($read['rows']) - $added];
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    $args = array_slice($argv, 1);
    $opt = static function (string $name) use (&$args): ?string {
        $i = array_search($name, $args, true);
        if ($i === false || !isset($args[$i + 1])) {
            return null;
        }
        $v = $args[$i + 1];
        array_splice($args, $i, 2);

        return $v;
    };
    $supplier = $opt('--supplier');
    $by = $opt('--by') ?? '0';
    $dry = in_array('--dry-run', $args, true);
    $args = array_values(array_diff($args, ['--dry-run']));
    [$file, $csv] = $args + [null, null];
    if ($file === null || $csv === null || !is_file($file) || !is_file($csv) || $supplier === null || !ctype_digit($supplier) || !ctype_digit($by)) {
        fwrite(STDERR, "usage: php tools/seed-dr-aliases.php <pos.sqlite> <aliases.csv> --supplier <person_id> [--by <person_id>] [--dry-run]\n");
        exit(2);
    }
    try {
        $db = Db::connect('seed_aliases', ['driver' => 'sqlite', 'path' => $file]);
        $zone = (string) ($db->value("SELECT value FROM {app_config} WHERE `key` = 'timezone'") ?? '');
        date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
        $done = rpos_seed_aliases($db, $csv, (int) $supplier, (int) $by, $dry);
        echo ($dry ? 'would add ' : 'added ') . $done['added'] . ' of ' . $done['read'] . ' rows (' . $done['kept'] . ' already there or no such item, ' . $done['bad'] . " did not read)\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'seed-dr-aliases: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
