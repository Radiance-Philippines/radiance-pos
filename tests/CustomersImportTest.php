<?php
use PHPUnit\Framework\TestCase;

/*
 * The customer CSV import (modules/customers/lib/Customer_import.php): RadOSPOS's template and rules
 * (Customers::do_csv_import), every line checked before anything is written, the good lines imported and the failed
 * ones listed in OSPOS's words.
 */
require_once __DIR__ . '/PeopleShopTest.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_import.php';
require_once __DIR__ . '/../modules/customers/lib/Customer_store.php';

final class CustomersImportTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function csv(string $content): string
    {
        $file = sys_get_temp_dir() . '/rpos-customers-' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    private function context(array $emails = [], array $accounts = []): array
    {
        return [
            'email_taken' => static fn (string $e): bool => in_array($e, $emails, true),
            'account_taken' => static fn (string $a): bool => in_array($a, $accounts, true),
            'person_id' => 3,
            'now' => '2026-10-22 09:30:00',
        ];
    }

    public function testTheTemplateIsRadOsposOwn(): void
    {
        $this->assertSame(file_get_contents(__DIR__ . '/../modules/customers/import_customers.csv'), Customer_import::template());
        $header = str_getcsv(strtok(Customer_import::template(), "\n"), ',', '"', '');
        $this->assertSame(Customer_import::COLUMNS, $header);
        // the template's own sample line imports
        $rows = Customer_import::read($this->csv(Customer_import::template()));
        $checked = Customer_import::check($rows, $this->context());
        $this->assertSame([], $checked['failed']);
        $row = $checked['rows'][0];
        $this->assertSame(['Bob', 'Smith', 1, 'bsmith@nowhere.com', '585-555-1111', 'Apt 4', 'Awesome guy'], [$row['person']['first_name'], $row['person']['last_name'], $row['person']['gender'], $row['person']['email'], $row['person']['phone_number'], $row['person']['address_2'], $row['person']['comments']]);
        $this->assertSame([1, '', 500, 0, 1, '2026-10-22 09:30:00', 3], [$row['customer']['consent'], $row['customer']['company_name'], $row['customer']['discount'], $row['customer']['discount_type'], $row['customer']['taxable'], $row['customer']['date'], $row['customer']['employee_id']]);
        $this->assertArrayNotHasKey('account_number', $row['customer']);
        $this->assertArrayNotHasKey('discount_code', $row['customer']); // C-029
    }

    public function testEachLineIsCheckedAsOspos(): void
    {
        $head = implode(',', Customer_import::COLUMNS) . "\n";
        $line = static fn (array $over): string => implode(',', array_replace(['ana', 'cruz', '0', 'y', '', '', '', '', '', '', '', '', '', '', '', '0', '0', ''], $over)) . "\n";
        $content = "\xEF\xBB\xBF" . $head
            . $line([4 => 'ANA@x.ph'])                     // 1 ok (the email lowercased; names as typed)
            . $line([3 => ''])                             // 2 no consent
            . "a,b,1,y,,,,,,,,,,,,\n"                      // 3 16 cells: ok
            . "a,b,1,y,,,,,,,,,,,\n"                       // 4 15 cells: fails
            . $line([4 => 'ana@x.ph'])                     // 5 the email of line 1
            . $line([4 => 'old@x.ph'])                     // 6 a customer's email already
            . $line([14 => 'A-1'])                         // 7 ok, account A-1
            . $line([14 => 'a-1'])                         // 8 the account of line 7 (case-insensitive, as MySQL)
            . $line([14 => 'ACC-7'])                       // 9 a customer's account already
            . $line([2 => 'M'])                            // 10 gender must be blank, 1 or 0
            . $line([2 => ''])                             // 11 ok: no gender
            . $line([15 => '12.345'])                      // 12 discount: 2 decimals at most
            . $line([15 => 'abc'])                         // 13 not a number
            . $line([16 => '2'])                           // 14 discount type 0 or 1
            . $line([4 => 'new@x.ph', 14 => 'ACC-7'])      // 15 a new email, a taken account: fails (OSPOS let it in)
            . ",,,,,,,,,,,,,,,,,\n"                        // 16 an empty line: skipped
            . "\n"                                         // 17 a blank line: skipped
            . $line([0 => str_repeat('x', 256)])           // 18 too long
            . $line([15 => '"1,250.50"', 17 => 'yes']);    // 19 ok
        $rows = Customer_import::read($this->csv($content));
        $checked = Customer_import::check($rows, $this->context(['old@x.ph'], ['ACC-7']));
        $this->assertSame([2, 4, 5, 6, 8, 9, 10, 12, 13, 14, 15, 18], $checked['failed']);
        $this->assertSame([1, 3, 7, 11, 19], array_column($checked['rows'], 'line'));
        $first = $checked['rows'][0];
        $this->assertSame(['ana', 'cruz', 'ana@x.ph', 0], [$first['person']['first_name'], $first['person']['last_name'], $first['person']['email'], $first['person']['gender']]);
        $this->assertNull($checked['rows'][3]['person']['gender']);
        $this->assertSame([125050, 1], [$checked['rows'][4]['customer']['discount'], $checked['rows'][4]['customer']['taxable']]);
        $this->assertSame('Customer import successful with some failures: (12): 2, 4, 5, 6, 8, 9, 10, 12, 13, 14, 15, 18', Customer_import::failure_message('Customer import successful with some failures:', $checked['failed']));
    }

    public function testAWindowsFileKeepsItsLetters(): void
    {
        $content = implode(',', Customer_import::COLUMNS) . "\n" . "Jos\xE9,Pe\xF1aflor,1,y,,,,,,,,,,,,0,0,y\n" . "Ma\xC3\xB1a,UTF-8,1,y,,,,,,,,,,,,0,0,y\n";
        $rows = Customer_import::read($this->csv($content));
        $this->assertSame(['José', 'Peñaflor'], array_slice($rows[1], 0, 2));
        $this->assertSame('Maña', $rows[2][0]);
    }

    public function testNoFileNoRowsTooManyRows(): void
    {
        $this->assertNull(Customer_import::read('/nonexistent/file.csv'));
        $this->assertSame([], Customer_import::read($this->csv('')));
        $this->assertSame([], Customer_import::read($this->csv(implode(',', Customer_import::COLUMNS) . "\n")));
        $this->assertNull(Customer_import::read($this->csv(str_repeat("a,b\n", Customer_import::MAX_ROWS + 2))));
    }

    public function testTheGoodLinesAreWritten(): void
    {
        [$db, $file] = rpos_people_test_shop('customers_import');
        try {
            $store = new Customer_store($db);
            $content = implode(',', Customer_import::COLUMNS) . "\n" . "Pedro,Penduko,1,y,pedro@x.ph,0917,,,,,,,,ACME,P-1,0,0,y\n" . "Sc,Dup,1,y,sc@example.com,,,,,,,,,,,0,0,y\n";
            $checked = Customer_import::check(Customer_import::read($this->csv($content)), [
                'email_taken' => static fn (string $e): bool => $store->email_taken($e, null),
                'account_taken' => static fn (string $a): bool => $store->account_taken($a, null),
                'person_id' => 3,
                'now' => '2026-10-22 09:30:00',
            ]);
            $this->assertSame([2], $checked['failed']);
            $this->assertSame(1, $store->import($checked['rows']));
            $row = $db->row("SELECT c.*, p.* FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE p.email = 'pedro@x.ph'");
            $this->assertSame(['Pedro', 'ACME', 'P-1', 1, 3, null], [$row['first_name'], $row['company_name'], $row['account_number'], $row['consent'], $row['employee_id'], $row['discount_code']]);
        } finally {
            rpos_people_test_drop($file);
        }
    }
}
