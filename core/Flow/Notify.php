<?php
namespace Radiance\Flow;

use Radiance\ShopMode;

/**
 * POS tells Flow when it changes something the admin mirrors (radiance-flow#15; owner, 2026-11-17, "Oo, lahat": event
 * based, no polling for these): the shop's people and access (-> posv3.admin.shop-access-emails) and its settings
 * (-> posv3.shop.apply-settings), each for this shop only (params {shop: slug}).
 *
 * changed() only remembers the job; flush() runs once as a shutdown function (the pattern of Push::soon and LivePublish),
 * after the response, and sends one Jobs/Dispatch per job name with queue posv3, unique_key "<name>:<slug>", coalesce
 * (one running and one pending follow-up per key on store-vps), max_attempts 3, timeout_s 120. Best effort: it never
 * throws into the request; a failed call logs one line (the admin's own hourly refresh catches up).
 * On only when run/flow.json is valid and says "dispatch_on_write": true; command-line runs (tools, seeds) never dispatch.
 * Unit-tested: tests/FlowNotifyTest.php.
 */
final class Notify
{
    public const ACCESS = 'posv3.admin.shop-access-emails';
    public const SETTINGS = 'posv3.shop.apply-settings';

    /** @var array<string, true> job names this request asked for */
    private static array $pending = [];
    private static bool $registered = false;
    /** @var array{slug: string, client: Client}|false|null null: not read yet, false: off */
    private static array|false|null $setup = null;

    /** The shop's people or access changed */
    public static function access_changed(): void
    {
        self::changed(self::ACCESS);
    }

    /** The shop's settings changed */
    public static function settings_changed(): void
    {
        self::changed(self::SETTINGS);
    }

    public static function changed(string $job): void
    {
        try {
            if (self::setup() === false) {
                return;
            }
            self::$pending[$job] = true;
            if (!self::$registered) {
                self::$registered = true;
                register_shutdown_function([self::class, 'flush']);
            }
        } catch (\Throwable $e) {
            error_log('radiance-pos flow notify: ' . $e->getMessage());
        }
    }

    /** Sends what the request asked for; returns how many jobs were dispatched */
    public static function flush(): int
    {
        $pending = array_keys(self::$pending);
        self::$pending = [];
        $setup = self::setup();
        if ($setup === false || $pending === []) {
            return 0;
        }
        $sent = 0;
        foreach ($pending as $job) {
            try {
                $setup['client']->dispatch(self::spec($job, $setup['slug']));
                $sent++;
            } catch (\Throwable $e) {
                error_log('radiance-pos flow notify: ' . $job . ' (' . $setup['slug'] . ') not dispatched: ' . $e->getMessage());
            }
        }

        return $sent;
    }

    /** @return array<string, mixed> the JobSpec (proto3 JSON names) */
    public static function spec(string $job, string $slug): array
    {
        return [
            'name' => $job,
            'queue' => 'posv3',
            'uniqueKey' => $job . ':' . $slug,
            'coalesce' => true,
            'maxAttempts' => 3,
            'timeoutS' => 120,
            'params' => ['shop' => $slug],
            'tags' => ['shop:' . $slug],
        ];
    }

    /** @return array{slug: string, client: Client}|false */
    private static function setup(): array|false
    {
        if (self::$setup !== null) {
            return self::$setup;
        }
        self::$setup = false;
        if (PHP_SAPI !== 'cli' && defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR')) {
            $config = Config::load(ShopMode::home(RPOS_TENANT_DIR));
            if ($config !== null && $config->dispatch_on_write) {
                self::$setup = ['slug' => (string) RPOS_TENANT, 'client' => $config->client()];
            }
        }

        return self::$setup;
    }

    /** The tests' own setting: a shop slug and a client (no client: off); null clears it (read from the files again) */
    public static function use_for_tests(?string $slug, ?Client $client = null): void
    {
        self::$pending = [];
        self::$setup = $slug === null ? null : ($client === null ? false : ['slug' => $slug, 'client' => $client]);
    }
}
