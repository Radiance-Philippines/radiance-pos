#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/kits-report.php: a shop's Kits v2 conversion report (#256 W2; modules/item_kits/lib/Kit_report), as JSON. For
 * every kit: its old options, what the list and the register charge for one kit today, what it costs once the shop's
 * kits_v2 is on, and why; then the old kit items (item type Kit). The shop file is opened READ-ONLY (query_only): a run
 * writes nothing to it. Run it on a bench copy (the demo, the test shop, a kept copy); a live shop's file only after the
 * owner's OK, through the read-only survey.
 *
 *   php tools/kits-report.php <shop folder or pos.sqlite> [--out=<file>] [--person=<id>] [--at="Y-m-d H:i:s"]
 *     --out     write the JSON there (a shop's own: <home>/run/kits/<slug>.json); without it, print it
 *     --person  whose register rings the kits (its branch); the shop's first employee by default
 *     --at      the register's clock (today's prices and promotions); now by default
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$repo = dirname(__DIR__);
require $repo . '/core/autoload.php';
require $repo . '/modules/db/Db.php';
require $repo . '/modules/item_kits/lib/Kit_report.php';

$args = array_slice($argv, 1);
$path = '';
$out = null;
$person = 0;
$at = 'now';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--person=')) {
        $person = (int) substr($arg, 9);
    } elseif (str_starts_with($arg, '--at=')) {
        $at = substr($arg, 5);
    } elseif ($path === '') {
        $path = $arg;
    }
}
if (is_dir($path)) {
    $path = rtrim($path, '/') . '/pos.sqlite';
}
if ($path === '' || !is_file($path)) {
    fwrite(STDERR, "usage: php tools/kits-report.php <shop folder or pos.sqlite> [--out=<file>] [--person=<id>] [--at=\"Y-m-d H:i:s\"]\n");
    exit(2);
}

$db = Db::connect('default', ['driver' => 'sqlite', 'path' => $path, 'readonly' => true]);
\Radiance\AppConfig::load($db);
date_default_timezone_set(\Radiance\AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
if ($person <= 0) {
    $person = (int) ($db->value('SELECT MIN(person_id) FROM {employees} WHERE deleted = 0') ?? 1);
}
$report = Kit_report::build($db, $person, new DateTimeImmutable($at));
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
if ($out === null) {
    echo $json;
    exit(0);
}
if (!is_dir(dirname($out)) && !mkdir(dirname($out), 0750, true)) {
    fwrite(STDERR, "cannot make the folder of $out\n");
    exit(1);
}
file_put_contents($out, $json);
fwrite(STDERR, sprintf("%s: %d kits (%d the same, %d changed, %d to check, %d not rung)\n", $out, ...array_values($report['counts'])));
