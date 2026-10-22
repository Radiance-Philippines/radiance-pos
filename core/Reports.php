<?php
namespace Radiance;

/**
 * The bridge to the report engine (DECISIONS.md: "The report engine is written in Rust, called from PHP"):
 * Reports::run('summary_sales', ['start_date' => '2025-01-01', 'end_date' => '2025-01-31', 'sale_type' => 'complete',
 * 'location_id' => 'all']) runs <app root>/bin/rpos-report on the shop's pos.sqlite with exec() and returns the
 * decoded answer: columns (key, kind, scale, format), rows, summary, details. Money and quantities come back as
 * whole numbers at their column's scale, exactly the figures OSPOS shows (format them with Money).
 *
 * The engine opens the file read-only (a report never blocks a cashier: WAL). It stops itself after the timeout
 * (exit 124), and timeout(1) stops it too when the host has it. Every failure is a RuntimeException: exec disabled
 * on the host (hPanel), the binary missing, the engine's own error ({"error": ...} on stderr), unreadable output.
 * The shop's language is passed as "labels": OSPOS's wording that ends up inside figures (type codes, payment
 * groups, the gift card name the payments report merges on).
 */
final class Reports
{
    public const TIMEOUT_SECONDS = 30;

    /** OSPOS's language lines the engine puts inside report rows */
    private const LABELS = [
        'reports' => ['reports_code_pos', 'reports_code_invoice', 'reports_code_work_order', 'reports_code_quote',
            'reports_code_return', 'reports_code_canceled', 'reports_trans_sales', 'reports_trans_payments',
            'reports_trans_nopay_sales'],
        'sales' => ['sales_invoice', 'sales_return', 'sales_giftcard', 'sales_cash', 'sales_due', 'sales_check',
            'sales_credit', 'sales_debit'],
    ];

    /** The engine's pool for one report (it never takes more than cores - 2; Hostinger's shared hosting is small) */
    public const THREADS = 2;

    /**
     * @param array<string, mixed> $params the report's inputs (reports/README.md)
     * @param string|null $db the shop's pos.sqlite (default: the tenant's, see database())
     * @param string|null $binary the engine (default: <app root>/bin/rpos-report)
     * @param array{threads?: int, rollup?: bool} $options threads (default 2), rollup (false: read everything live)
     * @return array<string, mixed>
     */
    public static function run(string $report, array $params, ?string $db = null, ?string $binary = null, ?int $timeout = null, array $options = []): array
    {
        if (!preg_match('/^[a-z_]+$/', $report)) {
            throw new \RuntimeException('radiance-pos reports: not a report name: ' . $report);
        }
        if (!self::exec_enabled()) {
            throw new \RuntimeException('radiance-pos reports: exec() is disabled on this host (enable exec and shell_exec in hPanel > PHP Configuration > Disabled functions)');
        }
        $binary ??= self::binary();
        if (!is_file($binary) || !is_executable($binary)) {
            throw new \RuntimeException('radiance-pos reports: the report engine is not installed at ' . $binary);
        }
        $db ??= self::database();
        if ($db === '' || !is_file($db)) {
            throw new \RuntimeException('radiance-pos reports: no shop database at ' . ($db === '' ? '(not configured)' : $db));
        }
        if (!isset($params['labels'])) {
            $params['labels'] = self::labels();
        }
        $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $timeout ??= self::TIMEOUT_SECONDS;

        $out = tempnam(sys_get_temp_dir(), 'rpos-out-');
        $err = tempnam(sys_get_temp_dir(), 'rpos-err-');
        if ($out === false || $err === false) {
            throw new \RuntimeException('radiance-pos reports: cannot make a temporary file in ' . sys_get_temp_dir());
        }
        try {
            $command = self::command($report, $db, $json, $binary, $timeout, (int) ($options['threads'] ?? self::THREADS), (bool) ($options['rollup'] ?? true))
                . ' >' . escapeshellarg($out) . ' 2>' . escapeshellarg($err);
            $lines = [];
            $code = 1;
            $result = exec($command, $lines, $code);
            if ($result === false) {
                throw new \RuntimeException('radiance-pos reports: exec() could not start the report engine');
            }
            if ($code !== 0) {
                $message = trim((string) file_get_contents($err));
                $decoded = json_decode($message, true);
                if (is_array($decoded) && isset($decoded['error'])) {
                    $message = (string) $decoded['error'];
                }
                if ($code === 124) {
                    throw new \RuntimeException('radiance-pos reports: ' . $report . ' took longer than ' . $timeout . ' s' . ($message !== '' ? ' (' . $message . ')' : ''));
                }
                throw new \RuntimeException('radiance-pos reports: ' . $report . ' failed (exit ' . $code . '): ' . ($message !== '' ? $message : 'no message'));
            }
            $answer = json_decode((string) file_get_contents($out), true, 512, JSON_BIGINT_AS_STRING);
            if (!is_array($answer)) {
                throw new \RuntimeException('radiance-pos reports: ' . $report . ' gave no readable answer');
            }

            return $answer;
        } finally {
            @unlink($out);
            @unlink($err);
        }
    }

    /** The command line (every value quoted with escapeshellarg); timeout(1) around it when the host has it */
    public static function command(string $report, string $db, string $params_json, string $binary, int $timeout, int $threads = self::THREADS, bool $rollup = true): string
    {
        $cmd = escapeshellarg($binary) . ' ' . escapeshellarg($report)
            . ' --db ' . escapeshellarg($db)
            . ' --params ' . escapeshellarg($params_json)
            . ' --timeout ' . max(1, $timeout)
            . ' --threads ' . max(1, $threads)
            . ($rollup ? '' : ' --no-rollup');
        foreach (['/usr/bin/timeout', '/bin/timeout'] as $t) {
            if (is_executable($t)) {
                return escapeshellarg($t) . ' -k 2 ' . (max(1, $timeout) + 2) . ' ' . $cmd;
            }
        }

        return $cmd;
    }

    /** exec() exists and is not in disable_functions */
    public static function exec_enabled(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));

        return !in_array('exec', $disabled, true);
    }

    /** <app root>/bin/rpos-report (CI places the static binary there) */
    public static function binary(): string
    {
        return dirname(__DIR__) . '/bin/rpos-report';
    }

    /** The shop's pos.sqlite, as config/database.php finds it: DB_PATH, or pos.sqlite in the tenant's folder */
    public static function database(): string
    {
        $env = $GLOBALS['rpos_env'] ?? [];
        if (!empty($env['DB_PATH'])) {
            return (string) $env['DB_PATH'];
        }

        return defined('RPOS_TENANT_DIR') ? constant('RPOS_TENANT_DIR') . '/pos.sqlite' : '';
    }

    /** @return array<string, string> the shop's wording for the labels the engine writes into rows */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::LABELS as $file => $keys) {
            Lang::load($file);
            foreach ($keys as $key) {
                $line = Lang::line($key);
                if ($line !== $key) {
                    $labels[$key] = $line;
                }
            }
        }

        return $labels;
    }
}
