<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_orders_lang.php, the wording of orders to suppliers (modules/orders and the Receivings screen's Order
 * mode, #77, #78): the same keys in the same order in en-US and tl-PH, the same placeholders, every line used by the
 * code and every line the code uses there, and none of the words RadOSPOS's Taglish checker (scripts/i18n-check.php
 * there, docs/i18n/pos-glossary.md) bans. The status names are read by status (Order_rules::STATUSES).
 */
require_once __DIR__ . '/../modules/orders/lib/Order_rules.php';

final class OrdersLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu',
    ];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_orders_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function testSameKeysSameOrderSamePlaceholders(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertNotEmpty($en);
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%(\d+\$)?s|%\d/', $value, $a);
            preg_match_all('/%(\d+\$)?s|%\d/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            $this->assertStringStartsWith('rpos_orders_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (['orders', 'receivings'] as $module) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../modules/' . $module, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        $keys = array_column(self::pairs('en-US'), 0);
        $this->assertStringContainsString("'rpos_orders_status_' . ", $code);
        $dynamic = array_map(static fn (string $s): string => 'rpos_orders_status_' . $s, Order_rules::STATUSES);
        foreach ($keys as $key) {
            if (in_array($key, $dynamic, true)) {
                continue;
            }
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        foreach ($dynamic as $key) {
            $this->assertContains($key, $keys);
        }
        preg_match_all("/'(rpos_orders_[a-z_]*[a-z])'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_orders_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
