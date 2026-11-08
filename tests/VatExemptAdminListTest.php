<?php
use PHPUnit\Framework\TestCase;

/*
 * The VAT-exempt list from the admin (#101; owner, 2026-11-08: "single database", "1 + auto sync from BIR"):
 * admin.radianceph.com writes run/vat-exempt/current.json (format 1, radianceph docs/vat-exempt-api.md) and
 * Vat_exempt::list() uses it when its version is above the built-in list's (1) and it passes the apps' core's checks:
 * format 1, the count, rows_sha256 over "section TAB no TAB generic TAB strength TAB form TAB page LF", each group
 * numbered 1..N to its count, every row's section a group's. Anything else leaves the built-in list.
 */
require_once __DIR__ . '/../modules/items/Vat_exempt.php';

final class VatExemptAdminListTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-vatx-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($this->dir);
    }

    /** The built-in list as the admin's JSON would carry it */
    private static function json(int $version, ?callable $change = null): array
    {
        $list = require dirname(__DIR__) . '/modules/items/data/vat_exempt_drugs.php';
        $groups = [];
        foreach ($list['groups'] as $section => [$disease, $count, $header, $page]) {
            $groups[] = ['section' => $section, 'disease' => $disease, 'count' => $count, 'header' => $header, 'page' => $page];
        }
        $pairs = static fn (array $a): array => array_map(null, array_keys($a), array_values($a));
        $json = ['format' => 1, 'version' => $version, 'rmc' => $list['source']['rmc'], 'rmc_key' => '87-2026', 'issued' => $list['source']['issued'],
            'published_at' => '2026-11-08T10:00:00Z', 'current' => true, 'source' => $list['source'], 'groups' => $groups,
            'spellings' => $pairs($list['spellings']), 'abbreviations' => $pairs($list['abbreviations']), 'entries' => $list['entries']];
        if ($change !== null) {
            $json = $change($json);
        }
        $json['count'] ??= count($json['entries']);
        $json['rows_sha256'] ??= hash('sha256', implode('', array_map(static fn (array $e): string => implode("\t", [$e[0], $e[1], $e[2], $e[3], $e[4], $e[5] ?? '']) . "\n", $json['entries'])));

        return $json;
    }

    private function file(array $json): string
    {
        $file = $this->dir . '/current.json';
        file_put_contents($file, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $file;
    }

    public function test_the_built_in_list_is_version_1_with_the_documented_rows_hash(): void
    {
        // the admin's doc: "the list built into the app is RMC No. 87-2026, version 1, rows_sha256 7f0c188b...10fa"
        $this->assertSame('7f0c188b18b372d0875402dd2475c633dc0b6c1634f736683e9a4cdec3cd10fa', self::json(1)['rows_sha256'], 'the row lines are worked out as the admin and the apps do');
        $built_in = Vat_exempt::load(null);
        $this->assertSame(1, $built_in['version']);
        $this->assertSame('RMC No. 87-2026', $built_in['source']['rmc']);
    }

    public function test_a_newer_sound_list_is_used_as_the_built_in_one_reads(): void
    {
        $checked = Vat_exempt::checked(self::json(2));
        $built_in = Vat_exempt::load(null);
        $this->assertNotNull($checked);
        foreach (['groups', 'entries', 'spellings', 'abbreviations', 'source'] as $part) {
            $this->assertSame($built_in[$part], $checked[$part], $part);
        }
        $this->assertSame(2, Vat_exempt::load($this->file(self::json(2)))['version']);
        $this->assertSame(1, Vat_exempt::load($this->file(self::json(1)))['version'], 'not newer: the built-in one');

        // a medicine only the new circular has is found
        $new = self::json(3, static function (array $j): array {
            $j['groups'][1]['count']++;
            $j['entries'][] = ['B', $j['groups'][1]['count'], 'Zeltravimab', '5 mg', 'Film-Coated Tablet', 30];
            $j['rmc'] = 'RMC No. 120-2026';
            $j['source']['rmc'] = 'RMC No. 120-2026';

            return $j;
        });
        $list = Vat_exempt::load($this->file($new));
        $this->assertSame('RMC No. 120-2026', $list['source']['rmc']);
        $this->assertNull(Vat_exempt::match('ZELTRAVIMAB', '', Vat_exempt::load(null)), 'not on the built-in list');
        $this->assertSame('Zeltravimab', Vat_exempt::match('ZELTRAVIMAB', '', $list)['entries'][0][2] ?? null, 'a made-up medicine only the new list has');
    }

    public function test_a_list_that_fails_a_check_leaves_the_built_in_one(): void
    {
        $bad = [
            'format 2' => self::json(2, static fn (array $j): array => ['format' => 2] + $j),
            'rows changed after hashing' => self::json(2, static function (array $j): array {
                $j['rows_sha256'] = self::json(2)['rows_sha256'];
                $j['entries'][0][2] = 'Abemaciclib X';

                return $j;
            }),
            'a gap in the numbering' => self::json(2, static function (array $j): array {
                $j['entries'][5][1] = 99;

                return $j;
            }),
            'a group short of its count' => self::json(2, static function (array $j): array {
                $j['groups'][0]['count']++;

                return $j;
            }),
            'a row in no group' => self::json(2, static function (array $j): array {
                $j['entries'][] = ['Z', 1, 'Something', '', 'Tablet', 1];

                return $j;
            }),
            'the count wrong' => self::json(2, static fn (array $j): array => ['count' => 1] + $j),
            'a row of five' => self::json(2, static function (array $j): array {
                $j['entries'][0] = array_slice($j['entries'][0], 0, 5);

                return $j;
            }),
        ];
        foreach ($bad as $why => $json) {
            $this->assertNull(Vat_exempt::checked($json), $why);
            $this->assertSame(1, Vat_exempt::load($this->file($json))['version'], $why . ': the built-in list');
        }
        file_put_contents($this->dir . '/current.json', '{"format": 1, "version": 9');
        $this->assertSame(1, Vat_exempt::load($this->dir . '/current.json')['version'], 'half a file');
        $this->assertSame(1, Vat_exempt::load($this->dir . '/none.json')['version'], 'no file');
    }
}
