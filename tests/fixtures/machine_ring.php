<?php
/*
 * tests/BirMachinesTest's second cashier (#86): rings $count sales of item 12 on BIR machine $machine, each saved as the
 * web register saves it (one BEGIN IMMEDIATE transaction), on the test shop file $file, as fast as it can, while the
 * test's other copy of this script does the same. The test then checks that no two sales share a number.
 *   php tests/fixtures/machine_ring.php <file> <machine id> <count>
 */
define('DB_PREFIX', 'ospos_');
require __DIR__ . '/../../core/autoload.php';
require __DIR__ . '/../../modules/db/Db.php';
require __DIR__ . '/../../modules/reports/bir/Bir_machines.php';

use Radiance\Pos\Register;
use Radiance\Pos\SqliteStore;

[, $file, $machine, $count] = $argv + [null, '', '0', '0'];
date_default_timezone_set('Asia/Manila');
$db = Db::connect('machine_ring_' . getmypid(), ['driver' => 'sqlite', 'path' => $file]);
$store = new SqliteStore($db);
for ($i = 0; $i < (int) $count; $i++) {
    $register = new Register($store, 1, new DateTimeImmutable('2026-07-03 10:00:00'));
    $register->machine = new Bir_counter($db, (int) $machine);
    $register->set_comment('cashier ' . getmypid());
    $register->add('12');
    $page = $register->index();
    $register->add_payment('Cash', $page['total']->text());
    if ($store->transaction(fn () => $register->complete()) === null) {
        fwrite(STDERR, "sale $i was not saved\n");
        exit(1);
    }
}
echo "rang $count\n";
