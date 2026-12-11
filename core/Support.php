<?php
namespace Radiance;

/**
 * Radiance support: the operator account Radiance keeps in every shop, the employee named "super" (#124; owner,
 * 2026-10-26: "switch to sso. i don't know how but allow me only me as the system user / super seperate account from
 * their db").
 *
 * - Who it is, the one definition every rule reads (is(), person_id()): the employee whose username is "super" (any
 *   case: the column is NOCASE, so only one can exist) and who is not deleted. It is person 1 in every shop so far
 *   (register C-031..C-034 said person 1, C-051 / C-115 said the username; both now read this).
 * - It never signs in with a password (core/Auth refuses the name; its stored password is UNUSABLE_HASH, migrations/0021,
 *   deploy/new-shop-seed.sql). It signs in only through a pass that admin.radianceph.com signs for one shop
 *   (core/SupportPass, modules/sso), and that session carries SESSION = the admin's email.
 * - That session lasts at most IDLE seconds without a request and ABSOLUTE seconds in all (check_session(), run by
 *   modules/guard on every request); a "super" session without the flag (one signed in with a password before this
 *   release) is ended.
 * - It is left out of the shop's people: the Employees list and its look-up, and the pickers (chat, mentions, presence,
 *   the co-worker card, notices, the receiving's, sale's and expense's employee); its past sales and activity stay.
 * - It may view the shop as one of its employees (#130; owner, 2026-10-27: "mag add ng impersonate button"; dialog:
 *   "See only, no changes"): the session's person becomes that employee (their menus, pages and numbers), super kept
 *   as VIEW_SELF; modules/guard refuses every change and opens the shop file read-only meanwhile (view_start(),
 *   view_end(), viewing()). The session's own limits still apply.
 * Unit-tested: tests/SupportSsoTest.php.
 */
final class Support
{
    public const USERNAME = 'super';
    /** super's stored password: not a hash, so no password ever matches it (password_verify is false, md5 never equal) */
    public const UNUSABLE_HASH = '!sso-only';
    /** the session's flag: the admin account's email the pass named */
    public const SESSION = 'rpos_support';
    public const SESSION_NAME = 'rpos_support_name';
    public const SESSION_AT = 'rpos_support_at';
    public const SESSION_SEEN = 'rpos_support_seen';
    /** viewing the shop as an employee (#130): who is viewed, and the support session's own person (super) */
    public const VIEW_AS = 'rpos_support_view_as';
    public const VIEW_SELF = 'rpos_support_view_self';
    /** where "Bumalik sa admin" goes once the session has ended (#130): admin.radianceph.com > POS v3 */
    public const ADMIN_URL = 'https://admin.radianceph.com/pos';
    /** at most 2 hours without a request, 8 hours in all */
    public const IDLE = 7200;
    public const ABSOLUTE = 28800;

    /** @var \WeakMap<\PDO, int>|null per connection: super's person id (0: none); gone with the connection */
    private static ?\WeakMap $ids = null;

    /** Whether a typed sign-in name is super's (trimmed, any case) */
    public static function is_name(string $username): bool
    {
        return strtolower(trim($username)) === self::USERNAME;
    }

    /** super's person id in this shop file, 0 when it has none (renamed or deleted) */
    public static function person_id(object $db): int
    {
        self::$ids ??= new \WeakMap();
        $pdo = $db->pdo();

        return self::$ids[$pdo] ??= (int) ($db->value('SELECT person_id FROM {employees} WHERE username = :u AND deleted = 0 ORDER BY person_id LIMIT 1', ['u' => self::USERNAME]) ?? 0);
    }

    /** Whether $person_id is super */
    public static function is(object $db, int $person_id): bool
    {
        return $person_id > 0 && $person_id === self::person_id($db);
    }

    /**
     * The shop's modules are Radiance's to change (owner, 2026-11-09: "oh no do not allow others to edit the modules. only
     * system users"; asked which, "All of the above"): Settings (and the setup guide, which saves Settings), Item
     * attributes, Notices, and who holds which module (Employees > Permissions; a new employee's job when added is the
     * one exception, owner's dialog: "Role on add only"). Everyone else with the page's grant sees them, read-only.
     * Each module's menu group is fixed for everyone already (Employee_rules::MENU_MAP, #177).
     * Settings since 2026-11-11 (#320; owner: "Ilang tab lang", "Anyone with Settings"): only its Tax, Stock and Setup
     * tabs stay here; the shop's tabs are anyone's with Settings again. Who saves which tab: core/SettingsTabs.
     */
    public const SYSTEM_ONLY = ['config', 'attributes', 'notices'];

    /** Whether $person_id may change the shop's modules (SYSTEM_ONLY): the system user, super, alone */
    public static function edits_modules(object $db, int $person_id): bool
    {
        return self::is($db, $person_id);
    }

    /** Forget the cached ids (a test that renames or adds employees) */
    public static function forget(): void
    {
        self::$ids = null;
    }

    /**
     * SQL that leaves super out of a list of employees: " AND <column> <> <id>" (nothing when the shop has no super),
     * and with it the access keys' own employees (#213, core/AccessKey), which are no more the shop's people than super
     * is: " AND <column> NOT IN (<ids>)"
     * @param string $column the employees' person id column of the query, e.g. "e.person_id"
     */
    public static function not_sql(object $db, string $column): string
    {
        $ids = array_values(array_unique(array_filter([self::person_id($db), ...array_keys(AccessKey::people($db))], static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return '';
        }

        return count($ids) === 1 ? ' AND ' . $column . ' <> ' . $ids[0] : ' AND ' . $column . ' NOT IN (' . implode(', ', array_map('intval', $ids)) . ')';
    }

    /** The signed-in session is Radiance support's (super, signed in with a pass): the admin's email, else null */
    public static function email(?array $session = null): ?string
    {
        $session ??= $_SESSION ?? [];
        $email = $session[self::SESSION] ?? null;

        return is_string($email) && $email !== '' && (int) ($session['rpos_person_id'] ?? 0) > 0 ? $email : null;
    }

    /** Whether this request is Radiance support's session (the flag, and its person is super) */
    public static function signed_in(object $db, ?array $session = null): bool
    {
        $session ??= $_SESSION ?? [];

        return self::email($session) !== null && self::is($db, (int) $session['rpos_person_id']);
    }

    /**
     * The employee Radiance support is viewing the shop as (#130), 0 when it is not: the session carries the flag, the
     * person viewed is the session's person, and the support person is kept
     */
    public static function viewing(?array $session = null): int
    {
        $session ??= $_SESSION ?? [];
        $as = (int) ($session[self::VIEW_AS] ?? 0);

        return $as > 0 && self::email($session) !== null && (int) ($session['rpos_person_id'] ?? 0) === $as && (int) ($session[self::VIEW_SELF] ?? 0) > 0 ? $as : 0;
    }

    /** Start viewing as $person_id (an employee of the shop, never super itself): Radiance support's session only */
    public static function view_start(array &$session, int $person_id): void
    {
        $session[self::VIEW_SELF] = (int) $session['rpos_person_id'];
        $session[self::VIEW_AS] = $person_id;
        $session['rpos_person_id'] = $person_id;
        $session['rpos_menu_group'] = 'home';
        unset($session['rpos_sale_location'], $session['rpos_bir_badge']);
    }

    /** Back to Radiance support's own person; nothing when not viewing */
    public static function view_end(array &$session): void
    {
        $self = (int) ($session[self::VIEW_SELF] ?? 0);
        if ($self > 0 && isset($session[self::VIEW_AS])) {
            $session['rpos_person_id'] = $self;
            $session['rpos_menu_group'] = 'home';
        }
        unset($session[self::VIEW_AS], $session[self::VIEW_SELF], $session['rpos_sale_location'], $session['rpos_bir_badge']);
    }

    /** How an activity row made in a support session names who did it: "Radiance support (<email>)" */
    public static function label(string $email): string
    {
        return 'Radiance support (' . $email . ')';
    }

    /**
     * The new session of a pass that was accepted: a fresh id (an id seen before is worthless), super as the person,
     * the flag and its clock; nothing of the session before is kept
     * @param array{email: string, name: string} $claims
     */
    public static function start(int $person_id, array $claims, int $now): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION = [
            'rpos_csrf' => bin2hex(random_bytes(32)),
            'rpos_person_id' => $person_id,
            'rpos_menu_group' => 'home',
            self::SESSION => $claims['email'],
            self::SESSION_NAME => $claims['name'],
            self::SESSION_AT => $now,
            self::SESSION_SEEN => $now,
        ];
    }

    /**
     * modules/guard, every request: 'none' (not super, no flag), 'ok' (a support session within its time; $touch moves
     * its idle clock on), or the reason it must end: 'password' (super without the flag: a password sign-in from before
     * #124), 'idle', 'expired', 'not_super' (the flag, but the person is not super any more)
     * @param array<string, mixed> $session
     */
    public static function check_session(object $db, array &$session, int $now, bool $touch): string
    {
        $person_id = (int) ($session['rpos_person_id'] ?? 0);
        $flag = isset($session[self::SESSION]);
        if ($person_id <= 0) {
            return 'none';
        }
        if (isset($session[self::VIEW_AS])) {
            // viewing as an employee (#130): still Radiance support's session, so its clock is the one checked below; the
            // person viewed must be the session's person, and the support person still super
            if (!$flag || self::viewing($session) === 0 || !self::is($db, (int) $session[self::VIEW_SELF])) {
                return 'not_super';
            }
            $person_id = (int) $session[self::VIEW_SELF];
        }
        $super = self::is($db, $person_id);
        if (!$super && !$flag) {
            return 'none';
        }
        if (!$super) {
            return 'not_super';
        }
        if (self::email($session) === null) {
            return 'password';
        }
        $at = (int) ($session[self::SESSION_AT] ?? 0);
        $seen = (int) ($session[self::SESSION_SEEN] ?? 0);
        if ($at <= 0 || $now - $at > self::ABSOLUTE) {
            return 'expired';
        }
        if ($now - $seen > self::IDLE) {
            return 'idle';
        }
        if ($touch) {
            $session[self::SESSION_SEEN] = $now;
        }

        return 'ok';
    }
}
