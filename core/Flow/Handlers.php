<?php
namespace Radiance\Flow;

/**
 * The allow-list of jobs Flow may run here (the only names /_flow/run runs; anything else is 404). Each entry:
 *   params    declared parameters: name => ['pattern' => regex, 'required' => bool]; an undeclared one is refused (422)
 *   per_shop  the job is one shop's (param "shop"); its lock is run/locks/flow-<name>-<shop>.lock
 *   heavy     Flow runs these one at a time (the dispatcher sets JobSpec.heavy; listed here for the admin and the tests)
 *   locks     more lock files under run/ taken as well (a cron script's own lock, so Flow and the cron never overlap)
 *   script    what it runs, for the admin's list
 *   role      what the job does, in plain words (owner, 2026-11-17: the names say the role; ROLES)
 *   deprecated, canonical   on an old name (ALIASES): the same entry as the new one, which names its lock file
 *   run       callable(Context): array{ok: bool, error?: string, no_retry?: bool}
 *
 * The script entries run today's CLI scripts, the very ones the Hostinger crons run (deploy/*.sh), with proc_open and an
 * argv array (never a shell string), streaming stdout and stderr as log lines and passing the exit code through.
 * Nothing is switched over: the crons stay until the owner moves them.
 */
final class Handlers
{
    public const SHOP = '^[a-z0-9_-]{1,64}$';

    /** the old names, each running the new entry (deprecated; the pipelines and schedules move to the new ones) */
    public const ALIASES = [
        'posv3.new-shop' => 'posv3.shop.create',
        'posv3.shops' => 'posv3.admin.shop-list',
        'posv3.shop-views' => 'posv3.admin.shop-access-emails',
        'posv3.snapshot' => 'posv3.backup.snapshot',
        'posv3.live-prune' => 'posv3.cleanup.live-history',
        'posv3.rollup' => 'posv3.reports.rollup',
        'posv3.shop-list' => 'posv3.shop.list',
        'posv3.live-forward' => 'posv3.live.forward',
        'posv3.live-sweep' => 'posv3.live.sweep',
        'posv3.compare' => 'posv3.iam-send',
        'posv3.demo-seed' => 'posv3.demo.reset',
    ];

    /** what each job does, in plain words (the admin's list shows it) */
    public const ROLES = [
        'posv3.live.forward' => 'the safety net for live updates: sends the shops\' newest live events to Flow for about a minute',
        'posv3.live.sweep' => 'one quick check that every shop\'s live events reached Flow (catches what was not sent as it happened)',
        'posv3.shop.create' => 'creates the new shops that were ordered on the admin site (reads the waiting queue)',
        'posv3.admin.shop-list' => 'the shop list on the admin\'s POS v3 page (size, last sale, newest backup)',
        'posv3.admin.shop-access-emails' => 'what each shop\'s people and customers see (emails, menus, who may see what), for the admin\'s Shop views page',
        'posv3.shop.apply-settings' => 'applies the settings and server-file changes the admin asked for, and refreshes the admin\'s copy of the shop\'s settings',
        'posv3.admin.backup-list' => 'lists each shop\'s backups for the admin\'s backups page',
        'posv3.backup.snapshot' => 'makes one shop\'s backup and keeps the newest 14',
        'posv3.cleanup.live-history' => 'clears one shop\'s old live-update history so its database stays small',
        'posv3.reports.rollup' => 'rolls one shop\'s sales up into the daily totals the reports read',
        'posv3.demo.reset' => 'puts the demo shop back to its seeded self',
        'posv3.shop.list' => 'lists the shops on this server (what the per-shop jobs are run for)',
        'posv3.iam-send' => 'sends sign-ins and changes to Radiance ID (and the ones that could not be sent at once)',
        'posv3.iam.retire' => 'retires one shop\'s accounts to Radiance ID (or steps back, or makes a new cache key): backup first, then the retirement tool\'s own steps; counts only',
        'posv3.config.apply' => 'writes the settings Radiance Flow keeps (today: the email/SMTP account) into run/config for every shop or one shop',
        'flow.selftest' => 'a test job: logs, a checkpoint and an echo, to prove Flow can reach this server',
        'flow.probe' => 'a test job: holds the request open to see how long this host allows it',
        'flow.probe-report' => 'reports what a probe recorded and what this host\'s PHP offers',
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(string $home, ?Config $config = null): array
    {
        $home = rtrim($home, '/');
        $line = static fn (string $line, string $file): string => $home . '/core/' . $line . '/' . $file;
        $php = static fn (): string => self::php($config);
        $tenant = static fn (string $shop): string => $home . '/tenants/' . $shop;
        $shopParam = ['shop' => ['pattern' => self::SHOP, 'required' => true]];
        $optionalShop = ['shop' => ['pattern' => self::SHOP, 'required' => false]];
        $env = ['RPOS_HOME' => $home];

        $script = static fn (string $line_, string $file, array $args, ?string $cwd = null): array => ['argv' => [$php(), $line($line_, $file), ...$args], 'cwd' => $cwd ?? dirname($line($line_, $file), 2), 'env' => ['RPOS_HOME' => $home]];
        $shopExists = static fn (Context $c): bool => is_file($tenant($c->shop()) . '/pos.sqlite');

        $entries = [
            'posv3.live.forward' => [
                'script' => 'tools/live-forward.php', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                // keeps its own run/live-forward.lock; exit 2 = the previous run still holds it
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/live-forward.php', ['--seconds', '55'])]),
            ],
            'posv3.live.sweep' => [
                // live-forward --once: one drain of every LIVE_HUB shop, then exit. The safety sweep once events are
                // published on write (run/live-hub.json "publish_on_write"), run every few minutes (radiance-flow#15)
                'script' => 'tools/live-forward.php --once', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/live-forward.php', ['--once'])]),
            ],
            'posv3.shop.create' => [
                'script' => 'tools/new-shop.php --queue', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/new-shop.php', ['--queue'])]),
            ],
            'posv3.admin.shop-list' => [
                'script' => 'tools/shops.php', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/shops.php', [])]),
            ],
            'posv3.admin.shop-access-emails' => [
                // no shop: every shop, skipping one done within the hour (the cron's way). A shop: that one shop now, its line
                // merged into run/shop-views/index.json (POS tells Flow when a shop's people or access change)
                'script' => 'tools/shop-views.php --all --stale 3600 | --shop <slug> --index', 'params' => $optionalShop, 'per_shop' => true, 'heavy' => false,
                'locks' => ['shop-views.lock'],
                'run' => static fn (Context $c): array => $c->shop() === ''
                    ? self::commands($c, [$script('current', 'tools/shop-views.php', ['--all', '--stale', '3600'])])
                    : ($shopExists($c)
                        ? self::commands($c, [$script('current', 'tools/shop-views.php', ['--shop', $c->shop(), '--index'])])
                        : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true]),
            ],
            'posv3.shop.apply-settings' => [
                // the first half of deploy/admin-tools-cron.sh, on the demo line (core/canary), under the cron's own lock file.
                // With a shop: only that shop (its line merged into run/shop-config/index.json)
                'script' => 'tools/shop-config.php --all --stale 3600 | --shop <slug> --index', 'params' => $optionalShop, 'per_shop' => true, 'heavy' => false,
                'locks' => ['admin-tools.lock'],
                'run' => static fn (Context $c): array => $c->shop() === ''
                    ? self::commands($c, [$script('canary', 'tools/shop-config.php', ['--all', '--stale', '3600'])])
                    : ($shopExists($c)
                        ? self::commands($c, [$script('canary', 'tools/shop-config.php', ['--shop', $c->shop(), '--index'])])
                        : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true]),
            ],
            'posv3.admin.backup-list' => [
                // the second half of deploy/admin-tools-cron.sh, under the same lock file
                'script' => 'tools/backups.php --all --stale 3600', 'params' => [], 'per_shop' => false, 'heavy' => false,
                'locks' => ['admin-tools.lock'],
                'run' => static fn (Context $c): array => self::commands($c, [$script('canary', 'tools/backups.php', ['--all', '--stale', '3600'])]),
            ],
            'posv3.backup.snapshot' => [
                // deploy/snapshot-all.sh, one shop per job
                'script' => 'tools/snapshot.php <tenant> --keep 14', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [$script('current', 'tools/snapshot.php', [$tenant($c->shop()), '--keep', '14'])])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.cleanup.live-history' => [
                'script' => 'tools/live-prune.php <tenant>/pos.sqlite', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [$script('current', 'tools/live-prune.php', [$tenant($c->shop()) . '/pos.sqlite'])])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.reports.rollup' => [
                // deploy/rollup-all.sh: the Rust rpos-report binary, nice 19 as the cron's
                'script' => 'bin/rpos-report rollup --db <tenant>/pos.sqlite --pause-ms 20', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [['argv' => ['nice', '-n', '19', $line('current', 'bin/rpos-report'), 'rollup', '--db', $tenant($c->shop()) . '/pos.sqlite', '--pause-ms', '20'], 'cwd' => $home, 'env' => $env]])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.demo.reset' => [
                // deploy/demo-seed-cron.sh: the demo shop back to its seeded self (the tool refuses any other shop)
                'script' => 'tools/seed-demo.php --reset --shop demo --yes', 'params' => [], 'per_shop' => false, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('canary', 'tools/seed-demo.php', ['--reset', '--shop', 'demo', '--yes'], $home . '/core/canary')]),
            ],
            'posv3.shop.list' => [
                // the shops deploy/snapshot-all.sh walks (every tenant with a pos.sqlite), as the JSON list Flow's
                // posv3-snapshot pipeline fans out over: snapshot, live-prune and rollup per shop (radiance-flow#15)
                'script' => '(built in) tenants/*/pos.sqlite', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static function (Context $c) use ($home): array {
                    $shops = [];
                    foreach (glob($home . '/tenants/*/pos.sqlite') ?: [] as $db) {
                        $slug = basename(dirname($db));
                        if (preg_match('/' . self::SHOP . '/D', $slug) === 1) {
                            $shops[] = $slug;
                        }
                    }
                    sort($shops, SORT_STRING);
                    $c->output('shops', (string) json_encode($shops));
                    $c->output('count', count($shops));
                    $c->log(count($shops) . ' shops');

                    return ['ok' => true];
                },
            ],
            'posv3.iam-send' => [
                // the Radiance ID sender (and the compares the sign-in could not send), on the demo line; keeps run/iam-send.lock.
                // Detached (#405): the tool is never stopped at the request's deadline (a Radiance ID step cut back halfway);
                // it goes on in its own session and the reporter sends Work/Complete when it is done (core/Flow/Detached)
                'script' => 'tools/iam-send.php (detached)', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [], 'detached' => true,
                'run' => static fn (Context $c): array => Detached::run($c, $home, $config, $script('canary', 'tools/iam-send.php', []), $php(), $line('canary', 'tools/flow-detached.php')),
            ],
            'posv3.config.apply' => [
                // #411: Flow's Secrets & Variables become run/config/posv3.json (no shop) or shops/<slug>.json, the files
                // core/DeployedConfig reads. The whole file is replaced; no value is ever logged or returned (core/Flow/ConfigApply)
                'script' => '(built in) run/config/posv3.json | run/config/shops/<slug>.json', 'params' => ConfigApply::params(), 'per_shop' => true, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => ConfigApply::run($c, $home),
            ],
            'posv3.iam.retire' => [
                // owner, 2026-11-23: the retirement moves to Flow (core/Flow/IamRetire): modes retire | back | new-key, confirm = the slug.
                // Never the demo. The tool's functions run in-process, each step safe to run again; the per-shop lock is one run per shop
                'script' => 'tools/iam-retire.php (its functions, in-process)', 'params' => IamRetire::params(), 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => IamRetire::run($c, $home),
            ],
            'flow.selftest' => [
                'script' => '(built in)', 'params' => ['msg' => ['pattern' => '^[\x20-\x7e]{0,200}$', 'required' => false]], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static function (Context $c): array {
                    $c->log('selftest start');
                    $c->checkpoint('selftest:1');
                    $c->log('previous checkpoint: ' . ($c->previousCheckpoint() === '' ? '(none)' : $c->previousCheckpoint()));
                    $c->output('echo', $c->params()['msg'] ?? '');
                    $c->log('selftest done');

                    return ['ok' => true];
                },
            ],
            // Phase 2's Hostinger check (owner, 2026-11-16: "Merge #362 for the test"): how long a request may stay open,
            // whether PHP keeps going after the line drops, and what the host offers (curl, proc_open, the CLI php)
            'flow.probe' => [
                'script' => '(built in: holds the request open, a log line and a heartbeat every few seconds)',
                'params' => [
                    'tag' => ['pattern' => '^[a-z0-9-]{1,32}$', 'required' => true],
                    'seconds' => ['pattern' => '^[0-9]{1,3}$', 'required' => true],
                    'every' => ['pattern' => '^[0-9]{1,2}$', 'required' => false],
                ],
                'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::probe($c, $home),
            ],
            'flow.probe-report' => [
                'script' => '(built in: what a probe recorded, and the host\'s PHP)',
                'params' => ['tag' => ['pattern' => '^[a-z0-9-]{1,32}$', 'required' => true]],
                'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::probeReport($c, $home, $config),
            ],
        ];
        foreach (self::ROLES as $name => $role) {
            $entries[$name]['role'] = $role;
        }
        // the old names, for the callers (Flow's pipelines, schedules) that still use them: the same entry, marked deprecated
        foreach (self::ALIASES as $old => $new) {
            $entries[$old] = ['deprecated' => 'use ' . $new, 'canonical' => $new] + $entries[$new];
        }
        // posv3.admin-tools ran both halves of the admin cron in one job; it still does, under the cron's lock file
        $entries['posv3.admin-tools'] = [
            'deprecated' => 'use posv3.shop.apply-settings and posv3.admin.backup-list',
            'role' => 'both admin refreshes in one job: every shop\'s settings and every shop\'s backup list',
            'script' => $entries['posv3.shop.apply-settings']['script'] . '; ' . $entries['posv3.admin.backup-list']['script'],
            'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => ['admin-tools.lock'],
            'run' => static fn (Context $c): array => self::commands($c, [
                $script('canary', 'tools/shop-config.php', ['--all', '--stale', '3600']),
                $script('canary', 'tools/backups.php', ['--all', '--stale', '3600']),
            ]),
        ];
        foreach ($config?->handlers ?? [] as $name => $override) {
            if (($override['enabled'] ?? true) === false) {
                unset($entries[$name]);
                // switching a job off switches its old name off too
                foreach (array_keys(self::ALIASES, $name, true) as $old) {
                    unset($entries[$old]);
                }
            }
        }

        return $entries;
    }

    /**
     * Holds the request open for `seconds`, a log line and a heartbeat every `every` seconds (default 10), and records
     * its progress in run/flow-probe/<tag>.json after every tick, so a cut line can be told apart from a killed PHP.
     * @return array{ok: bool}
     */
    public static function probe(Context $c, string $home, ?callable $sleep = null): array
    {
        $p = $c->params();
        $seconds = min(900, max(1, (int) $p['seconds']));
        $every = min(60, max(1, (int) ($p['every'] ?? 10)));
        $sleep ??= static function (int $s): void {
            sleep($s);
        };
        $dir = $home . '/run/flow-probe';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . '/' . $p['tag'] . '.json';
        $start = microtime(true);
        $ticks = 0;
        $abortedAt = null;
        $record = static function (bool $done) use ($file, $start, &$ticks, &$abortedAt, $seconds): void {
            @file_put_contents($file, json_encode([
                'seconds' => $seconds,
                'started' => gmdate('c', (int) $start),
                'elapsed' => round(microtime(true) - $start, 1),
                'ticks' => $ticks,
                'aborted_at' => $abortedAt,
                'done' => $done,
            ]), LOCK_EX);
        };
        $record(false);
        while (($elapsed = microtime(true) - $start) < $seconds) {
            $sleep(max(1, min($every, (int) ceil($seconds - $elapsed))));
            $ticks++;
            $c->log(sprintf('tick %d at %.1f s', $ticks, microtime(true) - $start));
            $c->heartbeat();
            if ($abortedAt === null && connection_aborted() === 1) {
                $abortedAt = round(microtime(true) - $start, 1);
            }
            $record(false);
        }
        $record(true);
        $c->output('elapsed', (string) round(microtime(true) - $start, 1));
        $c->output('ticks', (string) $ticks);
        $c->output('aborted_at', $abortedAt === null ? '' : (string) $abortedAt);

        return ['ok' => true];
    }

    /**
     * What a probe recorded, and what this host's PHP offers to Flow's jobs.
     * @return array{ok: bool, error?: string, no_retry?: bool}
     */
    public static function probeReport(Context $c, string $home, ?Config $config): array
    {
        $file = $home . '/run/flow-probe/' . $c->params()['tag'] . '.json';
        $rec = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        foreach (is_array($rec) ? $rec : [] as $k => $v) {
            $c->output('probe_' . $k, is_bool($v) ? ($v ? '1' : '0') : (string) $v);
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $c->output('php_version', PHP_VERSION);
        $c->output('sapi', PHP_SAPI);
        $c->output('php_binary', PHP_BINARY);
        $c->output('cli_php', self::php($config));
        $c->output('curl', function_exists('curl_init') ? '1' : '0');
        $c->output('setsid', Detached::setsid() ?? '');
        $c->output('posix_setsid', function_exists('posix_setsid') && !in_array('posix_setsid', $disabled, true) ? '1' : '0');
        $c->output('proc_open', function_exists('proc_open') && !in_array('proc_open', $disabled, true) ? '1' : '0');
        $c->output('max_execution_time', (string) ini_get('max_execution_time'));
        $c->output('output_buffering', (string) ini_get('output_buffering'));
        $c->output('zlib_output_compression', (string) ini_get('zlib.output_compression'));
        $c->output('remote_addr', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $c->output('forwarded_for', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        $c->output('server_software', (string) ($_SERVER['SERVER_SOFTWARE'] ?? ''));
        $r = self::commands($c, [['argv' => [self::php($config), '-r', 'echo PHP_VERSION, " ", PHP_SAPI;'], 'cwd' => $home, 'env' => []]]);
        $c->output('cli_php_runs', $r['ok'] ? '1' : '0');

        return ['ok' => true];
    }

    /**
     * The CLI binary: flow.json's "php", else this PHP when it is the CLI (a web request is often lsphp or php-cgi,
     * which cannot run a script the way the cron's php does), else a php next to it, else the host's alt-php 8.5
     */
    public static function php(?Config $config = null): string
    {
        if ($config !== null && $config->php !== '') {
            return $config->php;
        }
        if (preg_match('/^php[0-9.]*$/', basename(PHP_BINARY)) === 1) {
            return PHP_BINARY;
        }
        foreach ([dirname(PHP_BINARY) . '/php', PHP_BINDIR . '/php', '/opt/alt/php85/usr/bin/php'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return PHP_BINARY;
    }

    /**
     * Runs each command in turn (proc_open, argv array, no shell), every stdout/stderr line a log line; the exit code is passed through.
     * @param list<array{argv: list<string>, cwd?: string, env?: array<string, string>}> $commands
     * @param callable(): int $now seconds
     * @return array{ok: bool, error?: string, no_retry?: bool}
     */
    public static function commands(Context $c, array $commands, ?callable $now = null): array
    {
        $now ??= 'time';
        $first = 0;
        foreach ($commands as $cmd) {
            $file = $cmd['argv'][1] ?? '';
            if (str_contains($cmd['argv'][0], '/') && !is_file($cmd['argv'][0])) {
                return ['ok' => false, 'error' => 'no program: ' . $cmd['argv'][0], 'no_retry' => true];
            }
            if ($file !== '' && $file[0] === '/' && !is_file($file)) {
                return ['ok' => false, 'error' => 'no script: ' . $file, 'no_retry' => true];
            }
            $c->log('$ ' . implode(' ', array_map(static fn (string $a): string => basename($a) === $a ? $a : '…/' . basename($a), $cmd['argv'])));
            $code = self::spawn($c, $cmd, $now);
            $c->output('exit', $code);
            if ($code !== 0 && $first === 0) {
                $first = $code;
            }
        }
        $c->output('exit', $first);

        return $first === 0 ? ['ok' => true] : ['ok' => false, 'error' => 'exit code ' . $first];
    }

    /** @param array{argv: list<string>, cwd?: string, env?: array<string, string>} $cmd */
    private static function spawn(Context $c, array $cmd, callable $now): int
    {
        $env = null;
        if (isset($cmd['env'])) {
            $env = $cmd['env'] + (array) getenv();
        }
        $proc = @proc_open($cmd['argv'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cmd['cwd'] ?? null, $env);
        if (!is_resource($proc)) {
            $c->log('could not start ' . $cmd['argv'][0]);

            return 127;
        }
        foreach ([1, 2] as $i) {
            stream_set_blocking($pipes[$i], false);
        }
        $buffer = [1 => '', 2 => ''];
        $quiet = $now();
        $killed = false;
        $exit = null;
        while (true) {
            $read = array_filter($pipes, 'is_resource');
            $open = $read !== [];
            if ($open) {
                $write = $except = null;
                @stream_select($read, $write, $except, 1);
                foreach ($read as $i => $pipe) {
                    $chunk = (string) fread($pipe, 8192);
                    if ($chunk === '' && feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$i]);
                        if ($buffer[$i] !== '') {
                            $c->log(($i === 2 ? 'stderr: ' : '') . $buffer[$i]);
                            $buffer[$i] = '';
                        }
                        continue;
                    }
                    $buffer[$i] .= $chunk;
                    while (($nl = strpos($buffer[$i], "\n")) !== false) {
                        $line = rtrim(substr($buffer[$i], 0, $nl), "\r");
                        $buffer[$i] = substr($buffer[$i], $nl + 1);
                        $c->log(($i === 2 ? 'stderr: ' : '') . $line);
                        $quiet = $now();
                    }
                }
            } else {
                usleep(100000);
            }
            $status = proc_get_status($proc);
            if (!$status['running'] && $exit === null) {
                // the exit code is only given the first time the status says it has ended
                $exit = (int) $status['exitcode'];
            }
            if ($exit !== null && !$open) {
                break;
            }
            if ($now() - $quiet >= 10) {
                $c->heartbeat();
                $quiet = $now();
            }
            if (!$killed && $now() >= $c->deadline() - 2) {
                $killed = true;
                $c->log('the deadline came: stopping the script');
                proc_terminate($proc);
            }
        }
        $code = proc_close($proc);

        return $killed ? 124 : ($exit !== null && $exit >= 0 ? $exit : $code);
    }
}
