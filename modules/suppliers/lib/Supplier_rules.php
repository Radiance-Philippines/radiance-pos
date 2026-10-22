<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';

/**
 * The supplier form (RadOSPOS views/suppliers/form.php, Suppliers::save): the company (required), the agency, the
 * category (Supplier::GOODS_SUPPLIER 0 / COST_SUPPLIER 1), the person fields, the account number and the tax id.
 * Fixed on purpose: the required fields and the email format are checked on the server too; a category that is not
 * one of the two, a value longer than its column, or an account number another supplier has are refused with a
 * message (OSPOS stored what was posted, cut long text, and failed on the account number's unique key with "Supplier
 * update or add failed").
 */
final class Supplier_rules
{
    public const GOODS_SUPPLIER = 0;
    public const COST_SUPPLIER = 1;

    /** suppliers.tax_id is varchar(32) */
    public const TAX_ID_MAX = 32;

    /**
     * @param array<string, mixed> $post $_POST
     * @param callable(string): bool $account_taken another supplier has this account number
     * @return array{person: array<string, mixed>, supplier: array<string, mixed>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse(array $post, callable $account_taken): array
    {
        $parsed = People_rules::parse($post, true);
        $errors = [];
        $text = static fn (string $key): string => People_rules::text($post, $key);

        $company = $text('company_name');
        if (trim($company) === '') {
            $errors['company_name'] = ['suppliers_company_name_required', []];
        }
        $category = $text('category');
        if (!in_array($category, ['0', '1'], true)) {
            $errors['category'] = ['rpos_people_choose', ['suppliers_category']];
        }
        $account = $text('account_number');
        $supplier = [
            'company_name' => $company,
            'agency_name' => $text('agency_name'),
            'category' => (int) $category,
            'account_number' => $account === '' ? null : $account,
            'tax_id' => $text('tax_id'),
        ];
        foreach (['company_name' => 'suppliers_company_name', 'agency_name' => 'suppliers_agency_name', 'account_number' => 'suppliers_account_number'] as $field => $label) {
            if (!isset($errors[$field]) && People_rules::too_long($field, (string) $supplier[$field])) {
                $errors[$field] = People_rules::too_long_error($label, People_rules::TEXT_MAX);
            }
        }
        if (People_rules::too_long('tax_id', $supplier['tax_id'], self::TAX_ID_MAX)) {
            $errors['tax_id'] = People_rules::too_long_error('suppliers_tax_id', self::TAX_ID_MAX);
        }
        if ($supplier['account_number'] !== null && !isset($errors['account_number']) && $account_taken($supplier['account_number'])) {
            $errors['account_number'] = ['customers_account_number_duplicate', []];
        }

        // the form's order: company, category, agency, then the person fields, then account number and tax id
        $ordered = array_intersect_key($errors, array_flip(['company_name', 'category', 'agency_name'])) + $parsed['errors'] + $errors;

        return ['person' => $parsed['person'], 'supplier' => $supplier, 'errors' => $ordered];
    }

    /** Supplier::get_category_name */
    public static function category_name(int $category): string
    {
        return match ($category) {
            self::GOODS_SUPPLIER => \Radiance\Lang::line('suppliers_goods'),
            self::COST_SUPPLIER => \Radiance\Lang::line('suppliers_cost'),
            default => '',
        };
    }
}
