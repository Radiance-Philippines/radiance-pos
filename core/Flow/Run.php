<?php
namespace Radiance\Flow;

/**
 * POST /_flow/run: Radiance Flow's signed call to this host (radiance-flow docs/PROTOCOL.md §2; owner's ruling "the
 * store VPS calls a signed HTTPS URL"; there is no agent on Hostinger, the job runs inside this web request).
 *
 * prepare() is every check before anything runs, in the protocol's order, answering with the status Flow acts on:
 *   405 not a POST  ·  403 the address is not a store-vps one  ·  401 no time, a skew over 120 s, or a bad signature
 *   403 a lease used before  ·  400 not an Assignment  ·  404 a name that is not on the allow-list (core/Flow/Handlers)
 *   422 a parameter the handler does not declare or that fails its pattern  ·  409 the job's (or its shop's) lock is held.
 * 400/401/403/404/422 fail the job for good; 409 is retried after the backoff.
 * execute() streams NDJSON (log, checkpoint, output, heartbeat lines, then the result), one flushed line at a time.
 * A dropped connection never stops the handler (ignore_user_abort); when it ends with the line gone, the answer goes to
 * Work/Complete with the lease (the late answer); "accepted": false (fenced) is logged and dropped.
 */
final class Run
{
    public const PATH = '/_flow/run';

    /**
     * The paths a call may be signed for. The installed copy is a folder (public_html/_flow/run/index.php), and the web
     * server redirects "/_flow/run" to "/_flow/run/", a redirect that would turn Flow's POST into a GET; so on Hostinger
     * Flow calls "/_flow/run/" itself and signs that path (the runner's URL carries it).
     */
    public const PATHS = ['/_flow/run', '/_flow/run/'];
    public const SKEW = 120;

    /** @var callable(): int */
    private $clock;
    /** @var callable(string, string): void */
    private $log;

    /**
     * @param string $home the account home (<home>/run holds flow.json, flow-leases.json, locks/)
     * @param array<string, array<string, mixed>>|null $handlers the allow-list (default Handlers::all)
     * @param callable|null $clock seconds, for the tests
     */
    public function __construct(private readonly Config $config, private readonly string $home, private readonly ?array $handlers = null, ?callable $clock = null, private readonly ?Client $client = null, ?callable $log = null)
    {
        $this->clock = $clock ?? 'time';
        $this->log = $log ?? static function (string $what, string $detail): void {
            error_log('radiance-pos flow: ' . $what . ' ' . $detail);
        };
    }

    /** The signature header's value for a call (what Flow computes; the tests and the integration script sign with it) */
    public static function sign(string $secret, string $time, string $raw, string $path = self::PATH): string
    {
        return 'sha256=' . hash_hmac('sha256', "POST\n" . $path . "\n" . $time . "\n" . hash('sha256', $raw), $secret);
    }

    /**
     * @param array<string, string> $headers lower-case names
     * @return array{status: int, error?: string, lease?: string, job_id?: string, name?: string, shop?: string, params?: array<string, string>, payload?: string, checkpoint?: string, deadline?: int, entry?: array<string, mixed>, locks?: list<resource>}
     */
    public function prepare(string $method, string $ip, array $headers, string $raw, string $path = self::PATH): array
    {
        if (!in_array($path, self::PATHS, true)) {
            return ['status' => 404, 'error' => 'not here'];
        }
        if ($method !== 'POST') {
            return ['status' => 405, 'error' => 'POST only'];
        }
        if (!$this->config->allows($ip)) {
            return ['status' => 403, 'error' => 'not a store address'];
        }
        $time = $headers['x-flow-time'] ?? '';
        if (preg_match('/^[0-9]{1,12}$/', $time) !== 1 || abs(($this->clock)() - (int) $time) > self::SKEW) {
            return ['status' => 401, 'error' => 'bad time'];
        }
        if (!hash_equals(self::sign($this->config->runner_secret, $time, $raw, $path), $headers['x-flow-signature'] ?? '')) {
            return ['status' => 401, 'error' => 'bad signature'];
        }
        $a = json_decode($raw, true);
        $job = is_array($a) && is_array($a['job'] ?? null) ? $a['job'] : null;
        $spec = $job !== null && is_array($job['spec'] ?? null) ? $job['spec'] : null;
        $lease = is_array($a) ? (string) ($a['lease'] ?? '') : '';
        if ($spec === null || $lease === '' || !is_string($spec['name'] ?? null)) {
            return ['status' => 400, 'error' => 'not an assignment'];
        }
        if (!is_dir($this->home . '/run/locks') && !@mkdir($this->home . '/run/locks', 0700, true) && !is_dir($this->home . '/run/locks')) {
            return ['status' => 500, 'error' => 'no run folder'];
        }
        if (!Leases::use($this->home . '/run/flow-leases.json', $lease, ($this->clock)(), 2 * self::SKEW + 60)) {
            return ['status' => 403, 'error' => 'lease used before'];
        }
        $name = $spec['name'];
        $entry = ($this->handlers ?? Handlers::all($this->home, $this->config))[$name] ?? null;
        if ($entry === null) {
            return ['status' => 404, 'error' => 'no such job'];
        }
        $params = [];
        foreach (is_array($spec['params'] ?? null) ? $spec['params'] : [] as $k => $v) {
            $params[(string) $k] = is_scalar($v) ? (string) $v : "\0";
        }
        foreach ($params as $k => $v) {
            $rule = $entry['params'][$k] ?? null;
            if ($rule === null || preg_match('/' . str_replace('/', '\/', $rule['pattern']) . '/D', $v) !== 1) {
                return ['status' => 422, 'error' => 'bad parameter ' . $k];
            }
        }
        foreach ($entry['params'] as $k => $rule) {
            if (($rule['required'] ?? false) && !isset($params[$k])) {
                return ['status' => 422, 'error' => 'missing parameter ' . $k];
            }
        }
        $shop = !empty($entry['per_shop']) ? ($params['shop'] ?? '') : '';
        // the lock's name only ever names a file in run/locks: whatever a job's pattern lets through, no "/" or ".." leaves it
        $lock_name = preg_replace('/[^A-Za-z0-9_.-]/', '_', 'flow-' . ($entry['canonical'] ?? $name) . ($shop !== '' ? '-' . $shop : '')) . '.lock';
        $files = [$this->home . '/run/locks/' . basename($lock_name)];
        foreach ($entry['locks'] ?? [] as $extra) {
            $files[] = $this->home . '/run/' . $extra;
        }
        $held = [];
        foreach ($files as $file) {
            $fh = @fopen($file, 'c');
            if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
                if ($fh !== false) {
                    fclose($fh);
                }
                foreach ($held as $h) {
                    flock($h, LOCK_UN);
                    fclose($h);
                }

                return ['status' => 409, 'error' => 'busy'];
            }
            $held[] = $fh;
        }
        $payload = base64_decode((string) ($spec['payload'] ?? ''), true);
        $checkpoint = base64_decode((string) ($job['checkpoint'] ?? ''), true);
        $deadline = (int) round(((int) ($a['deadline'] ?? 0)) / 1000);

        return ['status' => 200, 'lease' => $lease, 'job_id' => (string) ($job['id'] ?? ''), 'name' => $name, 'shop' => $shop, 'params' => $params,
            'payload' => $payload === false ? '' : $payload, 'checkpoint' => $checkpoint === false ? '' : $checkpoint,
            'deadline' => $deadline > 0 ? $deadline : ($this->clock)() + 300, 'entry' => $entry, 'locks' => $held];
    }

    /**
     * Runs the prepared job, writing NDJSON lines; releases its locks
     * @param array<string, mixed> $p what prepare() answered with status 200
     * @param callable(string): void $write one finished line (with its newline); the caller flushes
     * @param callable(): bool $aborted the connection is gone
     * @return array<string, mixed> the result line
     */
    public function execute(array $p, callable $write, callable $aborted): array
    {
        $emit = static function (array $line) use ($write): void {
            $write(json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        };
        $ctx = new Context($p['params'], $p['payload'], $p['checkpoint'], $p['deadline'], $emit, $p['shop'], $p['job_id'] ?? '', $p['lease'] ?? '');
        try {
            $r = ($p['entry']['run'])($ctx);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => 'handler failed: ' . $e->getMessage()];
        } finally {
            foreach ($p['locks'] as $h) {
                flock($h, LOCK_UN);
                fclose($h);
            }
        }
        if (!empty($r['detached'])) {
            // a detached job: the tool goes on in its own session and Detached reports it (once) when it is done; this
            // stream ends WITHOUT a result, so Flow keeps the lease until the job's deadline (PROTOCOL §2)
            return ['type' => 'detached'];
        }
        $ok = (bool) ($r['ok'] ?? false);
        $error = (string) ($r['error'] ?? '');
        $no_retry = (bool) ($r['no_retry'] ?? false);
        $result = ['type' => 'result', 'ok' => $ok, 'outputs' => (object) $ctx->outputs(), 'error' => $error === '' ? null : $error] + ($no_retry ? ['no_retry' => true] : []);
        $emit($result);
        if ($aborted()) {
            $this->late($p, $ok, $ctx->outputs(), $error, $no_retry);
        }

        return $result;
    }

    /** The connection dropped before the result: it goes to Work/Complete with the lease; a fenced answer is dropped */
    private function late(array $p, bool $ok, array $outputs, string $error, bool $no_retry): void
    {
        try {
            $answer = ($this->client ?? $this->config->client())->complete($p['job_id'], $p['lease'], $ok, $outputs, $error, $no_retry);
            ($this->log)('late complete', $p['job_id'] . (($answer['accepted'] ?? false) ? ' accepted' : ' dropped (' . (string) ($answer['reason'] ?? 'not accepted') . ')'));
        } catch (FlowException $e) {
            ($this->log)('late complete failed', $p['job_id'] . ' ' . $e->getMessage());
        }
    }

    /** The web entry: reads the request, answers it. Never starts a session or asks for a login. */
    public function serve(): void
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_') && is_string($v)) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        // REMOTE_ADDR, as the rest of this repo does (Login, Activity, Sync_auth); X-Forwarded-For is never trusted
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? self::PATH), PHP_URL_PATH);
        $p = $this->prepare((string) ($_SERVER['REQUEST_METHOD'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''), $headers, (string) file_get_contents('php://input'), $path);
        header('Cache-Control: no-store');
        if ($p['status'] !== 200) {
            http_response_code($p['status']);
            header('Content-Type: application/json');
            echo json_encode(['error' => $p['error'] ?? 'refused']);

            return;
        }
        ignore_user_abort(true);
        @set_time_limit(max(10, $p['deadline'] - ($this->clock)() + 5));
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-ndjson');
        header('X-Accel-Buffering: no');
        header('Content-Encoding: identity');
        $this->execute($p, static function (string $line): void {
            echo $line;
            flush();
        }, static fn (): bool => connection_aborted() === 1);
    }
}
