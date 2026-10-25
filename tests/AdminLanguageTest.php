<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_admin_lang.php, what radiance-pos tells admin.radianceph.com about a shop's Settings and server file
 * (#98: tools/shop-config.php, modules/config/lib/Fields.php, core/ServerFile.php): the same keys in the same (sorted)
 * order in en-US and tl-PH, the same placeholders, every line used and every used line there, none of the words
 * RadOSPOS's Taglish checker bans, and Tagalog wherever the English is not a word kept as it is.
 */
final class AdminLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu', '/transaksiyon/iu',
    ];

    private const CODE = ['core/ServerFile.php', 'modules/config/lib/Fields.php', 'tools/shop-config.php'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_admin_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            // numbered placeholders may move with the Tagalog word order; plain %s may not
            [$a, $b] = [$a[0], $b[0]];
            if (preg_grep('/^%\d+\$s$/', $a) === $a) {
                sort($a);
                sort($b);
            }
            $this->assertSame($a, $b, $key);
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            $this->assertNotSame($value, $tl[$i][1], $key . ' is still English');
            $this->assertStringStartsWith('rpos_admin_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (self::CODE as $file) {
            $code .= file_get_contents(__DIR__ . '/../' . $file);
        }
        $keys = array_column(self::pairs('en-US'), 0);
        foreach ($keys as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        preg_match_all("/'(rpos_admin_[a-z0-9_]*[a-z0-9])'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_admin_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
