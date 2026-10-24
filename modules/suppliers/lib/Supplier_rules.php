<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';
require_once dirname(__DIR__, 2) . '/reports/bir/Bir_atc.php';

/**
 * The supplier form (RadOSPOS views/suppliers/form.php, Suppliers::save): the company (required), the agency, the
 * category (Supplier::GOODS_SUPPLIER 0 / COST_SUPPLIER 1), the person fields, the account number and the tax id.
 * Fixed on purpose: the required fields and the email format are checked on the server too; a category that is not
 * one of the two, a value longer than its column, or an account number another supplier has are refused with a
 * message (OSPOS stored what was posted, cut long text, and failed on the account number's unique key with "Supplier
 * update or add failed").
 *
 * The BIR fields (#74, owner 2026-10-25: "2307 for suppliers"; migrations/0006, rpos_bir_suppliers): individual or
 * corporation, VAT-registered or not, the tax code withheld (Bir_atc: WI codes for individuals, WC for corporations),
 * and the registered name, address and ZIP when they differ from the form's. The TIN stays the Tax Id. Each is a
 * choice from the form's list or text up to 255 characters; the ZIP is 4 digits. A post without them (an older
 * screen) leaves the stored ones as they are ('bir' => null).
 */
final class Supplier_rules
{
    public const GOODS_SUPPLIER = 0;
    public const COST_SUPPLIER = 1;

    /** suppliers.tax_id is varchar(32) */
    public const TAX_ID_MAX = 32;

    /** The BIR fields' choices (value => language key) */
    public const PAYEE_TYPES = ['' => 'rpos_bir_not_set', 'I' => 'rpos_bir_payee_individual', 'C' => 'rpos_bir_payee_corporation'];
    public const VAT_STATUSES = ['' => 'rpos_bir_not_set', 'V' => 'rpos_bir_vat_registered', 'N' => 'rpos_bir_non_vat'];

    /**
     * @param array<string, mixed> $post $_POST
     * @param callable(string): bool $account_taken another supplier has this account number
     * @return array{person: array<string, mixed>, supplier: array<string, mixed>, bir: array<string, string>|null, errors: array<string, array{0: string, 1: list<string>}>}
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
        $bir = self::bir($post, $errors);

        // the form's order: company, category, agency, then the person fields, then account number and tax id
        $ordered = array_intersect_key($errors, array_flip(['company_name', 'category', 'agency_name'])) + $parsed['errors'] + $errors;

        return ['person' => $parsed['person'], 'supplier' => $supplier, 'bir' => $bir, 'errors' => $ordered];
    }

    /**
     * The BIR fields as posted (null when the post has none of them); a problem goes into $errors
     * @param array<string, array{0: string, 1: list<string>}> $errors
     * @return array<string, string>|null payee_type, vat_status, atc, registered_name, registered_address, zip
     */
    private static function bir(array $post, array &$errors): ?array
    {
        $fields = ['bir_payee_type', 'bir_vat_status', 'bir_atc', 'bir_registered_name', 'bir_registered_address', 'bir_zip'];
        if (array_intersect($fields, array_keys($post)) === []) {
            return null;
        }
        $text = static fn (string $key): string => trim(People_rules::text($post, $key));
        $bir = [
            'payee_type' => $text('bir_payee_type'),
            'vat_status' => $text('bir_vat_status'),
            'atc' => $text('bir_atc'),
            'registered_name' => $text('bir_registered_name'),
            'registered_address' => $text('bir_registered_address'),
            'zip' => $text('bir_zip'),
        ];
        if (!isset(self::PAYEE_TYPES[$bir['payee_type']])) {
            $errors['bir_payee_type'] = ['rpos_people_choose', ['rpos_bir_supplier_payee_type']];
        }
        if (!isset(self::VAT_STATUSES[$bir['vat_status']])) {
            $errors['bir_vat_status'] = ['rpos_people_choose', ['rpos_bir_supplier_vat_status']];
        }
        if ($bir['atc'] !== '' && !Bir_atc::exists($bir['atc'])) {
            $errors['bir_atc'] = ['rpos_people_choose', ['rpos_bir_supplier_atc']];
        } elseif ($bir['atc'] !== '' && !isset($errors['bir_payee_type']) && !Bir_atc::fits($bir['atc'], $bir['payee_type'])) {
            $errors['bir_atc'] = ['rpos_bir_supplier_atc_payee', []];
        }
        foreach (['registered_name' => 'rpos_bir_supplier_registered_name', 'registered_address' => 'rpos_bir_supplier_registered_address'] as $field => $label) {
            if (People_rules::too_long($field, $bir[$field])) {
                $errors['bir_' . $field] = People_rules::too_long_error($label, People_rules::TEXT_MAX);
            }
        }
        if ($bir['zip'] !== '' && !preg_match('/^\d{4}$/', $bir['zip'])) {
            $errors['bir_zip'] = ['rpos_bir_zip_invalid', []];
        }

        return $bir;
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
