<?php
use PHPUnit\Framework\TestCase;

/*
 * Sinag guides the setup (#108; owner, 2026-10-25: "mascot should help the setup guide"): in the new shop's setup
 * (#91) and the setup check (#95), Sinag sits by each step with a short tip in its bubble, in both languages (what
 * the step is for and what to have at hand), its face worried while the step has problems, "oops" when a save was
 * refused, happy when it passes. One inline SVG on the page (modules/templates/views/sinag.php).
 */
require_once __DIR__ . '/../modules/setup/lib/Setup_state.php';

final class SetupGuideTest extends TestCase
{
    /** @return array<string, string> a language's rpos_setup lines */
    private static function lines(string $code): array
    {
        $lang = [];
        include __DIR__ . '/../language/' . $code . '/rpos_setup_lang.php';

        return $lang;
    }

    public function test_every_step_has_its_tip_in_both_languages(): void
    {
        $en = self::lines('en-US');
        $tl = self::lines('tl-PH');
        $this->assertCount(8, Setup_state::STEPS);
        foreach (Setup_state::STEPS as $step => $def) {
            $this->assertSame('rpos_setup_tip_' . $step, $def[5] ?? null, $step);
            foreach (['en-US' => $en, 'tl-PH' => $tl] as $code => $lines) {
                $tip = (string) ($lines[$def[5]] ?? '');
                $this->assertNotSame('', $tip, $code . ' ' . $step);
                // short: a sentence or two beside the step, never a page
                $this->assertLessThanOrEqual(200, mb_strlen($tip), $code . ' ' . $step);
                $this->assertDoesNotMatchRegularExpression('/%[0-9s$]/', $tip, $code . ' ' . $step . ': a tip has nothing to fill in');
            }
            $this->assertNotSame($en[$def[5]], $tl[$def[5]], $step . ' is translated');
        }
        // what to have at hand, where the owner said it: the TIN and branch code are on the COR (Form 2303)
        $this->assertStringContainsString('Your TIN and branch code are on your COR (Form 2303).', $en['rpos_setup_tip_bir']);
        $this->assertStringContainsString('Nasa COR mo (Form 2303) ang TIN at branch code mo.', $tl['rpos_setup_tip_bir']);
        // how the step stands, both languages
        foreach (['rpos_setup_guide_label', 'rpos_setup_guide_problems', 'rpos_setup_guide_problems_all', 'rpos_setup_guide_errors', 'rpos_setup_guide_ok'] as $key) {
            $this->assertNotSame('', $en[$key] ?? '', $key);
            $this->assertNotSame('', $tl[$key] ?? '', $key);
        }
        $this->assertSame("Sinag's tip", $en['rpos_setup_guide_label']);
        $this->assertSame('Payo ni Sinag', $tl['rpos_setup_guide_label']);
    }

    public function test_sinags_face_follows_the_step(): void
    {
        $problem = [['id' => 'tin_missing', 'level' => 'warn', 'message' => 'No TIN yet', 'fields' => ['business_tin']]];
        $this->assertSame('success', Setup_state::face([], []), 'passes: happy');
        $this->assertSame('warning', Setup_state::face($problem, []), 'problems: worried');
        $this->assertSame('danger', Setup_state::face([], ['company' => 'The Company Name is required.']), 'a refused save: oops');
        $this->assertSame('danger', Setup_state::face($problem, ['company' => 'x']));
    }

    public function test_the_step_page_shows_sinag_with_the_tip(): void
    {
        $view = (string) file_get_contents(__DIR__ . '/../modules/setup/views/wizard.php');
        $this->assertStringContainsString('<?php $rpos_face = Setup_state::face($problems, $errors); ?>', $view);
        $this->assertStringContainsString('aria-label="<?php echo rpos_t(\'rpos_setup_guide_label\'); ?>"', $view);
        $this->assertStringContainsString('<p class="rpos-guide-tip"><?php echo rpos_t($rpos_def[5]); ?></p>', $view);
        // one Sinag for the step, its face given to the one SVG; it says how many to fix, or that the step passes
        $this->assertSame(1, substr_count($view, "require dirname(__DIR__, 2) . '/templates/views/sinag.php'"));
        $this->assertStringContainsString("\$rpos_sinag = ['id' => 'rpos-guide-sinag', 'face' => \$rpos_face", $view);
        $this->assertStringContainsString("rpos_t(\$step === 'overview' ? 'rpos_setup_guide_problems_all' : 'rpos_setup_guide_problems', (string) count(\$problems))", $view);
        // it pops in once with the step, a fade for less motion (rpos-setup.css)
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-setup.css');
        $this->assertStringContainsString('#ospos .rpos-guide-sinag { animation: rpos-sinag-pop .56s ease-out both; }', $css);
        $this->assertStringContainsString('#ospos .rpos-guide-sinag, #ospos .rpos-guide-bubble { animation: rpos-toast-fade-in .15s linear both; }', $css);
    }
}
