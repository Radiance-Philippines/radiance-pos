<?php
namespace Radiance;

/**
 * A shop's plan: free or paid (the owner's ruling, 2026-12-07, dialog: "payagan ang free tier na limited lang ang free").
 * His answers: the free tier is limited BOTH in modules and in counts; a free shop's receipts are NOT official receipts
 * (BIR only on a paid plan, so no client ever gets a BIR penalty). docs/FREE-PLAN.md has the whole table.
 *
 * The file, written by whoever signs the shop up (the signup, the admin), read here once a request and never written:
 * run/plans/<slug>.json in the radiance-pos home (as run/features/<slug>.json is, core/Features):
 *   {"v": 1, "plan": "free", "at": <unix>}
 * No file: PAID, so every shop that exists today is untouched. A file that doesn't parse (or isn't one): paid too, and an
 * error_log line (a broken file never takes a paying shop's features away). Any plan but "free" is paid.
 *
 * What free means, all from here:
 * - the core only: Features::off_list() returns every id of Features::MAY_BE_OFF while the shop is free, so each place that
 *   already hides a feature (menus, tiles, routes, Settings, Help, sync tables) hides it with no further change;
 * - the counts, LIMITS, enforced on the server where a thing is made (check(): a new stock location, a new employee, a new
 *   item, a completed sale) with a plain bilingual message that names the limit and says the paid plan lifts it. Nothing
 *   existing is ever deleted or hidden: at the limit only new ones are refused;
 * - no apps: a paired device is refused, 402 plan_free (modules/sync);
 * - no BIR: the BIR books, the Z reading, the BIR machines and the BIR badge are hidden or refused (BIR_ROUTES), and every
 *   receipt carries "This is not an official receipt." (not_official()).
 * Unit-tested: tests/PlanTest.php; over HTTP: tests/PlanHttpTest.php.
 */
final class Plan
{
    /** The file's format */
    public const VERSION = 1;

    /** The folder of the files, under the radiance-pos home */
    public const DIR = '/run/plans';

    /** The free plan's counts: branches (stock locations), people who sign in (super never counts), items, sales in a calendar month */
    public const LIMITS = ['locations' => 1, 'people' => 2, 'items' => 300, 'sales_month' => 500];

    /** The clock of "a calendar month" (the owner's ruling: Asia/Manila) */
    public const TZ = 'Asia/Manila';

    /**
     * The BIR addresses a free shop doesn't have: module => its methods. They get the same refusal as an off feature's
     * ("not in this shop's POS v3"), under the pseudo id BIR_ID (never in Features::off_list())
     */
    public const BIR_ROUTES = [
        'reports' => ['bir', 'close_z'],
        'config' => ['save_machine', 'remove_machine', 'use_machine', 'stop_machine'],
    ];

    /** The pseudo feature id of the BIR pages, named in language/<code>/rpos_features_lang.php */
    public const BIR_ID = 'bir';

    /** @var array<string, bool> whether a shop is free, read once a request (slug => free) */
    private static array $read = [];

    /** @var bool|null what a test says (true: free, false: paid), in place of the shop's file */
    private static ?bool $given = null;

    /** The file of a shop */
    public static function file(string $home, string $slug): string
    {
        return rtrim($home, '/') . self::DIR . '/' . $slug . '.json';
    }

    /** Whether this shop (RPOS_TENANT) is on the free plan; false without a shop, without the file, or with a bad one */
    public static function free(): bool
    {
        if (self::$given !== null) {
            return self::$given;
        }
        if (!defined('RPOS_TENANT') || !defined('RPOS_TENANT_DIR')) {
            return false;
        }

        return self::$read[RPOS_TENANT] ??= self::read(ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT);
    }

    /** Whether a shop's file says free: false (paid) without the file, and false with an error_log line for one that isn't a plan file */
    public static function read(string $home, string $slug): bool
    {
        if (preg_match('/^[a-z0-9_-]+$/D', $slug) !== 1) {
            return false;
        }
        $file = self::file($home, $slug);
        if (!is_file($file)) {
            return false;
        }
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_int($data['v'] ?? null) || $data['v'] < self::VERSION || !is_string($data['plan'] ?? null)) {
            error_log('radiance-pos: run/plans/' . $slug . '.json is not a plan file; the shop is on the paid plan');

            return false;
        }

        return $data['plan'] === 'free';
    }

    /** For tests: free (true) or paid (false) in place of the shop's file (null: the file again), and nothing read kept */
    public static function given(?bool $free): void
    {
        self::$given = $free;
        self::$read = [];
    }

    /** Nothing read kept (a test that writes the file, then reads it again in the same process) */
    public static function forget(): void
    {
        self::$read = [];
    }

    /** The BIR pseudo feature an address belongs to while the shop is free (module and method as the guard cleans them), else null */
    public static function route_off(string $module, string $method): ?string
    {
        return self::free() && in_array($method, self::BIR_ROUTES[$module] ?? [], true) ? self::BIR_ID : null;
    }

    /**
     * What is used of a limit now: stock locations not archived; employees not deleted, without super and the access keys'
     * (core/Support::not_sql); items not deleted; completed sales since the 1st of this month in Asia/Manila (a sale voided
     * afterwards still counts, a return, a quote and a held sale don't: a slot is never given back)
     * @param object $db modules/db Db
     */
    public static function used(object $db, string $limit): int
    {
        return (int) match ($limit) {
            'locations' => $db->value('SELECT COUNT(*) FROM {stock_locations} WHERE deleted = 0'),
            'people' => $db->value('SELECT COUNT(*) FROM {employees} e WHERE e.deleted = 0' . Support::not_sql($db, 'e.person_id')),
            'items' => $db->value('SELECT COUNT(*) FROM {items} WHERE deleted = 0'),
            'sales_month' => $db->value(
                'SELECT COUNT(*) FROM {sales} s WHERE s.sale_type <> 4 AND s.sale_time >= :from
                 AND (s.sale_status = 0 OR (s.sale_status = 2 AND EXISTS (SELECT 1 FROM {sales_payments} p WHERE p.sale_id = s.sale_id)))',
                ['from' => (new \DateTimeImmutable('first day of this month 00:00:00', new \DateTimeZone(self::TZ)))->format('Y-m-d H:i:s')]
            ),
            default => 0,
        };
    }

    /** Whether $adding more of a limit fit: always on the paid plan */
    public static function room(object $db, string $limit, int $adding = 1): bool
    {
        return !self::free() || self::used($db, $limit) + $adding <= self::LIMITS[$limit];
    }

    /**
     * Refuse making $adding more of a limit's thing: PlanLimit (its message in the page's language); nothing on the paid
     * plan. Called inside the write's own transaction, so a refusal writes nothing
     * @param object $db modules/db Db
     * @throws PlanLimit
     */
    public static function check(object $db, string $limit, int $adding = 1): void
    {
        if (!self::room($db, $limit, $adding)) {
            throw new PlanLimit($limit);
        }
    }

    /** The plain message of a limit in the page's language (the number is in the words, as a form shows a key without arguments): "Free plan: up to 300 items. Talk to Radiance to move to the full plan." */
    public static function message(string $limit): string
    {
        Lang::load('rpos_plan');

        return Lang::line('rpos_plan_limit_' . $limit);
    }

    /** The line every receipt of a free shop carries, in the language in use (receipts print in English: Sales_receipt::LANGUAGE) */
    public static function not_official(): string
    {
        Lang::load('rpos_plan');

        return Lang::line('rpos_plan_not_official');
    }

    /**
     * What a free shop's admin sees on Home: each limit with what is used, in the order of LIMITS; [] on the paid plan
     * @param object $db modules/db Db
     * @return list<array{limit: string, used: int, max: int}>
     */
    public static function summary(object $db): array
    {
        if (!self::free()) {
            return [];
        }
        $out = [];
        foreach (self::LIMITS as $limit => $max) {
            $out[] = ['limit' => $limit, 'used' => self::used($db, $limit), 'max' => $max];
        }

        return $out;
    }
}
