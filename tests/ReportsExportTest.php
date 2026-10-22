<?php
use PHPUnit\Framework\TestCase;

/*
 * modules/reports/Report_export.php: the Export menu's files in tableExport.jquery.plugin's shapes (checked byte for
 * byte against RadOSPOS's own downloads of the same report: TXT, XML, SQL identical; CSV with a BOM; JSON's numbers).
 * And modules/reports/Report_snapshot.php: a report kept for its page.
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/table/Table_list.php';
require_once __DIR__ . '/../modules/reports/Report_export.php';
require_once __DIR__ . '/../modules/reports/Report_snapshot.php';

final class ReportsExportTest extends TestCase
{
    private const TITLES = ['Date', 'Transactions', 'Total', 'Sold To'];
    private const ROWS = [['03/31/2025', '8', '₱1,635.00', ''], ['03/29/2025', '1,234', '-₱3.00', 'O\'Neil & "Sons" <b>']];

    private static function file(string $type): string
    {
        $out = fopen('php://memory', 'w+');
        Report_export::write($out, $type, self::TITLES, self::ROWS);
        rewind($out);

        return (string) stream_get_contents($out);
    }

    public function testCsvAndTxt(): void
    {
        $csv = self::file('csv');
        $this->assertSame("\xEF\xBB\xBF" . "Date,Transactions,Total,\"Sold To\"\n03/31/2025,8,\"₱1,635.00\",\n03/29/2025,\"1,234\",'-₱3.00,\"O'Neil & \"\"Sons\"\" <b>\"\n", $csv,
            'quoted where needed; a cell starting with - that is not a number is guarded');
        $this->assertSame(substr($csv, 3), self::file('txt'), 'TXT: the same lines without the BOM');
    }

    public function testJson(): void
    {
        $json = json_decode(self::file('json'), true);
        $this->assertSame([self::TITLES], $json['header']);
        $this->assertSame(['Date' => '03/31/2025', 'Transactions' => 8, 'Total' => '₱1,635.00', 'Sold To' => ''], $json['data'][0]);
        $this->assertSame(1234, $json['data'][1]['Transactions'], 'a figure with thousands commas is a number, as tableExport\'s parseNumber');
        $this->assertSame(12.5, Report_export::json_value('12.50'));
        $this->assertSame(12, Report_export::json_value('12.0000'));
        $this->assertSame(-6, Report_export::json_value('-6'));
        $this->assertSame('98.36%', Report_export::json_value('98.36%'));
    }

    public function testXmlSqlExcel(): void
    {
        $this->assertSame('<?xml version="1.0" encoding="utf-8"?><tabledata><fields><field>Date</field><field>Transactions</field><field>Total</field><field>Sold To</field></fields><data>'
            . '<row id="1"><column-1>03/31/2025</column-1><column-2>8</column-2><column-3>₱1,635.00</column-3><column-4></column-4></row>'
            . '<row id="2"><column-1>03/29/2025</column-1><column-2>1,234</column-2><column-3>-₱3.00</column-3><column-4>O&apos;Neil &amp; &quot;Sons&quot; &lt;b&gt;</column-4></row></data></tabledata>', self::file('xml'));
        $this->assertSame("INSERT INTO `Table` (`Date`,`Transactions`,`Total`,`Sold To`) VALUES ('03/31/2025','8','₱1,635.00',''),('03/29/2025','1,234','-₱3.00','O''Neil & \"Sons\" <b>');", self::file('sql'));
        $xls = self::file('excel');
        $this->assertStringStartsWith('<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel"', $xls);
        $this->assertStringContainsString('<x:Name>Table</x:Name>', $xls);
        $this->assertStringContainsString('<thead><tr><th>Date</th><th>Transactions</th><th>Total</th><th>Sold To</th></tr></thead>', $xls);
        $this->assertStringContainsString('<td>O&#039;Neil &amp; &quot;Sons&quot; &lt;b&gt;</td>', $xls);
        $this->assertSame(['application/vnd.ms-excel; charset=utf-8', 'summary_sales.xls'], Report_export::headers('excel', 'summary_sales'));
        $this->assertSame('text/csv; charset=utf-8', Report_export::headers('csv', '../x')[0]);
        $this->assertSame('x.csv', Report_export::headers('csv', '../x')[1]);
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
