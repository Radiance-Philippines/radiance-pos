#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/export-mysql.php: the way back (DECISIONS.md: SQLite, "Going back"). Copies a shop's radiance-pos SQLite file
 * into an EMPTY MySQL database that has the shop's MySQL structure, then proves the copy is exact with the same
 * checks as the import (tools/import-mysql.php).
 *   mysqldump --no-data <the shop's frozen MySQL db> | mysql <new empty db>     (the shop's own MySQL structure)
 *   php tools/export-mysql.php --from ~/radiance-pos/tenants/<slug>/pos.sqlite --env <new db's .env>
 * Target: --socket PATH | --host HOST[:PORT], --user, --password, --db; or --env FILE. --prefix (default: the target's
 * own, read from it: rpos_detect_prefix).
 * Every target table must be empty (nothing is overwritten); its tables and columns must fit core/schema_map.php.
 * --batch 200 rows per INSERT transaction, --pause-ms 20 after each (the SQLite file is only read), --sample 50.
 * Steps. 1 preflight: target schema fits, target empty, every text fits its MySQL column length. 2 copy: every table in foreign-key order, scaled INTEGER ->
 * DECIMAL text by exact string arithmetic, then each AUTO_INCREMENT set past the SQLite counter. 3 verify (shared with
 * the import): row counts, every DECIMAL column's exact SUM, sampled rows and every row equal, integrity_check.
 * Exit 0 all equal; 1 a verification difference; 2 refused; 3 an error.
 */

require_once __DIR__ . '/import-mysql.php';

function rpos_export_usage(): string
{
    return "usage: php tools/export-mysql.php --from FILE.sqlite (--env FILE | --socket PATH | --host HOST[:PORT]) [--user U --password P --db DB] [--prefix PREFIX] [--batch 200] [--pause-ms 20] [--sample 50] [--no-full-compare]\n";
}

/** Insert one batch of rows into MySQL as a single multi-row INSERT */
function rpos_export_flush(PDO $my, string $table, array $cols, array $rows): void
{
    if (!$rows) {
        return;
    }
    $one = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $st = $my->prepare('INSERT INTO ' . rpos_qm($table) . ' (' . implode(', ', array_map('rpos_qm', $cols)) . ') VALUES ' . implode(', ', array_fill(0, count($rows), $one)));
    $st->execute(array_merge(...$rows));
}

function rpos_export_main(array $argv): int
{
    try {
        $o = rpos_cli_options($argv, ['from', 'socket', 'host', 'port', 'user', 'password', 'db', 'env', 'prefix', 'batch', 'pause-ms', 'sample', 'schema-map', 'migration'], ['no-full-compare', 'help']);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n" . rpos_export_usage());

        return 2;
    }
    if (isset($o['help'])) {
        echo rpos_export_usage();

        return 0;
    }
    $root = dirname(__DIR__);
    $env = [];
    if (rpos_opt($o, 'env') !== null) {
        require_once $root . '/core/Env.php';
        $env = \Radiance\Env::load((string) rpos_opt($o, 'env'));
    }
    [$host, $port] = rpos_split_host((string) rpos_opt($o, 'host', $env['MYSQL_HOST_NAME'] ?? ''), rpos_opt($o, 'port'));
    $conn = [
        'socket' => rpos_opt($o, 'socket'),
        'host' => $host !== '' ? $host : null,
        'port' => $port,
        'user' => rpos_opt($o, 'user', $env['MYSQL_USERNAME'] ?? null),
        'password' => rpos_opt($o, 'password', $env['MYSQL_PASSWORD'] ?? null),
        'db' => rpos_opt($o, 'db', $env['MYSQL_DB_NAME'] ?? null),
    ];
    $from = (string) rpos_opt($o, 'from', '');
    $prefix = rpos_opt($o, 'prefix'); // null: the target's own (rpos_detect_prefix, once connected)
    $batch = max(1, (int) rpos_opt($o, 'batch', '200'));
    $pauseUs = (int) round((float) rpos_opt($o, 'pause-ms', '20') * 1000);
    $sample = max(0, (int) rpos_opt($o, 'sample', '50'));
    $map = require (string) rpos_opt($o, 'schema-map', $root . '/core/schema_map.php');
    $migrationSql = (string) file_get_contents((string) rpos_opt($o, 'migration', $root . '/migrations/0001_schema.sql'));
    if ($from === '' || !is_file($from) || empty($conn['db'])) {
        fwrite(STDERR, "--from (an existing pos.sqlite) and the target --db (or --env) are required\n" . rpos_export_usage());

        return 2;
    }

    try {
        $t0 = hrtime(true);
        $lite = rpos_sqlite_open($from);
        $my = rpos_mysql_connect($conn);
        // rpos_mysql_connect() opens the import's READ ONLY session; the export is the one tool that writes MySQL
        $my->exec('SET SESSION TRANSACTION READ WRITE');
        $prefix ??= rpos_detect_prefix($my, (string) $conn['db']);
        rpos_out("export-mysql: $from -> {$conn['db']} (prefix $prefix)");

        // 1. preflight: the target has the shop's MySQL structure (the same fit check as the import) and is empty
        $target = rpos_read_schema($my, (string) $conn['db'], $prefix);
        $checked = rpos_import_plan($map, $target, $migrationSql);
        rpos_out('PREFLIGHT');
        foreach ($checked['notes'] as $x) {
            rpos_out("  note: $x");
        }
        if ($checked['errors']) {
            foreach ($checked['errors'] as $x) {
                rpos_out("  REFUSED: $x");
            }

            return 2;
        }
        $plan = $checked['plan'];
        $busy = [];
        foreach ($map as $t => $tmap) {
            if ($plan[$t]['in_source'] && (int) rpos_mysql_value($my, 'SELECT COUNT(*) FROM ' . rpos_qm($plan[$t]['source'])) > 0) {
                $busy[] = $plan[$t]['source'];
            }
        }
        if ($busy) {
            rpos_out('  REFUSED: the target is not empty (' . implode(', ', $busy) . '): nothing is overwritten');

            return 2;
        }
        rpos_out('  target structure fits, every table empty');

        // every text fits its MySQL column (SQLite TEXT has no length; MySQL would refuse or cut a longer value)
        $tooLong = [];
        foreach ($map as $t => $tmap) {
            if (!$plan[$t]['in_source']) {
                continue;
            }
            foreach ($tmap['columns'] as $c => $col) {
                if (!in_array($c, $plan[$t]['columns'], true) || !preg_match('/^(?:var)?char\((\d+)\)/i', (string) ($col['mysql'] ?? ''), $len)) {
                    continue;
                }
                $n = (int) $lite->query('SELECT COUNT(*) FROM ' . rpos_qi($t) . ' WHERE length(' . rpos_qi($c) . ') > ' . (int) $len[1])->fetchColumn();
                if ($n > 0) {
                    $tooLong[] = "$t.$c: $n value(s) longer than its {$col['mysql']}";
                }
            }
        }
        if ($tooLong) {
            foreach ($tooLong as $x) {
                rpos_out("  REFUSED: $x");
            }

            return 2;
        }
        rpos_out('  every text fits its MySQL column length');

        // 2. copy, parents first (the map is in foreign-key order); keys are checked again by the verify step
        rpos_out('COPY');
        $my->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $expectedSeq = [];
        foreach ($map as $t => $tmap) {
            $p = $plan[$t];
            if (!$p['in_source']) {
                continue;
            }
            $cols = $p['columns'];
            $kinds = array_map(static fn (string $c): array => $tmap['columns'][$c], $cols);
            $order = $tmap['primary'] ? ' ORDER BY ' . implode(', ', array_map('rpos_qi', $tmap['primary'])) : '';
            $st = $lite->query('SELECT ' . rpos_cols_sql($cols) . ' FROM ' . rpos_qi($t) . $order);
            $buffer = [];
            $n = 0;
            while (($row = $st->fetch(PDO::FETCH_NUM)) !== false) {
                foreach ($row as $i => $v) {
                    if ($v !== null && $kinds[$i]['type'] === 'decimal') {
                        $row[$i] = rpos_scaled_to_decimal($v, (int) $kinds[$i]['scale']);
                    }
                }
                $buffer[] = $row;
                if (count($buffer) >= $batch) {
                    $my->beginTransaction();
                    rpos_export_flush($my, $p['source'], $cols, $buffer);
                    $my->commit();
                    $n += count($buffer);
                    $buffer = [];
                    if ($pauseUs > 0) {
                        usleep($pauseUs);
                    }
                }
            }
            if ($buffer) {
                $my->beginTransaction();
                rpos_export_flush($my, $p['source'], $cols, $buffer);
                $my->commit();
                $n += count($buffer);
            }
            $col = $tmap['auto_increment'];
            if ($col !== null) {
                $seq = (int) ($lite->query("SELECT seq FROM sqlite_sequence WHERE name = " . rpos_qs($t))->fetchColumn() ?: 0);
                $seq = max($seq, (int) $lite->query('SELECT COALESCE(MAX(' . rpos_qi($col) . '), 0) FROM ' . rpos_qi($t))->fetchColumn());
                if ($seq > 0) {
                    $my->exec('ALTER TABLE ' . rpos_qm($p['source']) . ' AUTO_INCREMENT = ' . ($seq + 1));
                    $expectedSeq[$t] = $seq;
                }
            }
            rpos_out(sprintf('  %-24s %9d rows', $t, $n));
        }
        $my->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');

        // the counters MySQL will hand out next
        $counterErrors = [];
        foreach (rpos_mysql_rows($my, 'SELECT TABLE_NAME AS t, AUTO_INCREMENT AS ai FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$conn['db']]) as $r) {
            $t = rpos_strip_prefix($r['t'], $prefix);
            if (isset($expectedSeq[$t]) && (int) $r['ai'] !== $expectedSeq[$t] + 1) {
                $counterErrors[] = "$t: AUTO_INCREMENT {$r['ai']}, expected " . ($expectedSeq[$t] + 1);
            }
        }

        // 3. verify with the import's checks (MySQL rows against the SQLite rows they came from)
        $my->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        // null: rows without a parent that the shop's file carried from its source are reported, not failed (they went back as they were)
        $failures = rpos_import_verify($my, $lite, $map, $plan, $expectedSeq, $sample, !isset($o['no-full-compare']), null);
        $my->exec('COMMIT');
        foreach ($counterErrors as $x) {
            rpos_out("  COUNTER: $x");
        }
        $failures += count($counterErrors);
        rpos_out();
        rpos_out('TIME: ' . rpos_seconds($t0));
        rpos_out($failures === 0 ? "RESULT: OK. Every count, DECIMAL sum and row agrees; AUTO_INCREMENT counters set. Written: {$conn['db']}" : "RESULT: $failures difference(s): do NOT use this database for a shop");

        return $failures === 0 ? 0 : 1;
    } catch (Throwable $e) {
        fwrite(STDERR, 'export-mysql: ' . $e->getMessage() . "\n");

        return 3;
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_export_main($_SERVER['argv']));
}
