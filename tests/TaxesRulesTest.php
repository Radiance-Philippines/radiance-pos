<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/taxes Tax_rules: what the Tax Codes, Tax Categories and Tax Jurisdictions tabs and the tax rate form accept
 * and refuse, and how a typed tax rate is read (parse_tax() in the shop's number format, never rounded).
 */
require_once __DIR__ . '/../modules/config/lib/NumberLocale.php';
require_once __DIR__ . '/../modules/taxes/Tax_rules.php';

final class TaxesRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'taxes', 'enum', 'rpos_catalogue'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    private static function keys(array $errors): array
    {
        return array_map(static fn (array $e): string => $e['row'] . ':' . $e['field'] . ':' . $e['key'], $errors);
    }

    public function test_tax_code_rows_are_read_side_by_side_with_their_ids(): void
    {
        $result = Tax_rules::code_rows([
            'tax_code' => ['DEFAULT', 'EVAT'], 'tax_code_name' => ['default', 'Expanded'], 'city' => ['', 'Manila'], 'state' => ['', ''], 'tax_code_id' => ['1', '-1'],
        ]);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['id' => 1, 'tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => ''], $result['rows'][0]);
        $this->assertNull($result['rows'][1]['id']);
        $this->assertSame('Manila', $result['rows'][1]['city']);
    }

    public function test_tax_code_checks_run_on_the_server_for_every_row(): void
    {
        $result = Tax_rules::code_rows([
            'tax_code' => [' ', 'A_B', 'VAT', 'vat ', str_repeat('X', 33), 'NEW'],
            'tax_code_name' => ['x', 'x', 'x', 'x', 'x', ''],
            'tax_code_id' => ['1', '2', '3', '4', '5', '-1'],
        ]);
        $this->assertSame([
            '0:tax_code:taxes_tax_code_required',
            '1:tax_code:taxes_tax_code_invalid_chars',
            // MySQL's collation: case and trailing spaces do not count
            '3:tax_code:taxes_tax_code_duplicate',
            '4:tax_code:rpos_catalogue_too_long',
            // a row added on the page needs its name (OSPOS's browser check on new rows)
            '5:tax_code_name:rpos_catalogue_required',
        ], self::keys($result['errors']));
        $this->assertSame('Tax code is too long (32 characters at most).', Tax_rules::message($result['errors'][3]));
    }

    public function test_nothing_posted_never_removes_every_code(): void
    {
        $this->assertSame(['0:tax_code:taxes_tax_code_required'], self::keys(Tax_rules::code_rows([])['errors']));
    }

    public function test_tax_categories_need_a_whole_tinyint_sequence(): void
    {
        $result = Tax_rules::category_rows([
            'tax_category' => ['VAT', 'ZERO', 'EXEMPT', 'X', 'Y', 'vat'],
            'tax_group_sequence' => ['10', '', '128', '-5', '1.5', '1'],
            'tax_category_id' => ['1', '-1', '-1', '-1', '-1', '-1'],
        ]);
        $this->assertSame([
            '1:tax_group_sequence:rpos_catalogue_sequence_number',
            '2:tax_group_sequence:rpos_catalogue_sequence_number',
            '4:tax_group_sequence:rpos_catalogue_sequence_number',
            '5:tax_category:taxes_tax_category_duplicate',
        ], self::keys($result['errors']));
        $this->assertSame(-5, $result['rows'][3]['tax_group_sequence']);
        $this->assertSame('Tax group order must be a whole number from -128 to 127.', Tax_rules::message($result['errors'][0]));
    }

    public function test_tax_groups_are_unique_against_every_stored_row(): void
    {
        $post = [
            'jurisdiction_name' => ['Philippines', 'Manila', 'Cebu'],
            'tax_group' => ['VAT', 'LGU', 'OLD'],
            'tax_type' => ['0', '1', '1'],
            'reporting_authority' => ['BIR', '', ''],
            'tax_group_sequence' => ['10', '20', '30'],
            'cascade_sequence' => ['1', '2', '3'],
            'jurisdiction_id' => ['1', '-1', '-1'],
        ];
        // "old" is held by a removed jurisdiction (3): the unique key still counts it; VAT is row 1's own group
        $result = Tax_rules::jurisdiction_rows($post, ['vat' => 1, 'old' => 3]);
        $this->assertSame(['2:tax_group:taxes_tax_group_not_unique'], self::keys($result['errors']));
        $this->assertSame('Tax group OLD is used twice', Tax_rules::message($result['errors'][0]));
        $this->assertSame(1, $result['rows'][1]['tax_type']);

        $post['tax_group'][2] = 'lgu ';
        $post['tax_type'][2] = '7';
        $post['jurisdiction_name'][2] = 'Has_underscore';
        $this->assertSame([
            '2:jurisdiction_name:taxes_tax_jurisdiction_invalid_chars',
            '2:tax_group:taxes_tax_group_not_unique',
            '2:tax_type:rpos_catalogue_choose',
        ], self::keys(Tax_rules::jurisdiction_rows($post, ['vat' => 1])['errors']));
    }

    /** @return array<string, array{string, string, bool, int|string}> */
    public static function rates(): array
    {
        return [
            'whole' => ['12', 'en_PH', true, 120000],
            'four decimals' => ['12.1234', 'en_PH', true, 121234],
            'trailing zeros' => ['12.50000', 'en_PH', true, 125000],
            'a percent sign (ICU stopped there)' => ['5.5%', 'en_PH', true, 55000],
            'zero' => ['0', 'en_PH', true, 0],
            'negative' => ['-5', 'en_PH', true, -50000],
            'grouped' => ['1,234.5', 'en_PH', true, 12345000],
            'spaces around' => ['  7.25 ', 'en_PH', true, 72500],
            'more decimals than DECIMAL(15,4): refused, not rounded' => ['12.12345', 'en_PH', true, 'rpos_catalogue_tax_rate_decimals'],
            'blank' => ['', 'en_PH', true, 'taxes_tax_rate_required'],
            'not a number (OSPOS saved 0)' => ['abc', 'en_PH', true, 'taxes_tax_rate_numeric'],
            'a separator out of place (OSPOS saved 0)' => ['1,2', 'en_PH', true, 'taxes_tax_rate_numeric'],
            'grouping switched off' => ['1,234', 'en_PH', false, 'taxes_tax_rate_numeric'],
            'too large for DECIMAL(15,4)' => ['123456789012', 'en_PH', true, 'taxes_tax_rate_numeric'],
            'exponent' => ['1e3', 'en_PH', true, 'taxes_tax_rate_numeric'],
        ];
    }

    #[DataProvider('rates')]
    public function test_a_typed_rate_is_the_rate_saved(string $text, string $locale, bool $grouping, int|string $expected): void
    {
        $this->assertSame($expected, Tax_rules::parse_rate($text, $locale, $grouping));
    }

    public function test_a_rate_in_a_comma_decimal_locale(): void
    {
        if (!class_exists(NumberFormatter::class)) {
            $this->markTestSkipped('intl');
        }
        $this->assertSame(125000, Tax_rules::parse_rate('12,5', 'de_DE', true));
        $this->assertSame(12345000, Tax_rules::parse_rate('1.234,5', 'de_DE', true));
    }

    public function test_the_rate_form_takes_only_offered_choices(): void
    {
        $context = ['codes' => [1 => 'default'], 'categories' => [1 => 'VAT'], 'jurisdictions' => [1 => 'Philippines', 2 => 'Manila'], 'locale' => 'en_PH', 'grouping' => true];
        $ok = Tax_rules::rate(['rate_tax_code_id' => '1', 'rate_tax_category_id' => '1', 'rate_jurisdiction_id' => '2', 'tax_rate' => '2.75', 'tax_rounding_code' => '3'], $context);
        $this->assertSame([], $ok['errors']);
        $this->assertSame(['rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 2, 'tax_rate' => 27500, 'tax_rounding_code' => 3], $ok['rate']);

        // the empty first choice (OSPOS: '' or 0, which MySQL refused), a removed or unknown one, a rounding code that is none
        $bad = Tax_rules::rate(['rate_tax_code_id' => '', 'rate_tax_category_id' => '0', 'rate_jurisdiction_id' => '9', 'tax_rate' => '12', 'tax_rounding_code' => '0'], $context);
        $this->assertSame(['rate_tax_code_id', 'rate_tax_category_id', 'rate_jurisdiction_id', 'tax_rounding_code'], array_keys($bad['errors']));
        $this->assertSame('Choose the tax code.', Tax_rules::message($bad['errors']['rate_tax_code_id']));
    }

    public function test_the_catalogue_wording_has_the_same_keys_in_both_languages(): void
    {
        $read = static function (string $code): array {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_catalogue_lang.php';

            return $lang;
        };
        $en = $read('en-US');
        $tl = $read('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl), 'same keys, same order');
        foreach ($en as $key => $line) {
            $this->assertNotSame('', $tl[$key], $key);
            preg_match_all('/%[0-9]/', $line, $a);
            preg_match_all('/%[0-9]/', $tl[$key], $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], "$key: the same placeholders");
        }
        // the owner's terms (docs/i18n/pos-glossary.md): Kategorya, never "category"; linya, never "row"
        $this->assertDoesNotMatchRegularExpression('/\b(category|row)\b/i', implode(' ', $tl));
    }

    public function test_the_list_shows_rates_and_rounding_codes_as_ospos(): void
    {
        $this->assertSame('12.0000', Tax_rules::rate_text(120000));
        $this->assertSame('Nearest, halves up', Tax_rules::rounding_name(1));
        $this->assertSame('Nearest five centavos', Tax_rules::rounding_name(7));
        $this->assertSame('Not known', Tax_rules::rounding_name(0));
        $this->assertSame('vat', Tax_rules::key('VAT  '));
    }
}
