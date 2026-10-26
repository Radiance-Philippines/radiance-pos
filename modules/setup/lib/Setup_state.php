<?php
/**
 * When the shop's setup shows, and its steps (#91 the setup of a new shop, #95 the setup check of a running one).
 *
 * Owner, 2026-10-25: "fresh install setup wizard dapat muna ang lalabas" (#91), "for the setup wizard you are only
 * allowed to deploy on test isntance", "reconcile setup wizard for old shops???" (#95). So:
 * - nothing shows unless the shop's own setting rpos_setup_wizard is '1' (no shop has it, no migration and no new shop
 *   writes it: Radiance turns it on for the "test" shop by hand);
 * - a shop is FRESH while it has never had a sale (any sales row: completed, suspended, quote, canceled) and never a
 *   receiving, and its setup is not marked done (rpos_setup_done: "done" when the admin finishes, "skipped" when they
 *   choose Skip setup). A fresh shop's admin (the "config" grant) is sent to the setup on every page they open until
 *   then; "Later" leaves it for this sign-in only (anyone, so Radiance's "super" can always look around);
 * - a shop that is not fresh (it sells) is NEVER sent anywhere: its admin may open the same steps as the setup
 *   check, from a banner or from Settings, pre-filled with the shop's settings, its problems first; finishing it
 *   records rpos_setup_checked_at. Selling is never blocked;
 * - the sign-in, the Radiance Store bridge, the live stream, Settings, Taxes and the setup itself are never behind it.
 * Plain PHP: the settings, the request and the session come in; the database through the callables.
 */
final class Setup_state
{
    /** The shop's own switch: '1' shows the setup (and the setup check); anything else, nothing */
    public const FLAG = 'rpos_setup_wizard';

    /** "done" or "skipped" once the new shop's setup is over (empty: not yet) */
    public const DONE = 'rpos_setup_done';

    /** When a running shop's setup check was last finished (Y-m-d H:i:s) */
    public const CHECKED = 'rpos_setup_checked_at';

    /** This sign-in only: the admin chose Later */
    public const LATER = 'rpos_setup_away';

    /**
     * Modules the setup never stands in front of: itself and the screens it sends to (Settings, Taxes: a non-VAT shop
     * removes the install's 12% VAT there), signing in and out, Radiance support's pass (modules/sso), the Radiance
     * Store bridge, the live stream
     */
    public const PASS = ['setup', 'config', 'taxes', 'login', 'sso', 'radiance_sync', 'live'];

    /**
     * The steps, in order: id => [title key, intro key, the Settings sections it shows (modules/config/views/sections),
     * which setup it is part of: 'both', 'wizard' (a new shop only), 'check' (a running shop only), whether the new
     * shop's setup may leave it for later, Sinag's tip beside the step (#108: what the step is for and what to have at
     * hand)]
     */
    public const STEPS = [
        'overview' => ['rpos_setup_step_overview', 'rpos_setup_step_overview_intro', [], 'check', false, 'rpos_setup_tip_overview'],
        'business' => ['rpos_setup_step_business', 'rpos_setup_step_business_intro', ['info_business'], 'both', false, 'rpos_setup_tip_business'],
        'bir' => ['rpos_setup_step_bir', 'rpos_setup_step_bir_intro', ['bir_business', 'bir_machine'], 'both', true, 'rpos_setup_tip_bir'],
        'vat' => ['rpos_setup_step_vat', 'rpos_setup_step_vat_intro', ['bir_vat'], 'both', false, 'rpos_setup_tip_vat'],
        'receipt' => ['rpos_setup_step_receipt', 'rpos_setup_step_receipt_intro', ['receipt_basics'], 'both', false, 'rpos_setup_tip_receipt'],
        'cash' => ['rpos_setup_step_cash', 'rpos_setup_step_cash_intro', ['cash_open'], 'both', false, 'rpos_setup_tip_cash'],
        'location' => ['rpos_setup_step_location', 'rpos_setup_step_location_intro', [], 'wizard', false, 'rpos_setup_tip_location'],
        'language' => ['rpos_setup_step_language', 'rpos_setup_step_language_intro', ['locale_language'], 'both', false, 'rpos_setup_tip_language'],
    ];

    /**
     * Sinag's face beside a step (#108): "oops" when the step's save was refused, worried while it has problems,
     * happy when it passes (public/css/rpos-toast.css draws the faces)
     */
    public static function face(array $problems, array $errors): string
    {
        return $errors !== [] ? 'danger' : ($problems !== [] ? 'warning' : 'success');
    }

    /** The switch is on (the "test" shop, set by Radiance) */
    public static function enabled(array $config): bool
    {
        return trim((string) ($config[self::FLAG] ?? '')) === '1';
    }

    /** The new shop's setup is over (finished or skipped) */
    public static function done(array $config): bool
    {
        return trim((string) ($config[self::DONE] ?? '')) !== '';
    }

    /**
     * A shop that has never sold and never received
     * @param object $db modules/db Db (value())
     */
    public static function fresh(object $db): bool
    {
        return $db->value('SELECT 1 FROM {sales} LIMIT 1') === null && $db->value('SELECT 1 FROM {receivings} LIMIT 1') === null;
    }

    /** 'wizard' (a fresh shop whose setup is not over) or 'check' (any other shop) */
    public static function mode(array $config, bool $fresh): string
    {
        return $fresh && !self::done($config) ? 'wizard' : 'check';
    }

    /** The step ids of a mode, in order */
    public static function steps(string $mode): array
    {
        return array_keys(array_filter(self::STEPS, static fn (array $s): bool => $s[3] === 'both' || $s[3] === $mode));
    }

    /** The step after / before $step in $mode, null at the end */
    public static function next(string $mode, string $step, int $by = 1): ?string
    {
        $steps = self::steps($mode);
        $at = array_search($step, $steps, true);

        return $at === false ? null : ($steps[$at + $by] ?? null);
    }

    /**
     * A browser opening a page (not HTMX, not a script's fetch, not an image or a download): Sec-Fetch-Mode navigate,
     * or, from a browser that does not send it, a request that accepts HTML
     */
    public static function navigation(array $server): bool
    {
        if (($server['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !empty($server['HTTP_HX_REQUEST'])) {
            return false;
        }
        $mode = (string) ($server['HTTP_SEC_FETCH_MODE'] ?? '');
        if ($mode !== '') {
            return $mode === 'navigate' && in_array((string) ($server['HTTP_SEC_FETCH_DEST'] ?? 'document'), ['document', ''], true);
        }

        return str_contains((string) ($server['HTTP_ACCEPT'] ?? ''), 'text/html');
    }

    /**
     * Whether this request is sent to the new shop's setup: a page opened by a signed-in person who has not chosen
     * Later, on a shop whose switch is on and whose setup is not over, by someone with the "config" grant, while the
     * shop is fresh. The cheap tests first: with the switch off (every shop) nothing is asked of the database.
     * @param callable(): bool $may_configure the person holds "config"
     * @param callable(): bool $fresh Setup_state::fresh()
     */
    public static function sends(array $config, array $server, array $session, string $module, callable $may_configure, callable $fresh): bool
    {
        return self::enabled($config)
            && !self::done($config)
            && !in_array(strtolower($module), self::PASS, true)
            && (int) ($session['rpos_person_id'] ?? 0) > 0
            && empty($session[self::LATER])
            && self::navigation($server)
            && $may_configure()
            && $fresh();
    }

    /**
     * Whether the top of every page offers the setup check (#95): the switch on, a person with "config", a shop that is
     * not in its new-shop setup, and the check never finished
     */
    public static function offers_check(array $config, bool $may_configure, callable $fresh): bool
    {
        return self::enabled($config) && $may_configure && trim((string) ($config[self::CHECKED] ?? '')) === ''
            && self::mode($config, $fresh()) === 'check';
    }
}
