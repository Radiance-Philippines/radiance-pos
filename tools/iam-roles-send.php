<?php
/**
 * Radiance ID's roles sender (radiance-pos #386, task T33 of P5a; radianceph docs/IAM.md §P5.4, §P5.9 1 and 2; radianceph#167):
 * what each shop's `permissions`, `grants`, `stock_locations` and `employees` ids look like, sent to Radiance ID so it can
 * check that its roles say exactly what the shop's grants say. READ ONLY: the shop file is opened as a SQLite `file:` URI with
 * mode=ro (tools/iam-export.php's opener), so no `grants` row, nor anything else, can be written from here; the shop's own
 * `grants` keep deciding every request. Run by a cron on the POS v3 host once a day (the nightly compare), once the owner's
 * dialog says so:
 *   php tools/iam-roles-send.php [<slug>]            the compare of every person's fingerprint (iam/roles/compare)
 *   php tools/iam-roles-send.php --import <slug>     the ONE-TIME import of that shop (iam/roles/import), only when asked
 *   (RPOS_HOME: another radiance-pos home)
 *
 * - The import is the owner's dialog, never automatic: it runs ONLY with `--import <slug>` (one shop, named), never from the
 *   cron's plain run, never from Employees. Without that flag nothing is imported, whatever else is set. It sends the
 *   permissions (id, module, branch), the branches (id, name, deleted), each person's grant ids and the counts of what it
 *   sent: never a password or a hash. Radiance ID answers its mapping and the exactness check; an unmapped permission or a
 *   person who is not exact is a refusal (409 unmapped, 409 inexact) and nothing is written anywhere.
 * - The compare (no flag): every switched-on shop's people, each with the fingerprint of their effective keys and branches
 *   (core/RadianceIdRoles::fingerprint), in calls of at most 500 people. Radiance ID answers the ones that differ
 *   (`mismatch`); they are counted there and are never a lockout. Employees' save also sends the saved person's compare
 *   after its answer (core/RadianceIdRoles::after_save, through rpos_iam_roles_compare_now() below).
 * - Shops: the same rules as tools/iam-send.php: a shop whose .env has RADIANCE_ID=shadow, decide or retired
 *   (RadianceIdOutbox::switched_on, false under staging); never the demo shop, never ENV=demo; or just <slug>.
 * - The shop file's epoch (core/RadianceIdEpoch) goes with every body; a file without one is not read ("php tools/iam-epoch.php").
 * - One run at a time (run/iam-roles-send.lock): a second run says so and leaves.
 * - A shop whose Radiance ID answer is not trusted, unreachable, rate limited or not set up stops, and the next run tries again.
 * Prints counts only: people, grants, permissions, mapped, unmapped, matched, sent, mismatches. Exit 0, or 1 when a shop needs a
 * person to look. Tests: tests/RadianceIdRolesTest.php (a stand-in Radiance ID on php -S).
 */
// the shop's own request may load the tool after its answer (core/RadianceIdRoles), never a URL
if (PHP_SAPI !== 'cli' && !defined('RPOS_IAM_SEND_FROM_APP')) {
    exit(1);
}
require_once dirname(__DIR__) . '/core/autoload.php';
require_once __DIR__ . '/iam-export.php';

/**
 * The shops to send: slug => shop file, each with RADIANCE_ID=shadow, decide or retired in its .env; never the demo shop, never
 * a shop with ENV=demo, never staging
 * @return array<string, string>
 */
function rpos_iam_roles_shops(string $root, ?string $only = null): array
{
    $out = [];
    foreach (glob(rtrim($root, '/') . '/tenants/*/pos.sqlite') ?: [] as $file) {
        $dir = dirname($file);
        $slug = basename($dir);
        if (preg_match('/^[a-z0-9_-]{1,64}$/D', $slug) !== 1 || $slug === 'demo' || ($only !== null && $slug !== $only)) {
            continue;
        }
        $text = @file_get_contents($dir . '/.env');
        if (!is_string($text)) {
            continue;
        }
        $env = \Radiance\Env::parse($text);
        if (strtolower(trim((string) ($env['ENV'] ?? ''))) === 'demo' || \Radiance\Staging::on($env, $root)
            || !\Radiance\RadianceIdOutbox::switched_on($env)) {
            continue;
        }
        $out[$slug] = $file;
    }
    ksort($out);

    return $out;
}

/**
 * The shop's roles data, read-only in one snapshot, with its epoch (§P5.9 1, 2). Throws RuntimeException with a message that is
 * safe to print (never a row)
 * @return array{0: array<string, mixed>, 1: string}
 */
function rpos_iam_roles_read(string $file): array
{
    $pdo = rpos_iam_open_ro($file);
    $pdo->exec('BEGIN');
    try {
        $epoch = \Radiance\RadianceIdEpoch::read($pdo);
        if ($epoch === null) {
            throw new RuntimeException('the shop file has no Radiance ID epoch yet: php tools/iam-epoch.php <slug> makes it; nothing read');
        }
        $snapshot = \Radiance\RadianceIdRoles::snapshot($pdo);
    } finally {
        $pdo->exec('COMMIT');
        $pdo = null;
    }

    return [$snapshot, $epoch];
}

/** §P5.9 1's body */
function rpos_iam_roles_import_body(string $slug, string $epoch, array $snapshot, int $now): string
{
    return json_encode(['v' => 1, 'shop' => $slug, 'epoch' => $epoch, 'permissions' => $snapshot['permissions'], 'branches' => $snapshot['branches'],
        'people' => $snapshot['people'], 'counts' => $snapshot['counts'], 'at' => $now], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/**
 * §P5.9 2's bodies: each person's fingerprint, at most RadianceIdRoles::COMPARE_BATCH people a body
 * @param array<int, string> $fingerprints person id => fp
 * @return list<string>
 */
function rpos_iam_roles_compare_bodies(string $slug, string $epoch, array $fingerprints): array
{
    $bodies = [];
    foreach (array_chunk($fingerprints, \Radiance\RadianceIdRoles::COMPARE_BATCH, true) as $chunk) {
        $people = [];
        foreach ($chunk as $person => $fp) {
            $people[] = ['person' => (int) $person, 'fp' => $fp];
        }
        $bodies[] = json_encode(['v' => 1, 'shop' => $slug, 'epoch' => $epoch, 'people' => $people], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    return $bodies;
}

/**
 * The ONE-TIME import of one shop (§P5.4 1): refused unless $confirmed (the tool's `--import <slug>`: the owner's dialog). Reads
 * the shop file read-only, sends it, and says what Radiance ID answered. Counts only
 * @return array{sent: bool, ok: bool, error: ?string, next: ?string, counts: array<string, int>, mapped: int, unmapped: int, matched: int, inexact: int, why: ?string}
 */
function rpos_iam_roles_import(string $slug, string $file, bool $confirmed, ?int $now = null): array
{
    $none = ['sent' => false, 'ok' => false, 'error' => null, 'next' => null, 'counts' => [], 'mapped' => 0, 'unmapped' => 0, 'matched' => 0, 'inexact' => 0, 'why' => null];
    if (!$confirmed) {
        return ['why' => 'the import runs only when asked: php tools/iam-roles-send.php --import ' . $slug . ' (the owner\'s dialog); nothing read, nothing sent'] + $none;
    }
    try {
        [$snapshot, $epoch] = rpos_iam_roles_read($file);
        $body = rpos_iam_roles_import_body($slug, $epoch, $snapshot, $now ?? time());
    } catch (Throwable $e) {
        return ['why' => $e instanceof RuntimeException ? $e->getMessage() : 'the shop file could not be read'] + $none;
    }
    $answer = \Radiance\RadianceId::post('roles_import', $body);
    $body = '';
    $data = $answer['answer'];
    $unmapped = is_array($data['unmapped'] ?? null) ? count($data['unmapped']) : 0;
    $people = is_array($data['people'] ?? null) ? $data['people'] : [];
    $inexact = count(array_filter($people, static fn ($p): bool => is_array($p) && ($p['exact'] ?? null) === false));

    return ['sent' => true, 'ok' => $answer['ok'], 'error' => $answer['error'], 'next' => $answer['next'], 'counts' => $snapshot['counts'],
        'mapped' => (int) ($data['mapped'] ?? 0), 'unmapped' => $unmapped, 'matched' => (int) ($data['matched'] ?? 0), 'inexact' => $inexact, 'why' => null];
}

/**
 * One shop's compare (§P5.9 2): the fingerprints of $only (null: every person), sent in calls; counts only
 * @param list<int>|null $only
 * @return array{people: int, sent: int, calls: int, mismatch: int, stopped: ?string, next: ?string, why: ?string}
 */
function rpos_iam_roles_compare(string $slug, string $file, ?array $only = null): array
{
    $result = ['people' => 0, 'sent' => 0, 'calls' => 0, 'mismatch' => 0, 'stopped' => null, 'next' => null, 'why' => null];
    try {
        [$snapshot, $epoch] = rpos_iam_roles_read($file);
    } catch (Throwable $e) {
        return ['stopped' => 'not_read', 'next' => \Radiance\RadianceId::FIX, 'why' => $e instanceof RuntimeException ? $e->getMessage() : 'the shop file could not be read'] + $result;
    }
    $fingerprints = \Radiance\RadianceIdRoles::fingerprints($snapshot, $only);
    $snapshot = null;
    $result['people'] = count($fingerprints);
    foreach (rpos_iam_roles_compare_bodies($slug, $epoch, $fingerprints) as $body) {
        $answer = \Radiance\RadianceId::post('roles_compare', $body);
        $result['calls']++;
        if (!$answer['ok']) {
            $result['stopped'] = (string) $answer['error'];
            $result['next'] = $answer['next'];

            return $result;
        }
        $result['sent'] += min(\Radiance\RadianceIdRoles::COMPARE_BATCH, $result['people'] - $result['sent']);
        $result['mismatch'] += is_array($answer['answer']['mismatch'] ?? null) ? count($answer['answer']['mismatch']) : 0;
    }

    return $result;
}

/**
 * A saved person's compare, from the shop's own request after its answer (core/RadianceIdRoles::after_save): the same rules as
 * the cron (the switch, not the demo, not staging), behind a lock of its own (a run already sending is left to finish; the
 * nightly run compares everyone). Never throws; prints nothing
 * @param list<int> $people
 */
function rpos_iam_roles_compare_now(string $slug, string $file, string $root, array $people): void
{
    try {
        if ($slug === 'demo' || !is_file($file) || !\Radiance\RadianceId::ready() || rpos_iam_roles_shops($root, $slug) === []) {
            return;
        }
        @mkdir($root . '/run', 0700, true);
        $lock = @fopen($root . '/run/iam-roles-send.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            rpos_iam_roles_compare($slug, $file, $people);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable $e) {
        error_log('radiance-pos: Radiance ID roles compare not sent (' . get_class($e) . ')');
    }
}

/** The tool: counts on $out; problems on $err */
function rpos_iam_roles_main(array $argv, $out, $err): int
{
    $args = array_slice($argv, 1);
    $import = null;
    $only = null;
    if (($args[0] ?? '') === '--import') {
        $import = (string) ($args[1] ?? '');
        $args = array_slice($args, 2);
    } elseif ($args !== []) {
        $only = (string) array_shift($args);
    }
    $valid = static fn (string $s): bool => preg_match('/^[a-z0-9_-]{1,64}$/D', $s) === 1;
    if ($args !== [] || ($import !== null && !$valid($import)) || ($only !== null && !$valid($only))) {
        fwrite($err, "usage: php tools/iam-roles-send.php [<slug>]   (the compare)\n       php tools/iam-roles-send.php --import <slug>   (the one-time import, the owner's dialog)\n");

        return 2;
    }
    $home = getenv('HOME') ?: '';
    $root = rtrim((string) (getenv('RPOS_HOME') ?: $home . '/radiance-pos'), '/');
    $shops = rpos_iam_roles_shops($root, $import ?? $only);
    if ($shops === []) {
        fwrite($out, "iam-roles-send: no shop has RADIANCE_ID=shadow, decide or retired (never the demo, never staging); nothing to send\n");

        return 0;
    }
    if (!\Radiance\RadianceId::ready()) {
        fwrite($out, 'iam-roles-send: Radiance ID is not set up here (its keys in core/RadianceId, or run/keys/iam-host): nothing sent for ' . count($shops) . " shop(s); the next run tries again\n");

        return 0;
    }
    @mkdir($root . '/run', 0700, true);
    $lock = @fopen($root . '/run/iam-roles-send.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite($out, "iam-roles-send: another run is sending; this one leaves it to that\n");

        return 0;
    }
    $look = false;
    try {
        foreach ($shops as $slug => $file) {
            try {
                if ($import !== null) {
                    $r = rpos_iam_roles_import($slug, $file, true);
                    if (!$r['sent']) {
                        fwrite($err, 'iam-roles-send: ' . $slug . ': ' . $r['why'] . "\n");
                        $look = true;
                        continue;
                    }
                    $c = $r['counts'];
                    $line = sprintf('iam-roles-send: %s: import: %d people, %d grants, %d permissions sent', $slug, $c['people'] ?? 0, $c['grants'] ?? 0, $c['permissions'] ?? 0);
                    $line .= $r['ok'] ? sprintf('; Radiance ID mapped %d, unmapped %d, matched %d of %d people', $r['mapped'], $r['unmapped'], $r['matched'], $c['people'] ?? 0)
                        : sprintf('; refused: %s (unmapped %d, not exact %d)%s', $r['error'], $r['unmapped'], $r['inexact'], $r['next'] === \Radiance\RadianceId::FIX ? '; a person has to look' : '; the next run tries again');
                    $look = $look || (!$r['ok'] && $r['next'] === \Radiance\RadianceId::FIX);
                    fwrite($out, $line . "\n");
                    continue;
                }
                $r = rpos_iam_roles_compare($slug, $file);
            } catch (Throwable) {
                // SQLite's own words could name a path, never a row; still, only that it failed
                fwrite($err, "iam-roles-send: $slug: its shop file could not be read\n");
                $look = true;
                continue;
            }
            $line = sprintf('iam-roles-send: %s: %d people, %d compared in %d call(s), %d mismatch(es)', $slug, $r['people'], $r['sent'], $r['calls'], $r['mismatch']);
            if ($r['stopped'] !== null) {
                $person = $r['next'] === \Radiance\RadianceId::FIX;
                $line .= '; stopped: ' . $r['stopped'] . ' (' . ($r['why'] !== null ? $r['why'] . '; ' : '') . ($person ? 'a person has to look' : 'the next run tries again') . ')';
                $look = $look || $person;
            }
            fwrite($out, $line . "\n");
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    return $look ? 1 : 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(rpos_iam_roles_main($_SERVER['argv'], STDOUT, STDERR));
}
