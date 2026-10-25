<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../modules/items/Vat_exempt.php';

/*
 * language/*\/rpos_vat_exempt_lang.php, the wording of the VAT-exempt suggestions (#101: the chip, the item dialog's
 * notice and question, the bulk dialog, the setup check's line): the same keys in the same order (by key) in en-US and
 * tl-PH, the same placeholders, every line used by the code and every line the code uses there, none of the words
 * RadOSPOS's Taglish checker bans (Kategorya, not category; Sumatotal, not total), Tagalog wherever the English is not
 * a word kept as it is.
 */
final class VatExemptLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu', '/transaksiyon/iu',
    ];

    /** the lines that are the same words in both languages */
    private const KEPT = ['Item'];

    /** keys built in the code from a prefix (the disease groups of the FDA's list) */
    private const BUILT = ['rpos_vat_exempt_group_'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_vat_exempt_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertNotSame('', $value, $key);
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            if ($value === $tl[$i][1]) {
                $this->assertContains($value, self::KEPT, $key . ' is still English');
            }
            $this->assertStringStartsWith('rpos_vat_exempt_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (['items', 'config', 'setup'] as $module) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../modules/' . $module, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (str_ends_with((string) $file, '.php')) {
                    $code .= file_get_contents((string) $file);
                }
            }
        }
        $keys = array_column(self::pairs('en-US'), 0);
        $groups = array_unique(array_column(Vat_exempt::list()['groups'], 0));
        foreach ($keys as $key) {
            if (str_starts_with($key, self::BUILT[0])) {
                $this->assertContains(substr($key, strlen(self::BUILT[0])), array_merge($groups, ['other']), $key . ' is no group of the list');
                continue;
            }
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        foreach ($groups as $group) {
            $this->assertContains(self::BUILT[0] . $group, $keys, 'the group ' . $group . ' has its words');
        }
        preg_match_all("/'(rpos_vat_exempt_[a-z0-9_]*[a-z0-9])'/", $code, $used);
        // the shop's switch and the table are not wording
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys, ['rpos_vat_exempt_hints', 'rpos_vat_exempt_items'])));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            require __DIR__ . '/../language/' . $code . '/rpos_vat_exempt_lang.php';
            $this->assertCount(count(self::pairs('en-US')), $lang, $code);
        }
    }
}
