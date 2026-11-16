<?php
namespace Radiance\Flow;

/**
 * The allow-list of jobs Flow may run here (the only names /_flow/run runs; anything else is 404). Each entry:
 *   params    declared parameters: name => ['pattern' => regex, 'required' => bool]; an undeclared one is refused (422)
 *   per_shop  the job is one shop's (param "shop"); its lock is run/locks/flow-<name>-<shop>.lock
 *   heavy     Flow runs these one at a time (the dispatcher sets JobSpec.heavy; listed here for the admin and the tests)
 *   locks     more lock files under run/ taken as well (a cron script's own lock, so Flow and the cron never overlap)
 *   script    what it runs, for the admin's list
 *   run       callable(Context): array{ok: bool, error?: string, no_retry?: bool}
 *
 * The script entries run today's CLI scripts, the very ones the Hostinger crons run (deploy/*.sh), with proc_open and an
 * argv array (never a shell string), streaming stdout and stderr as log lines and passing the exit code through.
 * Nothing is switched over: the crons stay until the owner moves them.
 */
final class Handlers
{
    public const SHOP = '^[a-z0-9_-]{1,64}$';

    /** @return array<string, array<string, mixed>> */
    public static function all(string $home, ?Config $config = null): array
    {
        $home = rtrim($home, '/');
        $line = static fn (string $line, string $file): string => $home . '/core/' . $line . '/' . $file;
        $php = static fn (): string => self::php($config);
        $tenant = static fn (string $shop): string => $home . '/tenants/' . $shop;
        $shopParam = ['shop' => ['pattern' => self::SHOP, 'required' => true]];
        $env = ['RPOS_HOME' => $home];

        $script = static fn (string $line_, string $file, array $args, ?string $cwd = null): array => ['argv' => [$php(), $line($line_, $file), ...$args], 'cwd' => $cwd ?? dirname($line($line_, $file), 2), 'env' => ['RPOS_HOME' => $home]];
        $shopExists = static fn (Context $c): bool => is_file($tenant($c->shop()) . '/pos.sqlite');

        $entries = [
            'posv3.live-forward' => [
                'script' => 'tools/live-forward.php', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                // keeps its own run/live-forward.lock; exit 2 = the previous run still holds it
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/live-forward.php', ['--seconds', '55'])]),
            ],
            'posv3.new-shop' => [
                'script' => 'tools/new-shop.php --queue', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/new-shop.php', ['--queue'])]),
            ],
            'posv3.shops' => [
                'script' => 'tools/shops.php', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/shops.php', [])]),
            ],
            'posv3.shop-views' => [
                'script' => 'tools/shop-views.php --all --stale 3600', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('current', 'tools/shop-views.php', ['--all', '--stale', '3600'])]),
            ],
            'posv3.admin-tools' => [
                // deploy/admin-tools-cron.sh, on the demo line (core/canary), one run at a time under its own lock
                'script' => 'tools/shop-config.php --all --stale 3600; tools/backups.php --all --stale 3600', 'params' => [], 'per_shop' => false, 'heavy' => false,
                'locks' => ['admin-tools.lock'],
                'run' => static fn (Context $c): array => self::commands($c, [
                    $script('canary', 'tools/shop-config.php', ['--all', '--stale', '3600']),
                    $script('canary', 'tools/backups.php', ['--all', '--stale', '3600']),
                ]),
            ],
            'posv3.snapshot' => [
                // deploy/snapshot-all.sh, one shop per job
                'script' => 'tools/snapshot.php <tenant> --keep 14', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [$script('current', 'tools/snapshot.php', [$tenant($c->shop()), '--keep', '14'])])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.live-prune' => [
                'script' => 'tools/live-prune.php <tenant>/pos.sqlite', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [$script('current', 'tools/live-prune.php', [$tenant($c->shop()) . '/pos.sqlite'])])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.rollup' => [
                // deploy/rollup-all.sh: the Rust rpos-report binary, nice 19 as the cron's
                'script' => 'bin/rpos-report rollup --db <tenant>/pos.sqlite --pause-ms 20', 'params' => $shopParam, 'per_shop' => true, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => $shopExists($c)
                    ? self::commands($c, [['argv' => ['nice', '-n', '19', $line('current', 'bin/rpos-report'), 'rollup', '--db', $tenant($c->shop()) . '/pos.sqlite', '--pause-ms', '20'], 'cwd' => $home, 'env' => $env]])
                    : ['ok' => false, 'error' => 'no such shop: ' . $c->shop(), 'no_retry' => true],
            ],
            'posv3.demo-seed' => [
                // deploy/demo-seed-cron.sh: the demo shop back to its seeded self (the tool refuses any other shop)
                'script' => 'tools/seed-demo.php --reset --shop demo --yes', 'params' => [], 'per_shop' => false, 'heavy' => true, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('canary', 'tools/seed-demo.php', ['--reset', '--shop', 'demo', '--yes'], $home . '/core/canary')]),
            ],
            'posv3.compare' => [
                // the Radiance ID sender (and the compares the sign-in could not send), on the demo line; keeps run/iam-send.lock
                'script' => 'tools/iam-send.php', 'params' => [], 'per_shop' => false, 'heavy' => false, 'locks' => [],
                'run' => static fn (Context $c): array => self::commands($c, [$script('canary', 'tools/iam-send.php', [])]),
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
        ];
        foreach ($config?->handlers ?? [] as $name => $override) {
            if (isset($entries[$name]) && ($override['enabled'] ?? true) === false) {
                unset($entries[$name]);
            }
        }

        return $entries;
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
