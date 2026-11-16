<?php
use PHPUnit\Framework\TestCase;

/*
 * The words of IAM P3a (radiance-pos #366, language/<code>/rpos_iam_lang.php): the same keys in the same order with the same
 * placeholders in en-US and tl-PH, the contract's own sentences (radianceph docs/IAM.md §API (P3) 5, 6, 7), "po" once in a sentence
 * to a person, and every line used by the code.
 */
final class IamLanguageTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_iam_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_same_keys_same_order_same_placeholders_and_the_contracts_sentences(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertCount(6, $en);
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($en as $i => [$key, $value]) {
            preg_match_all('/%[0-9]/', $value, $a);
            preg_match_all('/%[0-9]/', $tl[$i][1], $b);
            $this->assertSame($a[0], $b[0], $key);
            $this->assertLessThanOrEqual(1, preg_match_all('/\bpo\b/iu', $tl[$i][1]), "$key: po once in a sentence");
        }
        $by = array_column($en, 1, 0);
        $fil = array_column($tl, 1, 0);
        $this->assertSame("Signing in isn't possible right now. Try again in a few minutes.", $by['rpos_iam_signin_later']);
        $this->assertSame('Hindi pa po makapag-log in ngayon. Subukan ulit pagkalipas ng ilang minuto.', $fil['rpos_iam_signin_later']);
        $this->assertSame('Too many tries. Try again in %1 minutes.', $by['rpos_iam_limited']);
        $this->assertSame('Masyado pong maraming subok. Subukan ulit pagkalipas ng %1 minuto.', $fil['rpos_iam_limited']);
        $this->assertSame("This account can no longer sign in. Please talk to the shop's owner.", $by['rpos_iam_banned']);
        $this->assertSame('Hindi na po puwedeng mag-log in ang account na ito. Kausapin ang may-ari ng shop.', $fil['rpos_iam_banned']);
        $this->assertSame('Banned by Radiance', $by['rpos_iam_banned_mark']);
        $this->assertSame('Na-ban ng Radiance', $fil['rpos_iam_banned_mark']);
        $this->assertSame("The account change can't be saved right now. Nothing was changed. Try again in a minute.", $by['rpos_iam_account_later']);
        $this->assertSame('Hindi pa po mai-save ang pagbabago sa account. Walang nabago. Subukan ulit pagkalipas ng isang minuto.', $fil['rpos_iam_account_later']);
    }

    public function test_every_line_is_used_by_the_code(): void
    {
        $code = '';
        foreach (['core', 'modules'] as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
                if (str_ends_with((string) $f, '.php')) {
                    $code .= file_get_contents((string) $f);
                }
            }
        }
        foreach (self::pairs('en-US') as [$key]) {
            $this->assertStringContainsString($key, $code, $key);
        }
    }
}
