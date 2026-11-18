<?php
use PHPUnit\Framework\TestCase;

/*
 * language/*\/rpos_mesa_lang.php, the wording of Settings > Table (Mesa) (#392, T2): the same keys in the same order in en-US
 * and tl-PH, the same placeholders, every line used by the code and every key the code names there, the owner's terms
 * (Mesa; Kahera, never "Register") in Filipino, and "po" only in a sentence to a person, never on a button or a label.
 */
final class MesaLanguageTest extends TestCase
{
    /** @return array<string, string> key => value in file order */
    private static function lines(string $code): array
    {
        $lines = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_mesa_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $lines[$m[1]] = stripcslashes($m[2]);
            }
        }

        return $lines;
    }

    public function test_both_languages_have_the_same_keys_in_the_same_order_with_the_same_placeholders(): void
    {
        $en = self::lines('en-US');
        $tl = self::lines('tl-PH');
        $this->assertNotEmpty($en);
        $this->assertSame(array_keys($en), array_keys($tl));
        foreach ($en as $key => $text) {
            $this->assertSame(substr_count($text, '%s'), substr_count($tl[$key], '%s'), $key . ' placeholders');
            $this->assertNotSame('', trim($tl[$key]), $key);
        }
    }

    public function test_every_line_is_used_and_every_key_the_code_names_is_there(): void
    {
        $source = '';
        foreach (array_merge(glob(__DIR__ . '/../modules/config/*.php') ?: [], glob(__DIR__ . '/../modules/config/lib/*.php') ?: [], glob(__DIR__ . '/../modules/config/views/*.php') ?: []) as $file) {
            $source .= (string) file_get_contents($file);
        }
        preg_match_all('/rpos_mesa_[a-z_]+/', $source, $used);
        $used = array_unique($used[0]);
        $have = array_keys(self::lines('en-US'));
        $named = array_filter($used, static fn (string $k): bool => !str_ends_with($k, '_') && $k !== 'rpos_mesa_');
        $this->assertSame([], array_values(array_diff($named, $have)), 'a key the code uses and no file has');
        // a line named by its value: rpos_mesa_shape_<shape>
        $dynamic = array_filter($have, static fn (string $k): bool => str_starts_with($k, 'rpos_mesa_shape_') && in_array(substr($k, 16), RposConfig\Mesa::SHAPES, true));
        $this->assertSame([], array_values(array_diff($have, $named, $dynamic)), 'a line nothing uses');
    }

    public function test_the_owners_terms_and_po_only_in_sentences(): void
    {
        $tl = self::lines('tl-PH');
        $this->assertSame('Mesa', $tl['rpos_mesa_title']);
        $this->assertSame('Mesa', $tl['rpos_mesa_col_name']);
        foreach ($tl as $key => $text) {
            $this->assertDoesNotMatchRegularExpression('/\bregister\b/iu', $text, $key . ' says Kahera');
            $this->assertDoesNotMatchRegularExpression('/\b(tagalog|taglish)\b/iu', $text, $key);
            $sentence = preg_match('/[.?!]$/u', $text) === 1 && str_contains($text, ' ');
            if (!$sentence) {
                $this->assertDoesNotMatchRegularExpression('/\bpo\b/iu', $text, $key . ': a button or a label never has po');
            } else {
                $this->assertLessThanOrEqual(1, preg_match_all('/\bpo\b/iu', $text), $key . ': po once per sentence');
            }
        }
    }
}
