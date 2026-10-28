<?php
use PHPUnit\Framework\TestCase;

/*
 * The tutorials' catalogue and words (#103, core/Tutorials): every tutorial has its video and poster here (made by
 * tools/tutorials), a known group and module, and its title, line and steps in both languages, the same keys in the
 * same order; the Tagalog in the owner's terms. And the recording kit never points at a client shop.
 */
final class TutorialsTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> key, value in file order */
    private static function pairs(string $code): array
    {
        $pairs = [];
        foreach (file(__DIR__ . '/../language/' . $code . '/rpos_tutorials_lang.php', FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\$lang\["([^"]+)"\]\s*=\s*"((?:[^"\\\\]|\\\\.)*)";$/', trim($line), $m)) {
                $pairs[] = [$m[1], stripcslashes($m[2])];
            }
        }

        return $pairs;
    }

    public function test_every_tutorial_has_its_video_its_group_and_its_words(): void
    {
        $en = array_column(self::pairs('en-US'), 1, 0);
        $tl = array_column(self::pairs('tl-PH'), 1, 0);
        foreach (\Radiance\Tutorials::ALL as $id => [$module, $pages, $group]) {
            // the Taglish video on Taglish screens, the English one on English screens (#142)
            foreach (['tl-PH' => '', 'en-US' => '.en'] as $code => $mark) {
                \Radiance\Lang::use($code);
                $this->assertSame('images/tutorials/' . $id . $mark . '.mp4', \Radiance\Tutorials::video($id), $id . ': its video in ' . $code);
                $this->assertSame('images/tutorials/' . $id . $mark . '.jpg', \Radiance\Tutorials::poster($id), $id . ': its poster in ' . $code);
                $this->assertTrue(\Radiance\Tutorials::in_language($id), $id . ': Sinag speaks ' . $code);
                $this->assertLessThan(3 * 1024 * 1024, filesize(dirname(__DIR__) . '/public/images/tutorials/' . $id . $mark . '.mp4'), $id . ': small enough for a shop\'s line');
            }
            \Radiance\Lang::use('en-US');
            $this->assertContains($group, \Radiance\Tutorials::GROUPS, $id);
            $this->assertNotSame([], $pages, $id . ': a page Sinag offers it on');
            $this->assertFileExists(dirname(__DIR__) . '/tools/tutorials/clips/' . $id . '.cjs', $id . ': its recording');
            $key = \Radiance\Tutorials::key($id);
            foreach (['_title', '_lead', '_steps'] as $part) {
                $this->assertArrayHasKey($key . $part, $en, $id . $part);
                $this->assertArrayHasKey($key . $part, $tl, $id . $part);
            }
            $this->assertSame(substr_count($en[$key . '_steps'], '|'), substr_count($tl[$key . '_steps'], '|'), $id . ': as many steps in both');
            if ($module !== '') {
                $this->assertDirectoryExists(dirname(__DIR__) . '/modules/' . $module, $id . ': a real module');
            }
        }
        $this->assertNull(\Radiance\Tutorials::video('../../core/Auth'), 'only the catalogue\'s');
        $this->assertNull(\Radiance\Tutorials::video('nope'));
        // nothing in the folder the catalogue does not know (a forgotten clip would be served to nobody)
        $files = array_map(static fn (string $f): string => preg_replace('/\.en$/', '', basename($f, '.mp4')), glob(dirname(__DIR__) . '/public/images/tutorials/*.mp4') ?: []);
        $this->assertSame([], array_values(array_diff($files, array_keys(\Radiance\Tutorials::ALL))));
    }

    public function test_the_steps_read_as_sinag_says_them(): void
    {
        \Radiance\Lang::use('tl-PH');
        \Radiance\Lang::load('rpos_tutorials');
        $steps = \Radiance\Tutorials::steps('benta');
        $this->assertSame('Buksan ang Kahera sa menu.', $steps[0]);
        $this->assertCount(9, $steps);
        $this->assertStringContainsString("'Buksan ang <b>Kahera</b> sa menu.'", (string) file_get_contents(dirname(__DIR__) . '/tools/tutorials/clips/benta.cjs'), 'the video says the first step too');
        \Radiance\Lang::use('en-US');
    }

    public function test_same_keys_same_order_and_the_owners_terms(): void
    {
        $en = self::pairs('en-US');
        $tl = self::pairs('tl-PH');
        $this->assertSame(array_column($en, 0), array_column($tl, 0));
        foreach ($tl as [$key, $value]) {
            $this->assertNotSame('', $value, $key);
            foreach (['/\binventor(y|ies)\b/iu', '/\bcashiers?\b/iu', '/\bstaff\b/iu', '/\bpuwede\b/iu', '/\bkaha\b/iu', '/telepono/iu', '/\brows?\b/iu'] as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $value, $key);
            }
        }
    }

    public function test_the_recordings_never_reach_a_client_shop(): void
    {
        $code = '';
        foreach (glob(dirname(__DIR__) . '/tools/tutorials/{*.cjs,clips/*.cjs,*.sh}', GLOB_BRACE) ?: [] as $f) {
            $code .= file_get_contents($f);
        }
        $this->assertStringContainsString("'http://127.0.0.1:8097/tutorial/'", $code, 'the local tutorial shop by default');
        $this->assertStringNotContainsString('radianceph.com', $code, 'no shop on the host');
    }

    public function test_a_video_with_sinags_voice_is_told_from_a_silent_one(): void
    {
        // #145: a +faststart MP4 lists its tracks first; one of sound has the handler "soun"
        $this->assertTrue(\Radiance\Tutorials::has_voice("ftypisom....moov....trak....mdia....hdlr\0\0\0\0\0\0\0\0vide....trak....hdlr\0\0\0\0\0\0\0\0soun"));
        $this->assertFalse(\Radiance\Tutorials::has_voice("ftypisom....moov....trak....mdia....hdlr\0\0\0\0\0\0\0\0vide"));
        // every video shipped has Sinag's voice now (#145), in both languages
        foreach (array_keys(\Radiance\Tutorials::ALL) as $id) {
            $this->assertTrue(\Radiance\Tutorials::voiced($id), $id . ': Sinag says it');
        }
        foreach (glob(dirname(__DIR__) . '/public/images/tutorials/*.mp4') as $file) {
            $this->assertTrue(\Radiance\Tutorials::has_voice((string) file_get_contents($file, false, null, 0, 262144)), basename($file) . ' has its sound');
        }
    }
}
