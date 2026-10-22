<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_people_lang.php, the people modules' own wording: the same keys in the same order in en-US and
 * tl-PH, the same placeholders, no quote the English lacks, and none of the words RadOSPOS's Taglish checker
 * (scripts/i18n-check.php there, docs/i18n/pos-glossary.md) bans.
 */
final class PeopleLanguageTest extends TestCase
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
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_people_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            $this->assertStringStartsWith('rpos_people_', $key);
        }
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_people_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
