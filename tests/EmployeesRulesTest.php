<?php
use PHPUnit\Framework\TestCase;

/*
 * The employee form's rules (modules/employees/lib/Employee_rules.php): the login tab, the permissions tree as
 * RadOSPOS lists it, what a posted permissions tab grants, and the rules that stop an employee from giving what they do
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

    public function testTheTreeAsRadOsposListsIt(): void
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
        $this->assertSame(['home' => 'both', 'reports' => 'home', 'reports_sales' => '--', 'reports_sales_all' => '--'], Employee_rules::parse_grants($post, $mine, [], $modules_of)['grants']);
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
        // a location with a space keeps its grant; an unknown menu group is home; the unlisted sales_hidden stays with sales
        $this->assertSame(['home' => 'both', 'items' => 'home', 'items_main branch' => '--', 'sales' => 'office', 'sales_delete' => '--', 'sales_stock' => '--', 'config' => 'home', 'sales_hidden' => '--'], $parsed['grants']);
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
        $this->assertSame(['employees_subpermission_required', []], Employee_rules::parse_grants(['grants' => []], $tree, [], self::modules_of())['errors']['grants']);
        $this->assertSame(['employees_subpermission_required', []], Employee_rules::parse_grants(['grants' => ['home', 'sales']], $tree, [], self::modules_of())['errors']['grants']);
        $this->assertSame([], Employee_rules::parse_grants(['grants' => ['home', 'sales', 'sales_stock']], $tree, [], self::modules_of())['errors']);
        // a sub-permission without its module is not given
        $parsed = Employee_rules::parse_grants(['grants' => ['home', 'sales_stock']], $tree, [], self::modules_of());
        $this->assertSame(['home' => 'home'], $parsed['grants']);
        // and an unticked module takes its unlisted sub-permissions with it
        $parsed = Employee_rules::parse_grants(['grants' => ['home']], $tree, ['home' => 'both', 'sales' => 'home', 'sales_hidden' => '--'], self::modules_of());
        $this->assertSame(['home' => 'home'], $parsed['grants']);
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
