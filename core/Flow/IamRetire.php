<?php
namespace Radiance\Flow;

use Radiance\Env;
use Radiance\RadianceIdDecide;

/**
 * posv3.iam.retire (owner, 2026-11-23: "ilipat ang iam retire sa flow"): retiring one shop's accounts to Radiance ID, the step
 * back, and the new cache key, run as a Flow job instead of someone running `php tools/iam-retire.php <slug>` on the host.
 *
 *   shop     the shop's slug: must have tenants/<slug>/pos.sqlite; never the demo (its lock: one run per shop at a time)
 *   mode     retire | back | new-key
 *   confirm  must equal the slug (a typed safety check)
 *
 * In order, each step safe to run again (the same rules as the tool): the refusals; an integrity-checked SQLite backup into
 * run/pre-retire/<slug>-<ts>.sqlite (VACUUM INTO; removed and refused when integrity_check says anything but ok); the .env
 * copied to run/pre-retire/<slug>-<ts>.env and its RADIANCE_ID= line set to `retired` (retire) or `decide` (back) when it
 * says something else; then the very functions of tools/iam-retire.php (the CLI stays, for emergencies, and the cron's step
 * back calls the same ones), their output streamed as log lines. The outputs are counts and ids only: never a hash, a key, a
 * row or a password. The pre-retire files DO hold the old hashes (that is what they are for): 0600 in a 0700 folder, never
 * read here after they are written, never deleted here.
 */
final class IamRetire
{
    public const MODES = ['retire', 'back', 'new-key'];
    public const DIR = 'run/pre-retire';

    /** @return array<string, array{pattern: string, required: bool}> */
    public static function params(): array
    {
        return [
            'shop' => ['pattern' => Handlers::SHOP, 'required' => true],
            'mode' => ['pattern' => '^(retire|back|new-key)$', 'required' => true],
            'confirm' => ['pattern' => Handlers::SHOP, 'required' => true],
        ];
    }

    /**
     * @param ?int $now unix seconds, for the tests
     * @return array{ok: bool, error?: string, no_retry?: bool}
     */
    public static function run(Context $c, string $home, ?int $now = null): array
    {
        $home = rtrim($home, '/');
        $now ??= time();
        $p = $c->params();
        $shop = (string) ($p['shop'] ?? '');
        $mode = (string) ($p['mode'] ?? '');
        $confirm = (string) ($p['confirm'] ?? '');
        if (array_diff_key($p, self::params()) !== []) {
            return self::refuse('unknown parameter');
        }
        if (preg_match('/' . Handlers::SHOP . '/D', $shop) !== 1 || !in_array($mode, self::MODES, true)) {
            return self::refuse('shop or mode is not valid');
        }
        if ($shop === 'demo') {
            return self::refuse('never the demo shop');
        }
        if ($confirm !== $shop) {
            return self::refuse('confirm must be the shop\'s slug typed again');
        }
        $file = $home . '/tenants/' . $shop . '/pos.sqlite';
        if (!is_file($file)) {
            return self::refuse('no such shop: ' . $shop);
        }
        $envFile = $home . '/tenants/' . $shop . '/.env';
        $env = @file_get_contents($envFile);
        if (!is_string($env)) {
            return self::refuse('the shop has no .env');
        }
        $current = RadianceIdDecide::mode(Env::parse($env));
        if ($mode === 'new-key' && $current !== RadianceIdDecide::RETIRED) {
            return self::refuse('a new key is for a retired shop: its .env does not say RADIANCE_ID=retired');
        }

        $lines = [];
        try {
            // 1: the backup, before anything changes
            $dir = $home . '/' . self::DIR;
            $ts = gmdate('Ymd\THis\Z', $now);
            $backup = self::backup($file, $dir, $shop, $ts);
            if ($backup === null) {
                return ['ok' => false, 'error' => 'the backup could not be made or did not pass integrity_check; nothing changed'];
            }
            $c->log('backup made and checked: ' . self::DIR . '/' . basename($backup));
            $c->output('backup', self::DIR . '/' . basename($backup));
            $c->checkpoint('backup:' . basename($backup));

            // 2: the .env
            $want = $mode === 'back' ? RadianceIdDecide::DECIDE : ($mode === 'retire' ? RadianceIdDecide::RETIRED : null);
            $changed = false;
            if ($want !== null && $current !== $want) {
                $copy = self::copyPrivate($envFile, $dir . '/' . $shop . '-' . $ts . '.env');
                if ($copy === null) {
                    return ['ok' => false, 'error' => 'the .env could not be backed up; it was not changed'];
                }
                if (!self::replace($envFile, self::withRadianceId($env, $want)) || RadianceIdDecide::mode(Env::parse((string) @file_get_contents($envFile))) !== $want) {
                    return ['ok' => false, 'error' => 'the .env could not be written (its copy is in ' . self::DIR . '); run again'];
                }
                $changed = true;
                $c->log('.env: RADIANCE_ID=' . $want . ' (copy in ' . self::DIR . '/' . basename($copy) . ')');
            } elseif ($want !== null) {
                $c->log('.env already says RADIANCE_ID=' . $want);
            }
            $c->output('env_changed', $changed);
            $c->checkpoint('env:' . $mode);

            // 3: the tool's own functions
            putenv('RPOS_HOME=' . $home);
            if (!defined('RPOS_IAM_SEND_FROM_APP')) {
                define('RPOS_IAM_SEND_FROM_APP', true);
            }
            require_once dirname(__DIR__, 2) . '/tools/iam-retire.php';
            $out = IamRetireLog::open($c, $lines);
            $err = IamRetireLog::open($c, $lines);
            $code = match ($mode) {
                'retire' => \rpos_iam_retire($home, $shop, false, $out, $err, $now),
                'new-key' => \rpos_iam_retire($home, $shop, true, $out, $err, $now),
                'back' => \rpos_iam_retire_back($home, $shop, $out, $err, $now),
            };
            fclose($out);
            fclose($err);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'stopped: ' . get_class($e) . '; every step is safe to run again'];
        }

        $result = self::result($file, $mode, $shop, $code, $lines);
        $c->output('result', (string) json_encode($result, JSON_UNESCAPED_SLASHES));
        foreach (['people', 'hashes', 'cache_key_id', 'in_effect', 'retired'] as $k) {
            $c->output($k, $result[$k]);
        }
        if ($code === 0) {
            return ['ok' => true];
        }
        $why = 'the tool stopped (exit ' . $code . ')';
        foreach (array_reverse($lines) as $line) {
            if (str_starts_with($line, 'iam-retire: ')) {
                $why = substr($line, 12);
                break;
            }
        }

        // "another run is sending" clears by itself: that one may be tried again; every other refusal needs a person
        return ['ok' => false, 'error' => $why . ' (the shop is as the tool leaves it; every step is safe to run again)', 'no_retry' => !str_contains($why, 'another run is sending')];
    }

    /**
     * Counts and ids only, from the tool's own lines and the shop file's state
     * @param list<string> $lines
     * @return array<string, mixed>
     */
    private static function result(string $file, string $mode, string $shop, int $code, array $lines): array
    {
        $text = implode("\n", $lines);
        $people = $hashes = null;
        if (preg_match('/re-copied for retirement: (\d+) people, (\d+) hashes/', $text, $m) === 1) {
            [$people, $hashes] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/(?:every entry checked|the markers are in for|stepped back): (\d+) people/', $text, $m) === 1) {
            $people = (int) $m[1];
        }
        $keyId = '';
        $retired = false;
        try {
            $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 10000');
            $st = $pdo->query('SELECT key_id, retired_at FROM rpos_iam_cache_state WHERE id = 1')->fetch(\PDO::FETCH_ASSOC);
            $keyId = is_array($st) ? (string) ($st['key_id'] ?? '') : '';
            $retired = is_array($st) && $st['retired_at'] !== null;
            if ($people === null) {
                $people = (int) $pdo->query('SELECT COUNT(*) FROM rpos_iam_cache WHERE deleted = 0')->fetchColumn();
            }
            $hashes ??= (int) $pdo->query('SELECT COUNT(*) FROM rpos_iam_cache WHERE deleted = 0 AND kind IS NOT NULL')->fetchColumn();
        } catch (\Throwable) {
            $people ??= 0;
            $hashes ??= 0;
        }
        $in_effect = match ($mode) {
            'back' => str_contains($text, 'Radiance ID has the step back'),
            'retire' => str_contains($text, 'marked the shop retired in effect'),
            default => false,
        };

        return ['shop' => $shop, 'mode' => $mode, 'ok' => $code === 0, 'people' => $people, 'hashes' => $hashes, 'cache_key_id' => $keyId,
            'retired' => $retired, 'in_effect' => $in_effect];
    }

    /** VACUUM INTO a new 0600 file in a 0700 folder; the copy must pass integrity_check or it is removed. Null on any failure */
    private static function backup(string $file, string $dir, string $shop, string $ts): ?string
    {
        $old = umask(0077);
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return null;
            }
            @chmod($dir, 0700);
            $target = $dir . '/' . $shop . '-' . $ts . '.sqlite';
            for ($i = 2; file_exists($target); $i++) {
                $target = $dir . '/' . $shop . '-' . $ts . '-' . $i . '.sqlite';
            }
            $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 30000');
            $pdo->exec("VACUUM INTO '" . str_replace("'", "''", $target) . "'");
            $pdo = null;
            @chmod($target, 0600);
            $copy = new \PDO('sqlite:' . $target, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $check = $copy->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN);
            $copy = null;
            if ($check !== ['ok']) {
                @unlink($target);

                return null;
            }

            return $target;
        } catch (\Throwable) {
            return null;
        } finally {
            umask($old);
        }
    }

    /** A private (0600) copy of $from at $to (a number added before the extension when it exists); its path, or null */
    private static function copyPrivate(string $from, string $to): ?string
    {
        $old = umask(0077);
        try {
            $base = substr($to, 0, -strlen('.env'));
            for ($i = 2; file_exists($to); $i++) {
                $to = $base . '-' . $i . '.env';
            }

            return @copy($from, $to) && @chmod($to, 0600) ? $to : null;
        } finally {
            umask($old);
        }
    }

    /** The .env text with its RADIANCE_ID= line set (the first one; added at the end when there is none) */
    public static function withRadianceId(string $env, string $value): string
    {
        $done = false;
        $lines = preg_split('/(?<=\n)/', $env) ?: [''];
        foreach ($lines as $i => $line) {
            if (!$done && preg_match('/^\s*(export\s+)?RADIANCE_ID\s*=/', $line) === 1) {
                $nl = str_ends_with($line, "\r\n") ? "\r\n" : (str_ends_with($line, "\n") ? "\n" : '');
                $lines[$i] = 'RADIANCE_ID=' . $value . $nl;
                $done = true;
            }
        }
        $text = implode('', $lines);
        if (!$done) {
            $text .= ($text !== '' && !str_ends_with($text, "\n") ? "\n" : '') . 'RADIANCE_ID=' . $value . "\n";
        }

        return $text;
    }

    /** Replaces $file with $text: a temp file beside it with the old mode, then renamed over it */
    private static function replace(string $file, string $text): bool
    {
        $mode = @fileperms($file);
        $tmp = dirname($file) . '/.' . basename($file) . '.tmp-' . bin2hex(random_bytes(6));
        $old = umask(0077);
        try {
            if (@file_put_contents($tmp, $text, LOCK_EX) !== strlen($text)) {
                @unlink($tmp);

                return false;
            }
            @chmod($tmp, $mode !== false ? $mode & 0777 : 0600);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);

                return false;
            }

            return true;
        } finally {
            umask($old);
        }
    }

    /** @return array{ok: bool, error: string, no_retry: bool} */
    private static function refuse(string $why): array
    {
        return ['ok' => false, 'error' => $why . '; nothing changed', 'no_retry' => true];
    }
}

/**
 * A write-only stream whose every finished line becomes one Flow log line (and one entry of $lines), with anything that
 * looks like a hash or a key blanked first: the tool prints counts only, this is the belt to its braces.
 */
final class IamRetireLog
{
    /** @var array<string, array{c: Context, lines: array<int, string>}> */
    private static array $open = [];
    /** @var resource|null set by PHP */
    public $context;
    private string $id = '';
    private string $buffer = '';

    /**
     * @param array<int, string> $lines gets every line, by reference
     * @return resource
     */
    public static function open(Context $c, array &$lines)
    {
        if (!in_array('rposiamlog', stream_get_wrappers(), true)) {
            stream_wrapper_register('rposiamlog', self::class);
        }
        $id = bin2hex(random_bytes(6));
        self::$open[$id] = ['c' => $c, 'lines' => &$lines];

        return fopen('rposiamlog://' . $id, 'w');
    }

    public static function clean(string $line): string
    {
        $line = preg_replace('/\$(2y|2a|argon2id|argon2i)\$\S+/', '[hash]', $line) ?? '';

        return preg_replace('/[A-Fa-f0-9]{32,}|[A-Za-z0-9+\/=_-]{40,}/', '[redacted]', $line) ?? '';
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->id = substr($path, strlen('rposiamlog://'));

        return isset(self::$open[$this->id]);
    }

    public function stream_write(string $data): int
    {
        $this->buffer .= $data;
        while (($n = strpos($this->buffer, "\n")) !== false) {
            $this->emit(substr($this->buffer, 0, $n));
            $this->buffer = substr($this->buffer, $n + 1);
        }

        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
        if ($this->buffer !== '') {
            $this->emit($this->buffer);
            $this->buffer = '';
        }
    }

    private function emit(string $line): void
    {
        $line = self::clean(rtrim($line, "\r"));
        if ($line === '' || !isset(self::$open[$this->id])) {
            return;
        }
        self::$open[$this->id]['lines'][] = $line;
        self::$open[$this->id]['c']->log($line);
    }
}
