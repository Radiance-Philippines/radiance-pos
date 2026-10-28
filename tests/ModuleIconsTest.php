<?php
use PHPUnit\Framework\TestCase;

/*
 * core/ModuleIcons and public/css/rpos-module-icons.css (#115, owner 2026-10-25: "palitan na ang mga icon. squircle.
 * react icons."): every module a menu can show has its own Lucide icon and its own colour, in light and in dark mode;
 * every place that shows a module's icon draws the same tile; the stylesheet stays within Chrome 99.
 */
final class ModuleIconsTest extends TestCase
{
    private const CSS = __DIR__ . '/../public/css/rpos-module-icons.css';

    /** A new shop's modules, permissions and grants exactly as deploy/new-shop-seed.sql writes them (OSPOS's install) */
    private static function seeded_shop(): array
    {
        $file = sys_get_temp_dir() . '/rpos-module-icons-' . bin2hex(random_bytes(4)) . '.sqlite';
        $db = Db::connect('module_icons', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $db->pdo()->exec((string) preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql')));
        // the seed is in table order; written here parents first (the grants' keys)
        $inserts = array_fill_keys(['modules', 'people', 'employees', 'stock_locations', 'permissions', 'grants'], []);
        foreach (file(__DIR__ . '/../deploy/new-shop-seed.sql', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^INSERT INTO "(modules|permissions|grants|people|employees|stock_locations)" /', $line, $m)) {
                $inserts[$m[1]][] = 'INSERT INTO "ospos_' . $m[1] . '" ' . substr($line, strlen('INSERT INTO "' . $m[1] . '" '));
            }
        }
        $rows = 0;
        foreach ($inserts as $lines) {
            foreach ($lines as $sql) {
                $db->pdo()->exec($sql);
                $rows++;
            }
        }
        self::assertGreaterThan(100, $rows, 'the seed\'s rows were read');

        return [$db, $file];
    }

    /** modules/guard Guard::RETIRED, read from its file (the guard needs the framework to load) */
    private static function retired(): array
    {
        preg_match("/public const RETIRED = \\[([^\\]]*)\\];/", (string) file_get_contents(__DIR__ . '/../modules/guard/Guard.php'), $m);
        self::assertNotEmpty($m, 'Guard::RETIRED');
        preg_match_all("/'([a-z_]+)'/", $m[1], $ids);

        return $ids[1];
    }

    /** module => [light [a, b], dark [a, b]] from the stylesheet */
    private static function colours(): array
    {
        $css = (string) file_get_contents(self::CSS);
        $found = [];
        preg_match_all('/#ospos(\[data-mode=dark\])? \.rpos-module-tile-([a-z_]+) \{ --mt-a: (#[0-9a-f]{6}); --mt-b: (#[0-9a-f]{6});/', $css, $m, PREG_SET_ORDER);
        foreach ($m as [, $dark, $id, $a, $b]) {
            $found[$id][$dark === '' ? 'light' : 'dark'] = [$a, $b];
        }

        return $found;
    }

    public function test_every_module_on_a_new_shops_menus_has_its_own_icon(): void
    {
        [$db, $file] = self::seeded_shop();
        try {
            $all = array_column($db->select('SELECT module_id FROM {modules}'), 'module_id');
            $this->assertCount(19, $all, 'OSPOS\'s 19 modules');
            $shown = [];
            foreach (array_column($db->select('SELECT person_id FROM {employees}'), 'person_id') as $person) {
                foreach (['home', 'office'] as $group) {
                    $menu = array_column(Radiance\Grants::menu_with_home($db, (int) $person, $group), 'module_id');
                    $this->assertNotEmpty($menu, "person $person, $group menu");
                    $shown = array_merge($shown, $menu);
                }
            }
            // super's and the admin's menus between them hold all 19 (the layout then drops the retired ones), but item
            // attributes, hidden unless Radiance support turns them on (#155): the icon is there for when it does
            $shown = array_values(array_unique(array_merge($shown, ['attributes'])));
            sort($shown);
            sort($all);
            $this->assertSame($all, $shown);
            foreach (array_merge($all, ['activity_log']) as $id) {
                $this->assertArrayHasKey($id, Radiance\ModuleIcons::ICONS, "$id has an icon");
                $tile = Radiance\ModuleIcons::tile($id);
                $this->assertStringContainsString('class="rpos-module-tile rpos-module-tile-' . $id . '"', $tile, $id);
                $this->assertStringNotContainsString('rpos-module-tile-other', $tile, $id);
            }
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }
    }

    public function test_each_icon_is_a_lucide_line_drawing(): void
    {
        $names = [];
        foreach (Radiance\ModuleIcons::ICONS + ['(other)' => Radiance\ModuleIcons::OTHER] as $id => [$name, $elements]) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name, "$id: a Lucide icon name");
            $svg = simplexml_load_string('<svg xmlns="http://www.w3.org/2000/svg">' . $elements . '</svg>');
            $this->assertNotFalse($svg, "$id: well-formed SVG");
            $this->assertGreaterThan(0, count($svg->children()), $id);
            foreach ($svg->children() as $element) {
                $this->assertContains($element->getName(), ['path', 'circle', 'rect', 'line', 'ellipse', 'polyline', 'polygon'], "$id: drawing elements only");
                foreach ($element->attributes() as $attribute => $value) {
                    $this->assertContains($attribute, ['d', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'width', 'height', 'x1', 'x2', 'y1', 'y2', 'points', 'fill'], "$id: $attribute");
                }
            }
            $names[] = $name;
        }
        // one icon per module
        $this->assertSame(count($names), count(array_unique($names)), 'no two modules share an icon');
    }

    public function test_each_module_has_its_own_colour_in_light_and_dark(): void
    {
        $colours = self::colours();
        foreach (array_merge(array_keys(Radiance\ModuleIcons::ICONS), ['other']) as $id) {
            $this->assertArrayHasKey('light', $colours[$id] ?? [], "$id: a light colour");
            $this->assertArrayHasKey('dark', $colours[$id] ?? [], "$id: a dark colour");
        }
        $this->assertSame([], array_diff(array_keys($colours), array_merge(array_keys(Radiance\ModuleIcons::ICONS), ['other'])), 'no colour for a module without an icon');
        // the modules a shop's menus can show (all but the retired ones; OSPOS's migrate is on no shop's menu): each its own
        $seen = [];
        foreach (array_diff(array_keys(Radiance\ModuleIcons::ICONS), self::retired(), ['migrate']) as $id) {
            foreach (['light', 'dark'] as $mode) {
                $key = $mode . ' ' . implode(' ', $colours[$id][$mode]);
                $this->assertArrayNotHasKey($key, $seen, "$id shares its $mode colour with " . ($seen[$key] ?? ''));
                $seen[$key] = $id;
            }
        }
    }

    public function test_the_tile_names_itself_only_when_asked(): void
    {
        $decor = Radiance\ModuleIcons::tile('sales', '', 'radiance-module-icon');
        $this->assertStringStartsWith('<span class="rpos-module-tile rpos-module-tile-sales radiance-module-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">', $decor);
        $this->assertStringEndsWith('</svg></span>', $decor);
        $this->assertStringContainsString(Radiance\ModuleIcons::ICONS['sales'][1], $decor);
        // the picture of a link with no other text: role="img" and the name, escaped
        $named = Radiance\ModuleIcons::tile('items', 'Mga "item" <b>');
        $this->assertStringContainsString(' role="img" aria-label="Mga &quot;item&quot; &lt;b&gt;">', $named);
        $this->assertStringNotContainsString('<span class="rpos-module-tile rpos-module-tile-items" aria-hidden', $named);
        // a module radiance-pos does not know (another OSPOS row), or an odd id: the stone grid, never broken markup
        foreach (['timeclocks', 'Sales"><script>', ''] as $odd) {
            $tile = Radiance\ModuleIcons::tile($odd);
            $this->assertStringStartsWith('<span class="rpos-module-tile rpos-module-tile-other" aria-hidden="true">', $tile, $odd);
            $this->assertStringContainsString(Radiance\ModuleIcons::OTHER[1], $tile);
        }
        $this->assertStringStartsWith('<span class="rpos-module-tile rpos-module-tile-home"', Radiance\ModuleIcons::tile('HOME'));
        // the helper the views call
        $this->assertSame(Radiance\ModuleIcons::tile('reports', 'Reports', 'x'), rpos_module_icon('reports', 'Reports', 'x'));
    }

    public function test_every_place_that_shows_a_module_draws_its_tile(): void
    {
        $root = __DIR__ . '/..';
        $places = [
            'modules/templates/views/radiance.php' => "rpos_module_icon(\$module['module_id'], '', 'radiance-module-icon')",
            'modules/home/views/home.php' => "rpos_module_icon(\$id, \\Radiance\\Lang::line('module_' . \$id))",
            'modules/office/views/office.php' => "rpos_module_icon(\$id, \\Radiance\\Lang::line('module_' . \$id))",
        ];
        foreach ($places as $view => $call) {
            $this->assertStringContainsString($call, (string) file_get_contents($root . '/' . $view), $view);
        }
        $this->assertStringContainsString("rpos_module_icon('activity_log', \\Radiance\\Lang::line('rpos_activity_title'))", (string) file_get_contents($root . '/modules/office/views/office.php'));
        // no view, script or stylesheet still asks for the old pictures
        $files = array_merge(glob($root . '/modules/*/views/*.php') ?: [], glob($root . '/modules/*/*.php') ?: [], glob($root . '/core/*.php') ?: [], glob($root . '/public/js/*.js') ?: [], glob($root . '/public/css/*.css') ?: []);
        $this->assertGreaterThan(50, count($files));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('images/menubar', (string) file_get_contents($file), basename($file));
        }
        // the layout loads the tiles' stylesheet before dark mode's (which comes last)
        $layout = (string) file_get_contents($root . '/modules/templates/views/radiance.php');
        $this->assertNotFalse(strpos($layout, "rpos_asset('css/rpos-module-icons.css')"));
        $this->assertLessThan(strpos($layout, "rpos_asset('css/rpos-dark.css')"), strpos($layout, "rpos_asset('css/rpos-module-icons.css')"));
    }

    public function test_the_stylesheet_stays_within_chrome_99_and_lucide_is_credited(): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::CSS));
        foreach ([':has(', 'color-mix(', 'oklch(', 'oklab(', '@container', 'container-type', 'lab(', 'lch('] as $newer) {
            $this->assertStringNotContainsString($newer, $css, $newer);
        }
        // Chrome 99 knows only the prefixed mask
        $this->assertSame(substr_count($css, "\n    mask:"), substr_count($css, "\n    -webkit-mask:"));
        $this->assertGreaterThan(0, substr_count($css, '-webkit-mask:'));
        // colours in hex only
        $this->assertSame(0, preg_match('/(?<![a-z-])(rgb|hsl)a?\((?!0, 0, 0|255, 255, 255)/', $css), 'hex colours (black and white shadows aside)');
        $license = (string) file_get_contents(__DIR__ . '/../public/license/lucide.license');
        $this->assertStringStartsWith('ISC License', $license);
        $this->assertStringContainsString('Lucide Icons and Contributors', $license);
        $this->assertStringStartsWith('Lucide 1.59.0', (string) file_get_contents(__DIR__ . '/../public/license/lucide.version'));
    }
}
