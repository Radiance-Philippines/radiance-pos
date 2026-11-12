<?php
namespace Radiance;

/**
 * Help / FAQ (owner, 2026-10-30: "add help / faq"; #170). Owner's dialog: a Help button in the top bar opens the Help
 * page (the questions, a search box, the tutorials, how to reach Radiance); the questions are shown by the person's
 * screens, as the tutorials are; written from how POS v3 really works, reviewed by the owner on demo; and a few on the
 * sign-in page for whoever cannot sign in yet (modules/login/views/signin.php).
 * Their words: language/<code>/rpos_help_lang.php (rpos_help_q_<id>, rpos_help_a_<id>, the answer's paragraphs
 * separated by |). The page: modules/help.
 */
final class Help
{
    /**
     * id => [the module it needs ('' anyone signed in), its group, the tutorials it points to (core/Tutorials ids)];
     * in the groups' order (GROUPS), as the page shows them
     */
    public const ALL = [
        'ring-sale' => ['sales', 'cashier', ['benta']],
        'not-found' => ['sales', 'cashier', []],
        'sc-pwd' => ['sales', 'cashier', ['sc-pwd']],
        'not-covered' => ['sales', 'cashier', ['special-discounts']],
        'gcash' => ['sales', 'cashier', []],
        'return' => ['sales', 'cashier', ['return']],
        'mistake' => ['sales', 'cashier', ['void']],
        'hold' => ['sales', 'cashier', ['suspend']],
        'reprint' => ['sales', 'cashier', ['reprint', 'email-receipt']],
        'change-price' => ['sales', 'cashier', []],
        'own-sales' => ['sales', 'cashier', []],
        'no-branch' => ['sales', 'cashier', []],
        'no-machine' => ['sales', 'cashier', []],
        'shortcuts' => ['sales', 'cashier', ['shortcuts']],
        'gift-card' => ['giftcards', 'cashier', ['giftcard']],
        'quote' => ['sales', 'cashier', ['quote-invoice']],
        'opening' => ['cashups', 'cash', ['cash-count']],
        'cash-count' => ['cashups', 'cash', ['cash-count']],
        'short-over' => ['cashups', 'cash', []],
        'gcash-closing' => ['cashups', 'cash', []],
        'closed-count' => ['cashups', 'cash', []],
        'branch-count' => ['cashups', 'cash', []],
        'remittance' => ['', 'cash', ['remittance']],
        'add-stock' => ['items', 'stock', ['receiving', 'update-stock']],
        'new-item-stock' => ['items', 'stock', ['new-item']],
        'why-stock' => ['items', 'stock', ['stock-card']],
        'damaged' => ['items', 'stock', ['update-stock', 'return-to-supplier']],
        'what-to-order' => ['receivings', 'stock', ['supplier-order']],
        'short-delivery' => ['receivings', 'stock', ['receive-order']],
        'receiving-fix' => ['receivings', 'stock', ['receiving-fix']],
        'transfer' => ['receivings', 'stock', ['transfer']],
        'papers' => ['receivings', 'stock', ['supplier-papers']],
        'acknowledge' => ['notices', 'stock', ['acknowledge']],
        'labels' => ['items', 'stock', ['barcodes']],
        'import' => ['items', 'stock', ['items-import']],
        'vat-exempt' => ['items', 'stock', []],
        'new-customer' => ['customers', 'customers', ['customers']],
        'points' => ['customers', 'customers', ['settings-reward']],
        'new-employee' => ['employees', 'owner', ['employees']],
        'their-password' => ['employees', 'owner', []],
        'profit' => ['reports', 'owner', ['reports']],
        'expenses' => ['expenses', 'owner', ['expenses']],
        'recurring' => ['expenses', 'owner', []],
        'who-did' => ['config', 'owner', ['activity-log']],
        'ask-opening' => ['config', 'owner', ['settings-cash']],
        'backup' => ['config', 'owner', ['backup']],
        'nte' => ['employees', 'owner', ['nte']],
        'training' => ['config', 'owner', ['training']],
        'bir-forms' => ['reports', 'bir', ['bir-z', 'bir-books']],
        'z-reading' => ['reports', 'bir', ['bir-z']],
        'bir-badge' => ['config', 'bir', ['bir-setup']],
        'bir-machine' => ['config', 'bir', ['bir-setup']],
        'password' => ['', 'account', ['profile']],
        'dark' => ['', 'account', []],
        'chat' => ['', 'account', ['chat']],
        'tell-everyone' => ['', 'account', ['notices']],
        'certified' => ['', 'account', []],
        'refer' => ['', 'account', []],
        // Radiance Kasama, the phone app (#172, #173); each person links their own phone (#194). Kasama retired (#344,
        // core/Phones::RETIRED): kasama-retired in place of link-phone; phones can't time in (TimeClock::PHONES_PAUSED):
        // time-clock-paused in place of time-clock
        'link-phone' => ['', 'account', []],
        'kasama-retired' => ['', 'account', []],
        'time-clock' => ['', 'account', []],
        'time-clock-paused' => ['', 'account', []],
        'updating' => ['', 'account', []],
    ];
    public const GROUPS = ['cashier', 'cash', 'stock', 'customers', 'owner', 'bir', 'account'];

    /** The sign-in page's questions, for whoever cannot sign in yet */
    public const SIGNIN = ['forgot', 'wrong', 'wrong-shop', 'closed'];

    /** The questions of the person (their modules), in the catalogue's order */
    public static function for_person(object $db, int $person_id): array
    {
        $has = [];
        $may = static function (string $module) use ($db, $person_id, &$has): bool {
            return $module === '' || ($has[$module] ??= Grants::has_module($db, $person_id, $module));
        };

        return array_values(array_filter(array_keys(self::ALL), static fn (string $id): bool => $may(self::ALL[$id][0]) && self::shop_has($db, $person_id, $id)));
    }

    /**
     * A question about something the shop may not have: one about a feature the admin has off for the shop (#326,
     * core/Features::HELP) never; a branch's own cash count and moving stock need two branches, a quote needs it turned on
     * (Settings > Invoice), the time clock too (Settings > Time clock), the badges their exams, Refer & earn a person of
     * the shop's; the others always
     */
    private static function shop_has(object $db, int $person_id, string $id): bool
    {
        if (!Features::help_on($id)) {
            return false;
        }

        return match ($id) {
            'branch-count', 'transfer' => (int) $db->value('SELECT COUNT(*) FROM {stock_locations} WHERE deleted = 0') > 1,
            'quote' => AppConfig::enabled('invoice_enable'),
            'certified' => Certification::ready($db) && Certification::roles($db, $person_id) !== [],
            // Refer & earn (#171): the shop's people, not Radiance support
            'refer' => !Support::is($db, $person_id),
            // linking a phone, or what took Radiance Kasama's place (#344): one of the two, by core/Phones::RETIRED
            'link-phone' => !Phones::RETIRED,
            'kasama-retired' => Phones::RETIRED,
            // timing in and out: while the shop's time clock is on (#210, Settings > Time clock); while phones can't time
            // in (#344, TimeClock::PHONES_PAUSED), why not, in its place
            'time-clock' => TimeClock::on($db) && !TimeClock::PHONES_PAUSED,
            'time-clock-paused' => TimeClock::on($db) && TimeClock::PHONES_PAUSED,
            default => true,
        };
    }

    /** The person's questions by group: group => ids, the empty groups left out */
    public static function groups(array $ids): array
    {
        $out = [];
        foreach (self::GROUPS as $group) {
            $in = array_values(array_filter($ids, static fn (string $id): bool => self::ALL[$id][1] === $group));
            if ($in !== []) {
                $out[$group] = $in;
            }
        }

        return $out;
    }

    /** A question's language keys' stem: rpos_help_<id with _> (its question _q, its answer _a) */
    public static function key(string $id): string
    {
        return 'rpos_help_' . str_replace('-', '_', $id);
    }

    /** The sign-in page's question's stem: rpos_help_signin_<id with _> */
    public static function signin_key(string $id): string
    {
        return 'rpos_help_signin_' . str_replace('-', '_', $id);
    }

    /**
     * An answer's paragraphs
     * @return list<string>
     */
    public static function paragraphs(string $line): array
    {
        return array_values(array_filter(array_map('trim', explode('|', $line)), static fn (string $p): bool => $p !== ''));
    }
}
