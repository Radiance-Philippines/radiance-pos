<?php
namespace Radiance\Flow;

use Radiance\DeployedConfig;

/**
 * posv3.config.apply (#411): Flow writes the settings it keeps (Secrets & Variables; today the email/SMTP account) into
 * the files core/DeployedConfig reads:
 *   <home>/run/config/posv3.json           every shop     (no "shop" param)
 *   <home>/run/config/shops/<slug>.json    one shop       ("shop" = the slug)
 * The file is Flow's WHOLE desired state for that layer: it is replaced, never merged. A parameter left empty is "not
 * set" (its key is left out); no key at all is refused. "forget" = "1" removes the layer's file instead, so a shop falls
 * back to the layer below.
 *
 * Every value is checked by DeployedConfig::accept(), the reader's own rules. NOTHING of a value ever leaves here: not in
 * an output, a log line, an error or an exception message (smtp_pass arrives as a normal job parameter, resolved by Flow
 * from its Secrets). Only key names and the file's path are told. Nothing is written outside <home>/run/config.
 */
final class ConfigApply
{
    /** the job's parameters: a line without a line break, and the reader's own rules decide the rest */
    public static function params(): array
    {
        $params = ['shop' => ['pattern' => Handlers::SHOP, 'required' => false], 'forget' => ['pattern' => '^1?$', 'required' => false]];
        foreach (DeployedConfig::key_names() as $key) {
            $params[$key] = ['pattern' => '^[^\r\n]{0,600}$', 'required' => false];
        }

        return $params;
    }

    /** @return array{ok: bool, error?: string, no_retry?: bool} */
    public static function run(Context $c, string $home): array
    {
        $p = $c->params();
        if (array_diff_key($p, self::params()) !== []) {
            return self::refuse('unknown parameter'); // Run refuses it first (422); this keeps a direct call as strict
        }
        if (!in_array($p['forget'] ?? '', ['', '1'], true)) {
            return self::refuse('forget is not valid');
        }
        $shop = $p['shop'] ?? '';
        if ($shop !== '' && preg_match(DeployedConfig::SLUG, $shop) !== 1) {
            return self::refuse('shop is not valid');
        }
        $relative = $shop === '' ? 'run/config/posv3.json' : 'run/config/shops/' . $shop . '.json';
        $file = rtrim($home, '/') . '/' . $relative;

        $values = [];
        foreach (DeployedConfig::key_names() as $key) {
            $raw = $p[$key] ?? '';
            if ($raw === '') {
                continue;
            }
            $accepted = DeployedConfig::accept($key, $raw);
            if ($accepted === null) {
                return self::refuse($key . ' is not valid');
            }
            $values[$key] = $accepted;
        }

        if (($p['forget'] ?? '') === '1') {
            if ($values !== []) {
                return self::refuse('forget takes no settings');
            }
            $existed = is_file($file);
            if ($existed && !@unlink($file)) {
                return ['ok' => false, 'error' => 'could not remove ' . $relative];
            }
            $c->log(($existed ? 'removed ' : 'nothing to remove: ') . $relative);
            $c->output('removed', $existed ? $relative : '');
            $c->output('version', DeployedConfig::VERSION);

            return ['ok' => true];
        }
        if ($values === []) {
            return self::refuse('no setting given');
        }

        try {
            $json = json_encode(['version' => DeployedConfig::VERSION] + $values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return self::refuse('the settings cannot be written as JSON');
        }
        if (!self::write($file, $json . "\n")) {
            return ['ok' => false, 'error' => 'could not write ' . $relative];
        }
        $keys = implode(',', array_keys($values));
        $c->log('wrote ' . $relative . ': ' . $keys);
        $c->output('written', $relative);
        $c->output('keys', $keys);
        $c->output('version', DeployedConfig::VERSION);

        return ['ok' => true];
    }

    /** @return array{ok: bool, error: string, no_retry: bool} a refused call is not retried: the same values would fail again */
    private static function refuse(string $why): array
    {
        return ['ok' => false, 'error' => $why, 'no_retry' => true];
    }

    /** Replaces $file: a temp file in the same folder, mode 0600 before any byte is in it, synced, then renamed over it */
    private static function write(string $file, string $text): bool
    {
        $dir = dirname($file);
        // the folders below run/ at 0700 (the ones made here; an existing one is left as it is)
        $missing = [];
        for ($d = $dir; !is_dir($d) && $d !== dirname($d); $d = dirname($d)) {
            $missing[] = $d;
        }
        foreach (array_reverse($missing) as $d) {
            if (!@mkdir($d, 0700) && !is_dir($d)) {
                return false;
            }
            @chmod($d, 0700);
        }
        $tmp = $dir . '/.' . basename($file) . '.tmp-' . bin2hex(random_bytes(6));
        $old = umask(0077);
        try {
            $h = @fopen($tmp, 'xb');
        } finally {
            umask($old);
        }
        if ($h === false) {
            return false;
        }
        $ok = @chmod($tmp, 0600) && @fwrite($h, $text) === strlen($text) && fflush($h);
        if ($ok && function_exists('fsync')) {
            @fsync($h);
        }
        $ok = (bool) @fclose($h) && $ok && @rename($tmp, $file);
        if (!$ok) {
            @unlink($tmp);
        }

        return $ok;
    }
}
