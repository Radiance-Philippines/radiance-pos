<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_void_lang.php and rpos_activity_lang.php (#97: a completed sale is never changed, Void with a
 * reason, the activity log), and rpos_return_lang.php (#350: a return's receipt and reason): the same keys in the same
 * order (sorted) in en-US and tl-PH, the same placeholders, every line used by the code and every line the code uses
 * there, none of the words the Taglish checker bans (Kahera,
 * not cashier; Sumatotal, not total; Imbentaryo, not inventory; Tauhan, not staff), and Tagalog wherever the English is
 * not a word kept as it is.
 */
final class VoidLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu', '/transaksiyon/iu',
    ];

    /** the files, the prefix of their keys, and the folders whose code uses them */
    private const FILES = [
        'rpos_void' => ['rpos_void_', ['modules/sales', 'modules/reports', 'core/Pos']],
        'rpos_activity' => ['rpos_activity_', ['modules/activity_log', 'modules/office', 'modules/reports']],
        // #350: every return names its original receipt and its reason (core/Pos/Returns, the register, a device's push)
        'rpos_return' => ['rpos_return_', ['modules/sales', 'core/Pos', 'core/Sync']],
    ];

    /** The reasons named by their code: 'rpos_void_reason_' . $code (Voids::REASONS), 'rpos_return_reason_' . $code (Returns) */
    private static function reason(string $key): bool
    {
        foreach (['rpos_void_reason_' => \Radiance\Pos\Voids::REASONS, 'rpos_return_reason_' => \Radiance\Pos\Returns::REASONS] as $prefix => $codes) {
            if (str_starts_with($key, $prefix) && in_array(substr($key, strlen($prefix)), $codes, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $file, string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/' . $file . '_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function testSameKeysSameOrderSamePlaceholders(): void
    {
        foreach (self::FILES as $file => [$prefix]) {
            $en = self::pairs($file, 'en-US');
            $tl = self::pairs($file, 'tl-PH');
            $this->assertNotEmpty($en, $file);
            $this->assertSame(array_column($en, 0), array_column($tl, 0), $file);
            $keys = array_column($en, 0);
            $sorted = $keys;
            sort($sorted);
            $this->assertSame($sorted, $keys, $file . ' in key order');
            foreach ($en as $i => [$key, $value]) {
                preg_match_all('/%(\d+\$)?s|%\d/', $value, $a);
                preg_match_all('/%(\d+\$)?s|%\d/', $tl[$i][1], $b);
                $this->assertSame($a[0], $b[0], $key);
                $this->assertNotSame('', $value, $key);
                $this->assertNotSame('', $tl[$i][1], $key);
                foreach (self::BANNED as $re) {
                    $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
                }
                $this->assertNotSame($value, $tl[$i][1], $key . ' is still English');
                $this->assertStringStartsWith($prefix, $key);
            }
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        foreach (self::FILES as $file => [$prefix, $modules]) {
            $code = '';
            foreach ($modules as $module) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../' . $module, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $code .= file_get_contents((string) $f);
                }
            }
            $keys = array_column(self::pairs($file, 'en-US'), 0);
            foreach ($keys as $key) {
                // the reasons are named by their code (Voids::REASONS, Returns::REASONS)
                if (!self::reason($key)) {
                    $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
                }
            }
            preg_match_all("/'(" . preg_quote($prefix, '/') . "[a-z0-9_]*[a-z0-9])'/", $code, $used);
            $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)), $file);
        }
        foreach (\Radiance\Pos\Voids::REASONS as $code) {
            $this->assertContains('rpos_void_reason_' . $code, array_column(self::pairs('rpos_void', 'en-US'), 0), $code);
        }
        foreach (\Radiance\Pos\Returns::REASONS as $code) {
            $this->assertContains('rpos_return_reason_' . $code, array_column(self::pairs('rpos_return', 'en-US'), 0), $code);
        }
        // every action the activity log can hold has its name
        require_once __DIR__ . '/../modules/table/Table_query.php';
        require_once __DIR__ . '/../modules/activity_log/lib/Activity_list.php';
        $activity = array_column(self::pairs('rpos_activity', 'en-US'), 0);
        foreach (array_merge(Activity_list::ACTIONS, Activity_list::GROUPS) as $key) {
            $this->assertContains($key, $activity, $key);
        }
    }

    public function testTheFilesLoad(): void
    {
        foreach (array_keys(self::FILES) as $file) {
            foreach (['en-US', 'tl-PH'] as $code) {
                $lang = [];
                include __DIR__ . '/../language/' . $code . '/' . $file . '_lang.php';
                $this->assertCount(count(self::pairs($file, $code)), $lang, $code . ' ' . $file);
            }
        }
    }
}
