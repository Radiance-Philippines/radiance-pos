<?php
namespace Radiance;

/**
 * The tutorials (owner, 2026-10-25: "tutorial gifs / vids"; 2026-10-27: Sinag presents them, in the videos and on the
 * pages; #103): short videos of the everyday tasks, recorded on the local tutorial shop by tools/tutorials (SAMPLE data,
 * never a client's), Sinag saying each step in Taglish or English. Each is for the people with the module it shows (Grants), and
 * Sinag offers it on the pages it is about (modules/tutorials/views/offer.php). The videos and their posters:
 * public/images/tutorials/<id>.mp4|.jpg, and <id>.en.mp4|.en.jpg in English (#142; images: the folder every shop already
 * serves, deploy/tenant.sh).
 * Their words: language/<code>/rpos_tutorials_lang.php (title, a line, the steps).
 */
final class Tutorials
{
    /** id => [the module it needs ('' anyone signed in), the pages (modules) Sinag offers it on, its group] */
    public const ALL = [
        // in the groups' order (GROUPS), as the Tutorials page shows them; each with Sinag's voice (#145, #146)
        'benta' => ['sales', ['sales'], 'cashier'],
        'sc-pwd' => ['sales', ['sales'], 'cashier'],
        'return' => ['sales', ['sales'], 'cashier'],
        'cash-count' => ['cashups', ['cashups'], 'cashier'],
        'suspend' => ['sales', ['sales'], 'cashier'],
        'void' => ['sales', ['sales'], 'cashier'],
        'reprint' => ['sales', ['sales'], 'cashier'],
        'giftcard' => ['giftcards', ['giftcards'], 'cashier'],
        'shortcuts' => ['sales', ['sales'], 'cashier'],
        'sale-note' => ['sales', ['sales'], 'cashier'],
        'quote-invoice' => ['sales', ['sales'], 'cashier'],
        'email-receipt' => ['sales', ['sales'], 'cashier'],
        'receiving' => ['receivings', ['receivings'], 'stock'],
        'supplier-order' => ['receivings', ['receivings', 'orders'], 'stock'],
        'receive-order' => ['receivings', ['receivings', 'orders'], 'stock'],
        'return-to-supplier' => ['receivings', ['receivings'], 'stock'],
        'transfer' => ['receivings', ['receivings'], 'stock'],
        'receiving-fix' => ['reports', ['reports'], 'stock'],
        'update-stock' => ['items', ['items'], 'stock'],
        'new-item' => ['items', ['items'], 'stock'],
        'items-import' => ['items', ['items'], 'stock'],
        'bulk-edit' => ['items', ['items'], 'stock'],
        'item-kits' => ['item_kits', ['item_kits'], 'stock'],
        'barcodes' => ['items', ['items'], 'stock'],
        'stock-card' => ['items', ['items'], 'stock'],
        'special-discounts' => ['items', ['items'], 'stock'],
        'supplier-papers' => ['config', ['supplier_papers', 'receiving_drafts'], 'stock'],
        'new-supplier' => ['suppliers', ['suppliers'], 'stock'],
        'acknowledge' => ['notices', ['home'], 'stock'],
        'customers' => ['customers', ['customers'], 'customers'],
        'customer-stats' => ['customers', ['customers'], 'customers'],
        'customers-import' => ['customers', ['customers'], 'customers'],
        'bir-z' => ['reports', ['reports'], 'owner'],
        'reports' => ['reports', ['reports'], 'owner'],
        'cash-check' => ['reports', ['cashups', 'reports'], 'owner'],
        'heatmap' => ['reports', ['reports'], 'owner'],
        'bir-books' => ['reports', ['reports'], 'owner'],
        'remittance' => ['', ['home'], 'owner'],
        'employees' => ['employees', ['employees'], 'owner'],
        'notices' => ['notices', ['notices'], 'owner'],
        'expenses' => ['expenses', ['expenses'], 'owner'],
        'activity-log' => ['config', ['activity_log'], 'owner'],
        'nte' => ['employees', ['nte'], 'owner'],
        'settings-receipt' => ['config', ['config'], 'owner'],
        'settings-cash' => ['config', ['config'], 'owner'],
        'settings-payments' => ['config', ['config'], 'owner'],
        'bir-setup' => ['config', ['config'], 'owner'],
        'settings-info' => ['config', ['config'], 'owner'],
        'settings-invoice' => ['config', ['config'], 'owner'],
        'settings-reward' => ['config', ['config'], 'owner'],
        'settings-email' => ['config', ['config'], 'owner'],
        'backup' => ['config', ['config'], 'owner'],
        'training' => ['config', ['training'], 'owner'],
        'chat' => ['', ['home'], 'team'],
        'profile' => ['', ['home'], 'team'],
        'home-cards' => ['', ['home'], 'team'],
        // time in and out on the branch's PC with Radiance Kasama (#220), while the shop's time clock is on (#210) and
        // phones may time in (#344, TimeClock::PHONES_PAUSED)
        'time-clock' => ['', ['home', 'timesheet'], 'team'],
    ];
    public const GROUPS = ['cashier', 'stock', 'customers', 'owner', 'team'];
    /**
     * The Settings tutorials => the tab each changes: offered to whoever may save that tab (core/SettingsTabs, #320; owner,
     * 2026-11-11: "Ilang tab lang", "Anyone with Settings"): the shop's tabs to anyone with Settings (and in the Certified
     * Manager training, core/Certification::ROLES, #329), Tax and Email to Radiance support alone (SYSTEM_ONLY)
     */
    public const SETTINGS_TABS = ['settings-receipt' => 'receipt', 'settings-cash' => 'general', 'settings-payments' => 'locale', 'bir-setup' => 'tax',
        'settings-info' => 'info', 'settings-invoice' => 'invoice', 'settings-reward' => 'reward', 'settings-email' => 'email'];
    /**
     * The tutorials about changing what only Radiance support changes (core/Support::SYSTEM_ONLY; owner, 2026-11-09):
     * posting a notice, and the Settings tabs that stay Radiance support's (SETTINGS_TABS on core/SettingsTabs::SUPPORT:
     * BIR setup on Tax, Email on Setup). Offered to the system user alone; the rest read and acknowledge notices
     * (acknowledge), and Backup still downloads (backup)
     */
    public const SYSTEM_ONLY = ['notices', 'bir-setup', 'settings-email'];
    /** A place in a tutorial worth picking up from (#224): from 5 s in; a tutorial is a few minutes at most */
    public const RESUME_MIN = 5.0;
    public const RESUME_MAX = 3600.0;

    /** The tutorials of the person (their modules), in the catalogue's order, the ones whose video is here */
    public static function for_person(object $db, int $person_id): array
    {
        // each screen asked once (a list of people asks for every row: Employees' Certified, #162)
        $has = [];
        $may = static function (string $module) use ($db, $person_id, &$has): bool {
            return $module === '' || ($has[$module] ??= Grants::has_module($db, $person_id, $module));
        };

        $system = null;
        $tabs = [];

        return array_values(array_filter(array_keys(self::ALL), static function (string $id) use ($db, $person_id, $may, &$system, &$tabs): bool {
            if (self::video($id) === null || !$may(self::ALL[$id][0]) || !self::shop_has($db, $id)) {
                return false;
            }
            // a Settings tab's: whoever may save it (core/SettingsTabs, #320)
            $tab = self::SETTINGS_TABS[$id] ?? null;
            if ($tab !== null) {
                return $tabs[$tab] ??= SettingsTabs::may_edit($db, $person_id, $tab);
            }

            return !in_array($id, self::SYSTEM_ONLY, true) || ($system ??= Support::edits_modules($db, $person_id));
        }));
    }

    /**
     * A tutorial about something the shop may not have: one about a feature the admin has off for the shop (#326,
     * core/Features::TUTORIALS) never; moving stock between branches needs two branches, a quote or an invoice needs them
     * turned on (Settings > Invoice), the time clock its switch on (Settings > Time clock, #210) and phones able to time in
     * (#344, TimeClock::PHONES_PAUSED); the others always
     */
    private static function shop_has(object $db, string $id): bool
    {
        if (!Features::tutorial_on($id)) {
            return false;
        }

        return match ($id) {
            'transfer' => (int) $db->value('SELECT COUNT(*) FROM {stock_locations} WHERE deleted = 0') > 1,
            'quote-invoice' => AppConfig::enabled('invoice_enable'),
            'time-clock' => TimeClock::on($db) && !TimeClock::PHONES_PAUSED,
            default => true,
        };
    }

    /**
     * Where the person stopped in each tutorial (#224): tutorial => the second reached, none for one never started or
     * finished (the end clears it); [] where the shop's file has no table yet (before migration 0040)
     * @return array<string, float>
     */
    public static function progress(object $db, int $person_id): array
    {
        try {
            $rows = $db->select('SELECT tutorial, seconds FROM {rpos_tutorial_progress} WHERE person_id = :p', ['p' => $person_id]);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['tutorial']] = (float) $row['seconds'];
        }

        return $out;
    }

    /** The second the person reached in a tutorial, kept; 0 (the end, or Start over) forgets it */
    public static function save_progress(object $db, int $person_id, string $id, float $seconds, string $now): void
    {
        if (!isset(self::ALL[$id]) || !is_finite($seconds)) {
            return;
        }
        if ($seconds < self::RESUME_MIN) {
            $db->exec('DELETE FROM {rpos_tutorial_progress} WHERE person_id = :p AND tutorial = :t', ['p' => $person_id, 't' => $id]);

            return;
        }
        $db->exec('INSERT INTO {rpos_tutorial_progress} (person_id, tutorial, seconds, updated_at) VALUES (:p, :t, :s, :at)'
            . ' ON CONFLICT (person_id, tutorial) DO UPDATE SET seconds = excluded.seconds, updated_at = excluded.updated_at',
            ['p' => $person_id, 't' => $id, 's' => round(min($seconds, self::RESUME_MAX), 1), 'at' => $now]);
    }

    /** The tutorial after this one in the person's list (the Tutorials page's order), null after the last (#224) */
    public static function next(object $db, int $person_id, string $id): ?string
    {
        $mine = self::for_person($db, $person_id);
        $at = array_search($id, $mine, true);

        return $at === false ? null : ($mine[$at + 1] ?? null);
    }

    /** "1:05" for 65 seconds, as the player shows a time */
    public static function clock(float $seconds): string
    {
        $s = max(0, (int) floor($seconds));

        return intdiv($s, 60) . ':' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);
    }

    /** The person's tutorials about a page (module) */
    public static function on_page(object $db, int $person_id, string $module): array
    {
        return array_values(array_filter(self::for_person($db, $person_id), static fn (string $id): bool => in_array($module, self::ALL[$id][1], true)));
    }

    /**
     * The video's path under public/, or null when it is not here (not recorded yet): the one in the person's language
     * (owner, 2026-10-28: "the training videos are still in tagalog even if we changed to english", #142), <id>.en.mp4
     * on English screens, else the Taglish one (<id>.mp4, the first recordings)
     */
    public static function video(string $id): ?string
    {
        return self::file($id, 'mp4');
    }

    public static function poster(string $id): ?string
    {
        return self::file($id, 'jpg');
    }

    /**
     * Whether the video has Sinag's voice (#145): until it does, it plays as before (muted, looped, like a GIF), so no
     * "Turn on Sinag's voice" is offered for a silent one. An MP4 made with +faststart has its track list first; a track
     * of sound is named "soun" there.
     */
    public static function voiced(string $id): bool
    {
        $video = self::video($id);
        if ($video === null) {
            return false;
        }

        return self::has_voice((string) file_get_contents(dirname(__DIR__) . '/public/' . $video, false, null, 0, 262144));
    }

    /** an MP4's first bytes say it has a sound track (its handler "soun") */
    public static function has_voice(string $head): bool
    {
        return preg_match('/hdlr.{8}soun/s', $head) === 1;
    }

    /** Whether Sinag speaks the page's language in the video (false: the Taglish one stands in for it) */
    public static function in_language(string $id): bool
    {
        return self::mark() === '' || (isset(self::ALL[$id]) && is_file(self::dir() . '/' . $id . self::mark() . '.mp4'));
    }

    /** A tutorial's language keys' stem: rpos_tutorial_<id with _> */
    public static function key(string $id): string
    {
        return 'rpos_tutorial_' . str_replace('-', '_', $id);
    }

    /**
     * Its steps, as Sinag says them in the video
     * @return list<string>
     */
    public static function steps(string $id): array
    {
        return array_values(array_filter(array_map('trim', explode('|', Lang::line(self::key($id) . '_steps'))), static fn (string $s): bool => $s !== ''));
    }

    private static function file(string $id, string $ext): ?string
    {
        if (!isset(self::ALL[$id])) {
            return null;
        }
        foreach (array_unique([self::mark(), '']) as $mark) {
            if (is_file(self::dir() . '/' . $id . $mark . '.' . $ext)) {
                return 'images/tutorials/' . $id . $mark . '.' . $ext;
            }
        }

        return null;
    }

    /** The files' language mark: '' Taglish, '.en' English (Lang::code(): the person's language, else the shop's) */
    private static function mark(): string
    {
        return Lang::code() === 'tl-PH' ? '' : '.en';
    }

    private static function dir(): string
    {
        return dirname(__DIR__) . '/public/images/tutorials';
    }
}
