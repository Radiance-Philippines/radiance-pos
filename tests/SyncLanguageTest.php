<?php
use PHPUnit\Framework\TestCase;

/*
 * The sync's words (radiance-pos-apps#6, language/<code>/rpos_sync_lang.php and rpos_devices_lang.php): the same keys in
 * the same order with the same placeholders in English and Tagalog, the Tagalog in the owner's own terms (the words
 * PhonesLanguageTest keeps out), and every line used (a refusal by its word: modules/sync refuses with
 * 'rpos_sync_error_' . <word>, from the controller or from core/Sync).
 */
final class SyncLanguageTest extends TestCase
{
    private const FILES = ['rpos_sync', 'rpos_devices'];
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
        foreach (self::FILES as $file) {
            $en = self::pairs('en-US', $file);
            $tl = self::pairs('tl-PH', $file);
            $this->assertNotEmpty($en);
            $this->assertSame(array_column($en, 0), array_column($tl, 0), $file);
            foreach ($en as $i => [$key, $value]) {
                $this->assertNotSame('', trim($value), $key);
                $this->assertNotSame('', trim($tl[$i][1]), $key);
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
        foreach (['modules/sync', 'modules/devices', 'modules/office', 'core/Sync'] as $path) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../' . $path, FilesystemIterator::SKIP_DOTS)) as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        foreach (self::FILES as $file) {
            foreach (array_column(self::pairs('en-US', $file), 0) as $key) {
                if (str_starts_with($key, 'rpos_sync_error_')) {
                    $word = substr($key, strlen('rpos_sync_error_'));
                    $this->assertMatchesRegularExpression('/\'' . preg_quote(str_replace('shop_', '', $word), '/') . '\'|\'shop_\' \. \$stop|' . preg_quote("'" . $key . "'", '/') . '/', $code, $key . ' is not used');
                    continue;
                }
                $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
            }
        }
    }
}
