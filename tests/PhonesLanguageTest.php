<?php
use PHPUnit\Framework\TestCase;

/*
 * The phones' words (#172, language/<code>/rpos_phones_lang.php and rpos_api_lang.php): the same keys in the same
 * order with the same placeholders in English and Tagalog, the Tagalog in the owner's own terms, and every line used
 * (an API error by its word: modules/api refuses with 'rpos_api_error_' . <word>).
 */
final class PhonesLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\bkawani\b/iu',
        '/\brows?\b/iu', '/\bkustomer\b/iu', '/\bprofit\b/iu',
    ];

    private static function pairs(string $code, string $file): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/' . $file . '_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_same_keys_same_order_same_placeholders(): void
    {
        foreach (['rpos_phones', 'rpos_api', 'rpos_clock', 'rpos_timesheet'] as $file) {
            $en = self::pairs('en-US', $file);
            $tl = self::pairs('tl-PH', $file);
            $this->assertNotEmpty($en);
            $this->assertSame(array_column($en, 0), array_column($tl, 0), $file);
            foreach ($en as $i => [$key, $value]) {
                preg_match_all('/%[0-9]/', $value, $a);
                preg_match_all('/%[0-9]/', $tl[$i][1], $b);
                $this->assertSame($a[0], $b[0], $key);
                foreach (self::BANNED as $re) {
                    $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
                }
                $this->assertStringStartsWith($file . '_', $key);
            }
        }
    }

    public function test_every_line_is_used(): void
    {
        $code = '';
        foreach (['modules/phones', 'modules/api', 'modules/clock', 'modules/timesheet', 'modules/home/Home.php', 'modules/home/views/profile_phone.php', 'core/Phones.php', 'core/TimeClock.php'] as $path) {
            $path = __DIR__ . '/../' . $path;
            $files = is_dir($path) ? iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS))) : [$path];
            foreach ($files as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        // the lines a view names by a value: a refusal's reason, in or out, what was done
        foreach (['rpos_phones', 'rpos_api', 'rpos_clock', 'rpos_timesheet'] as $file) {
            foreach (array_column(self::pairs('en-US', $file), 0) as $key) {
                if (preg_match('/^rpos_timesheet_(refused_(?!title$)[a-z_]+|done_[a-z]+|in|out)$/', $key) === 1) {
                    $prefix = preg_replace('/(refused_|done_)?[a-z_]+$/', '$1', substr($key, strlen('rpos_timesheet_')));
                    $this->assertStringContainsString("'rpos_timesheet_" . $prefix . "' . ", $code, $key . ': named by a value');
                    continue;
                }
                if (str_starts_with($key, 'rpos_api_error_')) {
                    $word = substr($key, strlen('rpos_api_error_'));
                    $this->assertMatchesRegularExpression('/\'' . preg_quote(str_replace('shop_', '', $word), '/') . '\'|refuse\(\d+, \'' . preg_quote($word, '/') . '\'\)|\'shop_\' \. \$stop/', $code, $key . ' is not used');
                    continue;
                }
                $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
            }
        }
    }
}
