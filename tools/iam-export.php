<?php
/**
 * One shop's accounts for Radiance ID's first copy, or a re-copy (radiance-pos #321; radianceph docs/IAM.md §4.6 and
 * §API 4), on the POS v3 host, only after the owner's dialog, straight into the admin's importer through a pipe:
 *   php tools/iam-export.php <slug> | php artisan iam:import          (RPOS_HOME: another radiance-pos home)
 *
 * - Read-only: the shop file is opened as a SQLite `file:` URI with mode=ro (and the read-only flag, query_only), in one
 *   read snapshot, and nothing is written: not the shop file, not a file of its own.
 * - One shop per run; never the demo shop (it stays local: its public sign-ins reset every hour).
 * - Every person but Radiance support (core/Support), an access key's person (core/AccessKey) and anyone without a
 *   password of their own (core/RadianceIdOutbox::person, the outbox's own rule); deleted people too (closed there).
 * - Each hash sealed to Radiance ID's intake key (core/RadianceId) as it is read: the plain hash is never held past its
 *   row, printed or written. Without the intake key in the code nothing is read ("not set up").
 * - counts that match the list (people, hashes, md5: hash_version 1 or 3), a batch id of its own, outbox_seq = the
 *   shop's outbox's last number (0: none yet, or no outbox), so Radiance ID counts the changes up to it as done.
 * - epoch: the shop file's own id (core/RadianceIdEpoch, migrations/0056; #354), read in the same snapshot. A file
 *   without one (not migrated yet), or one that looks restored to this host (run/iam/<slug>.json: its outbox numbers
 *   went back, or another epoch), is refused before anyone is read: `php tools/iam-epoch.php <slug>` makes its epoch,
 *   a new one for a restored file, and the export goes after it.
 * - The JSON goes to standard output, which must be a pipe (never a screen or a file); standard error says counts only.
 * Tests: tests/RadianceIdExportTest.php.
 */
// the shop's own request may load the sender after its answer (core/RadianceIdOutbox::send_soon, #360), never a URL
if (PHP_SAPI !== 'cli' && !defined('RPOS_IAM_SEND_FROM_APP')) {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';

/** Radiance ID's limits for one copy (§API 8) */
const RPOS_IAM_EXPORT_MAX_PEOPLE = 2000;
const RPOS_IAM_EXPORT_MAX_BYTES = 2097152;

/**
 * A shop file opened read-only: a `file:` URI with mode=ro, the read-only open flag, query_only; refused unless the
 * connection really is that file
 */
function rpos_iam_open_ro(string $file): PDO
{
    $uri = 'file:' . str_replace(['%', '?', '#'], ['%25', '%3F', '%23'], $file) . '?mode=ro';
    // PHP 8.4's Pdo\Sqlite names the flag (PDO::SQLITE_* is deprecated in 8.5)
    $readonly = class_exists('Pdo\Sqlite') ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY] : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
    $pdo = new PDO('sqlite:' . $uri, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC] + $readonly);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA query_only = ON');
    $main = '';
    foreach ($pdo->query('PRAGMA database_list')->fetchAll() as $db) {
        if (($db['name'] ?? '') === 'main') {
            $main = (string) ($db['file'] ?? '');
        }
    }
    if ($main === '' || realpath($main) !== realpath($file)) {
        throw new RuntimeException('the shop file could not be opened read-only');
    }

    return $pdo;
}

/**
 * The export of one shop (§API 4), read in one snapshot. Throws RuntimeException with a message that is safe to print
 * (never a row, a name or a hash). $for: `retire` (P3a, #366: tools/iam-retire.php's re-copy, so Radiance ID keeps EXACTLY the shop's
 * hashes before the cache is pulled) goes in the body as "for"; null for every other copy
 * @return array{0: array<string, mixed>, 1: array{people: int, hashes: int, md5: int, left_out: int, outbox_seq: int, epoch: string}}
 */
function rpos_iam_export(string $root, string $slug, int $now, ?string $for = null): array
{
    if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1) {
        throw new RuntimeException('not a shop slug');
    }
    if ($slug === 'demo') {
        throw new RuntimeException('never the demo shop: it stays local');
    }
    if (\Radiance\RadianceId::intake() === null) {
        throw new RuntimeException('Radiance ID is not set up: its intake key is not in core/RadianceId yet; nothing read');
    }
    $file = rtrim($root, '/') . '/tenants/' . $slug . '/pos.sqlite';
    if (!is_file($file)) {
        throw new RuntimeException('no shop file for ' . $slug);
    }

    $pdo = rpos_iam_open_ro($file);
    // one read snapshot: the people and the outbox's last number agree with each other
    $pdo->exec('BEGIN');
    try {
        // the file's epoch and its outbox's last number first: a file without an epoch, or one that looks restored,
        // is refused before anyone is read
        $outbox_seq = \Radiance\RadianceIdOutbox::last_seq($pdo);
        $epoch = \Radiance\RadianceIdEpoch::read($pdo);
        if ($epoch === null) {
            throw new RuntimeException('the shop file has no Radiance ID epoch yet: php tools/iam-epoch.php ' . $slug . ' makes it; nothing read');
        }
        if (\Radiance\RadianceIdEpoch::restored(\Radiance\RadianceIdEpoch::seen($root, $slug), $epoch, $outbox_seq)) {
            throw new RuntimeException('the shop file looks restored (its account changes\' numbers went back, or it is not the file this host saw last): php tools/iam-epoch.php ' . $slug . ' gives it a new epoch first; nothing read');
        }
        $config = $pdo->query("SELECT key, value FROM app_config WHERE key IN ('company', 'timezone')")->fetchAll(PDO::FETCH_KEY_PAIR);
        $zone = trim((string) ($config['timezone'] ?? ''));
        $zone = $zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila';
        $auth = array_map('strval', array_column($pdo->query("SELECT name FROM pragma_table_info('rpos_person_auth')")->fetchAll(), 'name'));
        $columns = array_values(array_intersect(['password_at', 'new_password_due'], $auth));
        $sql = 'SELECT e.person_id, e.username, e.password, e.hash_version, e.deleted, p.first_name, p.last_name, p.email'
            . implode('', array_map(static fn (string $c): string => ', a.' . $c, $columns))
            . ' FROM employees e LEFT JOIN people p ON p.person_id = e.person_id'
            . ($columns !== [] ? ' LEFT JOIN rpos_person_auth a ON a.person_id = e.person_id' : '')
            . ' ORDER BY e.person_id';
        $people = [];
        $usernames = [];
        $left_out = 0;
        $statement = $pdo->query($sql);
        while (($row = $statement->fetch()) !== false) {
            $person = \Radiance\RadianceIdOutbox::person($row, $zone);
            $row = null;
            if ($person === null) {
                $left_out++;
                continue;
            }
            $key = mb_strtolower($person['username']);
            if (isset($usernames[$key])) {
                throw new RuntimeException('two people share a username (any case): people ' . $usernames[$key] . ' and ' . $person['person'] . '; fix the shop first');
            }
            $usernames[$key] = $person['person'];
            // sealed as it is read: the plain hash goes with $person
            $people[] = \Radiance\RadianceIdOutbox::sealed($person, true);
            $person = null;
            if (count($people) > RPOS_IAM_EXPORT_MAX_PEOPLE) {
                throw new RuntimeException('more than ' . RPOS_IAM_EXPORT_MAX_PEOPLE . ' people: more than one copy takes');
            }
        }
        $statement = null;
    } finally {
        $pdo->exec('COMMIT');
        $pdo = null;
    }

    $company = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub((string) ($config['company'] ?? ''), 'UTF-8'))), 0, 160);
    $counts = [
        'people' => count($people),
        'hashes' => count(array_filter($people, static fn (array $p): bool => $p['hash_sealed'] !== null)),
        'md5' => count(array_filter($people, static fn (array $p): bool => $p['hash_sealed'] !== null && in_array($p['hash_version'], [1, 3], true))),
    ];
    $export = [
        'v' => 1,
        'batch' => substr($slug, 0, 48) . '-' . gmdate('Ymd\THis', $now) . '-' . bin2hex(random_bytes(4)),
        'shop' => $slug,
        'shop_name' => $company !== '' ? $company : null,
        'exported_at' => $now,
        'outbox_seq' => $outbox_seq,
        'epoch' => $epoch,
        'people' => $people,
        'counts' => $counts,
    ] + ($for !== null ? ['for' => $for] : []);

    return [$export, $counts + ['left_out' => $left_out, 'outbox_seq' => $outbox_seq, 'epoch' => $epoch]];
}

/** Whether a stream is a pipe or a socket (never a screen or a file) */
function rpos_iam_export_piped($stream): bool
{
    $stat = @fstat($stream);
    $type = is_array($stat) ? ((int) $stat['mode'] & 0170000) : 0;

    return ($type === 0010000 || $type === 0140000) && !stream_isatty($stream);
}

/** The tool: [slug] → the JSON on $out (a pipe), counts on $err; 0 when it was written */
function rpos_iam_export_main(array $argv, $out, $err, bool $pipe_only = true): int
{
    $slug = (string) ($argv[1] ?? '');
    if ($slug === '' || count($argv) > 2) {
        fwrite($err, "usage: php tools/iam-export.php <slug> | php artisan iam:import\n");

        return 2;
    }
    if ($pipe_only && !rpos_iam_export_piped($out)) {
        fwrite($err, "iam-export: standard output must be a pipe into php artisan iam:import, never a screen or a file; nothing read\n");

        return 2;
    }
    $home = getenv('HOME') ?: '';
    $root = getenv('RPOS_HOME') ?: $home . '/radiance-pos';
    try {
        [$export, $counts] = rpos_iam_export($root, $slug, time());
        $json = json_encode($export, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $export = null;
    } catch (Throwable $e) {
        // our own messages, or SQLite's (never a row): nothing of a person in it
        fwrite($err, 'iam-export: ' . $slug . ': ' . ($e instanceof RuntimeException ? $e->getMessage() : 'could not read the shop file') . "\n");

        return 1;
    }
    if (strlen($json) > RPOS_IAM_EXPORT_MAX_BYTES) {
        fwrite($err, 'iam-export: ' . $slug . ": the copy is over 2 MB, more than Radiance ID takes at once; nothing written\n");

        return 1;
    }
    $env = @file_get_contents(rtrim($root, '/') . '/tenants/' . $slug . '/.env');
    $on = is_string($env) && \Radiance\RadianceIdOutbox::switched_on(\Radiance\Env::parse($env));
    fwrite($out, $json);
    fwrite($err, sprintf("iam-export: %s: %d people (%d hashes, %d md5), %d left out (Radiance support, access keys, no password of their own), outbox_seq %d, epoch %s\n",
        $slug, $counts['people'], $counts['hashes'], $counts['md5'], $counts['left_out'], $counts['outbox_seq'], \Radiance\RadianceIdEpoch::short($counts['epoch'])));
    if (!$on) {
        fwrite($err, 'iam-export: ' . $slug . ": its RADIANCE_ID switch is off, so its changes after this copy are not kept for Radiance ID\n");
    }
    $json = '';

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_iam_export_main($_SERVER['argv'], STDOUT, STDERR));
}
