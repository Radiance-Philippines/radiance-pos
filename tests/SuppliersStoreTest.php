<?php
use PHPUnit\Framework\TestCase;

/*
 * Suppliers (modules/suppliers/lib): the form's rules (company required, category one of two, email format, account
 * number free, lengths) and the writes on a real SQLite shop file (the person and the supplier together, soft delete).
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/suppliers/lib/Supplier_rules.php';
require_once __DIR__ . '/../modules/suppliers/lib/Supplier_store.php';

final class SuppliersStoreTest extends TestCase
{
    private Db $db;
    private string $file;
    private Supplier_store $store;

    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'suppliers', 'rpos_people'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        [$this->db, $this->file] = rpos_people_test_shop('suppliers_store');
        $this->store = new Supplier_store($this->db);
    }

    protected function tearDown(): void
    {
        rpos_people_test_drop($this->file);
    }

    private function parse(array $over, ?int $id = null): array
    {
        $post = $over + ['company_name' => 'UNILAB INC', 'agency_name' => '', 'category' => '0', 'first_name' => 'uni', 'last_name' => 'lab', 'email' => '', 'account_number' => '', 'tax_id' => ''];

        return Supplier_rules::parse($post, fn (string $account): bool => $this->store->account_taken($account, $id));
    }

    public function testTheFormsRules(): void
    {
        $errors = $this->parse(['company_name' => ' ', 'category' => '5', 'email' => 'nope', 'first_name' => ''])['errors'];
        $this->assertSame(['company_name', 'category', 'first_name', 'email'], array_keys($errors));
        $this->assertSame(['suppliers_company_name_required', []], $errors['company_name']);
        $this->assertSame(['rpos_people_choose', ['suppliers_category']], $errors['category']);
        $this->assertSame(['customers_account_number_duplicate', []], $this->parse(['account_number' => 'PGTPH01'])['errors']['account_number']);
        $this->assertArrayNotHasKey('account_number', $this->parse(['account_number' => 'PGTPH01'], 11)['errors']);
        $this->assertSame(['rpos_people_too_long', ['suppliers_tax_id', '32']], $this->parse(['tax_id' => str_repeat('1', 33)])['errors']['tax_id']);

        $parsed = $this->parse(['category' => '1', 'agency_name' => 'Agency', 'account_number' => '', 'tax_id' => '000-111']);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['company_name' => 'UNILAB INC', 'agency_name' => 'Agency', 'category' => 1, 'account_number' => null, 'tax_id' => '000-111'], $parsed['supplier']);
        $this->assertSame(['Uni', 'Lab'], [$parsed['person']['first_name'], $parsed['person']['last_name']]);
        $this->assertSame('Cost Supplier', Supplier_rules::category_name(1));
        $this->assertSame('Goods Supplier', Supplier_rules::category_name(0));
    }

    public function testAddsAndUpdates(): void
    {
        $parsed = $this->parse(['account_number' => 'UNI-1']);
        $id = $this->store->save(null, $parsed['person'], $parsed['supplier']);
        $row = $this->store->supplier($id);
        $this->assertSame(['UNILAB INC', 'UNI-1', 0, 'Uni', 0], [$row['company_name'], $row['account_number'], $row['category'], $row['first_name'], $row['deleted']]);

        $parsed = $this->parse(['company_name' => 'UNILAB, INC.', 'category' => '1'], $id);
        $this->assertSame($id, $this->store->save($id, $parsed['person'], $parsed['supplier']));
        $row = $this->store->supplier($id);
        $this->assertSame(['UNILAB, INC.', null, 1], [$row['company_name'], $row['account_number'], $row['category']]);
    }

    public function testAnIdThatIsNotASupplierAddsOne(): void
    {
        $parsed = $this->parse([]);
        $before = $this->db->row('SELECT * FROM {people} WHERE person_id = 7');
        $id = $this->store->save(7, $parsed['person'], $parsed['supplier']);
        $this->assertNotSame(7, $id);
        $this->assertSame($before, $this->db->row('SELECT * FROM {people} WHERE person_id = 7'));
    }

    public function testDeleteIsSoft(): void
    {
        $this->assertSame(2, $this->store->delete([11, 12, 99]));
        $this->assertSame(2, (int) $this->db->value('SELECT COUNT(*) FROM {suppliers} WHERE deleted = 1'));
        $this->assertSame('TRIGEIA PHARMA', $this->store->supplier(11)['company_name']);
        $this->assertSame(0, $this->store->delete([]));
    }
}
