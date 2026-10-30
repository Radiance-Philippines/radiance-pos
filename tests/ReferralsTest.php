<?php
use PHPUnit\Framework\TestCase;
use Radiance\Referrals;

/*
 * Refer & earn's files and rules (#171, core/Referrals): one code per person, unique across shops and never one that
 * looks like another; the GCash form; Radiance's answer read back; the ₱500s; the Referrer badge's levels (Bronze 1,
 * Silver 3, Gold 5).
 */
final class ReferralsTest extends TestCase
{
    private string $home = '';

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/rpos-referrals-' . bin2hex(random_bytes(4));
        mkdir($this->home, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->home !== '' && is_dir($this->home)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->home, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->home);
        }
    }

    public function test_a_code_is_seven_of_the_alphabet_without_look_alikes(): void
    {
        foreach (['0', 'O', '1', 'I', 'L'] as $c) {
            $this->assertStringNotContainsString($c, Referrals::ALPHABET);
        }
        for ($i = 0; $i < 200; $i++) {
            $this->assertMatchesRegularExpression(Referrals::CODE, Referrals::new_code());
        }
        $this->assertDoesNotMatchRegularExpression(Referrals::CODE, 'ABC0EFG');
        $this->assertDoesNotMatchRegularExpression(Referrals::CODE, 'abcdefg');
        $this->assertDoesNotMatchRegularExpression(Referrals::CODE, 'ABCDEF');
    }

    public function test_ensure_gives_one_code_and_keeps_it(): void
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $a = Referrals::ensure($this->home, 'pgt', 7, 'Ana Cruz', 'PGT Pharmacy', $now);
        $this->assertNotNull($a);
        $this->assertMatchesRegularExpression(Referrals::CODE, $a['code']);
        $this->assertSame(7, $a['person_id']);
        $this->assertSame('', $a['gcash_number']);
        $file = $this->home . '/run/referrals/people/pgt/7.json';
        $this->assertFileExists($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));

        // again: the same code; a new name is kept with it
        $b = Referrals::ensure($this->home, 'pgt', 7, 'Ana Santos', 'PGT Pharmacy', $now->modify('+1 day'));
        $this->assertSame($a['code'], $b['code']);
        $this->assertSame('Ana Santos', Referrals::person($this->home, 'pgt', 7)['name']);
        $this->assertSame($a['created_at'], $b['created_at']);
        $this->assertSame(['pgt/7'], array_values(Referrals::codes($this->home)));
    }

    public function test_a_code_taken_in_another_shop_is_never_given_again(): void
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $queue = ['ABCDEFG', 'ABCDEFG', 'bad', 'HJKMNPQ'];
        $next = static function () use (&$queue): string {
            return (string) array_shift($queue);
        };
        $this->assertSame('ABCDEFG', Referrals::ensure($this->home, 'kxp', 3, 'Ben', 'KXP', $now, $next)['code']);
        $this->assertSame('HJKMNPQ', Referrals::ensure($this->home, 'pgt', 3, 'Carla', 'PGT', $now, $next)['code']);
        $this->assertSame(['ABCDEFG' => 'kxp/3', 'HJKMNPQ' => 'pgt/3'], Referrals::codes($this->home));
    }

    public function test_no_file_for_a_bad_shop_or_person(): void
    {
        $now = new DateTimeImmutable('now');
        $this->assertNull(Referrals::ensure($this->home, '../x', 1, 'A', 'B', $now));
        $this->assertNull(Referrals::ensure($this->home, 'pgt', 0, 'A', 'B', $now));
        $this->assertNull(Referrals::person($this->home, 'pgt', 9));
    }

    public function test_the_gcash_form(): void
    {
        [$ok, $errors] = Referrals::check_gcash(['gcash_name' => '  Ana   Dela Cruz ', 'gcash_number' => '+63 917-123-4567']);
        $this->assertSame([], $errors);
        $this->assertSame(['gcash_name' => 'Ana Dela Cruz', 'gcash_number' => '09171234567'], $ok);
        foreach (['0917 123 4567', '09171234567', '639171234567', '9171234567', '(0917) 123.4567'] as $n) {
            $this->assertSame('09171234567', Referrals::mobile($n), $n);
        }
        foreach (['', '0812 345 6789', '02 8123 4567', '0917 123 456', 'abc', '+1 917 123 4567'] as $n) {
            $this->assertNull(Referrals::mobile($n), $n);
        }
        $this->assertSame('0917 123 4567', Referrals::mobile_text('09171234567'));

        [$ok, $errors] = Referrals::check_gcash(['gcash_name' => '', 'gcash_number' => '']);
        $this->assertNull($ok);
        $this->assertSame(['gcash_name' => 'rpos_refer_gcash_name_required', 'gcash_number' => 'rpos_refer_gcash_number_required'], $errors);
        [, $errors] = Referrals::check_gcash(['gcash_name' => 'ewrwer 123', 'gcash_number' => '12345']);
        $this->assertSame(['gcash_name' => 'rpos_refer_gcash_name_invalid', 'gcash_number' => 'rpos_refer_gcash_number_invalid'], $errors);
        [$ok] = Referrals::check_gcash(['gcash_name' => 'Ma. Niña O\'Neil-Reyes', 'gcash_number' => '09981234567']);
        $this->assertSame('Ma. Niña O\'Neil-Reyes', $ok['gcash_name']);
    }

    public function test_save_gcash_needs_the_link_first(): void
    {
        $now = new DateTimeImmutable('2026-10-31 10:00:00');
        $gcash = ['gcash_name' => 'Ana Cruz', 'gcash_number' => '09171234567'];
        $this->assertFalse(Referrals::save_gcash($this->home, 'pgt', 7, $gcash, $now));
        $code = Referrals::ensure($this->home, 'pgt', 7, 'Ana Cruz', 'PGT', $now)['code'];
        $this->assertTrue(Referrals::save_gcash($this->home, 'pgt', 7, $gcash, $now));
        $saved = Referrals::person($this->home, 'pgt', 7);
        $this->assertSame($code, $saved['code']);
        $this->assertSame('09171234567', $saved['gcash_number']);
        $this->assertSame('Ana Cruz', $saved['gcash_name']);
    }

    public function test_radiance_answer_pesos_and_levels(): void
    {
        $dir = $this->home . '/run/referrals/status';
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/pgt.json', json_encode(['at' => '2026-10-31 10:00', 'people' => [
            '7' => [
                ['id' => 1, 'business' => 'Botika A', 'status' => 'paid', 'at' => '2026-09-01', 'paid_at' => '2026-10-05', 'reference' => '…1234', 'amount' => 500],
                ['id' => 2, 'business' => 'Botika B', 'status' => 'counted', 'at' => '2026-10-10', 'amount' => 500],
                ['id' => 3, 'business' => 'Botika C', 'status' => 'new', 'at' => '2026-10-30'],
                ['id' => 4, 'business' => 'Botika D', 'status' => 'not_counted', 'at' => '2026-10-20'],
                ['id' => 5, 'business' => 'Bad', 'status' => 'whatever', 'at' => '2026-10-21'],
            ],
            '8' => [['id' => 6, 'business' => 'Store', 'status' => 'signed_up', 'at' => '2026-10-29']],
            'x' => [['id' => 7, 'status' => 'paid']],
        ]]));
        $mine = Referrals::referrals($this->home, 'pgt', 7);
        $this->assertSame([3, 4, 2, 1], array_column($mine, 'id'), 'newest first, an unknown status left out');
        $this->assertSame(2, Referrals::counted($mine));
        $this->assertSame(['earned' => 1000, 'sent' => 500, 'waiting' => 500], Referrals::totals($mine));
        $this->assertSame([7 => 'bronze'], Referrals::levels($this->home, 'pgt'), 'only who has one');
        $this->assertSame([], Referrals::referrals($this->home, 'kxp', 7));
        $this->assertSame([], Referrals::shop_status($this->home, '../pgt'));
    }

    public function test_levels_and_the_next_one(): void
    {
        $this->assertNull(Referrals::level(0));
        $this->assertSame('bronze', Referrals::level(1));
        $this->assertSame('bronze', Referrals::level(2));
        $this->assertSame('silver', Referrals::level(3));
        $this->assertSame('silver', Referrals::level(4));
        $this->assertSame('gold', Referrals::level(5));
        $this->assertSame('gold', Referrals::level(40));
        $this->assertSame(['level' => 'bronze', 'need' => 1, 'to_go' => 1], Referrals::next_level(0));
        $this->assertSame(['level' => 'silver', 'need' => 3, 'to_go' => 2], Referrals::next_level(1));
        $this->assertSame(['level' => 'gold', 'need' => 5, 'to_go' => 1], Referrals::next_level(4));
        $this->assertNull(Referrals::next_level(5));
        $this->assertSame('https://radianceph.com/refer/?c=ABCDEFG', Referrals::link('ABCDEFG'));
    }

    public function test_the_demo_code_is_one_no_one_gets(): void
    {
        $this->assertMatchesRegularExpression(Referrals::CODE, Referrals::DEMO_CODE);
        $queue = [Referrals::DEMO_CODE, 'HJKMNPQ'];
        $next = static function () use (&$queue): string {
            return (string) array_shift($queue);
        };
        $this->assertSame('HJKMNPQ', Referrals::ensure($this->home, 'pgt', 1, 'A', 'B', new DateTimeImmutable('now'), $next)['code']);
    }
}
