<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_cashups_lang.php, the wording of the opening cash before selling and of reconciling the drawer at
 * close (#94: modules/cashups, the register's card in modules/sales, the Settings block in modules/config): the same
 * keys in the same order in en-US and tl-PH, the same placeholders, every line used by the code and every line the
 * code uses there, none of the words RadOSPOS's Taglish checker bans (Kahera, not cashier; Sumatotal, not total), and
 * Tagalog wherever the English is not a word kept as it is (BIR's SHORT / OVER, the paper sizes, the menu's name).
 */
final class CashupsLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu', '/transaksiyon/iu',
    ];

    /** the lines that are the same words in both languages */
    private const KEPT = ['SHORT', 'OVER', '80 mm', 'A4', 'Cash count', 'Shift %1', 'Branch: %1', 'GCash', '%1 · %2'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_cashups_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
        $keys = array_column($en, 0);
        $sorted = $keys;
        sort($sorted);
        $this->assertSame($sorted, $keys, 'in key order');
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%(\d+\$)?s|%\d/', $value, $a);
            preg_match_all('/%(\d+\$)?s|%\d/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertNotSame('', $value, $key);
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            if ($value === $tl[$i][1]) {
                $this->assertContains($value, self::KEPT, $key . ' is still English');
            }
            $this->assertStringStartsWith('rpos_cashups_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (['cashups', 'sales', 'config'] as $module) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../modules/' . $module, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        $keys = array_column(self::pairs('en-US'), 0);
        foreach ($keys as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        preg_match_all("/'(rpos_cashups_[a-z0-9_]*[a-z0-9])'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_cashups_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
