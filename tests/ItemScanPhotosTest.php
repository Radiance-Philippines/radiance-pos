<?php
use PHPUnit\Framework\TestCase;

/*
 * An item's photos for the scan by photo (#337, step A #338; migrations/0051, modules/items/Item_scan_photos.php,
 * views/scan_photos.php), on a real SQLite test shop file:
 * - a photo is written again: a JPEG, upright as its EXIF said, at most 640 px, no metadata left (a phone's GPS stays
 *   out), on white where it was transparent; its row says the side, the size, who and when;
 * - a named side holds one photo (taking it again replaces it, the old row removed); "Other side" holds four;
 * - refused, nothing kept: a side that isn't one, a file that isn't a photo, one too large, an upload that failed, an
 *   item that is archived or not there;
 * - removing keeps the row (deleted 1) and its file; a stored name that leaves the folder is never served;
 * - the table is the server's alone (core/Sync/Tables SKIP and COPY_EMPTY);
 * - the section: the demo shop is read-only (no form); a slot per side with "Take photo" (the back camera), "Retake"
 *   and "Remove" once filled, each with its leading icon; "Other side" one empty slot after its photos; the states the
 *   script fills (offline, error, saving, slow) and the toast's words for a failure (data-rpos-failed) are there.
 */
require_once __DIR__ . '/ItemsStoreTest.php';
require_once __DIR__ . '/../modules/items/Item_scan_photos.php';

final class ItemScanPhotosTest extends TestCase
{
    private Db $db;
    private string $file;
    private string $dir;
    private string $in;
    private Item_scan_photos $photos;
    private int $item;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('needs GD');
        }
        [$this->db, $this->file] = rpos_items_test_shop('scanph-' . bin2hex(random_bytes(3)));
        $this->dir = sys_get_temp_dir() . '/rpos-scanph-' . bin2hex(random_bytes(4));
        $this->in = $this->dir . '-in';
        mkdir($this->in, 0700, true);
        $this->item = $this->db->insert('items', ['name' => 'BIOGESIC 500MG TAB', 'category' => 'MEDICINE', 'item_number' => null, 'description' => '', 'cost_price' => 300, 'unit_price' => 500,
            'reorder_level' => 0, 'receiving_quantity' => 1000, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
        $this->photos = new Item_scan_photos($this->db, $this->dir, 1);
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir, $this->in] as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
            }
            rmdir($root);
        }
        @unlink($this->file);
    }

    /** A JPEG $w x $h, with an EXIF block (Orientation $orientation, and a GPS-looking marker) when $orientation > 0 */
    private static function jpeg(int $w, int $h, int $orientation = 0): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 30, 90, 200));
        imagefilledrectangle($im, 0, 0, (int) ($w / 4), (int) ($h / 4), imagecolorallocate($im, 240, 200, 20));
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();
        if ($orientation === 0) {
            return $jpeg;
        }
        // big-endian TIFF: one IFD entry, 0x0112 Orientation, SHORT, 1, the value; then a marker that must not survive
        $tiff = "MM\x00\x2a\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00" . "\x00\x00\x00\x00" . 'GPS-SECRET-14.0N';
        $app1 = "Exif\x00\x00" . $tiff;

        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    private function upload(string $bytes): string
    {
        $path = $this->in . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);

        return $path;
    }

    private function add(string $kind, string $bytes, int $error = UPLOAD_ERR_OK, ?int $item = null): array|string
    {
        return $this->photos->add($item ?? $this->item, $kind, $this->upload($bytes), $error, '2026-11-12 10:00:00');
    }

    public function test_a_photo_is_written_again_upright_small_and_without_metadata(): void
    {
        $this->assertTrue(Item_scan_photos::ready($this->db), 'migration 0051 on the test shop');
        $kept = $this->add('box_front', self::jpeg(1600, 800, function_exists('exif_read_data') ? 6 : 0));
        $this->assertIsArray($kept);
        $this->assertSame(['box_front', 'form', 1, '2026-11-12 10:00:00', 0, ''], [$kept['kind'], $kept['source'], $kept['created_by'], $kept['created_at'], $kept['deleted'], $kept['model']]);
        $this->assertMatchesRegularExpression('#^2026/11/[0-9a-f]{32}\.jpg$#', $kept['file'], 'under the month, a name nobody can guess');
        $path = $this->photos->path($kept);
        $this->assertNotNull($path);
        $info = getimagesize($path);
        $this->assertSame('image/jpeg', $info['mime']);
        if (function_exists('exif_read_data')) {
            $this->assertSame([320, 640], [$info[0], $info[1]], 'turned upright (EXIF 6), then 640 px on its long side');
        } else {
            $this->assertSame([640, 320], [$info[0], $info[1]]);
        }
        $this->assertSame([$info[0], $info[1]], [$kept['width'], $kept['height']]);
        $bytes = (string) file_get_contents($path);
        $this->assertStringNotContainsString('Exif', $bytes, 'no metadata kept');
        $this->assertStringNotContainsString('GPS-SECRET', $bytes);
        $row = $this->db->row('SELECT * FROM {rpos_item_scan_photos} WHERE photo_id = :id', ['id' => $kept['photo_id']]);
        $this->assertSame([$this->item, 'box_front', null], [(int) $row['item_id'], $row['kind'], $row['vector']], 'no vector until the scan makes one');

        // a small one stays its size; a transparent PNG comes out on white
        $small = $this->add('box_back', self::jpeg(300, 200));
        $this->assertSame([300, 200], [$small['width'], $small['height']]);
        $png = imagecreatetruecolor(100, 100);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        ob_start();
        imagepng($png);
        $kept = $this->add('open', (string) ob_get_clean());
        $this->assertIsArray($kept);
        $out = imagecreatefromjpeg((string) $this->photos->path($kept));
        $rgb = imagecolorat($out, 50, 50);
        $this->assertGreaterThan(240, ($rgb >> 16) & 0xFF, 'white where it was transparent');
    }

    public function test_a_named_side_holds_one_photo_and_other_side_holds_four(): void
    {
        $first = $this->add('banig_front', self::jpeg(400, 300));
        $again = $this->add('banig_front', self::jpeg(400, 300));
        $this->assertNotSame($first['photo_id'], $again['photo_id']);
        $kept = $this->photos->photos($this->item);
        $this->assertSame([$again['photo_id']], array_map(static fn (array $p): int => (int) $p['photo_id'], $kept), 'the retake replaced it');
        $this->assertNull($this->photos->photo((int) $first['photo_id']));
        $this->assertSame(1, (int) $this->db->value('SELECT deleted FROM {rpos_item_scan_photos} WHERE photo_id = :id', ['id' => $first['photo_id']]), 'the old row kept, removed');
        $this->assertFileExists($this->dir . '/' . $first['file'], 'and its file kept');

        for ($i = 0; $i < Item_scan_photos::OTHER_MAX; $i++) {
            $this->assertIsArray($this->add('other', self::jpeg(200, 200)));
        }
        $this->assertSame('rpos_items_scan_other_full', $this->add('other', self::jpeg(200, 200)));
        $this->add('box_front', self::jpeg(200, 200));
        $order = array_column($this->photos->photos($this->item), 'kind');
        $this->assertSame(['box_front', 'banig_front', 'other', 'other', 'other', 'other'], $order, 'the sides in the form\'s order');
    }

    public function test_what_is_refused_keeps_nothing(): void
    {
        $this->assertSame('rpos_items_scan_bad_kind', $this->add('loose_tablet', self::jpeg(200, 200)), 'loose tablets are left out for now');
        $this->assertSame('rpos_items_scan_type', $this->add('box_front', "not a photo\n"));
        $this->assertSame('rpos_items_scan_type', $this->add('box_front', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'));
        $this->assertSame('rpos_items_scan_too_big', $this->add('box_front', '', UPLOAD_ERR_INI_SIZE));
        $this->assertSame('rpos_items_scan_failed', $this->add('box_front', self::jpeg(200, 200), UPLOAD_ERR_PARTIAL));
        $this->assertSame('rpos_items_scan_failed', $this->add('box_front', ''));
        $big = $this->upload(self::jpeg(200, 200));
        $fh = fopen($big, 'ab');
        ftruncate($fh, Item_scan_photos::MAX_BYTES + 1);
        fclose($fh);
        $this->assertSame('rpos_items_scan_too_big', $this->photos->add($this->item, 'box_front', $big, UPLOAD_ERR_OK, '2026-11-12 10:00:00'));
        $this->assertSame('items_cannot_find_item', $this->add('box_front', self::jpeg(200, 200), UPLOAD_ERR_OK, 9999));
        $this->db->exec('UPDATE {items} SET deleted = 1 WHERE item_id = :id', ['id' => $this->item]);
        $this->assertSame('items_cannot_find_item', $this->add('box_front', self::jpeg(200, 200)), 'an archived item');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {rpos_item_scan_photos}'));
        $this->assertFalse(is_dir($this->dir) && (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS)))->valid(), 'no file kept');
    }

    public function test_remove_keeps_the_row_and_its_file_and_odd_names_are_never_served(): void
    {
        $kept = $this->add('box_front', self::jpeg(300, 300));
        $removed = $this->photos->remove((int) $kept['photo_id']);
        $this->assertSame((int) $kept['photo_id'], (int) $removed['photo_id']);
        $this->assertNull($this->photos->remove((int) $kept['photo_id']), 'once');
        $this->assertSame([], $this->photos->photos($this->item));
        $this->assertFileExists($this->dir . '/' . $kept['file']);
        foreach (['../../.env', '2026/11/../../../pos.sqlite', '/etc/passwd', '2026/11/ABC.jpg', ''] as $file) {
            $this->assertNull($this->photos->path(['file' => $file]), $file);
        }
    }

    public function test_the_table_is_the_servers_alone(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__) . '/migrations/0051_item_scan_photos.sql');
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS "rpos_item_scan_photos"', $sql);
        $this->assertStringContainsString(") STRICT;", $sql);
        $this->assertStringContainsString("CHECK (\"kind\" IN ('box_front', 'box_back', 'banig_front', 'banig_back', 'open', 'other'))", $sql, 'the same sides as Item_scan_photos::KINDS');
        $this->assertSame(['box_front', 'box_back', 'banig_front', 'banig_back', 'open', 'other'], array_keys(Item_scan_photos::KINDS));
        $this->assertFalse(\Radiance\Sync\Tables::synced('rpos_item_scan_photos'));
        $this->assertContains('rpos_item_scan_photos', \Radiance\Sync\Tables::COPY_EMPTY);
    }

    private static function section(int $item_id, array $photos, bool $demo, string $error = ''): string
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://shop.test/demo/');
        }
        if (!defined('APPPATH')) {
            define('APPPATH', dirname(__DIR__) . '/');
        }
        \Radiance\Lang::load('rpos_items');
        ob_start();
        require dirname(__DIR__) . '/modules/items/views/scan_photos.php';

        return (string) ob_get_clean();
    }

    public function test_the_section_in_each_state(): void
    {
        $demo = self::section($this->item, [], true);
        $this->assertStringContainsString('data-rpos-scan-state="demo"', $demo, 'the demo shop: read-only');
        $this->assertStringNotContainsString('<form', $demo);
        $this->assertStringNotContainsString('hx-post', $demo);

        $this->add('box_front', self::jpeg(300, 200));
        $this->add('other', self::jpeg(300, 200));
        $live = self::section($this->item, $this->photos->photos($this->item), false, 'The photo is larger than 15 MB.');
        $this->assertSame(7, substr_count($live, 'data-rpos-scan-slot='), 'five sides, the one Other photo, an empty Other slot');
        $this->assertSame(7, substr_count($live, 'capture="environment"'), 'the back camera on every slot');
        $this->assertSame(7, substr_count($live, 'accept="image/*"'));
        $this->assertSame(2, substr_count($live, 'hx-post="http://shop.test/demo/items/scan_photo_remove/'), 'Remove on the filled ones only');
        $this->assertSame(2, substr_count($live, 'glyphicon-rotate-ccw rpos-icon'), 'Retake with its icon');
        $this->assertSame(5, substr_count($live, 'glyphicon-camera rpos-icon') - 1, 'Take photo with its icon (and the title)');
        $this->assertSame(2, substr_count($live, 'glyphicon-trash rpos-icon'));
        $this->assertStringContainsString('src="http://shop.test/demo/items/scan_photo/', $live);
        $this->assertStringContainsString('hx-trigger="rpos-scan-photo-ready"', $live);
        $this->assertStringContainsString('data-rpos-scan-offline hidden', $live);
        $this->assertMatchesRegularExpression('/data-rpos-scan-error>.*The photo is larger than 15 MB\./', $live);
        $this->assertStringContainsString('data-rpos-scan-sending=', $live);
        $this->assertStringContainsString('data-rpos-scan-slow=', $live);
        $this->assertStringContainsString('data-rpos-failed="The photo was not saved. Take it again;', $live, 'the toast says a failure once, in these words');
        $this->assertStringContainsString('Photos: 2 · best 3 to 5', $live);
        $this->assertStringContainsString('js/rpos-scan-photos.js', $live);
        $this->assertStringNotContainsString('data-rpos-scan-state="empty"', $live);
        $this->assertStringContainsString('data-rpos-scan-state="empty"', self::section($this->item, [], false), 'no photos yet');
    }
}
