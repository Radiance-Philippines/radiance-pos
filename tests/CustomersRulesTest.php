<?php
use PHPUnit\Framework\TestCase;

/*
 * The customer form's rules (modules/customers/lib/Customer_rules.php): consent, duplicates, the SC/PWD discount code
 * (C-028) and DECISIONS.md Q10 (SC/PWD is 20% percent), what the form did not show keeps its stored value, the date and
 * the employee who added the customer come from the stored row, MailChimp only when its tab was shown.
 */
require_once __DIR__ . '/../modules/customers/lib/Customer_rules.php';

final class CustomersRulesTest extends TestCase
{
    private const STORED = [
        'person_id' => 7, 'discount' => 2000, 'discount_type' => 1, 'discount_code' => 'SC', 'package_id' => 2, 'points' => 15,
        'sales_tax_code_id' => 1, 'date' => '2025-01-28 15:20:40', 'employee_id' => 1, 'account_number' => 'ACC-7',
    ];

    private function context(?array $existing = self::STORED, array $over = []): array
    {
        return $over + [
            'existing' => $existing, 'person_id' => 3, 'now' => '2026-10-22 09:00:00', 'rewards' => false, 'package_ids' => [1, 2],
            'destination_tax' => false, 'tax_codes' => [1 => 'DEFAULT default'],
            'email_taken' => static fn (string $email): bool => $email === 'taken@example.com',
            'account_taken' => static fn (string $account): bool => $account === 'ACC-8',
        ];
    }

    private function post(array $over = []): array
    {
        return $over + ['consent' => '1', 'first_name' => 'Rosemarie', 'last_name' => 'Saba', 'discount_code' => 'SC', 'discount' => '20.00', 'discount_type' => '0', 'taxable' => '1'];
    }

    public function testConsentIsRequired(): void
    {
        $post = $this->post();
        unset($post['consent']);
        $parsed = Customer_rules::parse($post, $this->context());
        $this->assertSame(['customers_consent_required', []], $parsed['errors']['consent']);
        $this->assertSame(1, Customer_rules::parse($this->post(), $this->context())['customer']['consent']);
    }

    public function testDuplicatesAreRefused(): void
    {
        $parsed = Customer_rules::parse($this->post(['email' => 'TAKEN@example.com', 'account_number' => 'ACC-8']), $this->context());
        $this->assertSame(['customers_email_duplicate', []], $parsed['errors']['email']);
        $this->assertSame(['customers_account_number_duplicate', []], $parsed['errors']['account_number']);
        // the form's order: consent first, the person fields, then the customer's own
        $this->assertSame(['email', 'account_number'], array_keys($parsed['errors']));
    }

    public function testBlankAccountAndCompanyAreNull(): void
    {
        $customer = Customer_rules::parse($this->post(['account_number' => '', 'company_name' => '', 'tax_id' => '123-456']), $this->context())['customer'];
        $this->assertNull($customer['account_number']);
        $this->assertNull($customer['company_name']);
        $this->assertSame('123-456', $customer['tax_id']);
    }

    public function testTheDiscountFollowsTheCode(): void
    {
        // SC/PWD: 20.00, percent (Q10), even when Fixed is posted
        $customer = Customer_rules::parse($this->post(['discount_type' => '1']), $this->context())['customer'];
        $this->assertSame([2000, Customer_rules::PERCENT, 'SC'], [$customer['discount'], $customer['discount_type'], $customer['discount_code']]);
        $customer = Customer_rules::parse($this->post(['discount_code' => 'PWD']), $this->context())['customer'];
        $this->assertSame([2000, 'PWD'], [$customer['discount'], $customer['discount_code']]);
        // no code: 0.00, and then the type can be fixed
        $customer = Customer_rules::parse($this->post(['discount_code' => '', 'discount' => '0.00', 'discount_type' => '1']), $this->context())['customer'];
        $this->assertSame([0, Customer_rules::FIXED, ''], [$customer['discount'], $customer['discount_type'], $customer['discount_code']]);
        // a new customer's blank discount box is 0
        $this->assertSame(0, Customer_rules::parse($this->post(['discount_code' => '', 'discount' => '']), $this->context(null))['customer']['discount']);
        // the stored discount (an imported 5.00) may stay, read-only as it is
        $stored = ['discount' => 500, 'discount_code' => ''] + self::STORED;
        $customer = Customer_rules::parse($this->post(['discount_code' => '', 'discount' => '5.00']), $this->context($stored))['customer'];
        $this->assertSame(500, $customer['discount']);
        // anything else is refused: the box is read-only (C-028)
        foreach (['100', '19.99', '5.00'] as $typed) {
            $errors = Customer_rules::parse($this->post(['discount' => $typed]), $this->context())['errors'];
            $this->assertSame(['rpos_people_discount_follows_code', []], $errors['discount'], $typed);
        }
        $this->assertSame(['rpos_people_number', ['customers_discount']], Customer_rules::parse($this->post(['discount' => '20.001']), $this->context())['errors']['discount']);
        $this->assertSame(['rpos_people_choose', ['customers_discount_code']], Customer_rules::parse($this->post(['discount_code' => 'VIP']), $this->context())['errors']['discount_code']);
    }

    public function testTheDateAndTheEmployeeAreNeverTakenFromThePost(): void
    {
        $customer = Customer_rules::parse($this->post(['date' => '01/01/2000 01:00:00 AM', 'employee_id' => '2']), $this->context())['customer'];
        $this->assertSame(['2025-01-28 15:20:40', 1], [$customer['date'], $customer['employee_id']]);
        $customer = Customer_rules::parse($this->post(['date' => 'garbage', 'employee_id' => '2']), $this->context(null))['customer'];
        $this->assertSame(['2026-10-22 09:00:00', 3], [$customer['date'], $customer['employee_id']]);
    }

    public function testWhatTheFormDidNotShowKeepsItsValue(): void
    {
        $customer = Customer_rules::parse($this->post(), $this->context())['customer'];
        $this->assertArrayNotHasKey('package_id', $customer);
        $this->assertArrayNotHasKey('sales_tax_code_id', $customer);
        $this->assertArrayNotHasKey('points', $customer);
    }

    public function testThePackageWhenRewardsAreOn(): void
    {
        $context = $this->context(self::STORED, ['rewards' => true]);
        $this->assertSame(1, Customer_rules::parse($this->post(['package_id' => '1']), $context)['customer']['package_id']);
        $this->assertNull(Customer_rules::parse($this->post(['package_id' => '']), $context)['customer']['package_id']);
        $this->assertSame(['rpos_people_choose', ['rewards_package']], Customer_rules::parse($this->post(['package_id' => '3']), $context)['errors']['package_id']);
    }

    public function testTheTaxCodeWithDestinationBasedTax(): void
    {
        $context = $this->context(self::STORED, ['destination_tax' => true]);
        $this->assertSame(1, Customer_rules::parse($this->post(['sales_tax_code_name' => 'DEFAULT default', 'sales_tax_code_id' => '']), $context)['customer']['sales_tax_code_id']);
        $this->assertSame(1, Customer_rules::parse($this->post(['sales_tax_code_name' => 'DEF', 'sales_tax_code_id' => '1']), $context)['customer']['sales_tax_code_id']);
        $this->assertNull(Customer_rules::parse($this->post(['sales_tax_code_name' => '', 'sales_tax_code_id' => '1']), $context)['customer']['sales_tax_code_id']);
        $this->assertSame(['rpos_people_choose', ['customers_tax_code']], Customer_rules::parse($this->post(['sales_tax_code_name' => 'X', 'sales_tax_code_id' => '2']), $context)['errors']['sales_tax_code_name']);
    }

    public function testMailchimpOnlyWhenItsTabWasShown(): void
    {
        $this->assertSame(['status' => null, 'vip' => null], Customer_rules::parse($this->post(['mailchimp_status' => 'pending']), $this->context())['mailchimp']);
        $this->assertSame(['status' => 'unsubscribed', 'vip' => false], Customer_rules::parse($this->post(['mailchimp_shown' => '1', 'mailchimp_status' => 'unsubscribed']), $this->context())['mailchimp']);
        $this->assertSame(['status' => null, 'vip' => true], Customer_rules::parse($this->post(['mailchimp_shown' => '1', 'mailchimp_status' => 'evil', 'mailchimp_vip' => '1']), $this->context())['mailchimp']);
    }

    public function testLongValuesAreRefused(): void
    {
        $errors = Customer_rules::parse($this->post(['tax_id' => str_repeat('9', 33), 'company_name' => str_repeat('c', 256), 'account_number' => str_repeat('a', 256)]), $this->context())['errors'];
        $this->assertSame(['rpos_people_too_long', ['customers_tax_id', '32']], $errors['tax_id']);
        $this->assertSame(['rpos_people_too_long', ['customers_company_name', '255']], $errors['company_name']);
        $this->assertSame(['rpos_people_too_long', ['customers_account_number', '255']], $errors['account_number']);
        $this->assertArrayNotHasKey('tax_id', Customer_rules::parse($this->post(['tax_id' => str_repeat('9', 32)]), $this->context())['errors']);
    }
}
