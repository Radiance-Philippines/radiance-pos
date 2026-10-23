<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_export.php: the Export menu's files byte for byte as RadOSPOS's own tableExport.jquery.plugin
 * wrote them for the same report table (tests/fixtures/report_export_tableexport.json: its output in Chrome for
 * tables of awkward cells: & < quotes, tabs, line breaks, figures, formula-like cells, an empty report); the CSV
 * with the BOM radiance-pos adds (DECISIONS.md). And modules/reports/Report_snapshot.php: a report kept for its page.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/reports/Report_export.php';
require_once __DIR__ . '/../modules/reports/Report_snapshot.php';

final class ReportsExportTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/report_export_tableexport.json'), true)['cases'];
    }

    private static function file(string $type, array $case): string
    {
        $out = fopen('php://memory', 'w+');
        Report_export::write($out, $type, $case['titles'], $case['rows'], 'Table', $case['message']);
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** @return array<string, array{string, string}> */
    public static function files(): array
    {
        $all = [];
        foreach (self::fixture() as $name => $case) {
            foreach (['json', 'xml', 'csv', 'txt', 'sql', 'excel'] as $type) {
                $all[$name . ' ' . $type] = [$name, $type];
            }
        }

        return $all;
    }

    #[DataProvider('files')]
    public function test_the_file_is_tableexports_own(string $name, string $type): void
    {
        $case = self::fixture()[$name];
        $expected = $case['files'][$type]['text'];
        if ($type === 'csv') {
            $expected = "\xEF\xBB\xBF" . $expected;
        }
        $this->assertSame($expected, self::file($type, $case));
    }

    public function test_the_shapes_in_plain_words(): void
    {
        $case = ['titles' => ['Date', 'Total', 'Sold To'], 'rows' => [['03/29/2025', '-₱3.00', 'O\'Neil & "Sons" <b>'], ['-6', '1,234', "5\"\t"]], 'message' => null];
        $this->assertSame("\xEF\xBB\xBF" . "Date,Total,\"Sold To\"\n03/29/2025,'-₱3.00,\"O'Neil & \"\"Sons\"\" <b>\"\n'-6,\"1,234\",5\"\"\n", self::file('csv', $case),
            'quoted only for a comma, a space or a line break; = + - @ guarded, a negative figure too; each line trimmed');
        $this->assertStringContainsString('<column-3>O\'Neil & "Sons" <b></column-3>', self::file('xml', $case), 'nothing escaped, as RadOSPOS');
        $this->assertStringContainsString('<td>\'-₱3.00</td><td>O\'Neil & "Sons" <b></td>', self::file('excel', $case));
        $this->assertStringContainsString('{"Date":-6,"Total":1234,"Sold To":"5\""}', self::file('json', $case));
        $empty = ['titles' => ['Date', 'Total'], 'rows' => [], 'message' => 'No Items to display.'];
        $this->assertSame("\xEF\xBB\xBF" . "Date,Total\n\"No Items to display.\",\n", self::file('csv', $empty), 'bootstrap-table\'s message row');
        $this->assertStringContainsString('<tbody><tr><td colspan="2">No Items to display.</td></tr></tbody>', self::file('excel', $empty));
        $this->assertSame("Date,Total\n", substr(self::file('csv', ['message' => null] + $empty), 3), 'a detailed report: no message row');
    }

    public function testJson(): void
    {
        $this->assertSame(12.5, Report_export::json_value('12.50'));
        $this->assertSame(12, Report_export::json_value('12.0000'));
        $this->assertSame(-6, Report_export::json_value('-6'));
        $this->assertSame('98.36%', Report_export::json_value('98.36%'));
        $this->assertSame(1234, Report_export::json_value('1,234'), 'thousands commas go (parseNumber)');
        $this->assertSame('', Report_export::json_value(''));
        $this->assertSame(0, Report_export::json_value('  '), 'a cell of only spaces reads as 0');
        $this->assertSame(26, Report_export::json_value('0x1A'), 'jQuery 2.1.4 isNumeric and Number()');
        $this->assertSame('₱635.00', Report_export::json_value('₱635.00'));
        $this->assertSame('Infinity', Report_export::json_value('Infinity'));
        $this->assertSame('123456789012345680000', Report_export::js_number(123456789012345678901.0));
        $this->assertSame('9007199254740992', Report_export::js_number(9007199254740993.0));
        $this->assertSame('0.000001', Report_export::js_number(0.000001));
        $this->assertSame('1e-7', Report_export::js_number(0.0000001));
        $this->assertSame('1e+21', Report_export::js_number(1e21));
        $this->assertSame('-1234.5', Report_export::js_number(-1234.5));
        $this->assertSame('0', Report_export::js_number(-0.0));
    }

    public function test_the_files_names_and_types(): void
    {
        $this->assertSame('tableExport', Report_export::FILE_NAME, 'RadOSPOS\'s report tables give tableExport no fileName');
        $this->assertSame(['application/vnd.ms-excel; charset=utf-8', 'tableExport.xls'], Report_export::headers('excel', Report_export::FILE_NAME));
        $this->assertSame(['text/csv; charset=utf-8', 'tableExport.csv'], Report_export::headers('csv', Report_export::FILE_NAME));
        $this->assertSame('x.csv', Report_export::headers('csv', '../x')[1]);
        foreach (self::fixture() as $case) {
            foreach ($case['files'] as $type => $file) {
                $this->assertSame(Report_export::headers($type, Report_export::FILE_NAME)[1], $file['name'], $type);
            }
        }
    }


    public function testUnknownType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $out = fopen('php://memory', 'w+');
        Report_export::write($out, 'pdf', [], []);
    }

    public function testSnapshotKeepsTheAnswerForItsOwner(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-snapshot-test-' . bin2hex(random_bytes(4));
        $store = new Report_snapshot($dir);
        $answer = ['columns' => [['key' => 'id']], 'rows' => [['id' => 7], ['id' => 9]], 'summary' => ['total' => 5],
            'details' => ['7' => [['name' => 'A']], '9' => [['name' => 'B'], ['name' => 'C']]], 'rewards' => ['9' => [['used' => '1', 'earned' => '2']]]];
        [$token, $kept] = $store->save($answer, ['person' => 3, 'report' => 'detailed_sales']);
        $this->assertTrue(Report_snapshot::valid_token($token));
        $this->assertArrayNotHasKey('details', $kept, 'the lines live in their own file');
        $this->assertSame(3, $kept['_meta']['person']);
        $loaded = $store->load($token, 3);
        $this->assertSame($answer['rows'], $loaded['rows']);
        $this->assertNull($store->load($token, 4), 'someone else\'s');
        $this->assertNull($store->load('../../etc/passwd', 3));
        $this->assertNull($store->load(str_repeat('0', 32), 3));
        $details = $store->details($token, $loaded, ['9', '7', '12']);
        $this->assertSame([[['name' => 'B'], ['name' => 'C']], [['used' => '1', 'earned' => '2']]], $details['9']);
        $this->assertSame([[['name' => 'A']], null], $details['7']);
        $this->assertArrayNotHasKey('12', $details);
        $this->assertSame('600', substr(sprintf('%o', fileperms($dir . '/p3-' . $token . '.rows')), -3));
        $store->prune(time() + Report_snapshot::LIFETIME + 10);
        $this->assertNull($store->load($token, 3), 'old snapshots go');
        // a person keeps their newest few; someone else's stay
        [$other] = $store->save($answer, ['person' => 4]);
        $tokens = [];
        for ($i = 0; $i < Report_snapshot::KEEP + 2; $i++) {
            [$tokens[]] = $store->save($answer, ['person' => 3]);
            touch($dir . '/p3-' . end($tokens) . '.rows', time() - 100 + $i);
        }
        $this->assertCount(Report_snapshot::KEEP, glob($dir . '/p3-*.rows'));
        $this->assertCount(Report_snapshot::KEEP, glob($dir . '/p3-*.details'), 'with their lines');
        $this->assertNotNull($store->load(end($tokens), 3), 'the newest stays');
        $this->assertNull($store->load($tokens[0], 3), 'the oldest went');
        $this->assertNotNull($store->load($other, 4));
        foreach (glob($dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($dir);
    }
}
