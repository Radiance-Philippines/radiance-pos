<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/employees/lib/Employee_store.php on a real SQLite shop file (tests/PeopleShopTest.php's): the person, the
 * employee and the grants saved together (the grants replaced), a blank password keeping the hash, the hash never read
 * back, the delete removing the grants, and the whole permissions round trip for an editor without config.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_rules.php';
require_once __DIR__ . '/../modules/employees/lib/Employee_store.php';

final class EmployeesStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Employee_store $store;

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('employees_store');
        $this->store = new Employee_store($this->db);
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    private function person(string $first, string $last): array
    {
        return People_rules::parse(['first_name' => $first, 'last_name' => $last], true)['person'];
    }

    private function hash(int $id): string
    {
        return (string) $this->db->value('SELECT password FROM {employees} WHERE person_id = :id', ['id' => $id]);
    }

    public function testTheHashIsNeverReadForAPage(): void
    {
        $this->assertArrayNotHasKey('password', $this->store->employee(3));
        $this->assertSame('rosvil21', $this->store->employee(3)['username']);
        $this->assertNull($this->store->employee(7)); // a customer, not an employee
    }

    public function testAddsAnEmployeeWithGrants(): void
    {
        $login = Employee_rules::parse_login(['username' => 'cashier2', 'password' => 'first-pass-1', 'repeat_password' => 'first-pass-1', 'language' => 'tl-PH:talong'], ['existing' => null, 'locked' => false, 'username_taken' => fn (string $u): bool => $this->store->username_taken($u, null)]);
        $this->assertSame([], $login['errors']);
        $id = $this->store->save(null, $this->person('Ana', 'Cruz'), $login['employee'], ['home' => 'both', 'sales' => 'home', 'sales_stock' => '--']);
        $row = $this->db->row('SELECT * FROM {employees} WHERE person_id = :id', ['id' => $id]);
        $this->assertSame(['cashier2', 2, 0, 'tl-PH', 'talong'], [$row['username'], $row['hash_version'], $row['deleted'], $row['language_code'], $row['language']]);
        $this->assertTrue(password_verify('first-pass-1', $row['password']));
        $this->assertSame(['home' => 'both', 'sales' => 'home', 'sales_stock' => '--'], $this->store->grants($id));
        $this->assertTrue($this->store->username_taken('CASHIER2', null));
        $this->assertFalse($this->store->username_taken('cashier2', $id));
    }

    public function testABlankPasswordKeepsTheHashAndTheGrantsAreReplaced(): void
    {
        $before = $this->hash(3);
        $login = Employee_rules::parse_login(['username' => 'rosvil21', 'password' => '', 'language' => ':'], ['existing' => $this->store->employee(3), 'locked' => false, 'username_taken' => fn (string $u): bool => $this->store->username_taken($u, 3)]);
        $this->store->save(3, $this->person('Rosemarie', 'Saba'), $login['employee'], ['home' => 'both', 'customers' => 'office']);
        $this->assertSame($before, $this->hash(3));
        $this->assertSame(['customers' => 'office', 'home' => 'both'], $this->sorted($this->store->grants(3)));
    }

    public function testAFailedSaveKeepsTheOldGrants(): void
    {
        $before = $this->store->grants(3);
        try {
            $this->store->save(3, $this->person('Rosemarie', 'Saba'), ['username' => 'rosvil21'], ['home' => 'both', 'no_such_permission' => '--']);
            $this->fail('the grants key should refuse an unknown permission');
        } catch (PDOException $e) {
            $this->assertSame($before, $this->store->grants(3));
        }
    }

    public function testDeleteRemovesTheGrants(): void
    {
        $this->assertSame(1, $this->store->delete([4]));
        $this->assertSame([], $this->store->grants(4));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {employees} WHERE person_id = 4'));
        $this->assertSame('Johanna', $this->db->value('SELECT first_name FROM {people} WHERE person_id = 4'));
    }

    public function testAnEditorWithoutConfigCannotGiveIt(): void
    {
        // the manager (3) edits the cashier (4): config is not theirs to give, sales_delete is
        $permissions = [];
        foreach ($this->store->permissions() as $permission => $module) {
            $permissions[] = ['permission_id' => (string) $permission, 'module_id' => $module];
        }
        $target = $this->store->grants(4);
        $editor = $this->store->grants(3);
        $tree = Employee_rules::tree($this->store->modules(), $permissions, $target, $editor, false, static fn (string $p): string => $p);
        $config = array_values(array_filter($tree, static fn (array $m): bool => $m['module_id'] === 'config'))[0];
        $this->assertFalse($config['can_grant']);
        $this->assertFalse(Employee_rules::outranks($target, $editor, false));
        $this->assertTrue(Employee_rules::outranks($this->store->grants(2), $editor, false)); // the admin holds config

        $refused = Employee_rules::parse_grants(['grants' => ['home', 'sales', 'sales_stock', 'config'], 'menu_group' => ['home' => 'both', 'sales' => 'home', 'config' => 'office']], $tree, $target, $this->store->permissions());
        $this->assertSame(['rpos_people_grant_not_held', []], $refused['errors']['grants']);

        $given = Employee_rules::parse_grants(['grants' => ['home', 'sales', 'sales_stock', 'sales_delete'], 'menu_group' => ['home' => 'both', 'sales' => 'home']], $tree, $target, $this->store->permissions());
        $this->assertSame([], $given['errors']);
        $this->store->save(4, $this->person('Johanna', 'Maquirang'), ['username' => 'johanna'], $given['grants']);
        $this->assertSame(['home' => 'both', 'sales' => 'home', 'sales_delete' => '--', 'sales_stock' => '--'], $this->sorted($this->store->grants(4)));
        $this->assertSame([], $this->db->select('PRAGMA foreign_key_check'));
    }

    private function sorted(array $grants): array
    {
        ksort($grants);

        return $grants;
    }
}
