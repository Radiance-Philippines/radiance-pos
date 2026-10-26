<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';

/**
 * The employee form (RadOSPOS views/employees/form.php, Employees::save, Employee::save_employee), as plain PHP so the
 * rules are unit-tested: the login (username, password, language) and the permissions editor.
 *
 * As RadOSPOS: username required, at least 5 characters, not used by another employee; a new employee needs a
 * password, a password has at least 8 characters and must be typed twice the same; a blank password keeps the saved
 * one; a typed one is stored bcrypt (password_hash, hash_version 2); the language is the employee's own ("System
 * Language" = blank: follow the shop, C-099); the permissions are the modules ticked (each with its menu group: home,
 * office or both) and their sub-permissions (menu group "--"), at least one in all and at least one sub-permission for
 * each ticked module that has some; a sub-permission goes with its module. Only super opens or saves super (C-031;
 * super is Radiance support, core/Support: its login never changes, it signs in from the admin, #124).
 *
 * Fixed on purpose (security / data integrity):
 * - an employee can never give a permission they do not hold themselves (super, Radiance support, holds them all):
 *   such a box is shown greyed out and a posted one is refused; taking a permission away stays possible;
 * - nobody but super may change the username or password of an employee who holds a permission they do not hold
 *   (a password reset would let them sign in with those permissions);
 * - permissions the form does not list (no wording) keep what the employee had (OSPOS dropped them on every save),
 *   and a stock location whose name has a space or a dot keeps its grant (PHP renamed OSPOS's grant_<permission> field,
 *   so the grant was lost);
 * - the rules above are checked on the server too (OSPOS only in the browser); a password longer than bcrypt reads
 *   (72 bytes) is refused instead of being cut; the username is stored without surrounding spaces (sign-in trims it).
 */
final class Employee_rules
{
    /** get_languages() (the one list, core/Lang, #90), then "System Language" */
    public const LANGUAGES = \Radiance\Lang::SUPPORTED;

    public const MENU_GROUPS = ['home' => 'module_home', 'office' => 'module_office', 'both' => 'module_both'];

    /**
     * Radiance's own permissions (OSPOS has no wording for them): permission => [its wording, the plain-words line
     * under it] in language/*\/rpos_people_lang.php. "See the whole shop's sales" (#96, core/Grants::SHOP_SALES) sits
     * under Reports, after Transactions; "Operations heatmap" (#112, migrations/0019) among the reports.
     */
    public const OWN_PERMISSIONS = [
        \Radiance\Grants::SHOP_SALES => ['rpos_people_grant_shop_sales', 'rpos_people_grant_shop_sales_help'],
        'reports_operations' => ['rpos_people_grant_operations', 'rpos_people_grant_operations_help'],
    ];

    public const USERNAME_MIN = 5;
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX_BYTES = 72;

    /**
     * The login tab
     * @param array<string, mixed> $post $_POST
     * @param array{existing: array<string, mixed>|null, locked: bool, username_taken: callable(string): bool} $context
     *   locked = the editor may not change this employee's username or password
     * @return array{employee: array<string, mixed>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse_login(array $post, array $context): array
    {
        $existing = $context['existing'];
        $errors = [];
        $employee = [];
        $posted_username = $post['username'] ?? null;
        $password = People_rules::text($post, 'password');
        if ($context['locked']) {
            if ((is_string($posted_username) && trim($posted_username) !== (string) $existing['username']) || $password !== '') {
                $errors['username'] = ['rpos_people_login_locked', []];
            }
        } else {
            $username = trim(is_string($posted_username) ? $posted_username : '');
            if ($username === '') {
                $errors['username'] = ['employees_username_required', []];
            } elseif (mb_strlen($username) < self::USERNAME_MIN) {
                $errors['username'] = ['employees_username_minlength', []];
            } elseif (People_rules::too_long('username', $username)) {
                $errors['username'] = People_rules::too_long_error('employees_username', People_rules::TEXT_MAX);
            } elseif (($context['username_taken'])($username)) {
                $errors['username'] = ['employees_username_duplicate', []];
            }
            $employee['username'] = $username;

            if ($password === '') {
                if ($existing === null) {
                    $errors['password'] = ['employees_password_required', []];
                }
            } elseif (mb_strlen($password) < self::PASSWORD_MIN) {
                $errors['password'] = ['employees_password_minlength', []];
            } elseif (strlen($password) > self::PASSWORD_MAX_BYTES) {
                $errors['password'] = ['rpos_people_password_too_long', [(string) self::PASSWORD_MAX_BYTES]];
            } elseif ($password !== People_rules::text($post, 'repeat_password')) {
                $errors['repeat_password'] = ['employees_password_must_match', []];
            }
            if ($password !== '' && !isset($errors['password']) && !isset($errors['repeat_password'])) {
                $employee['password'] = password_hash($password, PASSWORD_DEFAULT);
                $employee['hash_version'] = 2;
            }
        }

        $language = People_rules::text($post, 'language');
        if ($language === ':' || $language === '') {
            $employee['language_code'] = '';
            $employee['language'] = '';
        } elseif (isset(self::LANGUAGES[$language])) {
            [$employee['language_code'], $employee['language']] = explode(':', $language, 2);
        } else {
            $errors['language'] = ['rpos_people_choose', ['employees_language']];
        }

        return ['employee' => $employee, 'errors' => $errors];
    }

    /**
     * The permissions editor's rows (Module::get_all_modules, get_all_subpermissions, Employee::has_grant /
     * get_menu_group): every module in sort order, each with its sub-permissions in permission order (MySQL's order of
     * the permissions key), with what the employee has and what the editor may give
     * @param list<array{module_id: string}> $modules sorted by sort
     * @param list<array{permission_id: string, module_id: string}> $permissions every permission
     * @param array<string, string> $target permission => menu group the employee holds
     * @param array<string, string> $editor permission => menu group the editor holds
     * @param callable(string): ?string $label a sub-permission's wording (null: not listed)
     * @param (callable(string): ?string)|null $help the plain-words line under a sub-permission (null: none)
     * @return list<array{module_id: string, granted: bool, menu_group: string, can_grant: bool, subs: list<array{permission_id: string, label: string, help: ?string, granted: bool, can_grant: bool}>}>
     */
    public static function tree(array $modules, array $permissions, array $target, array $editor, bool $super, callable $label, ?callable $help = null): array
    {
        $known = array_flip(array_map(static fn (array $m): string => (string) $m['module_id'], $modules));
        $subs = [];
        foreach ($permissions as $p) {
            $id = (string) $p['permission_id'];
            $module = (string) $p['module_id'];
            if ($id !== $module && isset($known[$module])) {
                $subs[$module][] = $id;
            }
        }
        $rows = [];
        foreach ($modules as $m) {
            $module = (string) $m['module_id'];
            $list = $subs[$module] ?? [];
            usort($list, [self::class, 'mysql_order']);
            $sub_rows = [];
            foreach ($list as $id) {
                $text = $label($id);
                if ($text === null) {
                    continue; // no wording: not listed (its grant is kept as it is)
                }
                $sub_rows[] = ['permission_id' => $id, 'label' => $text, 'help' => $help !== null ? $help($id) : null, 'granted' => isset($target[$id]),
                    'can_grant' => $super || isset($editor[$id]) || isset($target[$id])];
            }
            $rows[] = [
                'module_id' => $module,
                'granted' => isset($target[$module]),
                'menu_group' => isset($target[$module]) && isset(self::MENU_GROUPS[$target[$module]]) ? $target[$module] : 'home',
                'can_grant' => $super || isset($editor[$module]) || isset($target[$module]),
                'subs' => $sub_rows,
            ];
        }

        return $rows;
    }

    /**
     * The grants a posted permissions tab gives (grants[] = permission ids, menu_group[module] = home|office|both)
     * @param list<array{module_id: string, granted: bool, menu_group: string, can_grant: bool, subs: list<array{permission_id: string, label: string, granted: bool, can_grant: bool}>}> $tree
     * @param array<string, string> $target what the employee holds now (permission => menu group)
     * @param array<string, string> $permission_modules every permission => its module
     * @return array{grants: array<string, string>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse_grants(array $post, array $tree, array $target, array $permission_modules): array
    {
        $posted = [];
        foreach (is_array($post['grants'] ?? null) ? $post['grants'] : [] as $value) {
            if (is_string($value)) {
                $posted[$value] = true;
            }
        }
        $groups = is_array($post['menu_group'] ?? null) ? $post['menu_group'] : [];
        $grants = [];
        $errors = [];
        $listed = [];
        $missing_sub = false;
        foreach ($tree as $module) {
            $id = $module['module_id'];
            $listed[$id] = true;
            if (!isset($posted[$id])) {
                foreach ($module['subs'] as $sub) {
                    $listed[$sub['permission_id']] = true; // its sub-permissions go with it
                }
                continue;
            }
            if (!$module['can_grant']) {
                $errors['grants'] = ['rpos_people_grant_not_held', []];
                continue;
            }
            $group = is_string($groups[$id] ?? null) && isset(self::MENU_GROUPS[$groups[$id]]) ? $groups[$id] : 'home';
            $grants[$id] = $group;
            $with_sub = false;
            foreach ($module['subs'] as $sub) {
                $listed[$sub['permission_id']] = true;
                if (!isset($posted[$sub['permission_id']])) {
                    continue;
                }
                if (!$sub['can_grant']) {
                    $errors['grants'] = ['rpos_people_grant_not_held', []];
                    continue;
                }
                $grants[$sub['permission_id']] = '--';
                $with_sub = true;
            }
            if ($module['subs'] !== [] && !$with_sub) {
                $missing_sub = true;
            }
        }
        // what the form did not list stays as it was, unless its module is no longer granted
        foreach ($target as $permission => $group) {
            if (!isset($listed[$permission])) {
                $module = $permission_modules[$permission] ?? null;
                if ($module === null || $module === $permission || isset($grants[$module]) || !isset($listed[$module])) {
                    $grants[$permission] = $group;
                }
            }
        }
        if (!isset($errors['grants']) && ($grants === [] || $missing_sub)) {
            $errors['grants'] = ['employees_subpermission_required', []];
        }

        return ['grants' => $grants, 'errors' => $errors];
    }

    /** The editor may not change the login of an employee who holds a permission the editor does not (super may) */
    public static function outranks(array $target, array $editor, bool $editor_is_super): bool
    {
        if ($editor_is_super) {
            return false;
        }
        foreach ($target as $permission => $group) {
            if (!isset($editor[$permission])) {
                return true;
            }
        }

        return false;
    }

    /** "employees_form" lookups: the sub-permission's wording, its key <module>_<what follows the first _> */
    public static function label_key(string $module_id, string $permission_id): array
    {
        $parts = explode('_', $permission_id, 2);
        $rest = $parts[1] ?? $parts[0];

        return [$module_id . '_' . $rest, ucwords(str_replace('_', ' ', $rest))];
    }

    /** MySQL utf8_general_ci order for ASCII permission names (letters fold to upper case, so _ sorts after them) */
    public static function mysql_order(string $a, string $b): int
    {
        return strcmp(strtoupper($a), strtoupper($b)) ?: strcmp($a, $b);
    }
}
