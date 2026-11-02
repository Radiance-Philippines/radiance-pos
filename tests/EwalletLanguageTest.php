<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_ewallet_lang.php, the wording of GCash and the other e-wallets (#212: modules/cashups, the register's
 * button in modules/sales, Settings > E-wallets in modules/config, the expense form's "Paid from wallet", Reports >
 * Sales > E-wallet services): the same keys in the same order (sorted) in en-US and tl-PH, the same placeholders, every
 * line used by the code and every line the code uses there (a line named by its kind, move, step or provider counts),
 * none of the words the Taglish checker bans, and Tagalog wherever the English is not a word kept as it is.
 */
require_once __DIR__ . '/../modules/cashups/lib/Wallet_store.php';
require_once __DIR__ . '/../modules/cashups/lib/Wallet_rules.php';

final class EwalletLanguageTest extends TestCase
{
    private const BANNED = [
        '/\binventor(y|ies)\b/iu', '/lokasyon ng stock/iu', '/\bcashier\b/iu', '/\bstaff\b/iu', '/\btotal\b/iu', '/disk(u)?wento/iu',
        '/\bcategor(y|ies)\b/iu', '/kustomer/iu', '/\bpuwede\b/iu', '/telepono/iu', '/\bkawani\b/iu', '/\bdatos\b/iu',
        '/\bkaha\b/iu', '/(?<!pag-)\bregister\b/iu', '/\brows?\b/iu', '/transaksiyon/iu',
    ];

    /** the lines that are the same words in both languages (the services' and the wallets' own names, BIR's words) */
    private const KEPT = ['Cash-in / Cash-out', 'Invoice %1', 'Ref. no.', 'Wallet', 'Invoice', 'Cash-in', 'Cash-out', 'E-wallet %1 %2', 'Cash', 'partner outlet',
        'Reference no.', 'Remark', 'Fund-in', 'Branch', 'GCash', 'Maya'];

    /** the lines named by a value: kind_<kind>, move_<kind>[_help], set_provider_<provider>, set_step_<step>, step_<step> */
    private const NAMED = ['rpos_ewallet_kind_', 'rpos_ewallet_move_', 'rpos_ewallet_set_provider_', 'rpos_ewallet_set_step_', 'rpos_ewallet_step_'];

    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_ewallet_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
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
            $this->assertStringStartsWith('rpos_ewallet_', $key);
        }
    }

    public function testEveryLineIsUsedAndEveryUsedLineExists(): void
    {
        $code = '';
        foreach (['modules/cashups', 'modules/sales', 'modules/config', 'modules/expenses', 'modules/reports', 'core'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../' . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (str_ends_with((string) $file, '.php')) {
                    $code .= file_get_contents((string) $file);
                }
            }
        }
        $keys = array_column(self::pairs('en-US'), 0);
        foreach ($keys as $key) {
            $named = false;
            foreach (self::NAMED as $prefix) {
                $named = $named || (str_starts_with($key, $prefix) && str_contains($code, "'" . $prefix . "' . "));
            }
            $this->assertTrue($named || str_contains($code, "'" . $key . "'"), $key . ' is not used');
        }
        preg_match_all("/'(rpos_ewallet_[a-z0-9_]*[a-z0-9])'/", $code, $used);
        $this->assertSame([], array_values(array_diff(array_unique($used[1]), $keys)));
        // each value a named line takes has its line
        foreach (['kind_' => [...Wallet_store::SERVICES, ...Wallet_store::MOVES], 'move_' => Wallet_store::MOVES, 'set_provider_' => Wallet_store::PROVIDERS,
            'set_step_' => Wallet_rules::STEPS, 'step_' => ['amount', 'send', 'cash', 'wallets', 'check']] as $prefix => $values) {
            foreach ($values as $value) {
                $this->assertContains('rpos_ewallet_' . $prefix . $value, $keys);
            }
        }
        foreach (Wallet_store::MOVES as $move) {
            $this->assertContains('rpos_ewallet_move_' . $move . '_help', $keys);
        }
    }

    public function testTheFilesLoad(): void
    {
        foreach (['en-US', 'tl-PH'] as $code) {
            $lang = [];
            include __DIR__ . '/../language/' . $code . '/rpos_ewallet_lang.php';
            $this->assertCount(count(self::pairs($code)), $lang, $code);
        }
    }
}
