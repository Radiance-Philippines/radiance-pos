<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/templates/views/radiance.php: what every page has after the footer.
 */
final class LayoutTest extends TestCase
{
    public function test_every_page_has_the_back_to_top_button(): void
    {
        $view = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $label = "<?php echo rpos_t('radiance_back_to_top'); ?>";
        $button = '<button type="button" class="radiance-to-top" data-to-top aria-label="' . $label . '" title="' . $label . '" tabindex="-1">';
        $this->assertStringContainsString($button, $view, 'out of the tab order until it shows');
        $this->assertGreaterThan(strpos($view, "footer.php'"), strpos($view, $button), 'after the footer');
        $this->assertStringContainsString("window.scrollY > Math.max(600, window.innerHeight) && !footerInView", $view, 'shown after about a screen, hidden once the footer is in view');
        $this->assertStringContainsString("new IntersectionObserver(", $view);
        $this->assertStringContainsString("behavior: reduce ? 'auto' : 'smooth'", $view);
        foreach (['en-US' => 'Back to top', 'tl-PH' => 'Bumalik sa itaas'] as $code => $text) {
            $lang = [];
            require __DIR__ . '/../language/' . $code . '/radiance_lang.php';
            $this->assertSame($text, $lang['radiance_back_to_top'], $code);
        }
    }
}
