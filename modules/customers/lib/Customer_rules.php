<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';

/**
 * The customer form (RadOSPOS views/customers/form.php, Customers::save), as plain PHP so the rules are unit-tested.
 * Money is whole centavos (customers.discount is decimal(15,2): core/schema_map.php).
 *
 * As RadOSPOS: registration consent is required; first and last name are required and name-cased; the email and the
 * account number may not belong to another customer; a blank account number or company is stored as NULL; the
 * discount code (C-028: "(PWD) - Person with Disabilities", "(SC) - Senior Citizen"; #85 adds "(NAAC) - National
 * Athletes and Coaches" and "(SP) - Solo Parent") puts its discount in the read-only discount box (20.00, Solo Parent
 * 10.00: Radiance\Pos\DiscountBuyer) and blank puts 0.00, so no other discount can be typed; the discount type
 * defaults to percent; taxable is a checkbox; the rewards package and the tax code are offered only when the shop uses
 * them. DECISIONS.md Q10: a code's discount is a PERCENT discount, never a fixed ₱20 (the Fixed radio is off for them).
 *
 * Fixed on purpose (security / data integrity):
 * - the server checks what the browser checked (required fields, duplicates) and refuses a discount the form cannot
 *   produce (only the stored one, or the one the discount code gives): OSPOS saved any posted discount;
 * - the creation date and the employee who added the customer are kept from the stored row (OSPOS re-read both from
 *   the posted form, so a crafted post could change them, and an unparsable date was a fatal error);
 * - a rewards package or tax code the form did not show (rewards off, destination tax off) keeps its stored value
 *   (OSPOS saved NULL over it); a posted package or tax code must exist;
 * - a value longer than its column is refused (MySQL cut it).
 */
final class Customer_rules
{
    public const PERCENT = 0;
    public const FIXED = 1;

    /** The discount codes (value => option text, as the form lists them; what each gives: DiscountBuyer::PERCENT) */
    public const DISCOUNT_CODES = ['' => '', 'PWD' => '(PWD) - Person with Disabilities', 'SC' => '(SC) - Senior Citizen',
        'NAAC' => '(NAAC) - National Athletes and Coaches', 'SP' => '(SP) - Solo Parent'];

    /** customers.tax_id is varchar(32) */
    public const TAX_ID_MAX = 32;

    /** The MailChimp statuses the form offers */
    public const MAILCHIMP_STATUSES = ['subscribed', 'unsubscribed', 'cleaned', 'pending'];

    /**
     * @param array<string, mixed> $post $_POST
     * @param array{
     *   existing: array<string, mixed>|null, person_id: int, now: string,
     *   rewards: bool, package_ids: list<int>, destination_tax: bool, tax_codes: array<int, string>,
     *   email_taken: callable(string): bool, account_taken: callable(string): bool
     * } $context existing = the stored customer (null: a new one); person_id = who is saving; now = 'Y-m-d H:i:s';
     *   rewards = customer_reward_enable; destination_tax = use_destination_based_tax; tax_codes = id => "CODE name"
     * @return array{person: array<string, mixed>, customer: array<string, mixed>, mailchimp: array{status: ?string, vip: ?bool}, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, array $context): array
    {
        $existing = $context['existing'];
        $text = static fn (string $key): string => People_rules::text($post, $key);
        $errors = [];

        if (($post['consent'] ?? null) === null) {
            $errors['consent'] = ['customers_consent_required', []];
        }
        $parsed = People_rules::parse($post, false);
        $person = $parsed['person'];
        $errors += $parsed['errors'];
        if (!isset($errors['email']) && $person['email'] !== '' && ($context['email_taken'])($person['email'])) {
            $errors['email'] = ['customers_email_duplicate', []];
        }

        $code = $text('discount_code');
        if (!array_key_exists($code, self::DISCOUNT_CODES)) {
            $errors['discount_code'] = ['rpos_people_choose', ['customers_discount_code']];
            $code = (string) ($existing['discount_code'] ?? '');
        }
        $coded = isset(\Radiance\Pos\DiscountBuyer::PERCENT[$code]);
        $discount_text = trim($text('discount'));
        $discount = self::amount($discount_text === '' ? '0' : $discount_text);
        $implied = self::implied($code);
        if ($discount === null) {
            $errors['discount'] = ['rpos_people_number', ['customers_discount']];
        } elseif ($discount !== $implied && ($existing === null || $discount !== (int) $existing['discount'])) {
            $errors['discount'] = ['rpos_people_discount_follows_code', []];
        }
        $type = $text('discount_type') === '1' ? self::FIXED : self::PERCENT;
        if ($coded) {
            $type = self::PERCENT; // DECISIONS.md Q10
        }

        $account = $text('account_number');
        $company = $text('company_name');
        $customer = [
            'consent' => ($post['consent'] ?? null) !== null ? 1 : 0,
            'account_number' => $account === '' ? null : $account,
            'tax_id' => $text('tax_id'),
            'company_name' => $company === '' ? null : $company,
            'discount' => (int) $discount,
            'discount_type' => $type,
            'discount_code' => $code,
            'taxable' => ($post['taxable'] ?? null) !== null ? 1 : 0,
            'date' => $existing !== null ? (string) $existing['date'] : $context['now'],
            'employee_id' => $existing !== null ? (int) $existing['employee_id'] : $context['person_id'],
        ];
        foreach (['account_number' => 'customers_account_number', 'company_name' => 'customers_company_name'] as $field => $label) {
            if (People_rules::too_long($field, (string) $customer[$field])) {
                $errors[$field] = People_rules::too_long_error($label, People_rules::TEXT_MAX);
            }
        }
        if (People_rules::too_long('tax_id', $customer['tax_id'], self::TAX_ID_MAX)) {
            $errors['tax_id'] = People_rules::too_long_error('customers_tax_id', self::TAX_ID_MAX);
        }
        if ($customer['account_number'] !== null && !isset($errors['account_number']) && ($context['account_taken'])($customer['account_number'])) {
            $errors['account_number'] = ['customers_account_number_duplicate', []];
        }

        // the rewards package: only when the form showed it
        if ($context['rewards']) {
            $package = $text('package_id');
            if ($package === '') {
                $customer['package_id'] = null;
            } elseif (ctype_digit($package) && in_array((int) $package, $context['package_ids'], true)) {
                $customer['package_id'] = (int) $package;
            } else {
                $errors['package_id'] = ['rpos_people_choose', ['rewards_package']];
            }
        }
        // the tax code: only when the form showed it; the name typed picks it, a blank name clears it
        if ($context['destination_tax']) {
            $name = $text('sales_tax_code_name');
            $id = $text('sales_tax_code_id');
            if (trim($name) === '') {
                $customer['sales_tax_code_id'] = null;
            } elseif (($found = array_search($name, $context['tax_codes'], true)) !== false) {
                $customer['sales_tax_code_id'] = (int) $found;
            } elseif (ctype_digit($id) && isset($context['tax_codes'][(int) $id])) {
                $customer['sales_tax_code_id'] = (int) $id;
            } else {
                $errors['sales_tax_code_name'] = ['rpos_people_choose', ['customers_tax_code']];
            }
        }

        $status = $text('mailchimp_status');
        $shown = ($post['mailchimp_shown'] ?? null) === '1';
        $mailchimp = [
            'status' => $shown && in_array($status, self::MAILCHIMP_STATUSES, true) ? $status : null,
            'vip' => $shown ? ($post['mailchimp_vip'] ?? null) !== null : null,
        ];

        // the form's order: consent, the person fields, then the customer's own
        $order = array_flip(['consent', 'first_name', 'last_name', 'email', 'phone_number', 'address_1', 'address_2', 'city', 'state', 'zip', 'country', 'comments', 'discount_code', 'discount', 'company_name', 'account_number', 'tax_id', 'package_id', 'sales_tax_code_name']);
        uksort($errors, static fn (string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return ['person' => $person, 'customer' => $customer, 'mailchimp' => $mailchimp, 'errors' => $errors];
    }

    /** What a discount code puts in the discount box, in hundredths of a percent (SC, PWD, NAAC 20.00, SP 10.00, none 0) */
    public static function implied(string $code): int
    {
        return \Radiance\Pos\DiscountBuyer::PERCENT[$code] ?? 0;
    }

    /** A discount as centavos: up to 2 decimals, thousands commas allowed, inside decimal(15,2); null when it is not one */
    public static function amount(string $text): ?int
    {
        try {
            $value = \Radiance\Money::parse($text, 2);
        } catch (\InvalidArgumentException $e) {
            return null;
        }

        return abs($value) < 10 ** 15 ? $value : null;
    }
}
