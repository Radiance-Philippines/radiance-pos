<?php
namespace Radiance\Flow;

/**
 * Detached jobs (#405): a handler with "detached": true runs a CLI tool that must never be cut at the request's deadline
 * (the Radiance ID sender: a step back halfway). The tool is started by tools/flow-detached.php (the wrapper) in its own
 * session, so it is never in the web request's process group and outlives it. Files, all in <home>/run/flow-detached/:
 *   <job>.spec      the wrapper's orders (argv, cwd, env, Flow's url, the app token, the lease); 0600; the wrapper deletes it as it starts
 *   <job>.log       the tool's stdout and stderr, appended by the tool itself (the wrapper never kills it)
 *   <job>.exit      the exit code, written after the tool ended (atomic rename)
 *   <job>.reported  the claim (fopen 'x'): whoever creates it reports the job, once
 *   <job>.closed    the request ended without a result (it will not claim); the wrapper, when it is done, may claim at once
 * While the request is open it streams the .log as log lines. When the tool ends first it claims and answers with the normal
 * result line. Otherwise the stream ends WITHOUT a result (Flow keeps the lease until the job's deadline) and the wrapper,
 * when the tool is done, claims and sends Work/Complete (jobId, lease, ok = exit 0, outputs {exit}) with the app token. A
 * fenced answer is logged to the .log and dropped; a network failure is retried a few times, then given up.
 */
final class Detached
{
    public const DIR = 'run/flow-detached';
    /** the request stops following this many seconds before the attempt's deadline */
    public const MARGIN = 5;
    /** files older than this are removed (days) */
    public const KEEP_DAYS = 7;
    /** after the tool ended, the wrapper waits this long (seconds) for a request that is still open to take the result, before claiming */
    public const GRACE = 10;
    /** seconds to wait between the tries of the late Work/Complete (so four tries) */
    public const BACKOFF = [2, 5, 10];

    /** the line iam-send prints (stdout, exit 0) when run/iam-send.lock is held and it leaves the work to the holder */
    public const LOCK_MARKER = 'iam-send: another run is sending';
    /** exit code of the tool that means "a shop needs a person to look": a retry will not change it */
    public const EXIT_LOOK = 1;
    public const LOOK_ERROR = 'a shop needs a person to look (exit 1)';
    public const SUMMARY_MAX = 200;

    public static function dir(string $home): string
    {
        return rtrim($home, '/') . '/' . self::DIR;
    }

    /** A job id that is safe to use in a file name, or null */
    public static function safeId(string $id): ?string
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $id) === 1 ? $id : null;
    }

    /** An app token that is real: not empty, not a template, not a stub */
    public static function realToken(string $token): bool
    {
        $t = trim($token);

        return strlen($t) >= 16 && preg_match('/^(<.*>|\{.*\}|(change|replace|put|your|paste|todo|placeholder|example|token|secret|xxx).*)$/i', $t) !== 1;
    }

    /** The setsid binary of this host, or null */
    public static function setsid(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $f) {
            if (is_file($f) && is_executable($f)) {
                return $f;
            }
        }

        return null;
    }

    /** nohup, when there is no setsid */
    private static function nohup(): ?string
    {
        foreach (['/usr/bin/nohup', '/bin/nohup'] as $f) {
            if (is_file($f) && is_executable($f)) {
                return $f;
            }
        }

        return null;
    }

    /** Removes what is older than KEEP_DAYS from the folder (best effort) */
    public static function clean(string $dir, int $now): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && $now - (int) @filemtime($f) > self::KEEP_DAYS * 86400) {
                @unlink($f);
            }
        }
    }

    /** The exclusive-create claim: true for the one caller that creates it */
    public static function claim(string $dir, string $id): bool
    {
        $fh = @fopen($dir . '/' . $id . '.reported', 'x');
        if ($fh === false) {
            return false;
        }
        fclose($fh);

        return true;
    }

    /** Writes the current lease where the wrapper reads it at report time (0600, atomic rename) */
    public static function writeLease(string $dir, string $id, string $lease): bool
    {
        $tmp = $dir . '/' . $id . '.lease.tmp';
        $umask = umask(0077);
        $ok = @file_put_contents($tmp, $lease) !== false;
        umask($umask);
        if ($ok) {
            @chmod($tmp, 0600);
            $ok = @rename($tmp, $dir . '/' . $id . '.lease');
        }

        return $ok;
    }

    /**
     * The outputs of a finished job read from its log: summary = the tool's last non-empty line (not the wrapper's own
     * notes), at most SUMMARY_MAX chars; skipped=lock when the tool left because the lock was held.
     * @return array<string, string>
     */
    public static function logOutputs(string $log): array
    {
        $fh = is_file($log) ? @fopen($log, 'r') : false;
        if ($fh === false) {
            return [];
        }
        $size = (int) @filesize($log);
        fseek($fh, max(0, $size - 65536));
        $tail = (string) stream_get_contents($fh);
        fclose($fh);
        $out = [];
        $last = '';
        $lock = false;
        foreach (preg_split('/\r?\n/', $tail) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'flow-detached: ')) {
                continue;
            }
            $last = $line;
            if (str_starts_with($line, self::LOCK_MARKER)) {
                $lock = true;
            }
        }
        if ($last !== '') {
            $out['summary'] = function_exists('mb_substr') ? mb_substr($last, 0, self::SUMMARY_MAX) : substr($last, 0, self::SUMMARY_MAX);
        }
        if ($lock) {
            $out['skipped'] = 'lock';
        }

        return $out;
    }

    /**
     * The normal result of a finished job: outputs on the context, then ok / error / no_retry by the exit code
     * @return array{ok: bool, error?: string, no_retry?: bool}
     */
    private static function finish(Context $c, string $log, int $code): array
    {
        $c->output('exit', $code);
        foreach (self::logOutputs($log) as $k => $v) {
            $c->output($k, $v);
        }
        if ($code === 0) {
            return ['ok' => true];
        }

        return $code === self::EXIT_LOOK ? ['ok' => false, 'error' => self::LOOK_ERROR, 'no_retry' => true] : ['ok' => false, 'error' => 'exit code ' . $code];
    }

    /**
     * Starts the tool detached and follows it while the request lasts.
     * @param array{argv: list<string>, cwd?: string, env?: array<string, string>} $cmd the tool
     * @param string $php the CLI php that runs the wrapper
     * @param string $wrapper tools/flow-detached.php
     * @param callable(): int|null $now seconds
     * @param callable(float): void|null $sleep seconds
     * @return array{ok: bool, error?: string, no_retry?: bool, detached?: bool}
     */
    public static function run(Context $c, string $home, ?Config $config, array $cmd, string $php, string $wrapper, ?callable $now = null, ?callable $sleep = null): array
    {
        $now ??= 'time';
        $sleep ??= static function (float $s): void {
            usleep((int) ($s * 1000000));
        };
        if ($config === null || !self::realToken($config->token)) {
            return ['ok' => false, 'error' => 'detached jobs need the posv3 app token in run/flow.json', 'no_retry' => true];
        }
        $id = self::safeId($c->jobId());
        if ($id === null || $c->lease() === '') {
            return ['ok' => false, 'error' => 'a detached job needs the job id and the lease', 'no_retry' => true];
        }
        if (!is_file($wrapper) || ($php !== '' && str_contains($php, '/') && !is_file($php))) {
            return ['ok' => false, 'error' => 'no program or wrapper for the detached job', 'no_retry' => true];
        }
        $dir = self::dir($home);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'no folder for detached jobs'];
        }
        self::clean($dir, $now());
        $f = static fn (string $ext): string => $dir . '/' . $id . '.' . $ext;
        if (is_file($f('exit'))) {
            // a re-delivered job that already ended: take the claim (the wrapper then sends nothing) and answer with its result
            self::claim($dir, $id);
            $c->log('adopting a re-delivered job that already ended');

            return self::finish($c, $f('log'), (int) trim((string) @file_get_contents($f('exit'))));
        }
        if (file_exists($f('reported'))) {
            return ['ok' => false, 'error' => 'this job was started before', 'no_retry' => true];
        }
        if (file_exists($f('spec')) || file_exists($f('log'))) {
            // a re-delivered job still running: this request has the new lease; the wrapper reads it when it reports
            if (!self::writeLease($dir, $id, $c->lease())) {
                return ['ok' => false, 'error' => 'could not store the new lease of the job'];
            }
            @unlink($f('closed'));
            $c->log('adopting a re-delivered job that is still running');

            return self::follow($c, $dir, $id, $now, $sleep);
        }
        $spec = json_encode([
            'job_id' => $id, 'lease' => $c->lease(), 'url' => $config->url, 'home' => rtrim($home, '/'), 'dir' => $dir,
            'argv' => $cmd['argv'], 'cwd' => $cmd['cwd'] ?? null, 'env' => $cmd['env'] ?? [], 'backoff' => self::BACKOFF, 'grace' => self::GRACE,
        ], JSON_UNESCAPED_SLASHES);
        $specFile = $dir . '/' . $id . '.spec';
        $umask = umask(0077);
        $fh = @fopen($specFile, 'x');
        umask($umask);
        if ($fh === false) {
            return ['ok' => false, 'error' => 'could not write the job file'];
        }
        fwrite($fh, (string) $spec);
        fclose($fh);

        $c->log('$ (detached) ' . implode(' ', array_map(static fn (string $a): string => basename($a) === $a ? $a : '…/' . basename($a), $cmd['argv'])));
        if (!self::launch([$php, $wrapper, $specFile])) {
            @unlink($specFile);

            return ['ok' => false, 'error' => 'could not start the detached job'];
        }

        return self::follow($c, $dir, $id, $now, $sleep);
    }

    /**
     * Starts argv in its own session, without waiting for it. A shell that backgrounds it returns at once (a proc_open
     * resource is waited for when it is freed, so a child that stays would hold the request); setsid when the host has it,
     * else nohup, and the wrapper calls posix_setsid() itself when it is not a session leader. stdin, stdout and stderr
     * are /dev/null.
     * @param list<string> $argv
     */
    public static function launch(array $argv): bool
    {
        $lead = [];
        if (($s = self::setsid()) !== null) {
            $lead = [$s];
        } elseif (($n = self::nohup()) !== null) {
            $lead = [$n];
        }
        $sh = is_executable('/bin/sh') ? '/bin/sh' : '/usr/bin/sh';
        $proc = @proc_open([$sh, '-c', '"$@" </dev/null >/dev/null 2>&1 &', 'flow-detached', ...$lead, ...$argv],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }

        return proc_close($proc) === 0;
    }

    /** @return array{ok: bool, error?: string, no_retry?: bool, detached?: bool} */
    private static function follow(Context $c, string $dir, string $id, callable $now, callable $sleep): array
    {
        $log = $dir . '/' . $id . '.log';
        $exitFile = $dir . '/' . $id . '.exit';
        $offset = 0;
        $partial = '';
        $quiet = $now();
        $started = $now();
        $drain = static function (bool $last) use ($log, &$offset, &$partial, $c): void {
            $fh = is_file($log) ? @fopen($log, 'r') : false;
            if ($fh === false) {
                return;
            }
            fseek($fh, $offset);
            $data = (string) stream_get_contents($fh);
            fclose($fh);
            $offset += strlen($data);
            $partial .= $data;
            while (($nl = strpos($partial, "\n")) !== false) {
                $c->log(rtrim(substr($partial, 0, $nl), "\r"));
                $partial = substr($partial, $nl + 1);
            }
            if ($last && $partial !== '') {
                $c->log($partial);
                $partial = '';
            }
        };
        while (true) {
            $before = $offset;
            $drain(false);
            if ($offset !== $before) {
                $quiet = $now();
            }
            if (is_file($exitFile)) {
                $drain(true);
                if (!self::claim($dir, $id)) {
                    // the wrapper took the claim first: it reports (Flow will have it before this stream closes or just after)
                    $c->log('the detached job ended; reported by the reporter');
                    @touch($dir . '/' . $id . '.closed');

                    return ['ok' => true, 'detached' => true];
                }
                return self::finish($c, $log, (int) trim((string) @file_get_contents($exitFile)));
            }
            if (!is_file($log) && $now() - $started >= 15) {
                // the wrapper never started: nobody will report; take the claim so a late start does nothing, and fail
                if (self::claim($dir, $id)) {
                    $note = 'the request claimed the job at 15 s: the wrapper had not started, nobody else will report it';
                    @file_put_contents($log, 'flow-detached: ' . $note . "\n", FILE_APPEND);
                    $c->log($note);

                    return ['ok' => false, 'error' => 'the detached wrapper did not start'];
                }
            }
            if ($now() >= $c->deadline() - self::MARGIN) {
                $c->log('continuing detached, will report when done');
                @touch($dir . '/' . $id . '.closed');

                return ['ok' => true, 'detached' => true];
            }
            if ($now() - $quiet >= 10) {
                $c->heartbeat();
                $quiet = $now();
            }
            $sleep(0.2);
        }
    }

    /**
     * The wrapper's work (tools/flow-detached.php <spec file>): runs the tool to its end, never killing it, then reports
     * when it wins the claim. Returns the tool's exit code.
     * @param callable(float): void|null $sleep
     */
    public static function wrap(string $specFile, ?Client $client = null, ?callable $sleep = null): int
    {
        $spec = json_decode((string) @file_get_contents($specFile), true);
        @unlink($specFile);
        if (!is_array($spec) || !is_array($spec['argv'] ?? null) || ($id = self::safeId((string) ($spec['job_id'] ?? ''))) === null) {
            return 2;
        }
        $sleep ??= static function (float $s): void {
            usleep((int) ($s * 1000000));
        };
        $dir = (string) $spec['dir'];
        $log = $dir . '/' . $id . '.log';
        @touch($log);
        @chmod($log, 0600);
        if (file_exists($dir . '/' . $id . '.reported')) {
            // the request gave up on us before we started: do not start work nobody can report
            return 3;
        }
        // own session: never in the web request's process group (the launcher's setsid does it; this is for a host without it)
        if (function_exists('posix_setsid') && function_exists('posix_getsid') && posix_getsid(0) !== getmypid()) {
            @posix_setsid();
        }
        if (function_exists('pcntl_signal')) {
            @pcntl_signal(SIGHUP, SIG_IGN);
        }
        $env = array_map('strval', is_array($spec['env'] ?? null) ? $spec['env'] : []) + (array) getenv();
        $proc = @proc_open($spec['argv'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes,
            is_string($spec['cwd'] ?? null) ? $spec['cwd'] : null, $env);
        if (!is_resource($proc)) {
            @file_put_contents($log, "could not start " . ($spec['argv'][0] ?? '?') . "\n", FILE_APPEND);
            $code = 127;
        } else {
            $code = null;
            while (true) {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    $code = (int) $st['exitcode'];
                    if ($code < 0) {
                        $code = $st['signaled'] ? 128 + (int) $st['termsig'] : 1;
                    }
                    break;
                }
                $sleep(0.2);
            }
            proc_close($proc);
        }
        $tmp = $dir . '/' . $id . '.exit.tmp';
        file_put_contents($tmp, (string) $code);
        rename($tmp, $dir . '/' . $id . '.exit');

        // a request that is still open takes the result itself (it polls every 0.2 s); one that ended, or never was, does not
        $until = microtime(true) + (float) ($spec['grace'] ?? self::GRACE);
        while (!file_exists($dir . '/' . $id . '.closed') && !file_exists($dir . '/' . $id . '.reported') && microtime(true) < $until) {
            $sleep(0.1);
        }
        if (self::claim($dir, $id)) {
            self::report($spec, $id, $code, $log, $client, $sleep);
        }

        return $code;
    }

    /** @param array<string, mixed> $spec */
    private static function report(array $spec, string $id, int $code, string $log, ?Client $client, callable $sleep): void
    {
        $note = static function (string $text) use ($log): void {
            @file_put_contents($log, 'flow-detached: ' . $text . "\n", FILE_APPEND);
        };
        if ($client === null) {
            // the token is read here, from run/flow.json, when the job is reported: one copy of the secret, a rotation is picked up
            $config = Config::load((string) ($spec['home'] ?? ''));
            if ($config === null || !self::realToken($config->token)) {
                $note('late complete given up (no app token in run/flow.json)');

                return;
            }
            $client = $config->client();
        }
        // an adopting request may have stored a newer lease: the late result belongs to the newest attempt
        $lease = (string) $spec['lease'];
        $leaseFile = (string) ($spec['dir'] ?? '') . '/' . $id . '.lease';
        $newer = is_file($leaseFile) ? trim((string) @file_get_contents($leaseFile)) : '';
        if ($newer !== '') {
            $lease = $newer;
        }
        $outputs = ['exit' => (string) $code] + self::logOutputs($log);
        $look = $code === self::EXIT_LOOK;
        $backoff = array_values(array_map('floatval', is_array($spec['backoff'] ?? null) ? $spec['backoff'] : self::BACKOFF));
        $tries = count($backoff) + 1;
        for ($i = 0; $i < $tries; $i++) {
            try {
                $answer = $client->complete($id, $lease, $code === 0, $outputs, $code === 0 ? '' : ($look ? self::LOOK_ERROR : 'exit code ' . $code), $look);
                $note(($answer['accepted'] ?? false) ? 'late complete accepted' : 'late complete dropped (' . (string) ($answer['reason'] ?? 'not accepted') . ')');

                return;
            } catch (FlowException $e) {
                $note('late complete failed (' . $e->getMessage() . ')');
                // a refusal that will not change (bad token, unknown job) is not retried
                if ($e->httpStatus >= 400 && $e->httpStatus < 500 && !in_array($e->httpStatus, [408, 425, 429], true)) {
                    return;
                }
            }
            if ($i < $tries - 1) {
                $sleep($backoff[$i]);
            }
        }
        $note('late complete given up');
    }
}
