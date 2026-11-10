<?php
use PHPUnit\Framework\TestCase;

/*
 * The toasts, one system said by Sinag (#108; owner, 2026-10-25: "animate the mascot like it will pop up from nowhere
 * ... as if the mascot is the one speaking the notif/toast. like a chat bubble?? then disappear after the notif."):
 * ts/rpos-toast.ts draws every toast in the one region of modules/table/views/dialog.php, with Sinag
 * (modules/templates/views/sinag.php) beside the bubbles. Before this, rpos-dialog.js and rpos-config.js both answered
 * the server's "rpos-toast", so a Settings save showed TWO toasts. Here: the server's toast (HX-Trigger) reaches one
 * listener and one region, so it renders once; the motion is transform and opacity only, with a plain fade for less
 * motion, and nothing the cashier PCs' Chrome 99 cannot read. Checked in Chrome as well (the issue's report: a
 * Settings save shows one toast; 10 toasts, no long task or forced reflow on a laptop's CPU).
 */
if (!class_exists('Trongate')) {
    require_once __DIR__ . '/../engine/Trongate.php';
}
require_once __DIR__ . '/../modules/guard/Guard.php';

final class ToastTest extends TestCase
{
    /** The scripts' sources (#291: TypeScript, built into public/js); named here as the pages load them, rpos-toast.js */
    private const JS = __DIR__ . '/../ts';

    public static function setUpBeforeClass(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_radiance');
    }

    /** @return array<string, string> the app's own scripts (not the vendored ones in js/lib), name => source */
    private static function scripts(): array
    {
        $out = [];
        foreach (glob(self::JS . '/rpos*.ts') ?: [] as $file) {
            $out[basename($file, '.ts') . '.js'] = (string) file_get_contents($file);
        }

        return $out;
    }

    private static function css(): string
    {
        return (string) file_get_contents(__DIR__ . '/../public/css/rpos-toast.css');
    }

    public function test_a_server_toast_is_heard_by_one_listener_and_drawn_in_one_region(): void
    {
        // the server's answer: one "rpos-toast" event in the HX-Trigger header (htmx fires it once, on the element
        // that asked; it bubbles to document)
        $response = Guard::linked_response('rpos_radiance_linked_products', ['REQUEST_METHOD' => 'POST', 'HTTP_HX_REQUEST' => 'true']);
        $trigger = null;
        foreach ($response['headers'] as $header) {
            if (str_starts_with($header, 'HX-Trigger: ')) {
                $trigger = json_decode(substr($header, strlen('HX-Trigger: ')), true);
            }
        }
        $this->assertSame(['rpos-toast'], array_keys((array) $trigger));
        $this->assertSame(['type' => 'danger', 'message' => 'Products are now added and edited in Radiance Store.'], $trigger['rpos-toast']);

        // one script listens to it (on document or <body>, under any name of the event), and it is the toast system
        $listeners = [];
        foreach (self::scripts() as $name => $source) {
            $n = preg_match_all("/addEventListener\\(\\s*['\"]rpos-toast['\"]/", $source);
            if ($n > 0) {
                $listeners[$name] = $n;
            }
        }
        $this->assertSame(['rpos-toast.js' => 1], $listeners, 'one listener: a second one drew the same toast twice (Settings, #108)');

        // nobody else draws a toast: no other script builds the bubbles or the region
        foreach (self::scripts() as $name => $source) {
            if ($name === 'rpos-toast.js') {
                continue;
            }
            // rpos-boost.js names the one region only to keep it through a page swap (#222); it builds no bubble or region
            $draws = $name === 'rpos-boost.js'
                ? "/rpos-toast-bubble|className\\s*=\\s*['\"][^'\"]*rpos-toast\\b|createElement\\([^)]*\\)[^;]*rpos-toasts/"
                : "/['\"]rpos_?-?toasts['\"]|rpos-toast-bubble|className\\s*=\\s*['\"][^'\"]*rpos-toast\\b/";
            $this->assertDoesNotMatchRegularExpression($draws, $source, $name . ' draws a toast of its own');
        }
        // Settings' and the dialog's toast() hand the message on
        $config = self::scripts()['rpos-config.js'];
        $this->assertStringContainsString('window.rposToast(message, type);', $config);
        $this->assertStringNotContainsString("addEventListener('htmx:responseError'", $config, 'a refused request is said once, by rpos-toast.js');
        $this->assertStringNotContainsString("addEventListener('htmx:responseError', function (event) {\n        var xhr", self::scripts()['rpos-dialog.js']);

        // and one region on the page: the dialog's (printed once a page, Table::dialog)
        $regions = [];
        $modules = (string) realpath(__DIR__ . '/../modules');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modules, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (substr((string) $file, -4) === '.php' && preg_match('/id="rpos[-_]toasts"/', (string) file_get_contents((string) $file))) {
                $regions[] = substr((string) $file, strlen($modules) + 1);
            }
        }
        $this->assertSame(['table/views/dialog.php'], $regions);
    }

    public function test_the_same_toast_raised_twice_shows_once_and_errors_are_said_once(): void
    {
        $js = self::scripts()['rpos-toast.js'];
        // the same message showing or waiting: once, its time starting again
        $this->assertStringContainsString('if (!s.leaving && s.kind === kind && s.message === message) {', $js);
        $this->assertStringContainsString('if (waiting[j].kind === kind && waiting[j].message === message) { return; }', $js);
        // a refusal that explains itself (HX-Trigger) is that toast, not a second "Unexpected error"
        $this->assertStringContainsString("if (xhr && xhr.getResponseHeader('HX-Trigger')) { return; }", $js);
        // the region's words: Close, and "Unexpected error" in the shop's language (it showed "error_unknown")
        $dialog = (string) file_get_contents(__DIR__ . '/../modules/table/views/dialog.php');
        $this->assertStringContainsString("\\Radiance\\Lang::load('error');", $dialog);
        $this->assertStringContainsString('data-error-label="<?= rpos_t(\'error_unknown\') ?>"', $dialog);
        foreach (['en-US' => 'Something went wrong', 'tl-PH' => 'Hindi inaasahang error'] as $code => $text) {
            $lang = [];
            require __DIR__ . '/../language/' . $code . '/error_lang.php';
            $this->assertSame($text, $lang['error_unknown'], $code);
        }
    }

    public function test_the_layout_loads_the_toast_system_first(): void
    {
        $layout = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $this->assertStringContainsString("rpos_asset('css/rpos-toast.css')", $layout);
        $toast = strpos($layout, "rpos_asset('js/rpos-toast.js')");
        $this->assertNotFalse($toast);
        // before the scripts that hand it their toasts (deferred scripts run in order)
        foreach (['rpos-dialog.js', 'rpos-live.js', 'rpos-chat.js'] as $script) {
            $this->assertGreaterThan($toast, strpos($layout, "rpos_asset('js/" . $script . "')"), $script);
        }
        // Settings and the setup draw no region of their own any more
        foreach (['modules/config/views/manage.php', 'modules/setup/views/wizard.php'] as $view) {
            $this->assertStringNotContainsString('rpos_toasts', (string) file_get_contents(__DIR__ . '/../' . $view), $view);
        }
    }

    public function test_sinag_is_layers_whose_face_follows_the_kind(): void
    {
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        $render = static function (array $rpos_sinag): string {
            ob_start();
            require __DIR__ . '/../modules/templates/views/sinag.php';

            return (string) ob_get_clean();
        };
        $toast = $render(['face' => 'success', 'size' => 68, 'season' => 'off']);
        $footer = $render(['class' => 'radiance-brand-sinag', 'size' => 72, 'follow' => true, 'season' => 'off']);
        // radianceph's picture in layers (#220): the ray ring, the face, the eyes, the mouth and the hands
        foreach (['face', 'eye-l', 'eye-r', 'mouth', 'hand-l', 'hand-r'] as $layer) {
            $this->assertStringContainsString('<img class="rpos-sl rpos-sl-' . $layer . '" src="' . BASE_URL . 'images/sinag/' . $layer . '.webp', $toast, $layer);
        }
        $this->assertMatchesRegularExpression('#<img class="rpos-sl rpos-sl-ring" src="[^"]+ring-240\.webp[^"]*" srcset="[^"]+ring-240\.webp[^"]* 240w, [^"]+ring\.webp[^"]* 480w" sizes="77px"#', $toast);
        // the footer's is the one that follows the mouse (ts/rpos-footer.ts finds the first data-rpos-sinag and
        // turns its body, face and eyes)
        $this->assertStringContainsString(' data-rpos-sinag ', $footer);
        $this->assertStringNotContainsString('data-rpos-sinag', $toast);
        foreach (['rpos-sinag-body', 'rpos-sinag-face', 'rpos-sinag-eyes'] as $hook) {
            $this->assertStringContainsString('<span class="' . $hook . '">', $footer, $hook);
        }
        $this->assertStringStartsWith('<span class="rpos-sinag" data-face="success"', $toast);
        $this->assertStringContainsString('<span class="rpos-sinag radiance-brand-sinag" data-face=""', $footer);
        $this->assertStringContainsString('aria-hidden="true"', $toast);
        // every face a picture from radianceph (faces.mjs, tools/sinag/export.mjs), hidden until data-face shows it,
        // naming the layers it replaces: the footer's own face is Sinag as drawn
        $faces = \Radiance\SinagSeason::config()['everyday']['faces'];
        foreach (['success', 'warning', 'danger'] as $kind) {
            $this->assertStringContainsString('<img class="rpos-sf rpos-sf-' . $kind . '" src="' . BASE_URL . 'images/sinag/everyday/' . $kind . '.webp', $toast, $kind);
            $this->assertStringContainsString(' data-hide-' . $kind . '="' . implode(' ', $faces[$kind]['hides']) . '"', $toast, $kind);
        }
        // and the stylesheet shows each kind's face and hides what it replaces
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-sinag.css');
        foreach (\Radiance\SinagSeason::FACES as $kind) {
            $this->assertStringContainsString('.rpos-sinag[data-face=' . $kind . '] .rpos-sf-' . $kind, $css, $kind);
            // by opacity, so a face that changes on screen cross-fades (#221)
            $this->assertStringContainsString('.rpos-sinag .rpos-sf { opacity: 0; }', $css);
            foreach (array_merge(\Radiance\SinagSeason::BASE, ['features']) as $layer) {
                $this->assertStringContainsString('.rpos-sinag[data-face=' . $kind . '][data-hide-' . $kind . '~=' . $layer . '] .rpos-sl-' . $layer, $css, $kind . ' ' . $layer);
            }
        }
        // the cross-fade (#221): a new face in over 150 ms, the old one and what it covers out in 120 ms, only for those
        // who want motion
        $motion = (string) file_get_contents(__DIR__ . '/../public/css/rpos-sinag-motion.css');
        $this->assertStringContainsString('.rpos-sinag .rpos-sf { transition: opacity .12s', $motion);
        $this->assertStringContainsString('.rpos-sinag[data-face=danger] .rpos-sf-danger { transition: opacity .15s', $motion);
        $this->assertStringContainsString('.rpos-sinag[data-face=success][data-hide-success~=mouth] .rpos-sl-mouth', $motion);
        $this->assertSame(0, strpos($motion, '/*'));
        $this->assertGreaterThan(strpos($motion, '@media (prefers-reduced-motion: no-preference)'), strpos($motion, '.rpos-sinag .rpos-sf { transition'));
        // under 56 px: the small ring and faces
        $small = $render(['face' => 'danger', 'size' => 40, 'season' => 'off']);
        $this->assertStringStartsWith('<span class="rpos-sinag is-small" data-face="danger"', $small);
        $this->assertStringContainsString('images/sinag/everyday/danger-sm.webp', $small);
        $this->assertStringNotContainsString('srcset', $small);
        $js = self::scripts()['rpos-toast.js'];
        $this->assertStringContainsString("face.setAttribute('data-face', kind)", $js);
        $this->assertStringContainsString("var RANK: Record<Kind, number> = { success: 0, info: 1, warning: 2, danger: 3 };", $js, 'with several, the most serious face');
    }

    public function test_motion_is_transform_and_opacity_once_with_a_fade_for_less_motion(): void
    {
        $css = self::css();
        // every keyframe moves only transform and opacity (the compositor runs them; no layout, no paint per frame)
        preg_match_all('/@keyframes\s+([a-z0-9-]+)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/', $css, $frames, PREG_SET_ORDER);
        $this->assertGreaterThanOrEqual(8, count($frames));
        foreach ($frames as [, $name, $body]) {
            preg_match_all('/([a-z-]+)\s*:/', (string) preg_replace('/[0-9.%,\s]+\{/', '{', $body), $props);
            $this->assertSame([], array_values(array_diff(array_unique($props[1]), ['opacity', 'transform'])), $name);
        }
        // the only transitions are the bubbles' and the group's slide, on transform
        preg_match_all('/transition:\s*([a-z-]+)/', $css, $transitions);
        $this->assertSame(['transform'], array_values(array_unique($transitions[1])));
        // nothing runs while a toast just sits there: no infinite animation
        $this->assertStringNotContainsString('infinite', $css);
        // the motion only for a person who did not ask for less; a plain fade otherwise
        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference) {', $css);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{\s*#rpos \.rpos-toasts\.is-popping \.rpos-toast-sinag, #rpos \.rpos-toast\.is-in \.rpos-toast-bubble \{ animation: rpos-toast-fade-in/', $css);
        // Chrome 99 (the Windows 7 cashier PCs): no :has(), no nesting, no container queries; :popover-open (Chrome 114)
        // never in a rule the rest depends on
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $this->assertStringNotContainsString(':has(', $plain);
        $this->assertStringNotContainsString('@container', $plain);
        $this->assertStringNotContainsString('&', $plain);
        $this->assertStringNotContainsString(':popover-open', $plain);
        // 44 px to close on a phone or a touch screen
        $this->assertMatchesRegularExpression('/@media screen and \(max-width: 767px\), screen and \(pointer: coarse\) \{[^}]*\}\s*#rpos \.rpos-toast-close \{ width: 44px; height: 44px;/', $css);
    }

    public function test_how_long_a_toast_stays(): void
    {
        $js = self::scripts()['rpos-toast.js'];
        $this->assertStringContainsString('var BASE: Record<Kind, number> = { success: 4000, info: 5000, warning: 6000, danger: 7000 };', $js);
        $this->assertStringContainsString('var MOST: Record<Kind, number> = { success: 12000, info: 12000, warning: 15000, danger: 20000 };', $js);
        $this->assertStringContainsString('BASE[kind] + Math.max(0, message.length - 40) * 60', $js, 'longer text stays longer');
        // the pointer, the focus or a hidden page holds it; Escape and the x close it
        $this->assertStringContainsString('var paused = function () { return hover !== null || focused || hidden; };', $js);
        $this->assertStringContainsString("if (event.key !== 'Escape' && event.key !== 'Esc') { return; }", $js);
        $this->assertStringContainsString("x.setAttribute('aria-label', label('close-label', 'Close'));", $js);
        // an error is an alert, the rest a status, in the region's polite live region
        $this->assertStringContainsString("el.setAttribute('role', t.kind === 'danger' ? 'alert' : 'status');", $js);
        $dialog = (string) file_get_contents(__DIR__ . '/../modules/table/views/dialog.php');
        $this->assertMatchesRegularExpression('/<div id="rpos-toasts" class="rpos-toasts" popover="manual" role="status" aria-live="polite"/', $dialog);
        // the message is text, never HTML
        $this->assertStringContainsString('text.textContent = t.message;', $js);
        $this->assertStringNotContainsString('innerHTML = t.message', $js);
    }
}
