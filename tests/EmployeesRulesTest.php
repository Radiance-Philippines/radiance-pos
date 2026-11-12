<?php
use PHPUnit\Framework\TestCase;

/*
 * The employee form's rules (modules/employees/lib/Employee_rules.php): the login tab, the permissions tree as
 * the page lists it, what a posted permissions tab grants, and the rules that stop an employee from giving what they do
 * not hold or taking over a stronger account.
 */
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';

final class EmployeesRulesTest extends TestCase
{
    private const MODULES = [['module_id' => 'home'], ['module_id' => 'items'], ['module_id' => 'reports'], ['module_id' => 'sales'], ['module_id' => 'employees'], ['module_id' => 'config']];
    private const PERMISSIONS = [
        ['permission_id' => 'home', 'module_id' => 'home'], ['permission_id' => 'items', 'module_id' => 'items'], ['permission_id' => 'items_stock', 'module_id' => 'items'],
        ['permission_id' => 'reports', 'module_id' => 'reports'], ['permission_id' => 'reports_sales_taxes', 'module_id' => 'reports'], ['permission_id' => 'reports_sales', 'module_id' => 'reports'],
        ['permission_id' => 'reports_expenses_categories', 'module_id' => 'reports'], ['permission_id' => 'reports_employees', 'module_id' => 'reports'],
        ['permission_id' => 'sales', 'module_id' => 'sales'], ['permission_id' => 'sales_stock', 'module_id' => 'sales'], ['permission_id' => 'sales_delete', 'module_id' => 'sales'],
        ['permission_id' => 'employees', 'module_id' => 'employees'], ['permission_id' => 'config', 'module_id' => 'config'],
        ['permission_id' => 'items_main branch', 'module_id' => 'items'], ['permission_id' => 'sales_hidden', 'module_id' => 'sales'],
    ];

    private static function modules_of(): array
    {
        return array_column(self::PERMISSIONS, 'module_id', 'permission_id');
    }

    private static function tree(array $target, array $editor, bool $super = false): array
    {
        return Employee_rules::tree(self::MODULES, self::PERMISSIONS, $target, $editor, $super, static fn (string $p): ?string => $p === 'sales_hidden' ? null : strtoupper($p));
    }

    private static function login(array $post, ?array $existing = ['username' => 'rosvil21'], bool $locked = false): array
    {
        return Employee_rules::parse_login($post, ['existing' => $existing, 'locked' => $locked, 'username_taken' => static fn (string $u): bool => strtolower($u) === 'admin']);
    }

    public function testTheLoginTab(): void
    {
        $this->assertSame(['employees_username_required', []], self::login(['username' => ' '])['errors']['username']);
        $this->assertSame(['employees_username_minlength', []], self::login(['username' => 'abcd'])['errors']['username']);
        $this->assertSame(['employees_username_duplicate', []], self::login(['username' => 'ADMIN'])['errors']['username']);
        $this->assertSame('rosvil21', self::login(['username' => ' rosvil21 '])['employee']['username']);
        // a new employee needs a password; an existing one keeps it when blank
        $this->assertSame(['employees_password_required', []], self::login(['username' => 'newbie'], null)['errors']['password']);
        $kept = self::login(['username' => 'rosvil21', 'password' => '', 'language' => ':']);
        $this->assertSame([], $kept['errors']);
        $this->assertArrayNotHasKey('password', $kept['employee']);
        $this->assertSame(['employees_password_minlength', []], self::login(['username' => 'rosvil21', 'password' => 'short'])['errors']['password']);
        $this->assertSame(['employees_password_must_match', []], self::login(['username' => 'rosvil21', 'password' => 'longenough', 'repeat_password' => 'different'])['errors']['repeat_password']);
        $this->assertSame(['rpos_people_password_too_long', ['72']], self::login(['username' => 'rosvil21', 'password' => str_repeat('p', 73), 'repeat_password' => str_repeat('p', 73)])['errors']['password']);
        $set = self::login(['username' => 'rosvil21', 'password' => 'new-password-1', 'repeat_password' => 'new-password-1'])['employee'];
        $this->assertSame(2, $set['hash_version']);
        $this->assertTrue(password_verify('new-password-1', $set['password']));
        $this->assertStringStartsWith('$2y$', $set['password']);
    }

    public function testTheLanguageIsTheEmployeesOwn(): void
    {
        $this->assertSame(['language_code' => '', 'language' => ''], array_intersect_key(self::login(['username' => 'rosvil21', 'language' => ':'])['employee'], ['language_code' => 1, 'language' => 1]));
        $this->assertSame(['language_code' => 'tl-PH', 'language' => 'talong'], array_intersect_key(self::login(['username' => 'rosvil21', 'language' => 'tl-PH:talong'])['employee'], ['language_code' => 1, 'language' => 1]));
        $this->assertSame(['rpos_people_choose', ['employees_language']], self::login(['username' => 'rosvil21', 'language' => 'fr-FR:french'])['errors']['language']);
    }

    public function testALockedLoginCannotChange(): void
    {
        $this->assertSame([], self::login(['language' => ':'], ['username' => 'admin'], true)['errors']);
        $this->assertArrayNotHasKey('username', self::login(['language' => ':'], ['username' => 'admin'], true)['employee']);
        $this->assertSame(['rpos_people_login_locked', []], self::login(['username' => 'hacker'], ['username' => 'admin'], true)['errors']['username']);
        $this->assertSame(['rpos_people_login_locked', []], self::login(['password' => 'takeover-123'], ['username' => 'admin'], true)['errors']['username']);
    }

    public function testTheTreeAsListed(): void
    {
        $tree = self::tree(['home' => 'both', 'reports' => 'office', 'reports_sales' => '--'], ['home' => 'both', 'reports' => 'home', 'reports_sales' => '--', 'sales' => 'home']);
        $this->assertSame(['home', 'items', 'reports', 'sales', 'employees', 'config'], array_column($tree, 'module_id'));
        // sub-permissions in MySQL's key order (_ after the letters), the one with no wording left out
        $this->assertSame(['reports_employees', 'reports_expenses_categories', 'reports_sales', 'reports_sales_taxes'], array_column($tree[2]['subs'], 'permission_id'));
        $this->assertSame(['sales_delete', 'sales_stock'], array_column($tree[3]['subs'], 'permission_id'));
        $this->assertSame(['items_main branch', 'items_stock'], array_column($tree[1]['subs'], 'permission_id'));
        $this->assertSame([true, 'office', true], [$tree[2]['granted'], $tree[2]['menu_group'], $tree[2]['can_grant']]);
        $this->assertSame([false, 'home', false], [$tree[1]['granted'], $tree[1]['menu_group'], $tree[1]['can_grant']]);
        $this->assertTrue($tree[3]['can_grant']);
        $this->assertFalse($tree[5]['can_grant']); // config: the editor does not hold it
        $this->assertTrue(self::tree([], [], true)[5]['can_grant']); // person 1 may give anything
        $this->assertSame(['reports_sales', 'Sales'], Employee_rules::label_key('reports', 'reports_sales'));
        $this->assertSame(['items_main branch', 'Main Branch'], Employee_rules::label_key('items', 'items_main branch'));
    }

    public function testSeeTheWholeShopsSalesSitsAfterTransactionsWithItsHelpLine(): void
    {
        // #96: Radiance's own permission, under Reports right after Transactions (MySQL's key order), its wording and the
        // plain-words line under it from rpos_people_lang (en-US and tl-PH)
        $permissions = array_merge(self::PERMISSIONS, [['permission_id' => \Radiance\Grants::SHOP_SALES, 'module_id' => 'reports']]);
        $help = static fn (string $p): ?string => isset(Employee_rules::OWN_PERMISSIONS[$p]) ? 'HELP ' . $p : null;
        $tree = Employee_rules::tree(self::MODULES, $permissions, [], [], true, static fn (string $p): ?string => strtoupper($p), $help);
        $reports = array_column($tree, null, 'module_id')['reports']['subs'];
        $this->assertSame(['reports_employees', 'reports_expenses_categories', 'reports_sales', 'reports_sales_all', 'reports_sales_taxes'], array_column($reports, 'permission_id'));
        $this->assertSame([null, null, null, 'HELP reports_sales_all', null], array_column($reports, 'help'));
        $this->assertNull(self::tree([], [], true)[2]['subs'][0]['help'], 'no help line without one');
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_people_lang.php';
            foreach (Employee_rules::OWN_PERMISSIONS[\Radiance\Grants::SHOP_SALES] as $key) {
                $this->assertNotSame('', $lang[$key] ?? '', $code . ' ' . $key);
            }
        }
        // a manager who holds it may give it; one who does not may not
        $editor = ['home' => 'both', 'reports' => 'home', 'reports_sales' => '--', \Radiance\Grants::SHOP_SALES => '--'];
        $mine = Employee_rules::tree(self::MODULES, $permissions, [], $editor, false, static fn (string $p): ?string => $p);
        $post = ['grants' => ['home', 'reports', 'reports_sales', \Radiance\Grants::SHOP_SALES], 'menu_group' => ['home' => 'both', 'reports' => 'home']];
        $modules_of = array_column($permissions, 'module_id', 'permission_id');
        // the menu groups are MENU_MAP's (#177), not the posted ones
        $this->assertSame(['home' => 'both', 'reports' => 'office', 'reports_sales' => '--', 'reports_sales_all' => '--'], Employee_rules::parse_grants($post, $mine, [], $modules_of)['grants']);
        unset($editor[\Radiance\Grants::SHOP_SALES]);
        $theirs = Employee_rules::tree(self::MODULES, $permissions, [], $editor, false, static fn (string $p): ?string => $p);
        $this->assertSame(['rpos_people_grant_not_held', []], Employee_rules::parse_grants($post, $theirs, [], $modules_of)['errors']['grants']);
    }

    public function testPostedGrants(): void
    {
        $target = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'sales_hidden' => '--', 'config' => 'office'];
        $editor = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'sales_delete' => '--', 'items' => 'home', 'items_main branch' => '--', 'reports' => 'home', 'reports_sales' => '--'];
        $tree = self::tree($target, $editor);
        $post = ['grants' => ['home', 'sales', 'sales_stock', 'sales_delete', 'items', 'items_main branch', 'config'], 'menu_group' => ['home' => 'both', 'sales' => 'office', 'items' => 'evil', 'config' => 'home']];
        $parsed = Employee_rules::parse_grants($post, $tree, $target, self::modules_of());
        $this->assertSame([], $parsed['errors']);
        // a location with a space keeps its grant; the menu groups are MENU_MAP's whatever is posted (#177); the unlisted
        // sales_hidden stays with sales
        $this->assertSame(['home' => 'both', 'items' => 'home', 'items_main branch' => '--', 'sales' => 'home', 'sales_delete' => '--', 'sales_stock' => '--', 'config' => 'office', 'sales_hidden' => '--'], $parsed['grants']);
    }

    public function testNeverGiveWhatYouDoNotHold(): void
    {
        $target = ['home' => 'both', 'config' => 'office'];
        $editor = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--'];
        $tree = self::tree($target, $editor);
        // config may stay (the employee has it) or go; employees may not be given
        $this->assertSame([], Employee_rules::parse_grants(['grants' => ['home', 'config']], $tree, $target, self::modules_of())['errors']);
        $this->assertSame(['home' => 'both'], Employee_rules::parse_grants(['grants' => ['home'], 'menu_group' => ['home' => 'both']], $tree, $target, self::modules_of())['grants']);
        $this->assertSame(['rpos_people_grant_not_held', []], Employee_rules::parse_grants(['grants' => ['home', 'employees']], $tree, $target, self::modules_of())['errors']['grants']);
        $this->assertSame(['rpos_people_grant_not_held', []], Employee_rules::parse_grants(['grants' => ['home', 'sales', 'sales_delete']], $tree, $target, self::modules_of())['errors']['grants']);
        // person 1 may
        $this->assertSame([], Employee_rules::parse_grants(['grants' => ['home', 'employees']], self::tree($target, [], true), $target, self::modules_of())['errors']);
    }

    public function testAModuleNeedsOneOfItsSubPermissions(): void
    {
        $tree = self::tree([], [], true);
        // nothing ticked: Home by itself (#177, AUTOMATIC)
        $this->assertSame(['grants' => ['home' => 'both'], 'errors' => []], Employee_rules::parse_grants(['grants' => []], $tree, [], self::modules_of()));
        $this->assertSame(['employees_subpermission_required', []], Employee_rules::parse_grants(['grants' => ['home', 'sales']], $tree, [], self::modules_of())['errors']['grants']);
        $this->assertSame([], Employee_rules::parse_grants(['grants' => ['home', 'sales', 'sales_stock']], $tree, [], self::modules_of())['errors']);
        // a sub-permission without its module is not given
        $parsed = Employee_rules::parse_grants(['grants' => ['home', 'sales_stock']], $tree, [], self::modules_of());
        $this->assertSame(['home' => 'both'], $parsed['grants']);
        // and an unticked module takes its unlisted sub-permissions with it
        $parsed = Employee_rules::parse_grants(['grants' => ['home']], $tree, ['home' => 'both', 'sales' => 'home', 'sales_hidden' => '--'], self::modules_of());
        $this->assertSame(['home' => 'both'], $parsed['grants']);
    }

    // ------------------------------------------------------------------ the Permissions tab (#177)

    /** A shop as the demo: two branches (Lacson = the first, its permissions *_stock; Mandalagan), the usual modules */
    private const SHOP_MODULES = ['home', 'customers', 'items', 'item_kits', 'suppliers', 'reports', 'receivings', 'sales', 'employees', 'giftcards', 'notices', 'taxes', 'expenses', 'expenses_categories', 'cashups', 'config', 'office', 'mystery'];
    private const SHOP_SUBS = [
        'items' => ['items_stock' => 1, 'items_Mandalagan' => 2],
        'receivings' => ['receivings_change_price' => null, 'receivings_edit' => null, 'receivings_stock' => 1, 'receivings_Mandalagan' => 2],
        'sales' => ['sales_change_price' => null, 'sales_delete' => null, 'sales_stock' => 1, 'sales_Mandalagan' => 2],
        'reports' => ['reports_inventory' => null, 'reports_items' => null, 'reports_receivings' => null, 'reports_sales' => null, 'reports_sales_all' => null, 'reports_suppliers' => null],
        'mystery' => ['mystery_extra' => null],
    ];

    /** @return array{0: list<array>, 1: array<string, string>} the tree for $target as the owner (who holds everything) edits it, and every permission's module */
    private static function shop(array $target, array $editor = [], bool $super = true): array
    {
        $modules = array_map(static fn (string $m): array => ['module_id' => $m], self::SHOP_MODULES);
        $permissions = [];
        $locations = [];
        foreach (self::SHOP_MODULES as $m) {
            $permissions[] = ['permission_id' => $m, 'module_id' => $m];
            foreach (self::SHOP_SUBS[$m] ?? [] as $id => $location) {
                $permissions[] = ['permission_id' => $id, 'module_id' => $m];
                if ($location !== null) {
                    $locations[$id] = $location;
                }
            }
        }
        $names = ['items_stock' => 'Lacson', 'items_Mandalagan' => 'Mandalagan', 'receivings_stock' => 'Lacson', 'receivings_Mandalagan' => 'Mandalagan', 'sales_stock' => 'Lacson', 'sales_Mandalagan' => 'Mandalagan'];
        $tree = Employee_rules::tree($modules, $permissions, $target, $editor, $super, static fn (string $p): string => $names[$p] ?? strtoupper($p), null, $locations);

        return [$tree, array_column($permissions, 'module_id', 'permission_id')];
    }

    private const BRANCHES = [1 => 'Lacson', 2 => 'Mandalagan'];

    public function testTheMenuGroupIsTheMapsAndHomeAndOfficeGoByThemselves(): void
    {
        [$tree, $of] = self::shop([]);
        $post = ['branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'config'], 'menu_group' => ['sales' => 'office', 'config' => 'home']];
        $parsed = Employee_rules::parse_grants($post, $tree, [], $of);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'config' => 'office', 'office' => 'home'], $parsed['grants']);
        // no module in Office: no Office, even one the person had
        [$had, $of] = self::shop(['home' => 'both', 'office' => 'home']);
        $parsed = Employee_rules::parse_grants(['branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'office']], $had, ['home' => 'both', 'office' => 'home'], $of);
        $this->assertArrayNotHasKey('office', $parsed['grants']);
        foreach (Employee_rules::MENU_MAP as $module => $group) {
            $this->assertArrayHasKey($group, Employee_rules::MENU_GROUPS, $module);
        }
    }

    public function testTheBranchPickedOnceGoesToEveryPartThatIsOn(): void
    {
        [$tree, $of] = self::shop([]);
        // a part's own boxes are not read then: sales_stock posted, Mandalagan picked
        $post = ['branches_mode' => 'all', 'branches' => ['2', 'x', '99'], 'grants' => ['sales', 'sales_stock', 'items', 'cashups']];
        $parsed = Employee_rules::parse_grants($post, $tree, [], $of);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['home' => 'both', 'items' => 'home', 'items_Mandalagan' => '--', 'sales' => 'home', 'sales_Mandalagan' => '--', 'cashups' => 'home'], $parsed['grants']);
        // both branches
        $both = Employee_rules::parse_grants(['branches' => ['1', '2']] + $post, $tree, [], $of)['grants'];
        $this->assertSame(['items_Mandalagan', 'items_stock', 'sales_Mandalagan', 'sales_stock'], array_values(array_filter(array_keys($both), static fn (string $p): bool => str_contains($p, '_') && !str_starts_with($p, 'cash'))));
        // a part with branches needs one
        $none = Employee_rules::parse_grants(['branches_mode' => 'all', 'grants' => ['sales']], $tree, [], $of);
        $this->assertSame(['rpos_people_perm_branch_required', ['rpos_people_perm_sales']], $none['errors']['grants']);
        // Reports needs a report
        $this->assertSame(['rpos_people_perm_reports_required', []], Employee_rules::parse_grants(['branches_mode' => 'all', 'grants' => ['reports']], $tree, [], $of)['errors']['grants']);
    }

    public function testBranchesThatDifferPerPartAreKeptAsTheyAre(): void
    {
        // sells at Lacson, counts stock at both
        $target = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'items' => 'home', 'items_stock' => '--', 'items_Mandalagan' => '--'];
        [$tree, $of] = self::shop($target);
        $layout = Employee_rules::layout($tree, self::BRANCHES);
        $this->assertTrue($layout['mixed']);
        $this->assertSame([true, true], array_column($layout['branches'], 'checked'), 'the chips: every branch any part has');
        $parts = array_column($layout['parts'], null, 'module_id');
        $this->assertSame([true, false], array_column($parts['sales']['subs'], 'checked'));
        $this->assertSame(['Lacson', 'Mandalagan'], array_column($parts['items']['subs'], 'label'), 'a branch by its name, never "Stock"');
        // posted back as drawn (branches_mode=parts): the same grants
        $post = ['branches_mode' => 'parts', 'branches' => ['1', '2'], 'grants' => ['sales', 'sales_stock', 'items', 'items_stock', 'items_Mandalagan']];
        $kept = Employee_rules::parse_grants($post, $tree, $target, $of)['grants'];
        ksort($kept);
        ksort($target);
        $this->assertSame($target, $kept);
        // the same branches everywhere: not mixed, the chips are theirs
        [$tree] = self::shop(['home' => 'both', 'sales' => 'home', 'sales_Mandalagan' => '--', 'items' => 'home', 'items_Mandalagan' => '--']);
        $layout = Employee_rules::layout($tree, self::BRANCHES);
        $this->assertFalse($layout['mixed']);
        $this->assertSame([false, true], array_column($layout['branches'], 'checked'));
        // a new employee of a one-branch shop starts at that branch; of two, at none
        $this->assertSame([true], array_column(Employee_rules::layout(self::shop([])[0], [1 => 'Lacson'], false, true)['branches'], 'checked'));
        $this->assertSame([false, false], array_column(Employee_rules::layout(self::shop([])[0], self::BRANCHES, false, true)['branches'], 'checked'));
    }

    public function testTheJobs(): void
    {
        $layout = Employee_rules::layout(self::shop([])[0], self::BRANCHES, false, true);
        $this->assertNull($layout['role'], 'a new employee: no job yet');
        $this->assertSame(['sales', 'cashups', 'giftcards', 'customers'], $layout['roles']['cashier']);
        $this->assertSame(['items', 'item_kits', 'receivings', 'receivings_change_price', 'suppliers', 'notices', 'reports', 'reports_inventory', 'reports_items', 'reports_receivings', 'reports_suppliers'], $layout['roles']['inventory']);
        $this->assertNotContains('employees', $layout['roles']['manager']);
        $this->assertContains('employees', $layout['roles']['owner']);
        $this->assertContains('reports_sales_all', $layout['roles']['manager']);
        // #199: a saved receiving's Edit and Delete is the owner's and the manager's, never the Inventory job's
        $this->assertContains('receivings_edit', $layout['roles']['owner']);
        $this->assertContains('receivings_edit', $layout['roles']['manager']);
        $this->assertNotContains('receivings_edit', $layout['roles']['inventory']);
        $edit = array_column($layout['groups']['stock'], null, 'permission_id')['receivings_edit'];
        $this->assertSame(['rpos_people_perm_receivings_edit', 'receivings'], [$edit['label'], $edit['needs']]);
        $this->assertSame(['items', 'item_kits', 'receivings', 'receivings_change_price', 'receivings_edit', 'suppliers'], array_column($layout['groups']['stock'], 'permission_id'));
        // an employee opens as the job their grants are, else Other; home, office and branches do not count
        $cashier = ['home' => 'both', 'sales' => 'home', 'sales_Mandalagan' => '--', 'cashups' => 'home', 'giftcards' => 'home', 'customers' => 'home'];
        $this->assertSame('cashier', Employee_rules::layout(self::shop($cashier)[0], self::BRANCHES)['role']);
        $this->assertSame('custom', Employee_rules::layout(self::shop($cashier + ['sales_delete' => '--'])[0], self::BRANCHES)['role']);
        $owner = [];
        foreach (self::SHOP_MODULES as $m) {
            $owner[$m] = 'home';
            foreach (self::SHOP_SUBS[$m] ?? [] as $id => $location) {
                $owner[$id] = '--';
            }
        }
        $this->assertSame('owner', Employee_rules::layout(self::shop($owner)[0], self::BRANCHES)['role']);
        unset($owner['employees']);
        $this->assertSame('manager', Employee_rules::layout(self::shop($owner)[0], self::BRANCHES)['role']);
        // the groups and their order; the switch that needs Sales; the reports under Reports, "the whole shop's sales" its own switch
        $layout = Employee_rules::layout(self::shop($cashier)[0], self::BRANCHES);
        $this->assertSame(['selling', 'stock', 'people', 'money', 'settings'], array_keys($layout['groups']));
        $this->assertSame(['sales', 'cashups', 'sales_delete', 'sales_change_price', 'giftcards'], array_column($layout['groups']['selling'], 'permission_id'));
        $this->assertSame(['sales', true], [$layout['groups']['selling'][2]['needs'], $layout['groups']['selling'][2]['needs_on']]);
        $this->assertSame(['reports_inventory', 'reports_items', 'reports_receivings', 'reports_sales', 'reports_suppliers'], array_column($layout['reports'], 'permission_id'));
        $this->assertSame(['reports', false], [array_column($layout['groups']['money'], null, 'permission_id')['reports_sales_all']['needs'], array_column($layout['groups']['money'], null, 'permission_id')['reports_sales_all']['needs_on']]);
        // a module radiance-pos has no switch for, and its sub-permission: Other, as the shops word them
        $this->assertSame(['mystery', 'mystery_extra'], array_column($layout['others'], 'permission_id'));
        // never Home or Office as a switch
        $all = array_merge(...array_values(array_map(static fn (array $rows): array => array_column($rows, 'permission_id'), $layout['groups'])));
        $this->assertSame([], array_intersect($all, Employee_rules::AUTOMATIC));
    }

    public function testAJobIsNeverTrustedOnlyTheBoxes(): void
    {
        // the editor lacks config: posting it is refused whatever job is named
        $editor = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'customers' => 'home'];
        [$tree, $of] = self::shop([], $editor, false);
        $post = ['perm_role' => 'owner', 'branches_mode' => 'all', 'branches' => ['1'], 'grants' => ['sales', 'config']];
        $this->assertSame(['rpos_people_grant_not_held', []], Employee_rules::parse_grants($post, $tree, [], $of)['errors']['grants']);
        // nor a branch the editor does not hold
        $post = ['branches_mode' => 'all', 'branches' => ['2'], 'grants' => ['sales']];
        $this->assertSame(['rpos_people_grant_not_held', []], Employee_rules::parse_grants($post, $tree, [], $of)['errors']['grants']);
        $layout = Employee_rules::layout($tree, self::BRANCHES, false, true);
        $this->assertSame([true, false], array_column($layout['branches'], 'can_grant'));
    }

    // ------------------------------------------------------------------ a job given in full (#342)

    /**
     * The shop above with Cash-in and cash-out and the Expenses report too, as Employee_form builds its two tabs: [the
     * tab as it is (a feature that's off left out, as Employee_store leaves it out), the tab as if every feature were on,
     * every permission's module]; $without: modules this shop hasn't
     * @return array{0: list<array>, 1: list<array>, 2: array<string, string>}
     */
    private static function shop_with_features(array $target, array $editor = [], bool $super = true, array $without = []): array
    {
        $subs = self::SHOP_SUBS;
        $subs['cashups'] = [\Radiance\Wallets::PERMISSION => null];
        $subs['reports']['reports_expenses_categories'] = null;
        $modules = array_values(array_diff(self::SHOP_MODULES, $without));
        $permissions = [];
        $locations = [];
        foreach ($modules as $m) {
            $permissions[] = ['permission_id' => $m, 'module_id' => $m];
            foreach ($subs[$m] ?? [] as $id => $location) {
                $permissions[] = ['permission_id' => $id, 'module_id' => $m];
                if ($location !== null) {
                    $locations[$id] = $location;
                }
            }
        }
        $tree = static fn (array $modules, array $permissions): array => Employee_rules::tree(array_map(static fn (string $m): array => ['module_id' => $m], $modules), $permissions, $target, $editor, $super,
            static fn (string $p): string => strtoupper($p), null, $locations);
        $shown_modules = array_values(array_filter($modules, static fn (string $m): bool => \Radiance\Features::module_on($m)));
        $shown = array_values(array_filter($permissions, static fn (array $p): bool => \Radiance\Features::module_on($p['module_id']) && \Radiance\Features::permission_on($p['permission_id'])));

        return [$tree($shown_modules, $shown), $tree($modules, $permissions), array_column($permissions, 'module_id', 'permission_id')];
    }

    /** What a job's boxes (as the tab ticks them, the first branch) give, then the job given in full: [parse_grants' grants, with_hidden's] */
    private static function given_job(string $role, array $shop): array
    {
        [$tree, $full, $of] = $shop;
        $boxes = Employee_rules::layout($tree, self::BRANCHES, false, true)['roles'][$role];
        $parsed = Employee_rules::parse_grants(['branches_mode' => 'all', 'branches' => ['1'], 'grants' => $boxes], $tree, [], $of);
        TestCase::assertSame([], $parsed['errors'], $role);

        return [$parsed['grants'], Employee_rules::with_hidden($role, $parsed['grants'], $tree, $full)];
    }

    public function testAJobGivenWhileItsFeatureIsOffKeepsThatFeaturesGrantsHidden(): void
    {
        try {
            // Gift cards off: the Cashier's boxes are without it, and the job gives it all the same (owner: "Ibigay pa rin, nakatago")
            \Radiance\Features::given(['giftcards']);
            $shop = self::shop_with_features([]);
            $this->assertSame(['sales', 'cashups', \Radiance\Wallets::PERMISSION, 'customers'], Employee_rules::layout($shop[0], self::BRANCHES, false, true)['roles']['cashier']);
            $this->assertContains('giftcards', Employee_rules::layout($shop[1], self::BRANCHES, false, true)['roles']['cashier'], 'the tab as if every feature were on');
            [$parsed, $given] = self::given_job('cashier', $shop);
            $this->assertSame(['home' => 'both', 'customers' => 'home', 'sales' => 'home', 'sales_stock' => '--', 'cashups' => 'home', \Radiance\Wallets::PERMISSION => '--'], $parsed);
            $this->assertSame($parsed + ['giftcards' => 'home'], $given, 'Gift cards added with its menu group, nothing else changed');

            // E-wallets off too: Cash-in and cash-out, with its Cash count
            \Radiance\Features::given(['ewallets', 'giftcards']);
            [$parsed, $given] = self::given_job('cashier', self::shop_with_features([]));
            $this->assertArrayNotHasKey(\Radiance\Wallets::PERMISSION, $parsed);
            $this->assertSame($parsed + ['giftcards' => 'home', \Radiance\Wallets::PERMISSION => '--'], $given);

            // a feature off that isn't in the job: nothing added (Expenses off, a Cashier)
            \Radiance\Features::given(['expenses']);
            $shop = self::shop_with_features([]);
            [$parsed, $given] = self::given_job('cashier', $shop);
            $this->assertSame($parsed, $given);
            // the Manager with Expenses off: Expenses, Expense types and the Expenses report, the rest as the tab gives it
            $this->assertSame([], array_intersect(['expenses', 'expenses_categories', 'reports_expenses_categories'], Employee_rules::layout($shop[0], self::BRANCHES, false, true)['roles']['manager']));
            [$parsed, $given] = self::given_job('manager', $shop);
            $this->assertSame('home', $parsed['office'] ?? null, 'Office already, with Reports');
            $this->assertSame(['expenses' => 'home', 'expenses_categories' => 'office', 'reports_expenses_categories' => '--'], array_diff_key($given, $parsed));
            $this->assertSame($parsed, array_intersect_key($given, $parsed), 'no other grant changed');
            // every feature the Owner's "*" has, all off at once
            \Radiance\Features::given(\Radiance\Features::MAY_BE_OFF);
            [$parsed, $given] = self::given_job('owner', self::shop_with_features([]));
            $added = array_keys(array_diff_key($given, $parsed));
            sort($added);
            $this->assertSame(['cashups_ewallet', 'expenses', 'expenses_categories', 'giftcards', 'item_kits', 'notices', 'reports_expenses_categories'], $added);

            // never what the editor doesn't hold: an editor without Gift cards adds a Cashier without it
            \Radiance\Features::given(['giftcards']);
            $editor = ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--', 'cashups' => 'home', \Radiance\Wallets::PERMISSION => '--', 'customers' => 'home'];
            [$parsed, $given] = self::given_job('cashier', self::shop_with_features([], $editor, false));
            $this->assertSame($parsed, $given);
            $editor['giftcards'] = 'home';
            [$parsed, $given] = self::given_job('cashier', self::shop_with_features([], $editor, false));
            $this->assertSame($parsed + ['giftcards' => 'home'], $given, 'one who holds it gives it');

            // Office comes with an Office module that's hidden: Inventory in a shop without Reports, Notices off
            \Radiance\Features::given(['notices']);
            [$parsed, $given] = self::given_job('inventory', self::shop_with_features([], [], true, ['reports']));
            $this->assertArrayNotHasKey('office', $parsed);
            $this->assertSame(['notices' => 'office', 'office' => 'home'], array_diff_key($given, $parsed));

            // every feature on: the two tabs are one, nothing to add
            \Radiance\Features::given([]);
            $shop = self::shop_with_features([]);
            $this->assertSame($shop[0], $shop[1]);
            [$parsed, $given] = self::given_job('owner', $shop);
            $this->assertSame($parsed, $given);
        } finally {
            \Radiance\Features::given(null);
        }
    }

    public function testOutranks(): void
    {
        $this->assertTrue(Employee_rules::outranks(['config' => 'office', 'home' => 'both'], ['home' => 'both'], false));
        $this->assertFalse(Employee_rules::outranks(['home' => 'both'], ['home' => 'both', 'config' => 'office'], false));
        $this->assertFalse(Employee_rules::outranks(['config' => 'office'], [], true));
    }

    public function testMysqlOrder(): void
    {
        $list = ['reports_sales_taxes', 'reports_sales', 'Reports_Items', 'reports_inventory'];
        usort($list, [Employee_rules::class, 'mysql_order']);
        $this->assertSame(['reports_inventory', 'Reports_Items', 'reports_sales', 'reports_sales_taxes'], $list);
        $this->assertLessThan(0, Employee_rules::mysql_order('sales_z', 'sales__'));
    }
}
