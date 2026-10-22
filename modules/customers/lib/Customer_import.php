<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';
require_once __DIR__ . '/Customer_rules.php';

/**
 * Customers from a CSV file (RadOSPOS Customers::do_csv_import with import_customers.csv): the same 18 columns
 * (First Name, Last Name, Gender, Consent, Email, Phone Number, Address 1, Address2, City, State, Zip, Country,
 * Comments, Company, Account Number, Discount, Discount_Type, Taxable), the same rules and messages:
 * - the first line is the header; data lines are numbered from 1, as the failure message lists them;
 * - a line with fewer than 16 cells, or without consent, fails; Consent and Taxable are "yes" when not blank;
 * - an email or account number another customer already has (or an earlier line of the file) fails;
 * - the good lines are imported, the failed ones listed ("Customer import successful with some failures: (2): 3, 7");
 * - names are kept as typed (OSPOS name-cases only the form); no discount code (C-029); date now, added by the importer.
 *
 * Every line is checked before anything is written; the good ones are then written in batches (Db::in_batches).
 * Fixed on purpose (data integrity): a gender other than blank, 1 (M) or 0 (F), a discount that is not a number with at
 * most 2 decimals, a discount type other than blank, 0 or 1, or a value longer than its column fails the line (MySQL
 * stored 0, or cut it: a blank gender became F); a duplicate email fails the line even when the account number is new
 * (OSPOS let it in then); an entirely empty line is skipped instead of being reported as failed; a cell that is not
 * UTF-8 is read as Windows-1252 (Excel's "CSV" on Windows), so "Peñaflor" stays whole (MySQL cut it at the ñ).
 */
final class Customer_import
{
    public const COLUMNS = ['First Name', 'Last Name', 'Gender', 'Consent', 'Email', 'Phone Number', 'Address 1', 'Address2', 'City', 'State', 'Zip', 'Country', 'Comments', 'Company', 'Account Number', 'Discount', 'Discount_Type', 'Taxable'];

    /** The most data lines one file may hold */
    public const MAX_ROWS = 10000;

    /** The person columns, in the file's order (cells 0, 1, then 4 to 12) */
    private const PERSON_CELLS = [0 => 'first_name', 1 => 'last_name', 4 => 'email', 5 => 'phone_number', 6 => 'address_1', 7 => 'address_2', 8 => 'city', 9 => 'state', 10 => 'zip', 11 => 'country', 12 => 'comments'];

    /**
     * The data lines (fgetcsv after the header), numbered from 1
     * @return array<int, list<string>>|null null when the file cannot be read or has more than MAX_ROWS lines
     */
    public static function read(string $path): ?array
    {
        $file = @fopen($path, 'r');
        if ($file === false) {
            return null;
        }
        if (fread($file, 3) !== "\xEF\xBB\xBF") {
            rewind($file);
        }
        if (fgetcsv($file, null, ',', '"', '') === false) {
            fclose($file);

            return [];
        }
        $rows = [];
        $i = 0;
        while (($cells = fgetcsv($file, null, ',', '"', '')) !== false) {
            $i++;
            // a file Excel saved as Windows-1252 (not UTF-8) keeps its ñ and é
            $rows[$i] = array_map(static fn ($c): string => mb_check_encoding((string) $c, 'UTF-8') ? (string) $c : (string) mb_convert_encoding((string) $c, 'UTF-8', 'Windows-1252'), $cells);
            if ($i > self::MAX_ROWS) {
                fclose($file);

                return null;
            }
        }
        fclose($file);

        return $rows;
    }

    /**
     * Every line checked, in order (each sees the lines before it, as OSPOS saved them one by one)
     * @param array<int, list<string>> $rows line number => cells
     * @param array{email_taken: callable(string): bool, account_taken: callable(string): bool, person_id: int, now: string} $context
     * @return array{rows: list<array{line: int, person: array<string, mixed>, customer: array<string, mixed>}>, failed: list<int>}
     */
    public static function check(array $rows, array $context): array
    {
        $out = [];
        $failed = [];
        $emails = [];
        $accounts = [];
        foreach ($rows as $line => $cells) {
            if (implode('', array_map('trim', $cells)) === '') {
                continue; // an empty line
            }
            $row = self::check_row($cells, $context, $emails, $accounts);
            if ($row === null) {
                $failed[] = (int) $line;
                continue;
            }
            if ($row['person']['email'] !== '') {
                $emails[$row['person']['email']] = true;
            }
            if (isset($row['customer']['account_number'])) {
                $accounts[mb_strtolower($row['customer']['account_number'])] = true;
            }
            $out[] = ['line' => (int) $line] + $row;
        }

        return ['rows' => $out, 'failed' => $failed];
    }

    /** "Customer import successful with some failures: (2): 3, 7" */
    public static function failure_message(string $text, array $failed): string
    {
        return $text . ' (' . count($failed) . '): ' . implode(', ', $failed);
    }

    /** The template (import_customers.csv beside this module, as RadOSPOS ships it) */
    public static function template(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/import_customers.csv');
    }

    private static function check_row(array $cells, array $context, array $emails, array $accounts): ?array
    {
        if (count($cells) < 16) {
            return null;
        }
        $cell = static fn (int $i): string => $cells[$i] ?? '';
        if ($cell(3) === '') {
            return null; // no consent
        }
        $person = [];
        foreach (self::PERSON_CELLS as $i => $field) {
            $person[$field] = $cell($i);
            if (People_rules::too_long($field, $person[$field])) {
                return null;
            }
        }
        $person['email'] = strtolower($person['email']);
        $gender = $cell(2);
        if (!in_array($gender, ['', '0', '1'], true)) {
            return null;
        }
        $person['gender'] = $gender === '' ? null : (int) $gender;
        if ($person['email'] !== '' && (isset($emails[$person['email']]) || ($context['email_taken'])($person['email']))) {
            return null; // don't duplicate people with the same email
        }

        $discount = Customer_rules::amount(trim($cell(15)) === '' ? '0' : trim($cell(15)));
        $type = $cell(16);
        if ($discount === null || !in_array($type, ['', '0', '1'], true)) {
            return null;
        }
        $customer = [
            'consent' => 1,
            'company_name' => $cell(13),
            'discount' => $discount,
            'discount_type' => (int) $type,
            'taxable' => $cell(17) === '' ? 0 : 1,
            'date' => $context['now'],
            'employee_id' => $context['person_id'],
        ];
        if (People_rules::too_long('company_name', $customer['company_name'])) {
            return null;
        }
        $account = $cell(14);
        if ($account !== '') {
            if (People_rules::too_long('account_number', $account) || isset($accounts[mb_strtolower($account)]) || ($context['account_taken'])($account)) {
                return null;
            }
            $customer['account_number'] = $account;
        }

        return ['person' => $person, 'customer' => $customer];
    }
}
