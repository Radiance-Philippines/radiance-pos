<?php
use PHPUnit\Framework\TestCase;

/*
 * Moving between POS v3's pages without reloading the whole page, and Sinag while it loads (#222;
 * ts/rpos-boost.ts, public/css/rpos-boost.css, modules/templates): the navigator comes before every other
 * script, the page is one part between the header and the footer, every page's own scripts are ready for a swap,
 * Sinag's start shows once a sign-in (never in a swap or an htmx answer), the loader only after 200 ms, nothing moves
 * for a person who asked for less motion, and all of it works on the cashier PCs' Chrome 99 / 109.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class BoostTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-boost-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Boost Test', 'address' => 'Lipa City', 'phone' => '0917 123 4567', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        ), $pipes];
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-boost-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    /** @return array{0: int, 1: string} */
    private static function request(string $jar, string $method, string $path, string $post = '', array $headers = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }

    private static function sign_in(): string
    {
        $jar = sys_get_temp_dir() . '/rpos-boost-jar-' . bin2hex(random_bytes(4));
        [, $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        [$status] = self::request($jar, 'POST', 'login/submit', http_build_query(['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => $m[1] ?? '']));
        TestCase::assertSame(302, $status, 'signed in');

        return $jar;
    }

    private static function css_without(string $css, string $media): string
    {
        // the stylesheet with every "@media <$media> { ... }" block taken out
        $out = '';
        $at = 0;
        while (($p = strpos($css, '@media ' . $media, $at)) !== false) {
            $out .= substr($css, $at, $p - $at);
            $depth = 0;
            for ($i = strpos($css, '{', $p); $i < strlen($css); $i++) {
                if ($css[$i] === '{') {
                    $depth++;
                } elseif ($css[$i] === '}' && --$depth === 0) {
                    break;
                }
            }
            $at = $i + 1;
        }

        return $out . substr($css, $at);
    }

    /** @return list<string> READY in ts/rpos-boost.ts */
    private static function ready(): array
    {
        $boost = (string) file_get_contents(__DIR__ . '/../ts/rpos-boost.ts');
        preg_match('/var READY(?:: [^=]+)? = \{\};\s*\[(.*?)\]\.forEach/s', $boost, $m);
        preg_match_all("/'([^']+)'/", $m[1] ?? '', $names);

        return $names[1];
    }

    public function test_the_navigator_comes_first_and_the_page_is_one_part(): void
    {
        $view = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $boost = "<script src=\"<?php echo rpos_asset('js/rpos-boost.js'); ?>\"></script>";
        $this->assertStringContainsString($boost, $view, 'not deferred: rposPage is there before any page script runs');
        $this->assertSame(strpos($view, '<script src='), strpos($view, $boost), 'the first script, before htmx (its Back comes first)');
        $this->assertStringContainsString("<link rel=\"stylesheet\" href=\"<?php echo rpos_asset('css/rpos-boost.css'); ?>\">", $view);
        $this->assertStringContainsString('<meta name="rpos-base" content="<?php echo rpos_e(BASE_URL); ?>">', $view, 'the shop\'s own address: only its pages are swapped');
        // one page part, after the header and its menu, before the footer; the loader outside it
        $this->assertSame(1, substr_count($view, '<div id="rpos-page"'));
        $page = strpos($view, '<div id="rpos-page"');
        $this->assertGreaterThan(strpos($view, 'id="navbar-collapse"'), $page);
        $this->assertLessThan(strpos($view, "require __DIR__ . '/footer.php';"), $page);
        $this->assertLessThan(strpos($view, "require __DIR__ . '/balance_bar.php'"), $page, 'the balance bar and the page\'s offers are in it');
        $loader = strpos($view, '<div class="rpos-loader" aria-hidden="true">');
        $this->assertNotFalse($loader);
        $this->assertLessThan($page, $loader, 'the loader stays through a swap');
    }

    public function test_the_page_part_keeps_sinags_offer_flush_under_the_top_bar(): void
    {
        // #235 (owner, 2026-11-07: "my gap paden yung watch how to eh"): the offer is in #rpos-page, not beside the
        // header, so the rule that pulls it up by the header's 20 px (12 on a phone) names the page part too
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-tutorials.css');
        $rule = '#rpos #rpos-page > .rpos-tutorials-offer:not(.rpos-setup-banner ~ .rpos-tutorials-offer):not(.rpos-balance-bar ~ .rpos-tutorials-offer)';
        $this->assertStringContainsString($rule . ' { margin: -20px 0 20px; }', $css);
        $this->assertStringContainsString($rule . ' { margin: -12px 0 12px; }', $css);
        $view = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $page = (int) strpos($view, '<div id="rpos-page"');
        $this->assertLessThan(strpos($view, "tutorials/views/offer.php'", $page), $page, 'the offer is drawn inside the page part');
    }

    public function test_every_page_script_is_ready_for_a_swap(): void
    {
        $ready = self::ready();
        $this->assertContains('rpos-sales.js', $ready, 'the register too (owner\'s dialog, 2026-11-07)');
        // whole pages of their own, not the layout's: the sign-in, the time clock's kiosk, a chat file's preview
        $own = ['templates/views/radiance.php', 'login/views/signin.php', 'clock/views/kiosk.php', 'chat/views/preview.php'];
        $missing = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../modules', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $rel = preg_replace('#^.*?modules/#', '', str_replace('\\', '/', $f->getPathname()));
            if (in_array($rel, $own, true)) {
                continue;
            }
            preg_match_all("#rpos_asset\('js/([^']+\.js)'\)#", (string) file_get_contents($f->getPathname()), $m);
            foreach ($m[1] as $js) {
                if (!in_array($js, $ready, true)) {
                    $missing[] = $rel . ': ' . $js;
                }
            }
        }
        $this->assertSame([], $missing, 'a page with a script not in READY comes as a whole page load (ts/rpos-boost.ts)');
        foreach ($ready as $js) {
            $this->assertFileExists(__DIR__ . '/../public/js/' . $js);
            if (str_starts_with($js, 'lib/')) {
                continue;
            }
            // a page script binds each new page: through rposPage, htmx:load (a swap triggers it) or by watching the body
            $src = (string) file_get_contents(__DIR__ . '/../public/js/' . $js);
            if (preg_match('/DOMContentLoaded|document\.readyState/', $src)) {
                $this->assertMatchesRegularExpression('/rposPage|htmx:load|MutationObserver/', $src, $js . ' starts on every page swapped in');
            }
        }
    }

    public function test_a_script_already_on_the_page_never_runs_twice(): void
    {
        // #242: the page's own scripts come after rpos-boost.js; marked when parsed and before each swap, so a page loaded
        // whole, left and opened again by swaps does not load rpos-scan.js again (one tap or scan added the item twice)
        $js = (string) file_get_contents(__DIR__ . '/../ts/rpos-boost.ts');
        $this->assertStringContainsString("markLoaded();\n    document.addEventListener('DOMContentLoaded', markLoaded);", $js);
        $swap = substr($js, (int) strpos($js, 'var swap = function'), 400);
        $this->assertStringContainsString("if (!current) { full(url); return null; }\n        markLoaded();", $swap, 'marked again before the old page goes');
        $this->assertStringContainsString('if (loadedScripts[name]) { old.parentNode.removeChild(old); return null; }', $js);
    }

    public function test_a_swapped_page_always_has_its_stylesheets_or_is_a_whole_page_load(): void
    {
        // #431 ("sabog sabog" after #222): a whole page prints its stylesheets inside #rpos-page, and the swap counted such a
        // link as "already there" and then dropped it with the old page (Home's offer links rpos-tutorials.css: Tutorials,
        // opened from Home, came unstyled); a stylesheet late by 3 s was swapped in unstyled, and one that failed once
        // stayed in the head, counted as loaded
        $js = (string) file_get_contents(__DIR__ . '/../ts/rpos-boost.ts');
        $styles = substr($js, (int) strpos($js, 'var styles = function'), 2600);
        $this->assertStringNotContainsString("have[l.href]", $js, 'a link in the old page is never counted as already loaded');
        $this->assertStringNotContainsString('setTimeout(done, 3000)', $js, 'no cap that lets an unstyled page through');
        $this->assertStringContainsString("document.head.querySelectorAll('link[rel=\"stylesheet\"]:not([' + PAGE_CSS + '])')", $styles, 'only the layout\'s own head links count as there');
        $this->assertStringContainsString("made.setAttribute(PAGE_CSS, '');", $styles, 'the page\'s stylesheets are links of ours in the head');
        $this->assertStringContainsString("made.onerror = function () { clearTimeout(timer); fail(new Error('a stylesheet failed')); };", $styles, 'a failed one rejects: the swap becomes a whole page load');
        $this->assertStringContainsString("fail(new Error('a stylesheet is late')); }, CSS_WAIT_MS);", $styles, 'a late one too, never an unstyled page');
        $this->assertStringContainsString("made.parentNode.removeChild(made)", $styles, 'a failed link is taken out so the next swap asks again');
        $this->assertStringContainsString('if (link && (after || at < last))', $styles, 'the cascade keeps the page\'s own order');
        // the page left takes its stylesheets with it, in the same step as the swap
        $swap = substr($js, (int) strpos($js, 'var apply = function'), 200);
        $this->assertStringContainsString("dropStyles(keep);\n            current!.parentNode!.replaceChild(fresh, current!);", $swap);
        $this->assertStringContainsString('return swap(doc, next!, target, push, y, keep);', $js);
        $this->assertSame(1, preg_match('/var CSS_WAIT_MS = (\d+);/', $js, $wait));
        $this->assertGreaterThanOrEqual(10000, (int) $wait[1], 'long enough for a slow line, then a whole page load');
    }

    public function test_every_page_stylesheet_is_cache_busted_and_per_release(): void
    {
        // #431: a page's <link> that skips rpos_asset() has no ?v= and stays in the browser's cache across releases
        $bare = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../modules', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            foreach (file($f->getPathname()) as $n => $line) {
                if (preg_match('/<link rel="stylesheet"/', $line) && !str_contains($line, 'rpos_asset(') && !str_contains($line, 'fonts.googleapis.com')) {
                    $bare[] = $f->getPathname() . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $bare);
        $this->assertSame('/shop/css/a.css?v=abc', rpos_asset_url('css/a.css', ['css/a.css' => 'abc'], '/nope/', '/shop/'), 'a release\'s hash');
    }

    public function test_the_loader_waits_200_ms_and_a_swap_keeps_the_shop_safe(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../ts/rpos-boost.ts');
        $this->assertStringContainsString("document.documentElement.classList.add('rpos-is-loading'); }\n            }, 200);", $js, 'a fast load never shows it');
        $this->assertStringContainsString("xhr.addEventListener('loadend', function () { loading(false); }, { once: true });", $js, 'counted on the request: one whose element a swap took away still ends');
        $this->assertStringContainsString("document.addEventListener('htmx:beforeSend', function (e) {", $js, 'counted only once sent: a request the update cover cancels never ends (#238)');
        $this->assertStringNotContainsString("addEventListener('htmx:beforeRequest'", $js);
        $update = (string) file_get_contents(__DIR__ . '/../ts/rpos-update.ts');
        $this->assertStringContainsString("window.setInterval(function () { if (shown === 'updating') { check(); } }, COVERED_MS);", $update, 'the cover checks every 3 s (#238)');
        $this->assertStringContainsString('var COVERED_MS = 3000;', $update);
        $this->assertStringContainsString("headers: { 'X-Rpos-Boost': '1', Accept: 'text/html' }", $js, 'a normal GET: the controller answers its whole page');
        $this->assertStringContainsString("meta(doc, 'csrf-token') !== meta(document, 'csrf-token') || release(doc) !== release(document)", $js, 'another session or release: a whole page load');
        $this->assertStringContainsString("if (document.startViewTransition && !(reduce && reduce.matches) && !document.documentElement.hasAttribute('data-rpos-switching'))", $js, 'a View Transition only where the browser has it, motion is welcome and the theme switch is not running its own');
        // receipts, slips, prints, files and signing out are never swapped
        preg_match('/var NOT_PAGES = (\/.*\/i);/', $js, $m);
        $this->assertNotEmpty($m);
        $not = $m[1];
        foreach (['logout', 'sales/receipt/12', 'cashups/slip/3', 'activity_log/print', 'items/export', 'chat/file/9', 'certification/certificate', 'reports/x.csv'] as $path) {
            $this->assertMatchesRegularExpression($not, $path, $path);
        }
        foreach (['sales', 'items', 'reports/graphical_summary_sales', 'config/tab/general', 'office', 'tutorials'] as $path) {
            $this->assertDoesNotMatchRegularExpression($not, $path, $path);
        }
    }

    public function test_motion_only_when_welcome_and_nothing_chrome_99_lacks(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../public/css/rpos-boost.css');
        $still = self::css_without($css, '(prefers-reduced-motion: no-preference)');
        $this->assertDoesNotMatchRegularExpression('/\b(animation|transition)\s*:/', $still, 'every animation and transition only for a person who did not ask for less motion');
        $this->assertStringContainsString("@media (prefers-reduced-motion: reduce) {\n    #rpos .rpos-opening { display: none; }", $css, 'no start at all then');
        $this->assertStringNotContainsString('animation-duration', $css, 'his rays at the blueprint\'s 14°/s, never faster (#241)');
        // Chrome 99 / 109 on the cashier PCs: no :has(), no nesting, no individual transform properties
        $rules = preg_replace('#/\*.*?\*/#s', '', $css);
        $this->assertStringNotContainsString(':has(', $rules);
        $this->assertStringNotContainsString('&', $rules);
        $this->assertDoesNotMatchRegularExpression('/[{;\s](translate|rotate|scale)\s*:/', $rules);
        $view = (string) file_get_contents(__DIR__ . '/../modules/templates/views/radiance.php');
        $this->assertStringContainsString("if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { start.parentNode.removeChild(start); return; }", $view);
    }

    public function test_sinag_starts_once_a_sign_in_never_in_a_swap(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
        $login = (string) file_get_contents(__DIR__ . '/../modules/login/Login.php');
        $this->assertSame(2, substr_count($login, "\$_SESSION['rpos_start'] = 1;"), 'a password and an access key both');

        $jar = self::sign_in();
        // a page swap and an htmx answer neither show it nor use it up
        [$status, $swapped] = self::request($jar, 'GET', 'items', '', ['X-Rpos-Boost: 1']);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('<div id="rpos-page"', $swapped, 'a swap gets the whole page');
        $this->assertStringNotContainsString('data-rpos-opening', $swapped);
        [, $part] = self::request($jar, 'GET', 'home', '', ['HX-Request: true']);
        $this->assertStringNotContainsString('data-rpos-opening', $part);
        // the first whole page: Sinag rises with the product's name
        [, $first] = self::request($jar, 'GET', 'home');
        $this->assertSame(1, substr_count($first, '<div class="rpos-opening" data-rpos-opening aria-hidden="true">'));
        $this->assertMatchesRegularExpression('#<p class="rpos-opening-name">Radiance [^<]+</p>#', $first, 'the product\'s name (rpos_product)');
        $this->assertStringContainsString('<div class="rpos-loader" aria-hidden="true">', $first);
        // then never again in that session
        [, $again] = self::request($jar, 'GET', 'home');
        $this->assertStringNotContainsString('data-rpos-opening', $again);
        $this->assertStringContainsString('<div id="rpos-page" data-rpos-page="home">', $again);
        // the next sign-in has it once more
        $jar2 = self::sign_in();
        [, $next] = self::request($jar2, 'GET', 'home');
        $this->assertStringContainsString('data-rpos-opening', $next);
    }
}
