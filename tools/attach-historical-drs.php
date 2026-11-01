#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/attach-historical-drs.php: past DRs loaded into a shop as historical drafts (#205, #198; migrations/0031, 0032,
 * 0035), each with its pages' photos and its lines, and linked to the receivings they stood behind, so each receiving
 * shows its DR and the Investigation's DR-lines check reads them. Historical: no stock moves, nothing is approved.
 *
 *   php tools/attach-historical-drs.php <pos.sqlite> <drs.json> --photos <dir> --links <links.csv> --by <person_id>
 *       [--tenant-dir <dir>] [--dry-run]
 *
 * drs.json (money in centavos, quantities x1000, dates 'Y-m-d'):
 *   {"supplier_name": "...", "location_id": 0 (optional),
 *    "drs": [{"dr_no", "dr_date", "instruction", "total", "location_id" (optional),
 *             "pages": [{"page", "photo" (a file name in --photos; "" = a page with no photo)}],
 *             "lines": [{"page", "line", "dr_text", "dr_qty_text", "dr_qty", "dr_unit", "price", "amount", "lot",
 *                        "expiry" ('Y-m-d' or ''), "item_id", "pack_factor", "qty_here", "qty_other", "cost"}]}]}
 * links.csv: a header, then receiving_id, dr_no (and dr_date when two DRs share a number) per row: the receiving that
 *   DR stood behind (one DR may stand behind several receivings).
 *
 * The supplier is found by name (case-insensitive: the company, else the person's name), else left 0 (said). A DR's
 * branch is its location_id, else the JSON's, else its first linked receiving's, else 0 (every branch). A line's item
 * that is not in the shop is kept as not matched (0, said). The photos are kept as the Upload DR wizard keeps a page's
 * (Chat_files' checks, under <tenant dir>/supplier_papers; the tenant dir is --tenant-dir, else the folder of
 * pos.sqlite), so the receipt and the draft show them.
 *
 * Idempotent: a DR already in the shop (a draft with the same number and date that is not a draft or rejected) is
 * skipped, and its links still added; a link already there stays as it is. Everything is checked before anything is
 * written (a JSON that does not read, a photo that is not there: nothing written, exit 1). Written whole DRs at a time,
 * about 200 rows a transaction with a 20 ms pause between (a DR is never half loaded), links 200 a transaction; each DR
 * and each batch of links in the activity log as --by. --dry-run says what it would do and writes nothing.
 * Exit 0 done, 1 an error, 2 the arguments.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/core/autoload.php';
require_once $root . '/modules/db/Db.php';
require_once $root . '/modules/receiving_drafts/lib/Draft_store.php';
require_once $root . '/modules/receiving_drafts/lib/Dr_links.php';
require_once $root . '/modules/chat/lib/Chat_files.php';

/**
 * drs.json read and checked: the DRs as they will be written
 * @return array{supplier_name: string, location_id: int, drs: list<array>}
 */
function rpos_historical_read_json(string $file, string $photos): array
{
    $in = json_decode((string) @file_get_contents($file), true);
    if (!is_array($in) || !is_array($in['drs'] ?? null)) {
        throw new RuntimeException($file . ' does not read as {"supplier_name": ..., "drs": [...]}');
    }
    $int = static fn (mixed $v): int => is_int($v) || (is_string($v) && preg_match('/^-?\d+$/', $v) === 1) ? (int) $v : throw new RuntimeException('not a whole number: ' . json_encode($v));
    $text = static fn (mixed $v, int $max): string => is_scalar($v) || $v === null ? mb_substr(trim((string) $v), 0, $max) : throw new RuntimeException('not a text: ' . json_encode($v));
    $drs = [];
    foreach (array_values($in['drs']) as $n => $d) {
        $where = 'DR #' . ($n + 1);
        try {
            if (!is_array($d)) {
                throw new RuntimeException('not an object');
            }
            $no = $text($d['dr_no'] ?? '', Draft_rules::MAX_DR_NO + 1);
            $where = 'DR ' . $no;
            if ($no === '' || mb_strlen($no) > Draft_rules::MAX_DR_NO) {
                throw new RuntimeException('dr_no is empty or longer than ' . Draft_rules::MAX_DR_NO);
            }
            $date = (string) ($d['dr_date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new RuntimeException('dr_date is not Y-m-d');
            }
            $pages = [];
            foreach (is_array($d['pages'] ?? null) ? $d['pages'] : [] as $p) {
                $photo = is_array($p) ? (string) ($p['photo'] ?? '') : '';
                if ($photo !== '' && ($photo !== basename($photo) || !is_file($photos . '/' . $photo) || !in_array(strtolower(pathinfo($photo, PATHINFO_EXTENSION)), rpos_historical_photo_types(), true))) {
                    throw new RuntimeException('page photo ' . $photo . ' is not a JPG / PNG / WebP in ' . $photos);
                }
                $pages[] = ['page' => max(1, $int($p['page'] ?? 1)), 'photo' => $photo];
            }
            if (count($pages) > Draft_rules::MAX_PAGES) {
                throw new RuntimeException('more than ' . Draft_rules::MAX_PAGES . ' pages');
            }
            $lines = [];
            foreach (is_array($d['lines'] ?? null) ? $d['lines'] : [] as $l) {
                if (!is_array($l)) {
                    throw new RuntimeException('a line is not an object');
                }
                $expiry = (string) ($l['expiry'] ?? '');
                if ($expiry !== '' && Draft_rules::date($expiry) !== $expiry) {
                    throw new RuntimeException('line ' . ($l['line'] ?? '?') . ': expiry is not Y-m-d or ""');
                }
                $lines[] = ['page' => max(1, $int($l['page'] ?? 1)), 'line' => $int($l['line'] ?? 0), 'dr_text' => $text($l['dr_text'] ?? '', Draft_rules::MAX_TEXT),
                    'dr_qty_text' => $text($l['dr_qty_text'] ?? '', 40), 'dr_qty' => $int($l['dr_qty'] ?? 0), 'dr_unit' => $text($l['dr_unit'] ?? '', 20),
                    'price' => $int($l['price'] ?? 0), 'amount' => $int($l['amount'] ?? 0), 'lot' => $text($l['lot'] ?? '', 40), 'expiry' => $expiry,
                    'item_id' => max(0, $int($l['item_id'] ?? 0)), 'pack_factor' => max(1, $int($l['pack_factor'] ?? 1000)), 'qty_here' => max(0, $int($l['qty_here'] ?? 0)),
                    'qty_other' => max(0, $int($l['qty_other'] ?? 0)), 'cost' => max(0, $int($l['cost'] ?? 0))];
            }
            if (count($lines) > Draft_rules::MAX_LINES) {
                throw new RuntimeException('more than ' . Draft_rules::MAX_LINES . ' lines');
            }
            $drs[] = ['dr_no' => $no, 'dr_date' => $date, 'instruction' => $text($d['instruction'] ?? '', Draft_rules::MAX_TEXT), 'total' => max(0, $int($d['total'] ?? 0)),
                'location_id' => max(0, $int($d['location_id'] ?? 0)), 'pages' => $pages, 'lines' => $lines];
        } catch (RuntimeException $e) {
            throw new RuntimeException($where . ': ' . $e->getMessage());
        }
    }

    return ['supplier_name' => trim((string) ($in['supplier_name'] ?? '')), 'location_id' => max(0, (int) ($in['location_id'] ?? 0)), 'drs' => $drs];
}

/** the photo types a page may be (the wizard's Receiving_drafts::PHOTO_TYPES, without loading the controller) */
function rpos_historical_photo_types(): array
{
    return ['jpg', 'jpeg', 'png', 'webp'];
}

/**
 * links.csv read: receiving_id, dr_no (and dr_date) per row; the rows that do not read counted
 * @return array{rows: list<array{receiving_id: int, dr_no: string, dr_date: string}>, bad: int}
 */
function rpos_historical_read_links(string $csv): array
{
    $h = fopen($csv, 'r');
    if ($h === false) {
        throw new RuntimeException('cannot read ' . $csv);
    }
    $head = array_map(static fn ($c): string => strtolower(trim((string) $c, " \t\u{FEFF}")), (array) fgetcsv($h, null, ',', '"', ''));
    $col = array_flip($head);
    foreach (['receiving_id', 'dr_no'] as $need) {
        if (!isset($col[$need])) {
            fclose($h);
            throw new RuntimeException('the links CSV needs the columns receiving_id, dr_no (dr_date optional)');
        }
    }
    $rows = [];
    $bad = 0;
    while (($r = fgetcsv($h, null, ',', '"', '')) !== false) {
        $id = trim((string) ($r[$col['receiving_id']] ?? ''));
        $no = trim((string) ($r[$col['dr_no']] ?? ''));
        $date = isset($col['dr_date']) ? trim((string) ($r[$col['dr_date']] ?? '')) : '';
        if ($id === '' && $no === '') {
            continue;
        }
        if (!ctype_digit($id) || (int) $id <= 0 || $no === '' || ($date !== '' && Draft_rules::date($date) !== $date)) {
            $bad++;
            continue;
        }
        $rows[] = ['receiving_id' => (int) $id, 'dr_no' => $no, 'dr_date' => $date];
    }
    fclose($h);

    return ['rows' => $rows, 'bad' => $bad];
}

/**
 * The DRs loaded and linked (or, $dry_run, what would be). $say gets one line per thing done or skipped.
 * @param array{supplier_name: string, location_id: int, drs: list<array>} $json rpos_historical_read_json's
 * @param array{rows: list<array>, bad: int} $links rpos_historical_read_links'
 * @return array{loaded: int, skipped: int, lines: int, pages: int, linked: int, link_kept: int, no_receiving: int, no_dr: int, bad_links: int, supplier_id: int, items_unknown: int}
 */
function rpos_attach_historical(Db $db, array $json, string $photos, array $links, int $by, string $tenant_dir, bool $dry_run, callable $say): array
{
    foreach (['rpos_receiving_drafts', 'rpos_receiving_draft_pages', 'rpos_receiving_dr_links'] as $t) {
        if ((int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table($t), '`')]) !== 1) {
            throw new RuntimeException('the shop has no ' . $t . ' yet: run tools/migrate.php first');
        }
    }
    if ($by > 0 && $db->value('SELECT 1 FROM {employees} WHERE person_id = :id', ['id' => $by]) === null) {
        throw new RuntimeException('no employee ' . $by . ' in this shop (--by)');
    }
    $now = date('Y-m-d H:i:s');
    $out = ['loaded' => 0, 'skipped' => 0, 'lines' => 0, 'pages' => 0, 'linked' => 0, 'link_kept' => 0, 'no_receiving' => 0, 'no_dr' => 0, 'bad_links' => (int) $links['bad'], 'supplier_id' => 0, 'items_unknown' => 0];

    // the supplier, by name
    $name = mb_strtolower($json['supplier_name']);
    if ($name !== '') {
        foreach ($db->select("SELECT s.person_id, TRIM(COALESCE(s.company_name, '')) AS company, TRIM(p.first_name || ' ' || p.last_name) AS person FROM {suppliers} s JOIN {people} p ON p.person_id = s.person_id WHERE s.deleted = 0 ORDER BY s.person_id") as $s) {
            if (mb_strtolower((string) $s['company']) === $name || mb_strtolower((string) $s['person']) === $name) {
                $out['supplier_id'] = (int) $s['person_id'];
                break;
            }
        }
    }
    $say($out['supplier_id'] > 0 ? 'supplier "' . $json['supplier_name'] . '" is person ' . $out['supplier_id'] : 'supplier "' . $json['supplier_name'] . '" is not in this shop: the DRs keep no supplier (0)');

    // each link's receiving, checked once; each DR's own links (by number, and date when given)
    $receivings = [];
    foreach ($links['rows'] as $k) {
        $receivings[$k['receiving_id']] ??= $db->value('SELECT 1 FROM {receivings} WHERE receiving_id = :id', ['id' => $k['receiving_id']]) !== null;
    }
    $links_of = static fn (array $d): array => array_values(array_filter($links['rows'], static fn (array $k): bool => $k['dr_no'] === $d['dr_no'] && ($k['dr_date'] === '' || $k['dr_date'] === $d['dr_date'])));
    $branch_of = static function (array $d) use ($db, $json, $links_of, $receivings): int {
        if ($d['location_id'] > 0) {
            return $d['location_id'];
        }
        if ($json['location_id'] > 0) {
            return $json['location_id'];
        }
        foreach ($links_of($d) as $k) {
            if ($receivings[$k['receiving_id']]) {
                return (int) ($db->value('SELECT item_location FROM {receivings_items} WHERE receiving_id = :id ORDER BY line LIMIT 1', ['id' => $k['receiving_id']]) ?? 0);
            }
        }

        return 0;
    };
    $known = static fn (int $item): bool => $item > 0 && $db->value('SELECT 1 FROM {items} WHERE item_id = :id', ['id' => $item]) !== null;
    $files = new Chat_files(rtrim($tenant_dir, '/') . '/supplier_papers');

    // the DRs: whole DRs per transaction, about Db::BATCH_ROWS rows each, then a pause
    $draft_of = [];
    $batch = [];
    $rows = 0;
    $flush = static function () use (&$batch, &$rows, $db): void {
        if ($batch === []) {
            return;
        }
        $db->transaction(static function (Db $db) use ($batch): void {
            foreach ($batch as $write) {
                $write($db);
            }
        });
        $batch = [];
        $rows = 0;
        usleep(Db::BATCH_PAUSE_MS * 1000);
    };
    foreach ($json['drs'] as $d) {
        $label = 'DR ' . $d['dr_no'] . ' (' . $d['dr_date'] . ')';
        $there = $db->row("SELECT draft_id, status FROM {rpos_receiving_drafts} WHERE dr_no = :n AND dr_date = :d AND status NOT IN ('draft', 'rejected') ORDER BY draft_id LIMIT 1", ['n' => $d['dr_no'], 'd' => $d['dr_date']]);
        if ($there !== null) {
            $draft_of[$d['dr_no'] . '|' . $d['dr_date']] = (int) $there['draft_id'];
            $out['skipped']++;
            $say('skip ' . $label . ': already in the shop as ' . $there['status'] . ' draft ' . (int) $there['draft_id']);
            continue;
        }
        $location = $branch_of($d);
        $unknown = count(array_filter($d['lines'], static fn (array $l): bool => $l['item_id'] > 0 && !$known($l['item_id'])));
        $out['items_unknown'] += $unknown;
        $say(($dry_run ? 'would load ' : 'load ') . $label . ': ' . count($d['lines']) . ' lines, ' . count($d['pages']) . ' pages, branch ' . ($location > 0 ? $location : 'any') . ($unknown > 0 ? ', ' . $unknown . ' items not in the shop (kept unmatched)' : ''));
        $out['loaded']++;
        $out['lines'] += count($d['lines']);
        $out['pages'] += count($d['pages']);
        if ($dry_run) {
            continue;
        }
        // the photos kept first, as the wizard keeps a page's (a photo refused stops the load: nothing of this DR written)
        $kept = [];
        foreach ($d['pages'] as $p) {
            if ($p['photo'] === '') {
                $kept[] = null;
                continue;
            }
            $path = rtrim($photos, '/') . '/' . $p['photo'];
            $file = $files->keep($path, $p['photo'], (int) filesize($path), UPLOAD_ERR_OK, $now);
            if (is_string($file)) {
                throw new RuntimeException($label . ': the photo ' . $p['photo'] . ' was not kept (' . $file . ')');
            }
            $kept[] = $file;
        }
        $supplier = $out['supplier_id'];
        $batch[] = static function (Db $db) use ($d, $kept, $location, $supplier, $by, $now, $known, &$draft_of): void {
            $id = $db->insert('rpos_receiving_drafts', ['status' => 'historical', 'location_id' => $location, 'supplier_id' => $supplier, 'dr_no' => $d['dr_no'],
                'ref_key' => \Radiance\Papers::ref_key($d['dr_no']), 'dr_date' => $d['dr_date'], 'instruction' => $d['instruction'], 'total' => $d['total'],
                'created_by' => $by, 'created_at' => $now, 'updated_by' => $by, 'updated_at' => $now, 'submitted_by' => $by, 'submitted_at' => $now]);
            foreach ($d['pages'] as $i => $p) {
                $f = $kept[$i];
                $db->insert('rpos_receiving_draft_pages', ['draft_id' => $id, 'page' => $p['page'], 'file' => $f['path'] ?? '', 'file_name' => $f['name'] ?? '', 'file_type' => $f['mime'] ?? '',
                    'file_size' => (int) ($f['size'] ?? 0), 'added_by' => $by, 'added_at' => $now]);
            }
            foreach ($d['lines'] as $l) {
                $item = $known($l['item_id']) ? $l['item_id'] : 0;
                $db->insert('rpos_receiving_draft_lines', ['draft_id' => $id] + array_diff_key($l, ['item_id' => 1]) + ['item_id' => $item, 'matched' => $item > 0 ? 'picked' : '']);
            }
            \Radiance\Activity::log($db, 'receiving.draft.historical', 'rpos_receiving_drafts', $id, Draft_store::label(['draft_id' => $id, 'dr_no' => $d['dr_no']]) . ' · ' . count($d['lines']) . ' lines · '
                . count($d['pages']) . ' pages · no stock · loaded by tools/attach-historical-drs.php', null, ['dr_date' => $d['dr_date'], 'location_id' => $location, 'supplier_id' => $supplier], $by);
            $draft_of[$d['dr_no'] . '|' . $d['dr_date']] = $id;
        };
        $rows += 1 + count($d['pages']) + count($d['lines']);
        if ($rows >= Db::BATCH_ROWS) {
            $flush();
        }
    }
    $flush();

    // the links: each receiving to its DR ('historical'), 200 a transaction
    $todo = [];
    foreach ($links['rows'] as $k) {
        $dr = array_values(array_filter($json['drs'], static fn (array $d): bool => $d['dr_no'] === $k['dr_no'] && ($k['dr_date'] === '' || $k['dr_date'] === $d['dr_date'])));
        if (count($dr) !== 1) {
            $out['no_dr']++;
            $say('skip link RECV ' . $k['receiving_id'] . ' · DR ' . $k['dr_no'] . ': ' . ($dr === [] ? 'no such DR in the JSON' : 'two DRs have that number: give its dr_date'));
            continue;
        }
        if (!$receivings[$k['receiving_id']]) {
            $out['no_receiving']++;
            $say('skip link RECV ' . $k['receiving_id'] . ' · DR ' . $k['dr_no'] . ': no such receiving');
            continue;
        }
        $key = $dr[0]['dr_no'] . '|' . $dr[0]['dr_date'];
        $draft = $draft_of[$key] ?? 0;
        $already = $draft > 0 && $db->value('SELECT 1 FROM {rpos_receiving_dr_links} WHERE receiving_id = :r AND draft_id = :d', ['r' => $k['receiving_id'], 'd' => $draft]) !== null;
        if ($already) {
            $out['link_kept']++;
            $say('keep link RECV ' . $k['receiving_id'] . ' · DR ' . $k['dr_no'] . ': already linked');
            continue;
        }
        $say(($dry_run ? 'would link ' : 'link ') . 'RECV ' . $k['receiving_id'] . ' · DR ' . $k['dr_no'] . ' (' . $dr[0]['dr_date'] . ')');
        $out['linked']++;
        $todo[] = [$k['receiving_id'], $draft, $k['dr_no']];
    }
    if (!$dry_run) {
        foreach (array_chunk($todo, Db::BATCH_ROWS) as $chunk) {
            $db->transaction(static function (Db $db) use ($chunk, $by, $now): void {
                $n = 0;
                foreach ($chunk as [$receiving, $draft]) {
                    $n += (int) Dr_links::add($db, $receiving, $draft, 'historical', $by, $now);
                }
                \Radiance\Activity::log($db, 'receiving.dr.linked', 'rpos_receiving_dr_links', '', $n . ' receivings linked to their past DRs · ' . implode(', ', array_map(static fn (array $c): string => 'RECV ' . $c[0] . ' · DR ' . $c[2], $chunk)), null, null, $by);
            });
            usleep(Db::BATCH_PAUSE_MS * 1000);
        }
    }

    return $out;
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
    $photos = $opt('--photos');
    $links_csv = $opt('--links');
    $by = $opt('--by');
    $tenant = $opt('--tenant-dir');
    $dry = in_array('--dry-run', $args, true);
    $args = array_values(array_diff($args, ['--dry-run']));
    [$file, $json_file] = $args + [null, null];
    if ($file === null || $json_file === null || !is_file($file) || !is_file($json_file) || $photos === null || !is_dir($photos) || $links_csv === null || !is_file($links_csv)
        || $by === null || !ctype_digit($by) || ($tenant !== null && !is_dir($tenant))) {
        fwrite(STDERR, "usage: php tools/attach-historical-drs.php <pos.sqlite> <drs.json> --photos <dir> --links <links.csv> --by <person_id> [--tenant-dir <dir>] [--dry-run]\n");
        exit(2);
    }
    try {
        $db = Db::connect('attach_historical', ['driver' => 'sqlite', 'path' => $file]);
        $zone = (string) ($db->value("SELECT value FROM {app_config} WHERE `key` = 'timezone'") ?? '');
        date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
        $json = rpos_historical_read_json($json_file, $photos);
        $links = rpos_historical_read_links($links_csv);
        $done = rpos_attach_historical($db, $json, $photos, $links, (int) $by, $tenant ?? (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : dirname((string) realpath($file))), $dry,
            static function (string $line): void { echo $line, "\n"; });
        echo ($dry ? 'dry run: would load ' : 'loaded ') . $done['loaded'] . ' DRs (' . $done['lines'] . ' lines, ' . $done['pages'] . ' pages), ' . $done['skipped'] . ' already in the shop; '
            . ($dry ? 'would link ' : 'linked ') . $done['linked'] . ' receivings (' . $done['link_kept'] . ' already linked, ' . $done['no_receiving'] . ' no such receiving, ' . $done['no_dr'] . ' no such DR, '
            . $done['bad_links'] . " rows did not read)\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'attach-historical-drs: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
