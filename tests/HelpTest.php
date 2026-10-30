<?php
use PHPUnit\Framework\TestCase;

/*
 * Help / FAQ's questions and words (#170, core/Help): every question has a known group and module, points only at real
 * tutorials, and has its question and answer in both languages, the same keys in the same order and as many
 * paragraphs; the sign-in page's too; every group has questions; the Tagalog in the owner's terms; Radiance support's
 * sign-in is never mentioned.
 */
final class HelpTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_help_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_every_question_has_its_group_its_module_its_tutorials_and_its_words(): void
    {
        $en = array_column(self::pairs('en-US'), 1, 0);
        $tl = array_column(self::pairs('tl-PH'), 1, 0);
        $groups = [];
        foreach (\Radiance\Help::ALL as $id => [$module, $group, $tutorials]) {
            $this->assertMatchesRegularExpression('/^[a-z]+(-[a-z]+)*$/', $id, 'an id for the address: help#q-' . $id);
            $this->assertContains($group, \Radiance\Help::GROUPS, $id);
            $groups[$group] = true;
            if ($module !== '') {
                $this->assertDirectoryExists(dirname(__DIR__) . '/modules/' . $module, $id . ': a real module');
            }
            foreach ($tutorials as $tutorial) {
                $this->assertArrayHasKey($tutorial, \Radiance\Tutorials::ALL, $id . ': a real tutorial');
            }
            $key = \Radiance\Help::key($id);
            foreach (['_q', '_a'] as $part) {
                $this->assertArrayHasKey($key . $part, $en, $id . $part);
                $this->assertArrayHasKey($key . $part, $tl, $id . $part);
            }
            $this->assertSame(count(\Radiance\Help::paragraphs($en[$key . '_a'])), count(\Radiance\Help::paragraphs($tl[$key . '_a'])), $id . ': as many paragraphs in both');
        }
        $this->assertCount(count(\Radiance\Help::GROUPS), $groups, 'every group has questions');
        foreach (\Radiance\Help::SIGNIN as $id) {
            $key = \Radiance\Help::signin_key($id);
            foreach (['_q', '_a'] as $part) {
                $this->assertArrayHasKey($key . $part, $en, 'sign-in ' . $id . $part);
                $this->assertArrayHasKey($key . $part, $tl, 'sign-in ' . $id . $part);
            }
        }
        // no question the catalogue does not know (one would be shown to nobody)
        $known = array_merge(
            array_map(static fn (string $id): string => \Radiance\Help::key($id) . '_q', array_keys(\Radiance\Help::ALL)),
            array_map(static fn (string $id): string => \Radiance\Help::signin_key($id) . '_q', \Radiance\Help::SIGNIN)
        );
        $asked = array_values(array_filter(array_keys($en), static fn (string $k): bool => str_ends_with($k, '_q')));
        $this->assertSame([], array_values(array_diff($asked, $known)));
        $this->assertSame(['one', 'two'], \Radiance\Help::paragraphs(' one | |two|'));
    }

    public function test_the_groups_keep_the_catalogues_order(): void
    {
        $this->assertSame(['cashier' => ['ring-sale', 'return'], 'account' => ['password']], \Radiance\Help::groups(['password', 'ring-sale', 'return']));
        $this->assertSame([], \Radiance\Help::groups([]));
    }

    public function test_same_keys_same_order_and_the_owners_terms(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($tl as [$key, $value]) {
            $this->assertNotSame('', $value, $key);
            foreach (['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu', '/\bkawani\b/iu', '/\bkustomer\b/iu'] as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $value, $key);
            }
        }
        // owner, 2026-10-27: "remove super user do not mention those things"; the sign-in page never names Radiance
        // support (a refused sign-in says nothing of it, tests/SupportSsoHttpTest)
        foreach (array_merge($en, $tl) as [$key, $value]) {
            $this->assertDoesNotMatchRegularExpression('/\bsuper\b/iu', $value, $key);
            if (str_starts_with($key, 'rpos_help_signin_')) {
                $this->assertStringNotContainsStringIgnoringCase('Radiance support', $value, $key);
            }
        }
    }
}
