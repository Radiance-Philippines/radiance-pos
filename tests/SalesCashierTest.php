<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../modules/sales/Code128.php';

/**
 * The cashier's pieces that need no browser: the receipt barcode (Code 128, which the register reads back as
 * "POS 123" in return mode) and the cashier's own wording (language/*\/rpos_sales_lang.php) held to the Taglish
 * pack's rules (RadOSPOS scripts/i18n-check.php: same keys in the same order, same placeholders, no value left in
 * English unless it is a KEEP-EN word, no banned word).
 */
final class SalesCashierTest extends TestCase
{
    public function test_every_code128_symbol_is_eleven_modules_and_the_stop_thirteen(): void
    {
        $this->assertCount(107, Code128::PATTERNS);
        foreach (Code128::PATTERNS as $value => $pattern) {
            $this->assertSame($value === 106 ? 13 : 11, array_sum(str_split($pattern)), "symbol $value");
            $this->assertSame($value === 106 ? 7 : 6, strlen($pattern), "symbol $value");
        }
        $this->assertSame(107, count(array_unique(Code128::PATTERNS)), 'every symbol is different');
    }

    public function test_known_code128_symbols(): void
    {
        // the standard's bit strings: 0 = 11011001100, start B = 11010010000, stop = 1100011101011
        $bits = static function (string $pattern): string {
            $out = '';
            foreach (str_split($pattern) as $i => $w) {
                $out .= str_repeat($i % 2 === 0 ? '1' : '0', (int) $w);
            }

            return $out;
        };
        $this->assertSame('11011001100', $bits(Code128::PATTERNS[0]));
        $this->assertSame('11010010000', $bits(Code128::PATTERNS[104]));
        $this->assertSame('1100011101011', $bits(Code128::PATTERNS[106]));
        $this->assertSame('10011101100', $bits(Code128::PATTERNS[16])); // "0" in code set B
    }

    public function test_the_receipt_number_is_encoded_with_its_check_symbol(): void
    {
        // "POS 7": P=48 O=47 S=51 space=0 7=23; check = (104 + 1*48 + 2*47 + 3*51 + 4*0 + 5*23) mod 103 = 102
        $this->assertSame([104, 48, 47, 51, 0, 23, 102, 106], Code128::symbols('POS 7'));
        [$bars, $width] = Code128::bars('POS 7');
        $this->assertSame(10 + 11 * 7 + 13 + 10, $width);
        $this->assertStringContainsString('aria-label="POS 7"', Code128::svg('POS 7'));
    }

    public function test_the_taglish_wording_follows_the_language_pack_rules(): void
    {
        $en = self::lines('en-US');
        $tl = self::lines('tl-PH');
        $this->assertSame(array_keys($en), array_keys($tl), 'same keys, same order');
        $keep_en = ['item', 'cash', 'gcash', 'pos', '%'];
        $banned = ['/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/mode ng kahera/iu', '/\bstaff\b/iu', '/\btotal\b/iu',
            '/disk(u)?wento/iu', '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/transaksiyon/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu',
            '/\btill\b|rung up|ring up/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu'];
        $placeholders = static function (string $s): array {
            preg_match_all('/\{\d+\}|%\d+|%[sd]|<\/?[a-zA-Z][^>]*>|&[a-zA-Z#0-9]+;/', $s, $m);
            sort($m[0]);

            return [$m[0], substr_count($s, '%')];
        };
        foreach ($en as $key => $english) {
            $taglish = $tl[$key];
            $this->assertSame($placeholders($english), $placeholders($taglish), "$key placeholders");
            if (mb_strtolower(trim($english)) === mb_strtolower(trim($taglish))) {
                $this->assertContains(mb_strtolower(trim($english)), $keep_en, "$key is still English");
            }
            foreach ($banned as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $taglish, "$key has a banned word");
            }
            foreach (["'", '"'] as $quote) {
                if (!str_contains($english, $quote)) {
                    $this->assertStringNotContainsString($quote, $taglish, "$key quote");
                }
            }
        }
    }

    public function test_every_cashier_key_the_views_use_exists(): void
    {
        $en = self::lines('en-US');
        $used = [];
        // the register engine's own messages too (core/Pos/Register.php: the Withholding Tax limit, #84)
        foreach (array_merge(glob(dirname(__DIR__) . '/modules/sales/{*.php,views/*.php}', GLOB_BRACE), [dirname(__DIR__) . '/core/Pos/Register.php']) as $file) {
            preg_match_all("/'(rpos_sales_[a-z_]+)'/", (string) file_get_contents($file), $m);
            $used = array_merge($used, $m[1]);
        }
        $used = array_diff(array_unique($used), ['rpos_sales_print_after_sale', 'rpos_sales_line']); // a session key, a function
        foreach ($used as $key) {
            $this->assertArrayHasKey($key, $en, "$key is used but not defined");
        }
        foreach (array_keys($en) as $key) {
            $this->assertContains($key, $used, "$key is defined but never used");
        }
    }

    /** @return array<string, string> */
    private static function lines(string $code): array
    {
        $lang = [];
        include dirname(__DIR__) . "/language/$code/rpos_sales_lang.php";

        return $lang;
    }
}
