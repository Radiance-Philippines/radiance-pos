<?php
use PHPUnit\Framework\TestCase;

/*
 * Sinag's seasons (#220; owner, 2026-11-07): Sinag changes by season on its own, everywhere but the tutorials, by the
 * calendar's rule (core/SinagSeason): quiet days plain, then this year's moving dates, then the shortest window, in
 * Manila time; a shop's SINAG_SEASON=off keeps it plain. The costumes, faces and calendar are radianceph's, exported
 * into public/images/sinag and config/sinag-seasons.json (tools/sinag/export.mjs); every picture the partial
 * (modules/templates/views/sinag.php) links is there. Nothing moves on the sign-in page; motion is transform only and
 * none for less motion.
 */
final class SinagSeasonTest extends TestCase
{
    /** A calendar shaped as radianceph's scripts/stickers/calendar.json */
    private const CAL = [
        'tz' => 'Asia/Manila',
        'quiet' => [['name' => 'Undas', 'from' => '11-01', 'to' => '11-02']],
        'rules' => [
            ['id' => 'bagong-taon', 'from' => '12-27', 'to' => '01-07', 'rank' => 2],
            ['id' => 'chinese-new-year', 'yearly' => true, 'rank' => 3],
            ['id' => 'valentines', 'from' => '02-13', 'to' => '02-14', 'rank' => 3],
            ['id' => 'graduation', 'yearly' => true, 'rank' => 2],
            ['id' => 'summer', 'from' => '03-15', 'to' => '05-15', 'rank' => 0],
            ['id' => 'kalayaan', 'from' => '06-11', 'to' => '06-12', 'rank' => 3],
            ['id' => 'tag-ulan', 'from' => '06-13', 'to' => '10-31', 'rank' => 0],
            ['id' => 'nutrition-month', 'from' => '07-01', 'to' => '07-31', 'rank' => 1],
            ['id' => 'nutrition-week', 'from' => '07-10', 'to' => '07-12', 'rank' => 1],
            ['id' => 'teachers-month', 'from' => '09-05', 'to' => '10-05', 'rank' => 1],
            ['id' => 'halloween', 'from' => '10-31', 'to' => '10-31', 'rank' => 3],
            ['id' => 'pasko', 'from' => '09-01', 'to' => '12-26', 'rank' => 0],
        ],
        'years' => [
            '2027' => [
                'chinese-new-year' => ['02-05', '02-07'],
                'graduation' => ['03-24', '04-08'],
                'quiet' => [['name' => 'Holy Week', 'from' => '03-25', 'to' => '03-27']],
            ],
            '2029' => ['chinese-new-year' => ['02-12', '02-14']],
        ],
    ];

    public static function setUpBeforeClass(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
    }

    private static function on(string $date): ?string
    {
        return \Radiance\SinagSeason::pick(self::CAL, new \DateTimeImmutable($date, new \DateTimeZone('Asia/Manila')));
    }

    private static function render(array $rpos_sinag): string
    {
        ob_start();
        require __DIR__ . '/../modules/templates/views/sinag.php';

        return (string) ob_get_clean();
    }

    public function test_each_window_from_its_first_day_to_its_last(): void
    {
        $this->assertSame('pasko', self::on('2026-12-26'));
        // across the new year
        $this->assertSame('bagong-taon', self::on('2026-12-27'));
        $this->assertSame('bagong-taon', self::on('2027-01-07'));
        $this->assertNull(self::on('2027-01-08'));
        $this->assertSame('summer', self::on('2026-03-15'));
        $this->assertSame('summer', self::on('2026-05-15'));
        $this->assertNull(self::on('2026-05-16'));
        $this->assertNull(self::on('2026-06-10'));
        $this->assertSame('kalayaan', self::on('2026-06-11'));
        $this->assertSame('kalayaan', self::on('2026-06-12'));
        $this->assertSame('tag-ulan', self::on('2026-06-13'));
        $this->assertSame(12, \Radiance\SinagSeason::length('12-27', '01-07'));
        $this->assertSame(2, \Radiance\SinagSeason::length('02-13', '02-14'));
        $this->assertSame(365, \Radiance\SinagSeason::length('01-01', '12-31'));
    }

    public function test_the_highest_rank_wins_then_the_shorter_window(): void
    {
        // Halloween (3) over Tag-ulan and Pasko (0); Teachers' Month (1) over both
        $this->assertSame('halloween', self::on('2026-10-31'));
        $this->assertSame('teachers-month', self::on('2026-10-05'));
        // a tie: the shorter window (Pasko's 117 days over Tag-ulan's 141)
        $this->assertSame('pasko', self::on('2026-10-30'));
        $this->assertSame('nutrition-week', self::on('2026-07-11'));
        $this->assertSame('nutrition-month', self::on('2026-07-09'));
        // a season with no costume is passed over
        $this->assertSame('pasko', \Radiance\SinagSeason::pick(self::CAL, new \DateTimeImmutable('2026-10-31'), ['pasko', 'tag-ulan']));
        $this->assertNull(\Radiance\SinagSeason::pick(self::CAL, new \DateTimeImmutable('2026-10-31'), []));
    }

    public function test_quiet_days_are_the_plain_sinag(): void
    {
        // Undas, inside Pasko
        $this->assertNull(self::on('2026-11-01'));
        $this->assertNull(self::on('2026-11-02'));
        $this->assertSame('pasko', self::on('2026-11-03'));
        // Holy Week (Maundy Thursday to Black Saturday) from the year's table, inside graduation
        $this->assertSame('graduation', self::on('2027-03-24'));
        $this->assertNull(self::on('2027-03-25'));
        $this->assertNull(self::on('2027-03-27'));
        $this->assertSame('graduation', self::on('2027-03-28'));
        // a year without that table: no Holy Week to keep, no graduation
        $this->assertSame('summer', self::on('2028-03-25'));
    }

    public function test_a_moving_date_comes_from_the_years_table(): void
    {
        $this->assertSame('chinese-new-year', self::on('2027-02-05'));
        $this->assertSame('chinese-new-year', self::on('2027-02-07'));
        $this->assertNull(self::on('2027-02-08'));
        $this->assertNull(self::on('2028-02-06'), 'not in 2028\'s table: skipped');
        // the same rank as Valentine's: the shorter wins
        $this->assertSame('chinese-new-year', self::on('2029-02-12'));
        $this->assertSame('valentines', self::on('2029-02-13'));
    }

    public function test_the_same_sinag_as_radianceph_calendar_mjs_every_day(): void
    {
        // tools/sinag/export.mjs wrote calendar.mjs's answer for every day of the exported calendar's years
        $days = json_decode((string) file_get_contents(__DIR__ . '/fixtures/sinag-days.json'), true);
        $this->assertIsArray($days);
        $calendar = \Radiance\SinagSeason::config()['calendar'];
        if ($days === []) {
            $this->assertSame([], $calendar['rules'], 'no calendar yet (exported with EVERYDAY_ONLY), none to check');

            return;
        }
        $wrong = [];
        $n = 0;
        foreach ($days as $year => $runs) {
            foreach ($runs as [$from, $to, $id]) {
                $end = new \DateTimeImmutable($year . '-' . $to);
                for ($d = new \DateTimeImmutable($year . '-' . $from); $d <= $end; $d = $d->modify('+1 day')) {
                    $php = \Radiance\SinagSeason::pick($calendar, $d) ?? 'sinag';
                    if ($php !== $id) {
                        $wrong[] = $d->format('Y-m-d') . ': ' . $php . ', calendar.mjs ' . $id;
                    }
                    $n++;
                }
            }
        }
        $this->assertSame([], $wrong);
        $this->assertGreaterThanOrEqual(365 * 2, $n);
    }

    public function test_manila_time_a_shops_switch_and_another_day_only_on_a_local_copy(): void
    {
        $config = ['calendar' => self::CAL, 'seasons' => ['halloween' => [], 'pasko' => [], 'tag-ulan' => []]];
        $utc = new \DateTimeZone('UTC');
        // 4:30 PM in London on Oct 30 is already Oct 31 in Manila
        $this->assertSame('halloween', \Radiance\SinagSeason::resolve($config, [], 'live', null, new \DateTimeImmutable('2026-10-30 16:30:00', $utc)));
        $this->assertNull(\Radiance\SinagSeason::resolve($config, [], 'live', null, new \DateTimeImmutable('2026-10-31 16:00:00', $utc)), 'Nov 1 in Manila');
        $now = new \DateTimeImmutable('2026-10-15 03:00:00', $utc);
        $this->assertSame('pasko', \Radiance\SinagSeason::resolve($config, [], 'live', null, $now));
        // SINAG_SEASON=off in a shop's .env
        $this->assertNull(\Radiance\SinagSeason::resolve($config, ['SINAG_SEASON' => 'off'], 'live', null, $now));
        $this->assertNull(\Radiance\SinagSeason::resolve($config, ['SINAG_SEASON' => ' OFF '], 'local', '2026-10-31', $now));
        // another day: a local copy only (?sinag_date= or SINAG_DATE=), never a live or demo shop
        $this->assertSame('halloween', \Radiance\SinagSeason::resolve($config, [], 'local', '2026-10-31', $now));
        $this->assertSame('halloween', \Radiance\SinagSeason::resolve($config, ['SINAG_DATE' => '2026-10-31'], 'local', null, $now));
        $this->assertSame('pasko', \Radiance\SinagSeason::resolve($config, [], 'live', '2026-10-31', $now));
        $this->assertSame('pasko', \Radiance\SinagSeason::resolve($config, ['SINAG_DATE' => '2026-10-31'], 'demo', null, $now));
        $this->assertSame('pasko', \Radiance\SinagSeason::resolve($config, [], 'local', '2026-02-30', $now), 'not a day');
        $this->assertSame('pasko', \Radiance\SinagSeason::resolve($config, [], 'local', '<script>', $now));
    }

    public function test_the_export_names_only_seasons_with_art_and_faces_by_their_layers(): void
    {
        $config = \Radiance\SinagSeason::config();
        $this->assertSame('Asia/Manila', $config['calendar']['tz'] ?? null);
        $this->assertSame(['success', 'info', 'warning', 'danger'], array_keys($config['everyday']['faces']));
        // the tutorials show these faces: a picture each but info (Sinag as drawn)
        foreach (['success', 'warning', 'danger'] as $kind) {
            $this->assertNotEmpty($config['everyday']['faces'][$kind]['box'] ?? null, $kind);
        }
        foreach (array_unique(array_column($config['calendar']['rules'] ?? [], 'id')) as $slug) {
            $this->assertNotNull(\Radiance\SinagSeason::season($slug), $slug . ' is in the calendar but has no costume');
        }
        foreach ($config['seasons'] as $slug => $season) {
            $this->assertNotSame([], $season['layers'], $slug);
            $this->assertSame([], array_diff(array_keys($season['layers']), \Radiance\SinagSeason::LAYERS), $slug);
            foreach ($season['faces'] ?? [] as $kind => $face) {
                $this->assertContains($kind, \Radiance\SinagSeason::FACES, $slug);
                $this->assertSame([], array_diff($face['hides'] ?? [], \Radiance\SinagSeason::BASE), $slug . ' ' . $kind);
            }
        }
    }

    public function test_every_picture_the_partial_links_is_there(): void
    {
        $slugs = array_merge(['off'], array_keys(\Radiance\SinagSeason::config()['seasons'] ?? []));
        $seen = 0;
        foreach ($slugs as $slug) {
            foreach ([72, 40] as $size) {
                foreach (['', 'success', 'info', 'warning', 'danger'] as $face) {
                    $html = self::render(['face' => $face, 'size' => $size, 'season' => $slug]);
                    $this->assertStringContainsString('data-face="' . $face . '"', $html);
                    $this->assertSame($slug === 'off' ? 0 : 1, substr_count($html, 'data-season="' . $slug . '"'), $slug);
                    preg_match_all('#' . preg_quote(BASE_URL, '#') . '(images/sinag/[a-z0-9/_.-]+\.webp)#', $html, $m);
                    $this->assertNotSame([], $m[1]);
                    foreach (array_unique($m[1]) as $path) {
                        $this->assertFileExists(APPPATH . 'public/' . $path, $slug . ' ' . $size . ' ' . $face);
                        $seen++;
                    }
                    // under 56 px: the small pictures, no decor
                    if ($size < 56) {
                        $this->assertStringNotContainsString('rpos-sl-decor', $html);
                        $this->assertStringNotContainsString('ring.webp', $html);
                    }
                }
            }
        }
        $this->assertGreaterThan(0, $seen);
        // the base layers are radianceph's (app/visuals/sinag), the whole one for the Not found page too
        foreach (['ring', 'ring-240', 'face', 'eye-l', 'eye-r', 'mouth', 'hand-l', 'hand-r', 'sinag-160'] as $name) {
            $this->assertFileExists(APPPATH . 'public/images/sinag/' . $name . '.webp');
        }
        $this->assertFileDoesNotExist(APPPATH . 'public/images/sinag.svg', 'the old sun');
    }

    public function test_a_costumes_faces_replace_its_features_and_the_everyday_ones_stand_in(): void
    {
        $config = \Radiance\SinagSeason::config();
        foreach ($config['seasons'] as $slug => $season) {
            $html = self::render(['face' => 'danger', 'size' => 72, 'season' => $slug]);
            $face = $season['faces']['danger'] ?? $config['everyday']['faces']['danger'];
            $own = isset($season['faces']['danger']);
            if (!empty($face['box'])) {
                $this->assertStringContainsString($own ? 'seasons/' . $slug . '/face-danger.webp' : 'everyday/danger.webp', $html, $slug);
            }
            $hides = array_merge($face['hides'] ?? [], !empty($face['box']) && isset($season['layers']['features']) ? ['features'] : []);
            if ($hides !== []) {
                $this->assertStringContainsString(' data-hide-danger="' . implode(' ', $hides) . '"', $html, $slug);
            }
        }
        // the plain Sinag: its own faces, what each replaces
        $plain = self::render(['face' => 'success', 'size' => 72, 'season' => 'off']);
        $this->assertStringNotContainsString('data-season', $plain);
        foreach ($config['everyday']['faces'] as $kind => $face) {
            if (!empty($face['box'])) {
                $this->assertStringContainsString('<img class="rpos-sf rpos-sf-' . $kind . '" src="' . BASE_URL . 'images/sinag/everyday/' . $kind . '.webp', $plain);
            }
            if (($face['hides'] ?? []) !== []) {
                $this->assertStringContainsString(' data-hide-' . $kind . '="' . implode(' ', $face['hides']) . '"', $plain);
            }
        }
    }

    public function test_the_tutorials_and_the_certificate_are_the_plain_sinag(): void
    {
        $root = dirname(__DIR__);
        // the owner: "The tutorials use only the plain Sinag" (the videos: tools/tutorials/kit.cjs)
        foreach (['modules/tutorials/views/page.php', 'modules/tutorials/views/offer.php', 'modules/certification/views/certificate.php'] as $view) {
            $this->assertMatchesRegularExpression("/\\\$rpos_sinag = \\[[^\\]]*'season' => 'off'/", (string) file_get_contents($root . '/' . $view), $view);
        }
        $kit = (string) file_get_contents($root . '/tools/tutorials/kit.cjs');
        $this->assertStringContainsString('[data-rpos-sinag]', $kit);
        $this->assertStringContainsString("'.rpos-sl-behind, .rpos-sl-mid, .rpos-sl-features, .rpos-sl-hat, .rpos-sl-held, .rpos-sl-decor, .rpos-sl-front'", $kit, 'a season\'s layers left out of the copy');
        // printed as drawn
        $this->assertStringContainsString('print-color-adjust: exact', (string) file_get_contents($root . '/public/css/rpos-sinag.css'));
    }

    public function test_nothing_moves_on_the_sign_in_page_and_motion_is_light(): void
    {
        $root = dirname(__DIR__);
        $signin = (string) file_get_contents($root . '/modules/login/views/signin.php');
        $this->assertStringContainsString("rpos_asset('css/rpos-sinag.css')", $signin);
        $this->assertStringNotContainsString('rpos-sinag-motion.css', $signin);
        $this->assertStringNotContainsString('rpos-sinag.js', $signin);
        $this->assertStringNotContainsString('rpos-footer.js', $signin);
        $this->assertStringContainsString("'class' => 'rpos-update-sinag', 'size' => 240, 'still' => true]", $signin);
        $this->assertStringContainsString(' data-still ', self::render(['face' => 'info', 'size' => 240, 'still' => true, 'season' => 'off']));
        $this->assertStringContainsString('.rpos-update-sinag[data-still]', (string) file_get_contents($root . '/public/css/rpos-update.css'));
        // every other page moves it
        $layout = (string) file_get_contents($root . '/modules/templates/views/radiance.php');
        foreach (["css/rpos-sinag.css", "css/rpos-sinag-motion.css", "js/rpos-sinag.js"] as $file) {
            $this->assertStringContainsString("rpos_asset('" . $file . "')", $layout);
        }
        // the motion: only for a person who did not ask for less, never a still one, transform only, Chrome 99's CSS
        $css = (string) file_get_contents($root . '/public/css/rpos-sinag-motion.css');
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $this->assertSame(1, substr_count($plain, '@media (prefers-reduced-motion: no-preference) {'));
        preg_match_all('/animation:/', $plain, $all);
        preg_match('/@media \(prefers-reduced-motion: no-preference\) \{(.*?)\n\}/s', $plain, $media);
        $this->assertSame(count($all[0]), substr_count($media[1] ?? '', 'animation:'), 'every animation inside the media query');
        preg_match_all('/\.rpos-sinag(:not\(\[data-still\]\))? [^{]*\{ animation:/', $plain, $runs, PREG_SET_ORDER);
        foreach ($runs as $run) {
            $this->assertSame(':not([data-still])', $run[1], $run[0]);
        }
        preg_match_all('/@keyframes\s+([a-z0-9-]+)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/', $plain, $frames, PREG_SET_ORDER);
        // the ring's turn, each hand's sway, the blink, and the bob of two hands holding one prop (#221)
        $this->assertCount(5, $frames);
        foreach ($frames as [, $name, $body]) {
            preg_match_all('/([a-z-]+)\s*:/', (string) preg_replace('/[0-9.%,\s]+\{/', '{', $body), $props);
            $this->assertSame(['transform'], array_values(array_unique($props[1])), $name);
        }
        foreach ([$plain, (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($root . '/public/css/rpos-sinag.css'))] as $sheet) {
            $this->assertDoesNotMatchRegularExpression('/(^|[;{\s])(rotate|scale|translate)\s*:/', $sheet, 'no individual transform properties (Chrome 104)');
            $this->assertStringNotContainsString(':has(', $sheet);
            $this->assertStringNotContainsString('&', $sheet);
        }
        // paused off screen
        $js = (string) file_get_contents($root . '/public/js/rpos-sinag.js');
        $this->assertStringContainsString('IntersectionObserver', $js);
        $this->assertStringContainsString('data-away', $js);
        $this->assertStringContainsString('.rpos-sinag[data-away] .rpos-sinag-ring', $plain);
    }

    public function test_a_held_prop_moves_with_the_hand_that_holds_it(): void
    {
        // #221: a costume's held prop sits in the box of the hand it overlaps, so it sways with that hand; a prop in
        // both hands has both hands bob together, upright (data-hold="both"); one in neither stays where it is drawn
        $by = [];
        foreach (\Radiance\SinagSeason::config()['seasons'] ?? [] as $slug => $season) {
            if (!isset($season['layers']['held'])) {
                continue;
            }
            $hand = \Radiance\SinagSeason::held_by((string) $slug);
            $this->assertContains($hand, ['', 'l', 'r', 'both'], (string) $slug);
            $by[$hand][] = $slug;
            foreach ([72, 40] as $size) {
                $html = self::render(['size' => $size, 'season' => $slug]);
                $this->assertSame(1, substr_count($html, '<img class="rpos-sl rpos-sl-held"'), (string) $slug);
                $this->assertSame($hand === '' ? 0 : 1, substr_count($html, '<span class="rpos-sl-hold rpos-sl-hold-' . $hand . '"><img class="rpos-sl rpos-sl-held"'), (string) $slug);
                $this->assertSame($hand === 'both' ? 1 : 0, substr_count($html, ' data-hold="both"'), (string) $slug);
                // still under the hands
                $this->assertLessThan(strpos($html, 'rpos-sl-hand-l'), strpos($html, 'rpos-sl-held'), (string) $slug);
            }
        }
        // the export of 2026-11-07: Bagong Taon's prop in the right hand, Women's Month's in the left, Chinese New
        // Year's banner in both, Kalayaan's flag in neither
        $this->assertContains('bagong-taon', $by['r'] ?? []);
        $this->assertContains('womens-month', $by['l'] ?? []);
        $this->assertContains('chinese-new-year', $by['both'] ?? []);
        $this->assertContains('kalayaan', $by[''] ?? []);
        $this->assertSame('', \Radiance\SinagSeason::held_by('no-such-season'));
        // the plain Sinag holds nothing
        $this->assertStringNotContainsString('rpos-sl-hold', self::render(['size' => 72, 'season' => 'off']));
        // the hand boxes are the stylesheet's, and the props' boxes sway as the hands do
        $css = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-sinag.css');
        [$l, $r] = [\Radiance\SinagSeason::HANDS['l'], \Radiance\SinagSeason::HANDS['r']];
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hand-l { left: ' . $l[0] . '%; top: ' . $l[1] . '%; width: ' . $l[2] . '%;', $css);
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hand-r { left: ' . $r[0] . '%; top: ' . $r[1] . '%; width: ' . $r[2] . '%;', $css);
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hold-l, .rpos-sinag .rpos-sl-hold-both { left: ' . $l[0] . '%; top: ' . $l[1] . '%; width: ' . $l[2] . '%; height: ' . $l[3] . '%; transform-origin: 75.6% 35.5%; }', $css);
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hold-r { left: ' . $r[0] . '%; top: ' . $r[1] . '%; width: ' . $r[2] . '%; height: ' . $r[3] . '%; transform-origin: 24.1% 35.3%; }', $css);
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hand-l { left: 18.833%; top: 56.333%; width: 14.333%; transform-origin: 75.6% 35.5%; }', $css);
        $this->assertStringContainsString('.rpos-sinag .rpos-sl-hand-r { left: 66.917%; top: 56.333%; width: 14.167%; transform-origin: 24.1% 35.3%; }', $css);
        $motion = (string) file_get_contents(dirname(__DIR__) . '/public/css/rpos-sinag-motion.css');
        $this->assertStringContainsString('.rpos-sinag:not([data-still]) .rpos-sl-hold-l { animation: rpos-sinag-sway-l 2.73s ease-in-out infinite; }', $motion);
        $this->assertStringContainsString('.rpos-sinag:not([data-still]) .rpos-sl-hold-r { animation: rpos-sinag-sway-r 2.73s ease-in-out -.83s infinite; }', $motion);
        $this->assertStringContainsString('.rpos-sinag:not([data-still]) .rpos-sl-hand-r { animation: rpos-sinag-sway-r 2.73s ease-in-out -.83s infinite; }', $motion);
        $this->assertStringContainsString('.rpos-sinag[data-away] .rpos-sl-hold { animation-play-state: paused; }', preg_replace('/\s+/', ' ', $motion));
    }

    public function test_the_tab_icon_is_the_r_mark(): void
    {
        $root = dirname(__DIR__);
        foreach (['modules/templates/views/radiance.php', 'modules/login/views/signin.php'] as $view) {
            $html = (string) file_get_contents($root . '/' . $view);
            $svg = strpos($html, "rpos_asset('images/favicon.svg')");
            $png = strpos($html, "rpos_asset('images/favicon-32.png')");
            $ico = strpos($html, "rpos_asset('images/favicon.ico')");
            $this->assertNotFalse($svg, $view);
            $this->assertTrue($svg < $png && $png < $ico, $view . ': the SVG, then the PNG, then the .ico');
            $this->assertStringContainsString("<link rel=\"apple-touch-icon\" href=\"<?php echo rpos_asset('images/apple-touch-icon.png'); ?>\">", $html, $view);
        }
        $svg = (string) file_get_contents($root . '/public/images/favicon.svg');
        $this->assertStringContainsString('prefers-color-scheme: dark', $svg, 'a light R on a dark tab bar');
        foreach (['favicon-32.png' => [32, 32], 'apple-touch-icon.png' => [180, 180]] as $file => $size) {
            $this->assertSame($size, array_slice((array) getimagesize($root . '/public/images/' . $file), 0, 2), $file);
        }
        // the .ico: 16 and 32 px
        $ico = (string) file_get_contents($root . '/public/images/favicon.ico');
        $this->assertSame("\0\0\1\0", substr($ico, 0, 4));
        $sizes = [];
        for ($i = 0, $n = unpack('v', substr($ico, 4, 2))[1]; $i < $n; $i++) {
            $sizes[] = ord($ico[6 + $i * 16]) ?: 256;
        }
        sort($sizes);
        $this->assertSame([16, 32], $sizes);
    }
}
