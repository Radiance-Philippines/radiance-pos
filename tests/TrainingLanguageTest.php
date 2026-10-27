<?php
use PHPUnit\Framework\TestCase;

/*
 * The free training's words (#104, language/<code>/rpos_training_lang.php): the same keys in the same order with the same
 * placeholders in English and Tagalog, the Tagalog in the owner's own terms (Kahera, Imbentaryo, Tauhan, Tubo; no
 * "cashier", "inventory", "staff", "puwede", "kaha", "telepono"), and every line used.
 */
final class TrainingLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\bkawani\b/iu',
        '/\brows?\b/iu', '/\bkustomer\b/iu', '/\bprofit\b/iu',
    ];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_training_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_same_keys_same_order_same_placeholders(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertNotEmpty($en);
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%[0-9]/', $value, $a);
            preg_match_all('/%[0-9]/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key . ': the same placeholders');
            $this->assertNotSame('', $tl[$i][1], $key);
            foreach (self::BANNED as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $tl[$i][1], $key);
            }
            $this->assertStringStartsWith('rpos_training_', $key);
        }
    }

    public function test_every_line_is_used_and_every_used_line_exists(): void
    {
        $code = '';
        foreach (['modules/training', 'modules/home', 'modules/office', 'modules/setup', 'core/Training.php'] as $path) {
            $path = __DIR__ . '/../' . $path;
            $files = is_dir($path) ? iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS))) : [$path];
            foreach ($files as $file) {
                $code .= file_get_contents((string) $file);
            }
        }
        // the lines a view names by a value: each status, lesson (and its line), time of day
        $made = [];
        foreach (\Radiance\Training::STATUSES as $s) {
            $made[] = 'rpos_training_status_' . $s;
        }
        foreach (\Radiance\Training::TRACKS as $t) {
            array_push($made, 'rpos_training_track_' . $t, 'rpos_training_track_' . $t . '_help');
        }
        foreach (\Radiance\Training::TIMES as $t) {
            $made[] = 'rpos_training_time_' . $t;
        }
        $this->assertStringContainsString("'rpos_training_status_' . ", $code);
        $this->assertStringContainsString("'rpos_training_track_' . ", $code);
        $keys = array_column(self::pairs('en-US'), 0);
        foreach (array_diff($keys, $made) as $key) {
            $this->assertStringContainsString("'" . $key . "'", $code, $key . ' is not used');
        }
        $this->assertSame([], array_values(array_diff($made, $keys)), 'a status, lesson or time without its words');
        preg_match_all("/'(rpos_training_[a-z0-9_]+)'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys, ['rpos_training_status_', 'rpos_training_track_'])));
    }

    public function test_the_files_load(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_training_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
