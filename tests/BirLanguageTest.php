<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_bir_lang.php, the BIR forms' wording (#74): the same keys in the same order in en-US and tl-PH, the
 * same placeholders, no quote the English lacks, every line used by the code (modules/reports/bir, the Reports page,
 * the supplier form, Configuration > Tax and its sections, the BIR setup checks, its BIR machines) and every used line there, and none of the words RadOSPOS's Taglish checker
 * (scripts/i18n-check.php there, docs/i18n/pos-glossary.md) bans.
 */
final class BirLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu',
    ];

    /** The code that uses the wording */
    private const CODE = ['modules/reports/bir', 'modules/reports/Reports.php', 'modules/reports/views/listing.php', 'modules/suppliers', 'modules/config/views/tax.php', 'modules/config/views/sections', 'modules/config/lib/Rules.php', 'modules/config/lib/Checks.php',
        // the BIR machines (#86): their list and form in Configuration > Tax, and what the Settings controller answers
        'modules/config/views/machines.php', 'modules/config/views/machine_form.php', 'modules/config/Config.php'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_bir_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            if (!str_contains($value, '"') && !str_contains($value, "'")) {
                $this->assertDoesNotMatchRegularExpression('/["\']/', $tl[$i][1], $key);
            }
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            $this->assertStringStartsWith('rpos_bir_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (self::CODE as $path) {
            $full = __DIR__ . '/../' . $path;
            if (is_file($full)) {
                $code .= file_get_contents($full);
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        $keys = array_column(self::pairs('en-US'), 0);
        foreach ($keys as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        preg_match_all("/'(rpos_bir_[a-z0-9_]+)'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_bir_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
