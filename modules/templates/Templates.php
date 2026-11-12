<?php
require_once dirname(__DIR__) . '/table/Table_list.php';

/**
 * The Radiance layout (the header and the footer), as Trongate
 * templates: $this->templates->radiance($data) draws the top bar, the module menu, the page
 * (view_module / view_file, as display() finds it) and the aurora footer.
 * The top bar's Profile, My Remittance and Notice buttons open modules/home's dialogs in the slide-over dialog
 * (modules/table), which the layout prints at the end of every page unless the page already did (Table::dialog()
 * gives it once per request).
 * Not reachable by URL (block_url).
 */
class Templates extends Trongate
{
    public function __construct(?string $module_name = null)
    {
        parent::__construct($module_name);
        block_url('templates');
    }

    public function radiance(array $data): void
    {
        $db = new Db();
        $person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        $data['rpos_user'] = $db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $person_id]) ?? ['first_name' => '', 'last_name' => ''];
        // linked mode (C-076): a module Radiance Store manages leaves the menu and the home / office grid, and the banner
        // says selling continues here
        // one menu on every page, Office's pages too (#193; owner, 2026-11-01: "Same menu everywhere"): the main menu
        $data['rpos_menu'] = Guard::menu_without_locked(\Radiance\Grants::menu_with_home($db, $person_id, 'home'));
        // a new shop's setup comes first (modules/setup, #91): no module menu while it shows
        if (!empty($data['rpos_bare'])) {
            $data['rpos_menu'] = [];
        }
        // the setup check of a running shop (#95): offered at the top of every page to its admin until it is finished,
        // only on a shop whose own switch is on (rpos_setup_wizard = '1'); nothing is read with the switch off
        $data['rpos_check_banner'] = false;
        if (\Radiance\AppConfig::get('rpos_setup_wizard') === '1' && empty($data['rpos_bare']) && (string) ($data['view_module'] ?? '') !== 'setup') {
            require_once dirname(__DIR__) . '/setup/lib/Setup_state.php';
            $data['rpos_check_banner'] = \Setup_state::offers_check(
                ['rpos_setup_wizard' => '1', 'rpos_setup_done' => \Radiance\AppConfig::get('rpos_setup_done'), 'rpos_setup_checked_at' => \Radiance\AppConfig::get('rpos_setup_checked_at')],
                // the setup saves Settings: offered to whoever may save a step of it (core/SettingsTabs::may_open_setup)
                $person_id > 0 && \Radiance\Grants::has($db, $person_id, 'config') && \Radiance\SettingsTabs::may_open_setup($db, $person_id),
                static fn (): bool => \Setup_state::fresh($db)
            );
        }
        if (isset($data['modules']) && is_array($data['modules'])) {
            $data['modules'] = Guard::menu_without_locked($data['modules']);
        }
        $data['rpos_linked'] = Guard::linked();
        // Radiance support's session (#124, core/Support): its banner on every page, with the admin's email
        $data['rpos_support'] = \Radiance\Support::signed_in($db) ? \Radiance\Support::email() : null;
        // an access key's session (#213, core/AccessKey): its bar on every page, whose key it is and when the access ends
        $data['rpos_access_key'] = null;
        if (\Radiance\AccessKey::signed_in($db)) {
            $until = (int) ($_SESSION[\Radiance\AccessKey::SESSION_UNTIL] ?? 0);
            $data['rpos_access_key'] = ['label' => (string) \Radiance\AccessKey::label(), 'until' => $until,
                'when' => date('M j, Y g:i A', $until), 'left' => \Radiance\AccessKey::left($until, time()), 'soon' => $until - time() < 3600];
        }
        // Radiance support's Investigation (#131, modules/investigation): on its own menu only, last
        if ($data['rpos_support'] !== null && empty($data['rpos_bare'])) {
            $data['rpos_menu'][] = ['module_id' => 'investigation', 'name_lang_key' => 'module_investigation', 'desc_lang_key' => 'module_investigation_desc', 'sort' => 999];
        }
        // viewing the shop as an employee (#130): whom, on the same bar, with Itigil and Bumalik sa admin
        $rpos_as = \Radiance\Support::viewing();
        $data['rpos_viewing'] = $rpos_as > 0 ? ['email' => \Radiance\Support::email(),
            'name' => (string) ($db->value("SELECT TRIM(first_name || ' ' || last_name) FROM {people} WHERE person_id = :id", ['id' => $rpos_as]) ?? '')] : null;
        $data['rpos_bir_badge'] = self::bir_badge($db, $person_id);
        // the menu item marked open: the module of the address, or the one a page belongs to (the orders: Receivings)
        $data['rpos_current'] = (string) ($data['menu_module'] ?? '') !== '' ? (string) $data['menu_module'] : (strtolower(explode('?', (string) (SEGMENTS[1] ?? DEFAULT_MODULE))[0]) ?: DEFAULT_MODULE);
        // the menu item lit (#193): the page's own, else Office for a page reached from Office (its modules, the time
        // clock, phones, the activity log, the free training)
        $menu_ids = array_column($data['rpos_menu'], 'module_id');
        $data['rpos_menu_current'] = $data['rpos_current'];
        if (!in_array($data['rpos_current'], $menu_ids, true) && in_array('office', $menu_ids, true)
            && (in_array($data['rpos_current'], ['timesheet', 'phones', 'activity_log', 'training'], true)
                || in_array($data['rpos_current'], array_column(\Radiance\Grants::menu($db, $person_id, 'office'), 'module_id'), true))) {
            $data['rpos_menu_current'] = 'office';
        }
        // the tutorials (#103): Sinag offers the page's under the top bar (modules/tutorials/views/offer.php), the footer
        // links to all of the person's; none while a new shop's setup shows
        $data['rpos_tutorials'] = $person_id > 0 && empty($data['rpos_bare']) ? \Radiance\Tutorials::on_page($db, $person_id, $data['rpos_current']) : [];
        // the time clock on this PC (#202): the top bar's Time clock opens its QR for a minute
        $data['rpos_clock'] = $person_id > 0 && empty($data['rpos_bare']) ? \Radiance\TimeClock::this_pc($db, $_COOKIE) : null;
        if ($data['rpos_clock'] !== null) {
            \Radiance\Lang::load('rpos_clock');
        }
        // once a sign-in (#222): Sinag's start on the first whole page after it (never in a page swap or an htmx answer)
        $data['rpos_start'] = !empty($_SESSION['rpos_start']) && empty($_SERVER['HTTP_HX_REQUEST']) && empty($_SERVER['HTTP_X_RPOS_BOOST']);
        if ($data['rpos_start']) {
            unset($_SESSION['rpos_start']);
        }
        // a toast on the first whole page after a round away (modules/login PAGE_TOAST: Google linked, a new password)
        $data['rpos_page_toast'] = null;
        if (is_array($_SESSION['rpos_page_toast'] ?? null) && empty($_SERVER['HTTP_HX_REQUEST'])) {
            $data['rpos_page_toast'] = $_SESSION['rpos_page_toast'];
            unset($_SESSION['rpos_page_toast']);
        }
        // a shop's admin still on the password the shop was made with (#331, core/NewPassword): the modal on every whole page
        // of a sign-in that marked the session, until it is saved or put off ("Remind me later"); never in a page swap or an
        // htmx answer (it sits outside #rpos-page), and gone once the password was set another way (Profile, another browser)
        $data['rpos_new_password'] = null;
        if (!empty($_SESSION[\Radiance\NewPassword::SESSION]) && empty($_SERVER['HTTP_HX_REQUEST']) && empty($_SERVER['HTTP_X_RPOS_BOOST'])) {
            if (\Radiance\NewPassword::due($db, $person_id)) {
                $base = (string) parse_url(BASE_URL, PHP_URL_PATH);
                $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
                $name = trim(($data['rpos_user']['first_name'] ?? '') . ' ' . ($data['rpos_user']['last_name'] ?? ''));
                $data['rpos_new_password'] = [
                    'name' => $name !== '' ? $name : (string) ($db->value('SELECT username FROM {employees} WHERE person_id = :p', ['p' => $person_id]) ?? ''),
                    'error' => is_string($_SESSION[\Radiance\NewPassword::ERROR] ?? null) ? $_SESSION[\Radiance\NewPassword::ERROR] : '',
                    // the page it is on, for Save and "Remind me later" to come back to (modules/login back())
                    'back' => $base !== '' && str_starts_with($path, $base) ? substr($path, strlen($base)) : '',
                ];
            } else {
                unset($_SESSION[\Radiance\NewPassword::SESSION]);
            }
            unset($_SESSION[\Radiance\NewPassword::ERROR]);
        }
        $data['rpos_tutorials_any'] = $person_id > 0 && empty($data['rpos_bare']) && \Radiance\Tutorials::for_person($db, $person_id) !== [];
        // the page's own name for Sinag's offer, "Watch how to use <page>" (#179; owner, 2026-10-31, of "Want to see how it
        // is done?": "ang alin???"): the page's title, else its module's name on the menu
        $data['rpos_page_name'] = trim(html_entity_decode(strip_tags((string) ($data['title'] ?? '')), ENT_QUOTES, 'UTF-8'));
        if ($data['rpos_page_name'] === '') {
            $data['rpos_page_name'] = \Radiance\Lang::line('module_' . $data['rpos_current']);
        }
        // Sinag's update notice (#129, ts/rpos-update.ts): this page's release, where its line's release state is
        // read, and her words in the person's language
        $data['rpos_update'] = self::update_meta();
        $data['rpos_company'] = \Radiance\AppConfig::get('company');
        $data['rpos_now'] = date($this->date_format(\Radiance\AppConfig::get('dateformat', 'm/d/Y') . ' ' . \Radiance\AppConfig::get('timeformat', 'h:i:s A')));
        // the top bar's Notice and Chat counts, and where the live stream starts (core/Badges, core/Events; #27); the Notice
        // and Chat buttons only while the admin has them on for the shop (#326, core/Features)
        $data['rpos_badges'] = \Radiance\Badges::counts($db, $person_id);
        $data['rpos_has'] = ['notices' => \Radiance\Features::on('notices'), 'chat' => \Radiance\Features::on('chat')];
        // a co-worker's card on hovering their name (chat/person, #73): for people with Employees or Reports
        $data['rpos_person_card'] = $person_id > 0 && (\Radiance\Grants::has_module($db, $person_id, 'employees') || \Radiance\Grants::has_module($db, $person_id, 'reports'))
            ? rpos_url('chat/person/') : '';
        $data['rpos_live'] = \Radiance\AppConfig::get('rpos_live', '1') !== '0' && $person_id > 0
            ? ['url' => rpos_url('live'), 'after' => \Radiance\Events::latest($db, $person_id), 'key' => (defined('RPOS_TENANT') ? RPOS_TENANT : 'local') . ':' . $person_id,
                'me' => $person_id, 'notice_list' => rpos_url('home/notice_list'), 'notice_panel' => rpos_url('home/panel/notices'), 'labels' => self::live_labels(),
                'presence' => self::presence($db, $person_id)]
                + self::live_hub($person_id)
            : null;
        $this->render('radiance', $data);
    }

    /** Sinag's update notice (#129) on a page: its release, where its line's state is read, her words (the sign-in page too) */
    public static function update_meta(): array
    {
        return ['release' => \Radiance\Release::id()] + \Radiance\Release::notice_source(BASE_URL) + ['words' => self::update_words()];
    }

    /** Sinag's words in the update notice (#129, language/<code>/rpos_update_lang.php) */
    private static function update_words(): array
    {
        \Radiance\Lang::load('rpos_update');
        $words = [];
        foreach (['title', 'text', 'hold', 'done_title', 'done_text', 'slow', 'refresh'] as $key) {
            $words[$key] = \Radiance\Lang::line('rpos_update_' . $key);
        }

        return $words;
    }

    /**
     * The footer's "BIR Compliant" badge (#100): earned, for everyone; "! BIR setup · N to fix" only for who may fix it
     * (the "config" grant), opening the setup check where the shop has it, else Settings > Tax; nothing for others.
     * Kept in the session for a while (Store::bir_badge_cached); never breaks a page.
     * @return array{ok: bool, count: int, href: string|null}|null
     */
    private static function bir_badge(object $db, int $person_id): ?array
    {
        if ($person_id <= 0) {
            return null;
        }
        try {
            require_once dirname(__DIR__) . '/config/lib/Store.php';
            $badge = \RposConfig\Store::bir_badge_cached($db, $_SESSION);
            $shown = \RposConfig\Checks::badge_view($badge, !$badge['ok'] && \Radiance\Grants::has($db, $person_id, 'config'));
            if ($shown === null) {
                return null;
            }

            // the badge's checks are the Tax tab's: whoever saves it fixes them in the setup; the rest see what is missing on
            // Settings > Tax (core/SettingsTabs)
            $setup = \Radiance\AppConfig::get('rpos_setup_wizard') === '1' && \Radiance\SettingsTabs::may_edit($db, $person_id, 'tax');

            return $shown + ['href' => $shown['ok'] ? null : rpos_url($setup ? 'setup' : 'config/tab/tax')];
        } catch (\Throwable $e) {
            error_log('radiance-pos: the BIR badge could not be worked out: ' . $e->getMessage());

            return null;
        }
    }

    /** The live hub's line for this screen when the shop uses it (modules/live/lib/Live_hub), and where a new ticket comes from */
    private static function live_hub(int $person_id): array
    {
        require_once dirname(__DIR__) . '/live/lib/Live_hub.php';
        $config = Live_hub::enabled() ? Live_hub::config() : null;
        if ($config === null || !defined('RPOS_TENANT')) {
            return [];
        }

        return ['hub' => Live_hub::stream_url($config, RPOS_TENANT, $person_id), 'ticket' => rpos_url('live/ticket')];
    }

    /**
     * Who is online in the chat (#105, ts/rpos-presence.ts): where the heartbeat goes, whether this person sends
     * one (not Radiance support, core/Support: never shown as online), how often, and how often the open chat looks again
     * @return array{url: string, beat: bool, every: int, poll: int}
     */
    private static function presence(object $db, int $person_id): array
    {
        require_once dirname(__DIR__) . '/chat/lib/Chat_presence.php';

        // nor while Radiance support views the shop as someone (#130): that person is not online; nor without the chat (#326)
        return ['url' => rpos_url('chat/presence'), 'beat' => !\Radiance\Support::is($db, $person_id) && \Radiance\Support::viewing() === 0 && \Radiance\Features::on('chat'),
            'every' => Chat_presence::BEAT_SECONDS, 'poll' => Chat_presence::POLL_SECONDS];
    }

    /** The live toasts' wording (rpos-chat.js) */
    private static function live_labels(): array
    {
        \Radiance\Lang::load('rpos_chat');

        return ['notice' => \Radiance\Lang::line('rpos_live_new_notice'), 'mentioned' => \Radiance\Lang::line('rpos_chat_mentioned_you')];
    }

    public function error_404(): void
    {
        http_response_code(404);
        $this->render('error_404', []);
    }

    /** The shop keeps PHP date() formats already; this only guards an empty value */
    private function date_format(string $format): string
    {
        return trim($format) === '' ? 'm/d/Y h:i:s A' : $format;
    }

    private function render(string $view, array $data): void
    {
        extract($data, EXTR_SKIP);
        require __DIR__ . '/views/' . $view . '.php';
    }
}
