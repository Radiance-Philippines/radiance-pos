<?php
use PHPUnit\Framework\TestCase;

/*
 * The office screens' shared checks (modules/expenses/lib/Office_rules.php) and the expense form's rules
 * (Expense_rules): amounts in the shop's number format, exactly; dates in the shop's format, strictly; the payment
 * types get_payment_options() offers; what the form refuses and what it keeps.
 */
require_once __DIR__ . '/../modules/expenses/lib/Office_rules.php';
require_once __DIR__ . '/../modules/expenses/lib/Expense_rules.php';

final class ExpensesRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'sales', 'expenses_categories', 'expenses', 'rpos_office'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    protected function setUp(): void
    {
        \Radiance\AppConfig::set_all(['number_locale' => 'en_PH', 'thousands_separator' => '1', 'currency_decimals' => '2', 'currency_symbol' => '₱']);
        date_default_timezone_set('Asia/Manila');
    }

    public function test_amounts_are_read_in_the_shops_number_format_exactly(): void
    {
        $this->assertSame(125050, Office_rules::amount('1,250.50', true));
        $this->assertSame(125050, Office_rules::amount(' 1250.5 ', true));
        $this->assertSame(-5000, Office_rules::amount('-50', true));
        $this->assertSame(1, Office_rules::amount('0.01', true));
        $this->assertSame(0, Office_rules::amount('0', true));
        $this->assertSame(0, Office_rules::amount('', false), 'blank and not required: 0.00');
        $this->assertNull(Office_rules::amount('  ', true), 'blank and required: missing');
        $this->assertSame('decimals', Office_rules::amount('1.005', true), 'never rounded');
        $this->assertSame(100, Office_rules::amount('1.000', true), 'trailing zeros are not decimals');
        $this->assertSame('number', Office_rules::amount('12abc', true), 'never read as 12');
        $this->assertSame('number', Office_rules::amount('₱12', true));
        $this->assertSame('number', Office_rules::amount('1.2.3', true));
        $this->assertSame(999999999999999, Office_rules::amount('9999999999999.99', true), 'DECIMAL(15,2) holds 13 digits before the point');
        $this->assertSame('number', Office_rules::amount('10000000000000', true));
    }

    public function test_without_a_thousands_separator_a_comma_is_not_a_number(): void
    {
        \Radiance\AppConfig::set_all(['number_locale' => 'en_PH', 'thousands_separator' => '0']);
        $this->assertSame('number', Office_rules::amount('1,250.50', true));
        $this->assertSame(125050, Office_rules::amount('1250.50', true));
        if (class_exists(\NumberFormatter::class)) {
            // a shop that writes 1.250,50
            $this->assertSame(125050, Office_rules::amount('1.250,50', true, 'de_DE', true));
        }
    }

    public function test_amount_errors_name_the_field(): void
    {
        $this->assertNull(Office_rules::amount_error(5, 'expenses_amount', 'expenses_amount_required', 'expenses_amount_number'));
        $this->assertSame(['expenses_amount_required', []], Office_rules::amount_error(null, 'expenses_amount', 'expenses_amount_required', 'expenses_amount_number'));
        $this->assertSame(['expenses_amount_number', []], Office_rules::amount_error('number', 'expenses_amount', 'expenses_amount_required', 'expenses_amount_number'));
        $this->assertSame('Amount can have at most 2 decimals.', Office_rules::message(Office_rules::amount_error('decimals', 'expenses_amount', 'expenses_amount_required', 'expenses_amount_number')));
    }

    public function test_dates_are_read_in_the_shops_format_strictly(): void
    {
        $f = 'm/d/Y h:i:s A';
        $this->assertSame('2026-10-22 14:26:49', Office_rules::datetime('10/22/2026 02:26:49 PM', $f));
        $this->assertSame('2026-10-22 00:00:00', Office_rules::datetime('10/22/2026 12:00:00 AM', $f));
        $this->assertNull(Office_rules::datetime('13/45/2026 02:26:49 PM', $f), 'no roll-over into 2027');
        $this->assertNull(Office_rules::datetime('02/30/2026 02:26:49 PM', $f));
        $this->assertNull(Office_rules::datetime('10/22/2026', $f), 'the time is part of the format');
        $this->assertNull(Office_rules::datetime('10/22/2026 02:26:49 PM x', $f));
        $this->assertNull(Office_rules::datetime('', $f));
        $this->assertSame('2026-10-22 14:26:49', Office_rules::datetime('22.10.2026 14:26:49', 'd.m.Y H:i:s'));
        $this->assertSame('10/22/2026 02:26:49 PM', Office_rules::show_datetime('2026-10-22 14:26:49', $f));
    }

    public function test_jquery_validates_number_rule_for_series_card_numbers(): void
    {
        foreach (['1', '1001', '-12', '1,234', '1.5', '.5'] as $ok) {
            $this->assertTrue(Office_rules::jquery_number($ok), $ok);
        }
        foreach (['', 'abc', '12a', '1e5', '1,23', 'RPOS-GC-ref'] as $bad) {
            $this->assertFalse(Office_rules::jquery_number($bad), $bad);
        }
    }

    public function test_text_longer_than_its_column_is_refused_counting_characters(): void
    {
        $this->assertFalse(Office_rules::too_long(str_repeat('ñ', 255)));
        $this->assertTrue(Office_rules::too_long(str_repeat('ñ', 256)));
        $this->assertTrue(Office_rules::too_long(str_repeat('a', 41), Office_rules::PAYMENT_TYPE_MAX));
        $this->assertSame('Description is too long (at most 255 characters).', Office_rules::message(Office_rules::too_long_error('expenses_description')));
    }

    public function test_decimal_text_matches_how_mysql_writes_the_amount(): void
    {
        $pdo = new PDO('sqlite::memory:');
        foreach ([125050 => '1250.50', 5 => '0.05', 0 => '0.00', -50 => '-0.50', -125000 => '-1250.00'] as $centavos => $text) {
            $this->assertSame($text, $pdo->query('SELECT ' . Office_rules::decimal_sql((string) $centavos))->fetchColumn());
        }
    }

    public function test_payment_options_follow_the_locales_order_without_due_or_check(): void
    {
        $this->assertSame(['Cash' => 'Cash', 'GCash' => 'GCash'], Expense_rules::payment_options('cashgcash', 'ph'));
        $this->assertSame(['Cash', 'Debit Card', 'Credit Card'], array_keys(Expense_rules::payment_options('cashdebitcredit', 'us')));
        $this->assertSame(['Credit Card', 'Cash', 'Debit Card'], array_keys(Expense_rules::payment_options('creditcashdebit', '')));
        $this->assertSame(['Cash', 'Debit Card', 'Credit Card', 'UPI'], array_keys(Expense_rules::payment_options('', 'in')));
    }

    private static function ctx(array $over = []): array
    {
        return $over + [
            'existing' => null,
            'date_format' => 'm/d/Y h:i:s A',
            'payment_options' => ['Cash' => 'Cash', 'GCash' => 'GCash'],
            'category' => static fn (int $id): ?array => $id === 1 ? ['expense_category_id' => 1] : null,
            'supplier' => static fn (int $id): ?array => $id === 4 ? ['person_id' => 4] : null,
            'employee' => static fn (int $id): ?array => $id === 1 ? ['person_id' => 1] : null,
            // #211: the branches the form offers (1 Lacson, 2 Mandalagan; 3 archived)
            'location' => static fn (int $id): bool => in_array($id, [1, 2], true),
        ];
    }

    private static function post(array $over = []): array
    {
        return $over + [
            'date' => '10/22/2026 02:26:49 PM', 'supplier_name' => 'MERCURY DRUGS', 'supplier_id' => '4', 'supplier_tax_code' => 'TIN-1',
            'amount' => '1,250.50', 'tax_amount' => '134.00', 'payment_type' => 'Cash', 'expense_category_id' => '1',
            'employee_id' => '1', 'description' => 'Meralco',
        ];
    }

    public function test_an_expense_as_the_form_posts_it(): void
    {
        $parsed = Expense_rules::parse(self::post(), self::ctx());
        $this->assertSame([], $parsed['errors']);
        $this->assertSame([
            'date' => '2026-10-22 14:26:49', 'supplier_id' => 4, 'supplier_tax_code' => 'TIN-1', 'amount' => 125050, 'tax_amount' => 13400,
            'payment_type' => 'Cash', 'expense_category_id' => 1, 'description' => 'Meralco', 'employee_id' => 1, 'deleted' => 0, 'location_id' => null,
        ], $parsed['expense']);

        // a blank tax is 0.00; no supplier is NULL; the Deleted box of a new expense is ignored
        $parsed = Expense_rules::parse(self::post(['tax_amount' => '', 'supplier_id' => '', 'deleted' => '1']), self::ctx());
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(0, $parsed['expense']['tax_amount']);
        $this->assertNull($parsed['expense']['supplier_id']);
        $this->assertSame(0, $parsed['expense']['deleted']);
    }

    public function test_what_the_expense_form_refuses(): void
    {
        $parsed = Expense_rules::parse(self::post([
            'date' => '', 'amount' => '', 'tax_amount' => 'x', 'payment_type' => 'Due', 'expense_category_id' => '9',
            'employee_id' => '7', 'supplier_id' => '99', 'description' => str_repeat('d', 256),
        ]), self::ctx());
        $this->assertSame(['date', 'supplier_name', 'amount', 'tax_amount', 'payment_type', 'category', 'employee_id', 'description'], array_keys($parsed['errors']));
        $this->assertSame([
            'Type the date',
            'Choose the Supplier from the suggestions.',
            'Type the expense\'s amount',
            'Tax must be a number.',
            'Choose how it was paid from the list.',
            'Choose the Category from the list.',
            'Choose Recorded by from the list.',
            'Description is too long (at most 255 characters).',
        ], array_values(array_map([Office_rules::class, 'message'], $parsed['errors'])));

        $parsed = Expense_rules::parse(self::post(['date' => '10/22/2026', 'expense_category_id' => '']), self::ctx());
        $this->assertMatchesRegularExpression('#^Date must be a date and time like \d\d/\d\d/\d{4} \d\d:\d\d:\d\d [AP]M\.$#', Office_rules::message($parsed['errors']['date']));
        $this->assertSame(['expenses_category_required', []], $parsed['errors']['category']);
    }

    public function test_the_branch_an_expense_is_for(): void
    {
        // #211: a branch the form offers, or blank for the whole shop
        $this->assertSame(2, Expense_rules::parse(self::post(['location_id' => '2']), self::ctx())['expense']['location_id']);
        $this->assertNull(Expense_rules::parse(self::post(['location_id' => '']), self::ctx())['expense']['location_id'], 'Shop-wide');
        // an archived branch, or one that is not a number, is refused with a message in words
        foreach (['3', 'x', '-1', '99999999999'] as $bad) {
            $parsed = Expense_rules::parse(self::post(['location_id' => $bad]), self::ctx());
            $this->assertSame(['location_id'], array_keys($parsed['errors']), $bad);
            $this->assertSame('Choose a branch from the list, or Shop-wide.', Office_rules::message($parsed['errors']['location_id']));
        }
        // a saved expense keeps its own branch even once archived, and may be moved to another or to the whole shop
        $existing = ['expense_id' => 5, 'payment_type' => 'Cash', 'expense_category_id' => 1, 'supplier_id' => 4, 'employee_id' => 1, 'location_id' => 3];
        $this->assertSame(3, Expense_rules::parse(self::post(['location_id' => '3']), self::ctx(['existing' => $existing]))['expense']['location_id']);
        $this->assertSame(1, Expense_rules::parse(self::post(['location_id' => '1']), self::ctx(['existing' => $existing]))['expense']['location_id']);
        $this->assertNull(Expense_rules::parse(self::post(['location_id' => '']), self::ctx(['existing' => $existing]))['expense']['location_id']);
        // a caller that sends no Branch at all: a saved expense keeps its own, a new one is the whole shop's
        $this->assertSame(3, Expense_rules::parse(self::post(), self::ctx(['existing' => $existing]))['expense']['location_id']);
        $this->assertNull(Expense_rules::parse(self::post(), self::ctx())['expense']['location_id']);
        // no way to check a branch (an older caller): only blank is taken
        $this->assertSame(['location_id'], array_keys(Expense_rules::parse(self::post(['location_id' => '1']), ['location' => null] + self::ctx())['errors']));
    }

    public function test_a_saved_expense_keeps_what_the_form_no_longer_offers(): void
    {
        // a Due expense, a deleted category, a deleted supplier, a deleted employee: saving it changes none of them
        $existing = ['expense_id' => 5, 'payment_type' => 'Due', 'expense_category_id' => 9, 'supplier_id' => 99, 'employee_id' => 7, 'deleted' => 1];
        $parsed = Expense_rules::parse(self::post(['payment_type' => 'Due', 'expense_category_id' => '9', 'supplier_id' => '99', 'employee_id' => '7', 'deleted' => '1']), self::ctx(['existing' => $existing]));
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['Due', 9, 99, 7, 1], [$parsed['expense']['payment_type'], $parsed['expense']['expense_category_id'], $parsed['expense']['supplier_id'], $parsed['expense']['employee_id'], $parsed['expense']['deleted']]);
        // no Deleted box any more (owner, 2026-11-08): a posted one is not read; archived stays archived when saved
        $active = Expense_rules::parse(self::post(['deleted' => '1']), self::ctx(['existing' => ['deleted' => 0] + $existing]));
        $this->assertSame(0, $active['expense']['deleted']);
    }
}
