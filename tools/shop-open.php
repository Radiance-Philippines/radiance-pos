#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shop-open.php: is this shop open right now? (#116; owner, 2026-10-25: "moving forward normal release ===
 * kapag sarado lang ang tindahan.") deploy/activate.sh asks it for every shop on the paying shops' line before it
 * migrates anything, and the release waits while any shop is open.
 *
 *   php tools/shop-open.php <pos.sqlite> [--now 'Y-m-d H:i:s']
 *
 * Open, with each reason on its own line, when any of these holds (the shop's own time, Asia/Manila; read only, the
 * file is never written):
 * - a sale (any kind: suspended, a quote, a return) in the last 30 minutes;
 * - a cash count shift opened in the last 16 hours and not closed yet (#110; an older one is a shift left open);
 * - someone with a POS page open in front of them in the last 3 minutes (who is online, #105);
 * - its usual hours: in the last 28 days it sold within 45 minutes of this time of day on at least 3 days and on at
 *   least a quarter of the days it sold at all.
 * Exit 0 closed, 3 open, 2 not a radiance-pos shop file.
 */

if (PHP_SAPI !== 'cli') {
    exit(2);
}

/** minutes either side of now that count as "this time of day" for the usual hours */
const RPOS_OPEN_WINDOW = 45;

/**
 * Why the shop counts as open at $now (the shop's time, 'Y-m-d H:i:s'); [] when it is closed
 * @return list<string>
 */
function rpos_shop_open(PDO $db, string $now): array
{
    $has = static fn (string $table): bool => (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = " . $db->quote($table))->fetchColumn() === 1;
    if (!$has('rpos_migrations') || !$has('sales')) {
        throw new DomainException('not a radiance-pos shop file');
    }
    $at = new DateTimeImmutable($now);
    $ago = static fn (string $by): string => $at->modify($by)->format('Y-m-d H:i:s');
    $one = static function (string $sql, array $params) use ($db): mixed {
        $q = $db->prepare($sql);
        // numbers bound as numbers: SQLite holds any INTEGER less than any TEXT, so "<= '45'" would always be true
        foreach ($params as $name => $value) {
            $q->bindValue(':' . $name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $q->execute();

        return $q->fetchColumn();
    };
    $reasons = [];

    $last = $one('SELECT MAX(sale_time) FROM sales WHERE sale_time > :from AND sale_time <= :now', ['from' => $ago('-30 minutes'), 'now' => $now]);
    if (is_string($last)) {
        $reasons[] = 'a sale at ' . substr($last, 11, 5);
    }
    if ($has('rpos_cash_shifts')) {
        $opened = $one("SELECT MIN(opened_at) FROM rpos_cash_shifts WHERE closed_at = '' AND opened_at > :from AND opened_at <= :now", ['from' => $ago('-16 hours'), 'now' => $now]);
        if (is_string($opened)) {
            $reasons[] = 'a cash count shift open since ' . substr($opened, 11, 5);
        }
    }
    if ($has('rpos_presence')) {
        $online = (int) $one('SELECT COUNT(*) FROM rpos_presence WHERE last_seen > :from', ['from' => $ago('-3 minutes')]);
        if ($online > 0) {
            $reasons[] = $online . ($online === 1 ? ' person' : ' people') . ' with the POS open';
        }
    }
    // the usual hours: the days of the last 28 that sold near this time of day, among the days that sold at all
    $minute = (int) $at->format('G') * 60 + (int) $at->format('i');
    $of_day = "(CAST(substr(sale_time, 12, 2) AS INTEGER) * 60 + CAST(substr(sale_time, 15, 2) AS INTEGER))";
    $from = $at->modify('-28 days')->format('Y-m-d') . ' 00:00:00';
    $today = $at->format('Y-m-d') . ' 00:00:00';
    $days = (int) $one('SELECT COUNT(DISTINCT substr(sale_time, 1, 10)) FROM sales WHERE sale_time >= :from AND sale_time < :today', ['from' => $from, 'today' => $today]);
    $near = (int) $one("SELECT COUNT(DISTINCT substr(sale_time, 1, 10)) FROM sales WHERE sale_time >= :from AND sale_time < :today
        AND min(abs($of_day - :minute), 1440 - abs($of_day - :minute)) <= :window", ['from' => $from, 'today' => $today, 'minute' => $minute, 'window' => RPOS_OPEN_WINDOW]);
    if ($near >= 3 && $near * 4 >= $days) {
        $reasons[] = 'its usual hours: sold around ' . $at->format('g:i A') . ' on ' . $near . ' of its last ' . $days . ' selling days';
    }

    return $reasons;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $file = (string) ($argv[1] ?? '');
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    foreach ($argv as $i => $arg) {
        if ($arg === '--now' && isset($argv[$i + 1])) {
            $now = (string) $argv[$i + 1];
        }
    }
    if ($file === '' || !is_file($file)) {
        fwrite(STDERR, "usage: php tools/shop-open.php <pos.sqlite> [--now 'Y-m-d H:i:s']\n");
        exit(2);
    }
    try {
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('PRAGMA query_only = ON');
        $reasons = rpos_shop_open($db, $now);
    } catch (Throwable $e) {
        fwrite(STDERR, 'shop-open: ' . $e->getMessage() . "\n");
        exit(2);
    }
    if ($reasons === []) {
        echo "closed\n";
        exit(0);
    }
    echo 'open: ', implode('; ', $reasons), "\n";
    exit(3);
}
