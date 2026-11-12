<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';

/**
 * The employee form (Employees::save), as plain PHP so the
 * rules are unit-tested: the login (username, password, language) and the permissions editor.
 *
 * Username required, at least 5 characters, not used by another employee; a new employee needs a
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
 * - permissions the form does not list (no wording) keep what the employee had (never dropped by a save),
 *   and a stock location whose name has a space or a dot keeps its grant (PHP renames a grant_<permission> field with
 *   a space or a dot, which would lose the grant);
 * - the rules above are checked on the server too, not only in the browser; a password longer than bcrypt reads
 *   (72 bytes) is refused instead of being cut; the username is stored without surrounding spaces (sign-in trims it).
 *
 * Changed by the owner (2026-10-31, #177: "ang hirap intindihin ng permission page sa employees"; dialog: "Role first
 * + plain switches", menu place "Automatic"): the Permissions tab is the person's job (ROLES: a fixed set of switches,
 * picking one ticks them; any other mix is "Other"), their branch picked once for every part that has branches (a
 * different branch per part stays possible, and an employee whose branches already differ keeps them until changed),
 * and plain-words switches in five groups (GROUPS). Home and Office are given by themselves (AUTOMATIC) and where a
 * module shows in the menu is MENU_MAP's, the same for everyone, written when an employee is saved (the menu group
 * dropdowns are gone; the rows of employees not saved since stay as they are). The posted form is still the source of
 * truth: the job's name is never posted, every box is checked here as before, and a part with branches needs one.
 *
 * Changed by the owner (2026-11-12, #342; his dialog on #326: "Ibigay pa rin, nakatago"): a job given while a feature
 * is off for the shop (core/Features) still gives that feature's grants of its template (the Cashier's Gift cards, the
 * Manager's Expenses), the tab as if every feature were on (with_hidden()). They stay off the tab and count as not held
 * while it's off, and work at once when it's back; no other grant is taken or changed.
 */
final class Employee_rules
{
    /** get_languages() (the one list, core/Lang, #90), then "System Language" */
    public const LANGUAGES = \Radiance\Lang::SUPPORTED;

    public const MENU_GROUPS = ['home' => 'module_home', 'office' => 'module_office', 'both' => 'module_both'];

    /** Where each module shows (#177): core/Grants::MENU_MAP, the one list the menus and the saved grants follow */
    public const MENU_MAP = \Radiance\Grants::MENU_MAP;

    /** Given by themselves: Home always, Office when any module the person has is in Office */
    public const AUTOMATIC = ['home', 'office'];

    /** The switches, one permission each, in the tab's five groups (a permission not here: the "Other" group) */
    public const GROUPS = [
        // cashups_ewallet (#212, migrations/0039): Cash-in and cash-out, offered only while the shop's e-wallets are on
        'selling' => ['sales', 'cashups', \Radiance\Wallets::PERMISSION, 'sales_delete', 'sales_change_price', 'giftcards'],
        // receivings_edit (#199, migrations/0033): a saved receiving's Edit and Delete, the owner's and admins' (not Inventory's)
        'stock' => ['items', 'item_kits', 'receivings', 'receivings_change_price', 'receivings_edit', 'suppliers', 'attributes'],
        'people' => ['customers', 'employees', 'notices'],
        'money' => ['reports', \Radiance\Grants::SHOP_SALES, 'expenses', 'expenses_categories'],
        'settings' => ['config', 'taxes'],
    ];

    /** A switch that works only with another one on (its module) */
    public const NEEDS = [\Radiance\Wallets::PERMISSION => 'cashups', 'sales_delete' => 'sales', 'sales_change_price' => 'sales', 'receivings_change_price' => 'receivings', 'receivings_edit' => 'receivings', \Radiance\Grants::SHOP_SALES => 'reports'];

    /** The icon of each group's heading and of each job */
    public const ICONS = [
        'selling' => 'shopping-cart', 'stock' => 'tags', 'people' => 'user', 'money' => 'usd', 'settings' => 'cog', 'others' => 'option-horizontal',
        'cashier' => 'shopping-cart', 'inventory' => 'tags', 'manager' => 'stats', 'owner' => 'home', 'custom' => 'pencil',
    ];

    /**
     * The jobs (owner, 2026-10-31, the demo's own roles, tools/seed-demo.php): the switches and reports each ticks.
     * "*" = every switch and report the shop has; "-x" leaves x out. A job never sets the branches. Inventory receives
     * and reads the receivings report but never changes or deletes a saved receiving (receivings_edit, #199): the owner's
     * and the manager's "*" have it. A job is given in full: its grants of a feature the admin has off for the shop too,
     * hidden until it's back (#342, with_hidden()).
     */
    public const ROLES = [
        'cashier' => ['sales', 'cashups', \Radiance\Wallets::PERMISSION, 'giftcards', 'customers'],
        'inventory' => ['items', 'item_kits', 'receivings', 'receivings_change_price', 'suppliers', 'notices',
            'reports', 'reports_inventory', 'reports_items', 'reports_receivings', 'reports_suppliers'],
        'manager' => ['*', '-employees'],
        'owner' => ['*'],
    ];

    /**
     * Radiance's own permissions (the module files have no wording for them): permission => [its wording, the plain-words line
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
     * @param array<string, int> $locations a branch's permission => the branch (stock_locations.location_id)
     * @return list<array{module_id: string, granted: bool, menu_group: string, can_grant: bool, subs: list<array{permission_id: string, label: string, help: ?string, granted: bool, can_grant: bool, location_id: ?int}>}>
     */
    public static function tree(array $modules, array $permissions, array $target, array $editor, bool $super, callable $label, ?callable $help = null, array $locations = []): array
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
                    'can_grant' => $super || isset($editor[$id]) || isset($target[$id]), 'location_id' => isset($locations[$id]) ? (int) $locations[$id] : null];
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
     * The boxes a posted permissions tab ticks (permission => true): grants[]; with branches_mode=all (the tab's
     * "Which branch?"), every branch in branches[] for each part with branches that is on, the parts' own branch boxes
     * not read; with branches_mode=parts, or none posted (the form before #177, the tests), the parts' own boxes
     * @return array<string, true>
     */
    public static function ticked(array $post, array $tree): array
    {
        $posted = [];
        foreach (is_array($post['grants'] ?? null) ? $post['grants'] : [] as $value) {
            if (is_string($value)) {
                $posted[$value] = true;
            }
        }
        if (($post['branches_mode'] ?? null) !== 'all') {
            return $posted;
        }
        $branches = [];
        foreach (is_array($post['branches'] ?? null) ? $post['branches'] : [] as $value) {
            if (is_scalar($value) && preg_match('/^\d+$/D', (string) $value) === 1) {
                $branches[(int) $value] = true;
            }
        }
        foreach ($tree as $module) {
            foreach ($module['subs'] as $sub) {
                if (($sub['location_id'] ?? null) === null) {
                    continue;
                }
                unset($posted[$sub['permission_id']]);
                if (isset($posted[$module['module_id']]) && isset($branches[$sub['location_id']])) {
                    $posted[$sub['permission_id']] = true;
                }
            }
        }

        return $posted;
    }

    /**
     * The grants a posted permissions tab gives (ticked()). Home and Office are given or taken by themselves
     * (AUTOMATIC: Office while a module in Office is on); every module's menu group is MENU_MAP's (a posted menu_group
     * is not read, #177); a part with branches needs one of them, Reports one report.
     * @param list<array{module_id: string, granted: bool, menu_group: string, can_grant: bool, subs: list<array{permission_id: string, label: string, granted: bool, can_grant: bool, location_id?: ?int}>}> $tree
     * @param array<string, string> $target what the employee holds now (permission => menu group)
     * @param array<string, string> $permission_modules every permission => its module
     * @return array{grants: array<string, string>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse_grants(array $post, array $tree, array $target, array $permission_modules): array
    {
        $posted = self::ticked($post, $tree);
        $rows = array_column($tree, null, 'module_id');
        $office = false;
        foreach ($tree as $module) {
            $id = $module['module_id'];
            if (isset($posted[$id]) && !in_array($id, self::AUTOMATIC, true) && (self::MENU_MAP[$id] ?? 'home') === 'office') {
                $office = true;
            }
        }
        // an Office module the form does not list (a feature the admin has off for the shop, #326) that the employee
        // holds is kept (below), so Office stays theirs with it: it opens again when the feature is back
        foreach (array_keys($target) as $id) {
            if (!isset($rows[$id]) && ($permission_modules[$id] ?? null) === $id && !in_array($id, self::AUTOMATIC, true) && (self::MENU_MAP[$id] ?? 'home') === 'office'
                && !\Radiance\Features::module_on($id)) {
                $office = true;
            }
        }
        if (isset($rows['home']) && $rows['home']['can_grant']) {
            $posted['home'] = true;
        }
        if (isset($rows['office'])) {
            if (!$office) {
                unset($posted['office']);
            } elseif ($rows['office']['can_grant']) {
                $posted['office'] = true;
            }
        }
        $grants = [];
        $errors = [];
        $listed = [];
        $missing = null;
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
            $grants[$id] = self::MENU_MAP[$id] ?? 'home';
            $with_sub = false;
            $has_branches = false;
            $with_branch = false;
            foreach ($module['subs'] as $sub) {
                $listed[$sub['permission_id']] = true;
                $branch = ($sub['location_id'] ?? null) !== null;
                $has_branches = $has_branches || $branch;
                if (!isset($posted[$sub['permission_id']])) {
                    continue;
                }
                if (!$sub['can_grant']) {
                    $errors['grants'] = ['rpos_people_grant_not_held', []];
                    continue;
                }
                $grants[$sub['permission_id']] = '--';
                $with_sub = true;
                $with_branch = $with_branch || $branch;
            }
            if ($missing === null && $has_branches && !$with_branch) {
                $missing = ['rpos_people_perm_branch_required', [self::switch_label($id)]];
            } elseif ($missing === null && $module['subs'] !== [] && !$with_sub) {
                $missing = $id === 'reports' ? ['rpos_people_perm_reports_required', []] : ['employees_subpermission_required', []];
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
        if (!isset($errors['grants']) && $grants === []) {
            $errors['grants'] = ['employees_subpermission_required', []];
        } elseif (!isset($errors['grants']) && $missing !== null) {
            $errors['grants'] = $missing;
        }

        return ['grants' => $grants, 'errors' => $errors];
    }

    /** A module's switch wording (its own, else the module's name), a language key */
    public static function switch_label(string $permission_id): string
    {
        foreach (self::GROUPS as $ids) {
            if (in_array($permission_id, $ids, true)) {
                return 'rpos_people_perm_' . $permission_id;
            }
        }

        return 'module_' . $permission_id;
    }

    /**
     * The Permissions tab as the owner reads it (#177), from tree() (its boxes as granted, or as posted back): the
     * job, the branches, the five groups of switches and the other permissions, the reports
     * @param array<int, string> $branches the shop's branches (not archived): location_id => name
     * @param bool $parts show each part's own branches (they differ, or the owner asked for it)
     * @return array{role: ?string, roles: array<string, list<string>>, branches: list<array{location_id: int, name: string, checked: bool, can_grant: bool}>,
     *   parts: list<array{module_id: string, label: string, granted: bool, subs: list<array<string, mixed>>}>, mixed: bool,
     *   groups: array<string, list<array<string, mixed>>>, reports: list<array<string, mixed>>, others: list<array<string, mixed>>}
     */
    public static function layout(array $tree, array $branches, bool $parts = false, bool $new = false): array
    {
        $rows = [];
        foreach ($tree as $module) {
            $rows[$module['module_id']] = $module;
        }
        $subs = [];
        foreach ($tree as $module) {
            foreach ($module['subs'] as $sub) {
                $subs[$sub['permission_id']] = $sub + ['module_id' => $module['module_id'], 'module_granted' => $module['granted']];
            }
        }
        $switch = static function (string $id) use ($rows, $subs): ?array {
            if (isset($rows[$id])) {
                $m = $rows[$id];

                return ['permission_id' => $id, 'label' => 'rpos_people_perm_' . $id, 'help' => 'rpos_people_perm_' . $id . '_help', 'granted' => $m['granted'], 'can_grant' => $m['can_grant'], 'needs' => null];
            }
            if (isset($subs[$id]) && ($subs[$id]['location_id'] ?? null) === null) {
                $sub = $subs[$id];

                return ['permission_id' => $id, 'label' => 'rpos_people_perm_' . $id, 'help' => 'rpos_people_perm_' . $id . '_help', 'granted' => $sub['granted'] && $sub['module_granted'], 'can_grant' => $sub['can_grant'],
                    'needs' => self::NEEDS[$id] ?? $sub['module_id']];
            }

            return null;
        };
        $placed = array_fill_keys(self::AUTOMATIC, true);
        $groups = [];
        foreach (self::GROUPS as $group => $ids) {
            foreach ($ids as $id) {
                $row = $switch($id);
                if ($row !== null) {
                    // the shop's own wording for Radiance's permission (#96)
                    if (isset(self::OWN_PERMISSIONS[$id])) {
                        [$row['label'], $row['help']] = self::OWN_PERMISSIONS[$id];
                    }
                    $groups[$group][] = $row;
                    $placed[$id] = true;
                }
            }
        }
        // the reports, under the Reports switch
        $reports = [];
        foreach ($rows['reports']['subs'] ?? [] as $sub) {
            if (!isset($placed[$sub['permission_id']]) && ($sub['location_id'] ?? null) === null) {
                $reports[] = $sub + ['granted_now' => $sub['granted'] && $rows['reports']['granted']];
                $placed[$sub['permission_id']] = true;
            }
        }
        // the parts with branches: their own boxes
        $part_rows = [];
        foreach ($tree as $module) {
            $own = array_values(array_filter($module['subs'], static fn (array $sub): bool => ($sub['location_id'] ?? null) !== null));
            if ($own === []) {
                continue;
            }
            // in the branches' own order, as "Which branch?" lists them
            usort($own, static fn (array $a, array $b): int => (int) $a['location_id'] <=> (int) $b['location_id']);
            foreach ($own as $sub) {
                $placed[$sub['permission_id']] = true;
            }
            $part_rows[] = ['module_id' => $module['module_id'], 'label' => self::switch_label($module['module_id']), 'granted' => $module['granted'],
                'subs' => array_map(static fn (array $sub): array => $sub + ['checked' => $sub['granted'] && $module['granted']], $own)];
        }
        // everything else (a module radiance-pos has no switch for, a sub-permission of one): its module wording
        $others = [];
        foreach ($tree as $module) {
            if (!isset($placed[$module['module_id']])) {
                $others[] = ['permission_id' => $module['module_id'], 'label' => 'module_' . $module['module_id'], 'help' => 'module_' . $module['module_id'] . '_desc', 'text' => null,
                    'granted' => $module['granted'], 'can_grant' => $module['can_grant'], 'needs' => null];
                $placed[$module['module_id']] = true;
            }
            foreach ($module['subs'] as $sub) {
                if (!isset($placed[$sub['permission_id']])) {
                    $others[] = ['permission_id' => $sub['permission_id'], 'label' => 'module_' . $module['module_id'], 'help' => null, 'text' => $sub['label'],
                        'granted' => $sub['granted'] && $module['granted'], 'can_grant' => $sub['can_grant'], 'needs' => $module['module_id']];
                    $placed[$sub['permission_id']] = true;
                }
            }
        }
        // a switch that needs another: drawn off (and disabled) while that one is off
        foreach ($groups as &$list) {
            foreach ($list as &$row) {
                $row['needs_on'] = $row['needs'] === null || !empty($rows[$row['needs']]['granted']);
            }
            unset($row);
        }
        unset($list);
        foreach ($others as &$row) {
            $row['needs_on'] = $row['needs'] === null || !empty($rows[$row['needs']]['granted']);
        }
        unset($row);
        // the branches: the same for every part that is on, or they differ
        $sets = [];
        foreach ($part_rows as $part) {
            if ($part['granted']) {
                $set = array_values(array_map(static fn (array $sub): int => (int) $sub['location_id'], array_filter($part['subs'], static fn (array $sub): bool => $sub['checked'])));
                sort($set);
                $sets[implode(',', $set)] = $set;
            }
        }
        $mixed = count($sets) > 1;
        $common = $sets === [] ? ($new && count($branches) === 1 ? array_keys($branches) : []) : array_values($sets)[0];
        $union = [];
        foreach ($sets as $set) {
            $union = array_merge($union, $set);
        }
        $branch_rows = [];
        foreach ($branches as $location_id => $name) {
            $can = false;
            foreach ($part_rows as $part) {
                foreach ($part['subs'] as $sub) {
                    $can = $can || ((int) $sub['location_id'] === (int) $location_id && $sub['can_grant']);
                }
            }
            $branch_rows[] = ['location_id' => (int) $location_id, 'name' => (string) $name, 'checked' => in_array((int) $location_id, $mixed ? $union : $common, true), 'can_grant' => $can];
        }
        $layout = ['groups' => $groups, 'reports' => $reports, 'others' => $others, 'parts' => $part_rows, 'branches' => $branch_rows, 'mixed' => $mixed || $parts];
        $layout['roles'] = self::roles($layout);
        $layout['role'] = self::role_of($layout, $new);

        return $layout;
    }

    /**
     * Each job's boxes in this shop: its switches and reports (ROLES), of the ones the tab has
     * @return array<string, list<string>>
     */
    public static function roles(array $layout): array
    {
        $all = [];
        foreach ($layout['groups'] as $rows) {
            foreach ($rows as $row) {
                $all[] = $row['permission_id'];
            }
        }
        $reports = array_column($layout['reports'], 'permission_id');
        $out = [];
        foreach (self::ROLES as $role => $ids) {
            $list = in_array('*', $ids, true) ? array_merge($all, $reports) : array_values(array_intersect($ids, array_merge($all, $reports)));
            foreach ($ids as $id) {
                if (str_starts_with($id, '-')) {
                    $list = array_values(array_diff($list, [substr($id, 1)]));
                }
            }
            $out[$role] = array_values($list);
        }

        return $out;
    }

    /** The job the ticked switches and reports are exactly (null: a new employee with nothing ticked), else "custom" */
    public static function role_of(array $layout, bool $new = false): ?string
    {
        $on = [];
        foreach ($layout['groups'] as $rows) {
            foreach ($rows as $row) {
                if ($row['granted']) {
                    $on[] = $row['permission_id'];
                }
            }
        }
        foreach ($layout['reports'] as $sub) {
            if ($sub['granted_now']) {
                $on[] = $sub['permission_id'];
            }
        }
        if ($on === [] && $new) {
            return null;
        }
        sort($on);
        foreach ($layout['roles'] as $role => $ids) {
            sort($ids);
            if ($ids === $on) {
                return $role;
            }
        }

        return 'custom';
    }

    /**
     * A job given in full (#342; owner, 2026-11-12, his dialog on #326: "Ibigay pa rin, nakatago"): $grants (what the
     * posted tab gives, parse_grants()) with $role's switches and reports that the tab doesn't show because their feature
     * is off for the shop (core/Features), that is the job's in $full (the tab as if every feature were on) that $tree
     * (the tab as it is) lacks. Each only as the tab would give it: one the editor may give (can_grant), a module with
     * MENU_MAP's menu group, a sub-permission with its module, Office with an Office module (AUTOMATIC). Nothing else is
     * added, taken or changed. They count as not held and stay off the tab while the feature is off (core/Grants::has,
     * Employee_store), and work at once when it's back.
     * @param array<string, string> $grants permission => menu group
     * @return array<string, string>
     */
    public static function with_hidden(string $role, array $grants, array $tree, array $full): array
    {
        $hidden = array_diff(self::roles(self::layout($full, []))[$role] ?? [], self::roles(self::layout($tree, []))[$role] ?? []);
        $modules = array_column($full, null, 'module_id');
        $subs = [];
        foreach ($full as $module) {
            foreach ($module['subs'] as $sub) {
                $subs[$sub['permission_id']] = $sub + ['module_id' => $module['module_id']];
            }
        }
        // only what is hidden for a feature that's off (a module of it, a permission of it inside another module)
        $off = static fn (string $id, string $module): bool => !\Radiance\Features::module_on($module) || !\Radiance\Features::permission_on($id);
        $office = false;
        // the modules first, then the sub-permissions, each with its module
        foreach ($hidden as $id) {
            $row = $modules[$id] ?? null;
            if ($row === null || isset($grants[$id]) || in_array($id, self::AUTOMATIC, true) || !$row['can_grant'] || !$off($id, $id)) {
                continue;
            }
            $grants[$id] = self::MENU_MAP[$id] ?? 'home';
            $office = $office || $grants[$id] === 'office';
        }
        foreach ($hidden as $id) {
            $sub = $subs[$id] ?? null;
            if ($sub === null || isset($grants[$id]) || !$sub['can_grant'] || !isset($grants[$sub['module_id']]) || !$off($id, $sub['module_id'])) {
                continue;
            }
            $grants[$id] = '--';
        }
        if ($office && !isset($grants['office']) && !empty($modules['office']['can_grant'])) {
            $grants['office'] = self::MENU_MAP['office'] ?? 'home';
        }

        return $grants;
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
