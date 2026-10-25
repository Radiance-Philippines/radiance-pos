#!/usr/bin/env php
<?php
declare(strict_types=1);

/*
 * tools/shop-config.php: each shop's Settings and server file for admin.radianceph.com (POS v3 > the shop > Config;
 * owner, 2026-10-25: "allow edit config here", Edit config = "Both": the shop's Settings as inside the POS, with the
 * same checks and every change logged, plus the server file (.env) behind an extra confirmation, Radiance only; #98).
 * The admin never opens a shop's file: it reads what this writes into run/shop-config/ and writes its requests there.
 *
 * For every shop (tenants/<slug>/pos.sqlite and .env):
 * 1. a Settings change the admin asked for (<slug>.request.json: {"id", "by", "at", "changes": {key: new value},
 *    "seen": {key: the value the admin was shown}}) is posted through Settings' own rules and BIR setup checks
 *    (modules/config/lib/Fields.php, Rules::sections, Checks): all of it is saved in one transaction, or nothing, with
 *    the refusals in Settings' own words. How it went: <slug>.result.json;
 * 2. a server file change (<slug>.env-request.json: {"id", "by", "at", "confirm": the shop's address typed again,
 *    "changes", "seen"}) is checked by core/ServerFile (the allow-list; ENV only ever live; BASE_URL the shop's own
 *    https address); the file is copied to tenants/<slug>/env-backups/ first, written whole, read back, and put back as
 *    it was if it does not read as asked. How it went: <slug>.env-result.json;
 * 3. every change made is logged, old -> new and who asked (a secret's value never): into the shop's activity log when
 *    its rpos_activity table is there (migration 0014, #97), and always into <slug>.log (JSON lines) for the admin;
 * 4. <slug>.json: the shop's Settings by tab and section with every field's label, plain-words line, choices and
 *    value (Sections drawn and read back), the BIR setup checks of the settings as they are, the server file's keys
 *    (secrets only as set / not set) and the latest changes; index.json: every shop's line.
 *
 *   php tools/shop-config.php --all [--stale <seconds>]   every shop with a request waiting, an export older than
 *                                                       <seconds>, or a <slug>.refresh from the admin (removed after);
 *                                                       one PHP process each
 *   php tools/shop-config.php --shop <slug> [--lang en-US]   one shop; prints its index line (JSON)
 * RPOS_HOME (default ~/radiance-pos): where tenants/ and run/ are. Exit 0 done, 1 an error.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

/** How many of the latest changes the export shows */
const RPOS_CONFIG_HISTORY = 100;

/** A setting whose value is never written into a log or an export (none of Settings' sections is one today) */
const RPOS_CONFIG_SECRET = '/(pass|secret|token|api_?key|encryption|_key$)/i';

/** Write a file whole (a reader never sees half of it), for this account only */
function rpos_config_put(string $file, string $body): void
{
    $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body) === false || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('could not write ' . basename($file));
    }
}

function rpos_config_json(mixed $data): string
{
    return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** A request file as the admin wrote it, or the reason it cannot be one */
function rpos_config_request(string $file): array|string
{
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data)) {
        return 'not JSON';
    }
    if (!is_string($data['id'] ?? null) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $data['id']) !== 1) {
        return 'no id';
    }
    if (!is_array($data['changes'] ?? null) || count($data['changes']) > 200) {
        return 'no changes';
    }
    $data['seen'] = is_array($data['seen'] ?? null) ? $data['seen'] : [];
    $data['by'] = is_string($data['by'] ?? null) ? mb_substr($data['by'], 0, 200) : '';
    $data['at'] = is_string($data['at'] ?? null) ? mb_substr($data['at'], 0, 40) : null;
    $data['confirm'] = is_string($data['confirm'] ?? null) ? $data['confirm'] : '';

    return $data;
}

/** A value as the log and the export keep it */
function rpos_config_logged(string $key, ?string $value): ?string
{
    return $value !== null && preg_match(RPOS_CONFIG_SECRET, $key) === 1 ? '(secret)' : $value;
}

/**
 * Append the changes made to the admin's log (<slug>.log, JSON lines). The change is made by then: a log that cannot
 * be written is said in the result (a warning), never turned into a refusal
 */
function rpos_config_log(string $out, string $slug, array $lines): ?string
{
    if ($lines === []) {
        return null;
    }
    $file = $out . '/' . $slug . '.log';
    $body = '';
    foreach ($lines as $line) {
        $body .= rpos_config_json($line) . "\n";
    }
    if (@file_put_contents($file, $body, FILE_APPEND | LOCK_EX) === false) {
        return Radiance\Lang::line('rpos_admin_log_failed', basename($file));
    }
    @chmod($file, 0600);

    return null;
}

/** The latest changes, newest first */
function rpos_config_history(string $out, string $slug): array
{
    $lines = @file($out . '/' . $slug . '.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_reverse(array_slice($lines, -RPOS_CONFIG_HISTORY)) as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }

    return $out;
}

/**
 * The shop's activity log (migration 0014's rpos_activity, #97), when it is there: how a change is written into it,
 * or null. Its columns are read from the table (the migration is another helper's): a time, what happened, and the
 * change in words or as JSON; who (the admin is no person of the shop, so a person column is left empty) and the
 * subject when it has them. A table this cannot fill (a required column it does not know) is left alone; the admin's
 * own log (<slug>.log) has every change either way.
 * @return null|callable(Db, array<string, mixed>): void
 */
function rpos_config_activity(Db $db): ?callable
{
    if ($db->value("SELECT name FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => trim(Db::table('rpos_activity'), '`')]) === null) {
        return null;
    }
    $columns = [];
    foreach ($db->select('PRAGMA table_info(' . Db::table('rpos_activity') . ')') as $c) {
        $columns[(string) $c['name']] = $c;
    }
    $pick = static function (array $names) use ($columns): ?string {
        foreach ($names as $name) {
            if (isset($columns[$name])) {
                return $name;
            }
        }

        return null;
    };
    $map = [
        'time' => $pick(['at', 'created_at', 'logged_at', 'happened_at', 'time', 'when']),
        'action' => $pick(['action', 'kind', 'event', 'type', 'activity']),
        'detail' => $pick(['detail', 'details', 'data', 'payload', 'meta', 'info', 'changes']),
        'summary' => $pick(['summary', 'description', 'message', 'note', 'text']),
        'by' => $pick(['actor', 'by', 'who', 'source', 'actor_name', 'done_by']),
        'subject' => $pick(['subject', 'target', 'entity', 'object', 'module', 'area']),
    ];
    if ($map['time'] === null || $map['action'] === null || ($map['detail'] === null && $map['summary'] === null)) {
        return null;
    }
    $used = array_filter($map);
    foreach ($columns as $name => $c) {
        if ((int) $c['pk'] === 0 && (int) $c['notnull'] === 1 && $c['dflt_value'] === null && !in_array($name, $used, true)) {
            return null;
        }
    }

    return static function (Db $db, array $change) use ($map): void {
        $row = [$map['time'] => date('Y-m-d H:i:s'), $map['action'] => 'config.' . $change['kind']];
        $words = $change['label'] . ': ' . ($change['old_shown'] ?? $change['old'] ?? '-') . ' -> ' . ($change['new_shown'] ?? $change['new'] ?? '-') . ' (admin.radianceph.com, ' . $change['by'] . ')';
        if ($map['detail'] !== null) {
            $row[$map['detail']] = rpos_config_json($change);
        }
        if ($map['summary'] !== null) {
            $row[$map['summary']] = $words;
        }
        if ($map['by'] !== null) {
            $row[$map['by']] = 'admin.radianceph.com: ' . $change['by'];
        }
        if ($map['subject'] !== null) {
            $row[$map['subject']] = $change['key'];
        }
        $db->insert('rpos_activity', $row);
    };
}

/**
 * What Settings passes to a section, read from the shop (Config::tab_data's): the settings, what its taxes charge,
 * the tax lists, the money example
 */
function rpos_config_data(Db $db, array $stored): array
{
    $locale = $stored['number_locale'] ?? 'en_PH';

    return [
        'c' => $stored,
        'vat' => RposConfig\Store::vat_facts($db, $stored),
        'lists' => [
            'tax_codes' => RposConfig\Store::tax_code_options($db),
            'tax_categories' => RposConfig\Store::tax_category_options($db),
            'jurisdictions' => RposConfig\Store::tax_jurisdiction_options($db),
        ],
        'example' => RposConfig\NumberLocale::example($locale, $stored['currency_symbol'] ?? '', (int) ($stored['currency_decimals'] ?? 2), !in_array($stored['thousands_separator'] ?? '1', ['', '0'], true)),
        'problems' => [],
    ];
}

/** Every problem of the settings as they are (Settings > Tax's, > Localization's and the setup check's) */
function rpos_config_problems(Db $db, array $stored, array $data): array
{
    return array_merge(
        RposConfig\Checks::tax($stored, $data['vat'], date('Y-m-d')),
        RposConfig\Checks::locale($stored),
        RposConfig\Checks::shop($stored, RposConfig\Store::fixed_sc_pwd($db))
    );
}

/**
 * A Settings change the admin asked for, through Settings' rules and checks; its result
 * @return array<string, mixed>
 */
function rpos_config_apply_settings(Db $db, array $request, string $slug, string $out): array
{
    $result = ['id' => $request['id'], 'kind' => 'settings', 'by' => $request['by'], 'requested_at' => $request['at'], 'done_at' => null, 'state' => 'refused',
        'changes' => [], 'errors' => [], 'warnings' => [], 'problems' => null, 'logged_to' => []];
    $stored = RposConfig\Store::config($db);
    $data = rpos_config_data($db, $stored);
    $fields = RposConfig\Fields::by_key(RposConfig\Fields::tabs($data));
    $asked = RposConfig\Fields::post($fields, $request['changes'], $request['seen']);
    if ($asked['errors'] !== []) {
        return ['errors' => $asked['errors'], 'done_at' => gmdate('c')] + $result;
    }
    $rules = RposConfig\Rules::sections($asked['sections'], $asked['post'], $data['lists'], $stored['number_locale'] ?? 'en_PH',
        !in_array($stored['thousands_separator'] ?? '1', ['', '0'], true), $stored, $data['vat'], date('Y-m-d'));
    $result['warnings'] = $rules['warnings'];
    if ($rules['errors'] !== []) {
        return ['errors' => $rules['errors'], 'done_at' => gmdate('c')] + $result;
    }
    $label = static function (string $key) use ($fields): string {
        // the language choice writes language_code and language (Settings > Localization)
        $field = $fields[$key] ?? ($key === 'language_code' ? ($fields['language'] ?? null) : null);

        return $field !== null ? (string) $field['label'] : $key;
    };
    $changes = [];
    foreach ($rules['values'] as $key => $value) {
        $old = $stored[$key] ?? null;
        if ($old !== (string) $value) {
            $changes[] = ['key' => (string) $key, 'label' => $label((string) $key), 'old' => rpos_config_logged((string) $key, $old), 'new' => rpos_config_logged((string) $key, (string) $value)];
        }
    }
    if ($changes === []) {
        return ['state' => 'nothing', 'warnings' => array_merge($result['warnings'], [Radiance\Lang::line('rpos_admin_nothing')]), 'done_at' => gmdate('c')] + $result;
    }
    // each change as the Settings page shows it too ("No" -> "Yes", the amount in pesos), for people to read: the page
    // drawn from the settings as they will be
    $shown = RposConfig\Fields::by_key(RposConfig\Fields::tabs(rpos_config_data($db, $rules['values'] + $stored)));
    foreach ($changes as $i => $c) {
        $key = $c['key'] === 'language_code' ? 'language' : $c['key'];
        if (isset($fields[$key], $shown[$key]) && preg_match(RPOS_CONFIG_SECRET, $key) !== 1) {
            $changes[$i] += ['old_shown' => RposConfig\Fields::shown_value($fields[$key]), 'new_shown' => RposConfig\Fields::shown_value($shown[$key])];
        }
    }
    $now = gmdate('c');
    $lines = array_map(static fn (array $c): array => ['at' => $now, 'kind' => 'settings', 'by' => $request['by'], 'request' => $request['id']] + $c, $changes);
    $activity = rpos_config_activity($db);
    try {
        $db->transaction(static function (Db $db) use ($rules, $activity, $lines): void {
            RposConfig\Store::save_config($db, $rules['values']);
            foreach ($activity !== null ? $lines : [] as $line) {
                $activity($db, $line);
            }
        });
    } catch (Throwable $e) {
        return ['errors' => ['save' => Radiance\Lang::line('rpos_admin_save_failed', mb_substr($e->getMessage(), 0, 200))], 'done_at' => gmdate('c')] + $result;
    }
    $logged = $activity !== null ? ['activity'] : [];
    $log_failed = rpos_config_log($out, $slug, $lines);
    if ($log_failed === null) {
        $logged[] = 'file';
    } else {
        $result['warnings'][] = $log_failed;
    }
    $after = RposConfig\Store::config($db);
    $problems = rpos_config_problems($db, $after, rpos_config_data($db, $after));
    if ($problems !== []) {
        $result['warnings'][] = Radiance\Lang::line('rpos_setup_saved_with_checks', (string) count($problems));
    }

    return ['state' => 'applied', 'changes' => $changes, 'problems' => count($problems), 'logged_to' => $logged, 'done_at' => gmdate('c')] + $result;
}

/**
 * The websites that serve a shop: those with its folder (index.php naming the shop, as tools/shops.php finds them),
 * and the one its BASE_URL names now. RPOS_SITE_GLOB: where the websites are (default ~/domains/STAR/public_html)
 * @return list<string>
 */
function rpos_config_hosts(string $slug, array $env): array
{
    $glob = getenv('RPOS_SITE_GLOB') ?: (getenv('HOME') ?: '') . '/domains/*/public_html';
    $hosts = [];
    foreach (glob($glob . '/' . $slug . '/index.php') ?: [] as $index) {
        $php = (string) @file_get_contents($index, false, null, 0, 2000);
        if (str_contains($php, "define('RPOS_TENANT', '" . $slug . "')")) {
            $hosts[] = strtolower(basename(dirname($index, 3)));
        }
    }
    $now = parse_url((string) ($env['BASE_URL'] ?? ''), PHP_URL_HOST);
    if (is_string($now) && $now !== '') {
        $hosts[] = strtolower($now);
    }

    return array_values(array_unique($hosts));
}

/**
 * A server file change the admin asked for (core/ServerFile): a copy of the file kept first, the file written whole and
 * read back, put back as it was when it does not read as asked; its result
 * @return array<string, mixed>
 */
function rpos_config_apply_env(Db $db, array $request, string $slug, string $dir, string $out): array
{
    $result = ['id' => $request['id'], 'kind' => 'server_file', 'by' => $request['by'], 'requested_at' => $request['at'], 'done_at' => null, 'state' => 'refused',
        'changes' => [], 'errors' => [], 'warnings' => [], 'backup' => null, 'logged_to' => []];
    $file = $dir . '/.env';
    $text = (string) @file_get_contents($file);
    $applied = Radiance\ServerFile::apply($text, $request['changes'], $request['seen'], $request['confirm'], $slug, rpos_config_hosts($slug, Radiance\Env::parse($text)));
    if ($applied['errors'] !== []) {
        return ['errors' => $applied['errors'], 'done_at' => gmdate('c')] + $result;
    }
    if ($applied['changes'] === []) {
        return ['state' => 'nothing', 'warnings' => [Radiance\Lang::line('rpos_admin_nothing')], 'done_at' => gmdate('c')] + $result;
    }
    $backups = $dir . '/env-backups';
    $copy = $backups . '/.env-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2));
    try {
        if ((!is_dir($backups) && !@mkdir($backups, 0700, true) && !is_dir($backups)) || !@copy($file, $copy) || !@chmod($copy, 0600)) {
            throw new RuntimeException('no copy of the file could be kept');
        }
        rpos_config_put($file, $applied['text']);
        clearstatcache();
        $read = Radiance\Env::parse((string) @file_get_contents($file));
        foreach ($applied['changes'] as $change) {
            if (($read[$change['key']] ?? null) !== $change['new']) {
                rpos_config_put($file, $text);
                throw new RuntimeException($change['key'] . ' did not read back as written');
            }
        }
    } catch (Throwable $e) {
        return ['errors' => ['file' => Radiance\Lang::line('rpos_admin_env_write_failed', mb_substr($e->getMessage(), 0, 200))], 'done_at' => gmdate('c')] + $result;
    }
    $now = gmdate('c');
    $changes = array_map(static fn (array $c): array => ['key' => $c['key'], 'label' => $c['key'], 'old' => rpos_config_logged($c['key'], $c['old']), 'new' => rpos_config_logged($c['key'], $c['new'])], $applied['changes']);
    $lines = array_map(static fn (array $c): array => ['at' => $now, 'kind' => 'server_file', 'by' => $request['by'], 'request' => $request['id']] + $c, $changes);
    $logged = [];
    $activity = rpos_config_activity($db);
    if ($activity !== null) {
        try {
            $db->transaction(static function (Db $db) use ($activity, $lines): void {
                foreach ($lines as $line) {
                    $activity($db, $line);
                }
            });
            $logged[] = 'activity';
        } catch (Throwable) {
            // a table this cannot fill after all: the admin's log has it
        }
    }
    $log_failed = rpos_config_log($out, $slug, $lines);
    if ($log_failed === null) {
        $logged[] = 'file';
    } else {
        $result['warnings'][] = $log_failed;
    }

    return ['state' => 'applied', 'changes' => $changes, 'backup' => basename($copy), 'logged_to' => $logged, 'done_at' => gmdate('c')] + $result;
}

/**
 * One shop: its waiting requests applied, then its export; its index line
 * @return array<string, mixed>
 */
function rpos_config_shop(string $root, string $home, string $slug, string $out, string $lang): array
{
    $dir = $home . '/tenants/' . $slug;
    $env_text = (string) @file_get_contents($dir . '/.env');
    $env = Radiance\Env::parse($env_text);
    define('RPOS_TENANT', $slug);
    define('RPOS_TENANT_DIR', $dir);
    define('BASE_URL', rtrim((string) ($env['BASE_URL'] ?? 'https://posv3.radianceph.com/' . $slug), '/') . '/');
    define('DB_PREFIX', '');
    require_once $root . '/modules/db/Db.php';
    foreach (['Options', 'NumberLocale', 'Crypt', 'Rules', 'Store', 'Form', 'Fields'] as $lib) {
        require_once $root . '/modules/config/lib/' . $lib . '.php';
    }

    $settings_file = $out . '/' . $slug . '.request.json';
    $env_file = $out . '/' . $slug . '.env-request.json';
    $settings_request = is_file($settings_file) ? rpos_config_request($settings_file) : null;
    $env_request = is_file($env_file) ? rpos_config_request($env_file) : null;
    // the shop's file is opened for writing only when the admin asked for a change
    $db = Db::connect('shop-config', ['driver' => 'sqlite', 'path' => $dir . '/pos.sqlite', 'readonly' => $settings_request === null && $env_request === null]);
    Radiance\AppConfig::load($db);
    $zone = Radiance\AppConfig::get('timezone', 'Asia/Manila');
    date_default_timezone_set($zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Asia/Manila');
    Radiance\Lang::use($lang);
    foreach (RposConfig\Fields::LANG_FILES as $file) {
        Radiance\Lang::load($file);
    }

    foreach ([[$settings_file, $settings_request, 'result'], [$env_file, $env_request, 'env-result']] as [$file, $request, $name]) {
        if ($request === null) {
            continue;
        }
        if (is_string($request)) {
            $result = ['id' => null, 'kind' => $name === 'result' ? 'settings' : 'server_file', 'state' => 'refused', 'done_at' => gmdate('c'),
                'changes' => [], 'errors' => ['request' => Radiance\Lang::line('rpos_admin_request_bad', $request)], 'warnings' => []];
        } else {
            try {
                $result = $name === 'result' ? rpos_config_apply_settings($db, $request, $slug, $out) : rpos_config_apply_env($db, $request, $slug, $dir, $out);
            } catch (Throwable $e) {
                // nothing was saved (a save is one transaction, the server file is written whole): say why, once
                $result = ['id' => $request['id'], 'kind' => $name === 'result' ? 'settings' : 'server_file', 'by' => $request['by'], 'requested_at' => $request['at'], 'state' => 'refused',
                    'done_at' => gmdate('c'), 'changes' => [], 'errors' => ['save' => Radiance\Lang::line('rpos_admin_save_failed', mb_substr($e->getMessage(), 0, 200))], 'warnings' => []];
            }
        }
        rpos_config_put($out . '/' . $slug . '.' . $name . '.json', rpos_config_json($result));
        // the request is done (its result says how): a new one may come
        @unlink($file);
    }

    $stored = RposConfig\Store::config($db);
    $data = rpos_config_data($db, $stored);
    $problems = RposConfig\Fields::problems(rpos_config_problems($db, $stored, $data));
    $at = gmdate('c');
    $export = [
        'slug' => $slug,
        'at' => $at,
        'company' => $stored['company'] ?? null,
        'language' => Radiance\Lang::code(),
        'settings' => ['tabs' => RposConfig\Fields::tabs($data), 'problems' => $problems],
        'server_file' => [
            'keys' => Radiance\ServerFile::export((string) @file_get_contents($dir . '/.env')),
            // BASE_URL may name only these (a website without the shop's folder would break it)
            'hosts' => rpos_config_hosts($slug, Radiance\Env::parse((string) @file_get_contents($dir . '/.env'))),
            'backups' => count(glob($dir . '/env-backups/.env-*') ?: []),
        ],
        'history' => rpos_config_history($out, $slug),
    ];
    rpos_config_put($out . '/' . $slug . '.json', rpos_config_json($export));
    @unlink($out . '/' . $slug . '.refresh');

    return [
        'slug' => $slug,
        'company' => $export['company'],
        'problems' => count($problems),
        'refusals' => count(array_filter($problems, static fn (array $p): bool => $p['level'] === 'refuse')),
        'at' => $at,
        'error' => null,
    ];
}

function rpos_config_main(array $argv): int
{
    $root = dirname(__DIR__);
    require_once $root . '/core/autoload.php';
    $home = getenv('RPOS_HOME') ?: (getenv('HOME') ?: '') . '/radiance-pos';
    $out = $home . '/run/shop-config';
    if (!is_dir($out) && !@mkdir($out, 0700, true) && !is_dir($out)) {
        fwrite(STDERR, "shop-config: cannot make $out\n");

        return 1;
    }
    @chmod($out, 0700);
    $arg = static function (string $name) use ($argv): ?string {
        $i = array_search($name, $argv, true);

        return $i !== false && isset($argv[$i + 1]) ? (string) $argv[$i + 1] : null;
    };
    $lang = $arg('--lang') ?? 'en-US';
    $slug = $arg('--shop');
    if ($slug !== null) {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1 || !is_file($home . '/tenants/' . $slug . '/pos.sqlite')) {
            fwrite(STDERR, "shop-config: no shop $slug\n");

            return 1;
        }
        echo rpos_config_json(rpos_config_shop($root, $home, $slug, $out, $lang)), "\n";

        return 0;
    }
    if (!in_array('--all', $argv, true)) {
        fwrite(STDERR, "usage: php tools/shop-config.php --all [--stale <seconds>] | --shop <slug> [--lang en-US]\n");

        return 1;
    }
    // one run at a time (the cron is every minute): a run still going does the waiting requests itself
    $lock = fopen($out . '/.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;
    }
    $stale = (int) ($arg('--stale') ?? 0);
    $index = [];
    $old = json_decode((string) @file_get_contents($out . '/index.json'), true);
    foreach (is_array($old['shops'] ?? null) ? $old['shops'] : [] as $line) {
        if (is_array($line) && isset($line['slug'])) {
            $index[(string) $line['slug']] = $line;
        }
    }
    $slugs = array_values(array_filter(array_map(static fn (string $f): string => basename(dirname($f)), glob($home . '/tenants/*/pos.sqlite') ?: []),
        static fn (string $s): bool => preg_match('/^[a-z0-9_-]+$/D', $s) === 1));
    $changed = false;
    foreach ($slugs as $one) {
        $waiting = is_file($out . '/' . $one . '.request.json') || is_file($out . '/' . $one . '.env-request.json') || is_file($out . '/' . $one . '.refresh');
        $done = isset($index[$one]['at']) ? (int) strtotime((string) $index[$one]['at']) : 0;
        if (!$waiting && $stale > 0 && $done > time() - $stale && empty($index[$one]['error']) && is_file($out . '/' . $one . '.json')) {
            continue;
        }
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --shop ' . escapeshellarg($one) . ' --lang ' . escapeshellarg($lang) . ' 2>&1', $output, $code);
        $line = $code === 0 ? json_decode((string) end($output), true) : null;
        $index[$one] = is_array($line) ? $line : ['slug' => $one, 'company' => $index[$one]['company'] ?? null, 'at' => gmdate('c'), 'error' => 'could not read the shop: ' . mb_substr(implode(' ', $output), 0, 200)];
        $changed = true;
    }
    foreach (array_diff(array_keys($index), $slugs) as $gone) {
        unset($index[$gone]);
        $changed = true;
    }
    if ($changed || !is_file($out . '/index.json')) {
        ksort($index);
        rpos_config_put($out . '/index.json', rpos_config_json(['at' => gmdate('c'), 'shops' => array_values($index)]));
    }
    flock($lock, LOCK_UN);
    fclose($lock);

    return 0;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    try {
        exit(rpos_config_main($_SERVER['argv']));
    } catch (Throwable $e) {
        fwrite(STDERR, 'shop-config: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
