<?php
use PHPUnit\Framework\TestCase;

/*
 * The VAT-exempt list made once and kept for OPcache (#330): the built-in list's index written at release
 * (tools/vat-exempt-index.php, Vat_exempt::BUILT_INDEX) and the admin's list kept checked and indexed under the
 * radiance-pos home's run/cache/vat-exempt, named by its file's SHA-256 and the code. Each gives exactly the hints the
 * slow path gives (the same index, the same matches); a kept file is PHP of var_export() only, so nothing in the data
 * ever runs; written whole (no temp file left); one kept for another file or another code is never read; a folder that
 * can't be written leaves the list made in the request, as before.
 */
require_once __DIR__ . '/../modules/items/Vat_exempt.php';

final class VatExemptCacheTest extends TestCase
{
    private string $dir;

    /** Names from the shops and the tests (#101), devices and combinations among them */
    private const NAMES = [
        'LOSARTAN 50MG TAB', 'AMLODIPINE 10MG TAB', 'METFORMIN 500MG TAB', 'ATORVASTATIN 20MG TAB', 'ROSUVASTATIN 10MG TAB',
        'GLICLAZIDE 30MG', 'INSULIN SYRINGE    1/2 CC', 'BIOGESIC 500MG TAB', 'PARACETAMOL 500MG TAB', 'AMOXICILLIN 500MG CAP',
        'LOSARTAN + HCTZ 100MG/25MG TAB', 'LOSARTAN+HCTZ 50MG/12.5MG TAB', 'FUROSEMIDE 20MG', 'Losartan+Amlodipine 50mg/5mg tab',
        'AMLODIPINE+ATORVASTATIN 5MG/10MG TAB', 'AMLODIPINE+ATORVASTATIN 5MG/80MG TAB', 'ASPIRIN 80MG TAB', 'CLOPIDOGREL 75MG TAB',
        'SODIUM BICARBONATE 650MG', 'MIRAZEP 30MG TAB', 'ZELTRAVIMAB 5MG TAB', 'Insulin Glargine 100 IU/mL pen', 'METOPROLOL 50MG TAB',
    ];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-vatcache-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/run/vat-exempt', 0700, true);
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** The built-in list as the admin's JSON (format 1), version $version, with a medicine only it has, and $extra rows */
    private static function json(int $version, array $extra = []): array
    {
        $list = require dirname(__DIR__) . '/modules/items/data/vat_exempt_drugs.php';
        $groups = [];
        foreach ($list['groups'] as $section => [$disease, $count, $header, $page]) {
            $groups[] = ['section' => $section, 'disease' => $disease, 'count' => $count, 'header' => $header, 'page' => $page];
        }
        $entries = $list['entries'];
        foreach (array_merge([['Zeltravimab', '5 mg', 'Film-Coated Tablet']], $extra) as $row) {
            $groups[1]['count']++;
            $entries[] = ['B', $groups[1]['count'], $row[0], $row[1], $row[2], 30];
        }
        $pairs = static fn (array $a): array => array_map(null, array_keys($a), array_values($a));
        $source = ['rmc' => 'RMC No. 120-2026'] + $list['source'];

        return ['format' => 1, 'version' => $version, 'source' => $source, 'groups' => $groups, 'spellings' => $pairs($list['spellings']),
            'abbreviations' => $pairs($list['abbreviations']), 'entries' => $entries, 'count' => count($entries),
            'rows_sha256' => hash('sha256', implode('', array_map(static fn (array $e): string => implode("\t", [$e[0], $e[1], $e[2], $e[3], $e[4], $e[5] ?? '']) . "\n", $entries)))];
    }

    private function admin_file(array $json): string
    {
        $file = $this->dir . '/run/vat-exempt/current.json';
        file_put_contents($file, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $file;
    }

    /** Every name's match against $list, the slow path (the index made from the list) */
    private static function hints(array $list): array
    {
        $out = [];
        foreach (self::NAMES as $name) {
            $out[$name] = Vat_exempt::match($name, '', $list);
        }

        return $out;
    }

    /**
     * A shop's request in its own PHP (RPOS_TENANT_DIR under $home): list() and match() as Items calls them, each name's
     * hint, and which list it was
     */
    private function request(string $home): array
    {
        $script = $this->dir . '/request.php';
        file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/core/autoload.php', true) . '; require ' . var_export(dirname(__DIR__) . '/modules/items/Vat_exempt.php', true) . ";\n"
            . 'define("RPOS_TENANT_DIR", ' . var_export($home . '/tenants/shop', true) . ");\n"
            . '$out = ["rmc" => Vat_exempt::list()["source"]["rmc"]]; foreach (' . var_export(self::NAMES, true) . ' as $n) { $out["hints"][$n] = Vat_exempt::match($n); } echo json_encode($out);');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $lines, $code);
        $this->assertSame(0, $code, implode("\n", $lines));

        return json_decode(implode("\n", $lines), true);
    }

    public function test_the_built_in_index_written_at_release_is_the_one_a_request_makes(): void
    {
        $file = $this->dir . '/vat_exempt_index.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tools/vat-exempt-index.php') . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $built = include $file;
        $slow = Vat_exempt::index(Vat_exempt::load(null));
        $this->assertSame($slow, $built['index'], 'the same index, so the same hints');
        $this->assertSame(Vat_exempt::INDEX_FORMAT, $built['format']);
        $this->assertSame(filesize(Vat_exempt::DATA), $built['data_bytes']);
        $this->assertSame(hash_file('sha256', Vat_exempt::DATA), $built['data_sha256']);
        $this->assertStringStartsWith("<?php\n// radiance-pos modules/items/Vat_exempt.php (#330)", (string) file_get_contents($file));
        $this->assertSame([], glob($this->dir . '/.*.tmp'), 'written whole: no temp file left');
    }

    public function test_the_admins_list_is_kept_by_its_sha256_and_gives_the_same_hints(): void
    {
        $json = self::json(2);
        $file = $this->admin_file($json);
        $slow = self::hints(Vat_exempt::load($file));
        $this->assertSame('Zeltravimab', $slow['ZELTRAVIMAB 5MG TAB']['entries'][0][2] ?? null, 'the admin\'s list is the one used');

        $first = $this->request($this->dir);
        $kept = glob($this->dir . '/run/cache/vat-exempt/admin-*.php');
        $this->assertCount(1, $kept, 'kept once');
        $this->assertStringStartsWith('admin-' . hash_file('sha256', $file) . '-' . Vat_exempt::INDEX_FORMAT . '-', basename($kept[0]));
        $this->assertSame([], glob($this->dir . '/run/cache/vat-exempt/.*.tmp'), 'written whole: no temp file left');
        $this->assertSame('RMC No. 120-2026', $first['rmc']);
        $this->assertEquals(json_decode(json_encode($slow), true), $first['hints'], 'built and kept: the slow path\'s hints');

        // the next request reads the kept file (not the JSON): made so it would show, the hints are still the same
        touch($kept[0], time() - 60);
        $before = filemtime($kept[0]);
        $second = $this->request($this->dir);
        clearstatcache();
        $this->assertSame($before, filemtime($kept[0]), 'read, not written again');
        $this->assertEquals($first, $second);
        [$list, $index] = Vat_exempt::cached($this->dir . '/run/cache/vat-exempt', hash_file('sha256', $file));
        $this->assertSame(Vat_exempt::load($file), $list);
        $this->assertSame(Vat_exempt::index(Vat_exempt::load($file)), $index);

        // a new list from the admin: a new file of its own, the new hints
        $this->admin_file(self::json(3, [['Quorvaline', '10 mg', 'Tablet']]));
        $third = $this->request($this->dir);
        $this->assertCount(2, glob($this->dir . '/run/cache/vat-exempt/admin-*.php'));
        $this->assertSame('Quorvaline', Vat_exempt::match('QUORVALINE 10MG TAB', '', Vat_exempt::load($this->dir . '/run/vat-exempt/current.json'))['entries'][0][2] ?? null);
        $this->assertEquals($first['hints'], $third['hints'], 'the names asked about match as before');
    }

    public function test_nothing_in_the_data_is_ever_code(): void
    {
        $evil = ["Evil'; touch('" . $this->dir . "/ran'); //", '20 mg', 'Tablet'];
        $json = self::json(2, [$evil, ['<?php echo 1; ?> {$x} ${y} \\\' "' . "\0", '5 mg', 'Tablet']]);
        $file = $this->admin_file($json);
        $this->request($this->dir);
        $this->request($this->dir);
        $this->assertFileDoesNotExist($this->dir . '/ran');
        [$list] = Vat_exempt::cached($this->dir . '/run/cache/vat-exempt', hash_file('sha256', $file));
        $this->assertSame(Vat_exempt::load($file), $list, 'the odd names kept as they are, as text');
        $kept = (string) file_get_contents(glob($this->dir . '/run/cache/vat-exempt/admin-*.php')[0]);
        // values only: one PHP tag (ours; the name's is inside a quoted string), no variable, no call, no name but true,
        // false and NULL
        $kinds = [];
        foreach (token_get_all($kept) as $t) {
            if (is_array($t) && !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_ARRAY, T_DOUBLE_ARROW, T_RETURN], true)) {
                $kinds[] = token_name($t[0]) . ($t[0] === T_STRING ? ':' . $t[1] : '');
            }
        }
        $this->assertSame([], array_values(array_diff(array_unique($kinds), ['T_OPEN_TAG', 'T_STRING:true', 'T_STRING:false', 'T_STRING:NULL'])));
        $this->assertSame(1, count(array_keys($kinds, 'T_OPEN_TAG', true)));
        $this->assertSame(var_export(['format' => Vat_exempt::INDEX_FORMAT, 'sha256' => hash_file('sha256', $file), 'list' => $list, 'index' => Vat_exempt::index($list)], true),
            substr($kept, strpos($kept, 'return ') + 7, -2), 'var_export() and nothing else');
    }

    public function test_a_kept_file_for_another_list_or_code_is_never_read(): void
    {
        $file = $this->admin_file(self::json(2));
        $sha = hash_file('sha256', $file);
        $dir = $this->dir . '/run/cache/vat-exempt';
        mkdir($dir, 0700, true);
        $other = Vat_exempt::load(null);
        $this->assertTrue(Vat_exempt::export($dir . '/' . Vat_exempt::cache_name($sha), ['format' => Vat_exempt::INDEX_FORMAT, 'sha256' => str_repeat('0', 64), 'list' => $other, 'index' => Vat_exempt::index($other)]));
        $this->assertNull(Vat_exempt::cached($dir, $sha), 'another file\'s list under this name: not read');
        $this->assertTrue(Vat_exempt::export($dir . '/' . Vat_exempt::cache_name($sha), ['format' => Vat_exempt::INDEX_FORMAT + 1, 'sha256' => $sha, 'list' => $other, 'index' => Vat_exempt::index($other)]));
        $this->assertNull(Vat_exempt::cached($dir, $sha), 'another format: not read');
        file_put_contents($dir . '/' . Vat_exempt::cache_name($sha), '<?php return [');
        $this->assertStringContainsString('-' . dechex(filesize(dirname(__DIR__) . '/modules/items/Vat_exempt.php')) . '.php', Vat_exempt::cache_name($sha), 'the code is in the name');
        // a broken kept file is not read either: this request checks the JSON again and the hints are the slow path's
        $this->assertSame('RMC No. 120-2026', $this->request($this->dir)['rmc']);
    }

    public function test_a_folder_that_cant_be_written_leaves_the_list_made_in_the_request(): void
    {
        $file = $this->admin_file(self::json(2));
        $blocked = $this->dir . '/run/cache';
        file_put_contents($blocked, 'a file where the folder would be');
        [$list, $index] = Vat_exempt::loaded($file, $blocked . '/vat-exempt');
        $this->assertSame(Vat_exempt::load($file), $list);
        $this->assertSame(Vat_exempt::index($list), $index);
        $this->assertFalse(Vat_exempt::export($blocked . '/vat-exempt/x.php', ['a' => 1]));
        $this->assertSame('RMC No. 120-2026', $this->request($this->dir)['rmc'], 'and a shop\'s request works as before');
        // a list that is not newer than the built-in one: the built-in one, as before
        $this->admin_file(self::json(1));
        unlink($blocked);
        $this->assertSame('RMC No. 87-2026', $this->request($this->dir)['rmc']);
    }
}
