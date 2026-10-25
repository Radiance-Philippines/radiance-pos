<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_setup_lang.php, the wording of Settings > Buwis and > Wika at rehiyon in sections, their BIR setup
 * checks (#89, #90) and the setup of a new shop (#91): the same keys in the same order in en-US and tl-PH, the same
 * placeholders in the same order, every line used by the code and every used line there, a percent sign written as
 * %% only where the line has a placeholder (Lang::line runs vsprintf then), and none of the words RadOSPOS's Taglish
 * checker (scripts/i18n-check.php there, docs/i18n/pos-glossary.md) bans.
 */
final class SetupLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu',
    ];

    /** The code that uses the wording */
    private const CODE = ['modules/config', 'modules/setup', 'modules/templates'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_setup_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            if (!str_contains($value, '"')) {
                $this->assertStringNotContainsString('"', $tl[$i][1], $key);
            }
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            $this->assertStringStartsWith('rpos_setup_', $key);
        }
    }

    public function testAPercentSignIsWrittenTheWayItsLineIsFilled(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            foreach (self::pairs($code) as [$key, $value]) {
                $placeholders = preg_match('/%(\d+\$)?s/', $value) === 1;
                // with a placeholder: every other % doubled; without one: never doubled (it would show as %%)
                $rest = preg_replace('/%(\d+\$)?s|%%/', '', $value);
                if ($placeholders) {
                    $this->assertStringNotContainsString('%', (string) $rest, $code . ' ' . $key);
                    $this->assertNotSame($value, @vsprintf($value, array_fill(0, 9, 'x')), $code . ' ' . $key);
                } else {
                    $this->assertStringNotContainsString('%%', $value, $code . ' ' . $key);
                }
            }
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (self::CODE as $path) {
            $full = __DIR__ . '/../' . $path;
            if (!is_dir($full)) {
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
        preg_match_all("/'(rpos_setup_[a-z0-9_]+)'/", $code, $used);
        // the setup's own settings and session key (Setup_state) are not wording
        $settings = ['rpos_setup_wizard', 'rpos_setup_done', 'rpos_setup_checked_at', 'rpos_setup_away'];
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys, $settings)));
        $this->assertSame([], array_values(array_intersect($keys, $settings)));
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_setup_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
