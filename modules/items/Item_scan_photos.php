<?php
/**
 * An item's photos for the scan by photo (#337, step A #338; migrations/0051): a few photos of each side the camera may
 * see at the counter (the box's front and back, the banig's front and back, an opened box, anything else), taken in the
 * item form. The scan (step C) matches a camera frame against them on the device; they never replace the item's tile
 * picture (items.pic_filename) nor its limits. Loose tablets are left out for now (owner's dialog, 2026-11-12: "Wag muna
 * isama ang loose tablets").
 *
 * Each named side holds one photo: taking it again replaces it (the old one is removed). "Other" holds up to OTHER_MAX.
 * A photo is decoded and written again as a JPEG: upright (EXIF orientation), no metadata (a phone's GPS position stays
 * out), at most EDGE px on its long side, on white where it was transparent. Removing keeps the row (deleted 1) and its
 * file, as the shop's other rows are kept. The demo shop takes no file (#169).
 */
final class Item_scan_photos
{
    /** the sides, in the order the form shows them => their icon */
    public const KINDS = [
        'box_front' => 'package',
        'box_back' => 'package',
        'banig_front' => 'layers',
        'banig_back' => 'layers',
        'open' => 'package-open',
        'other' => 'image',
    ];

    /** the long side of a kept photo, in px (the scan's model looks at 224 px; the person sees it small) */
    public const EDGE = 640;

    /** what a browser may send: the form shrinks a photo to EDGE first, a browser that can't sends the camera's own */
    public const MAX_BYTES = 15 * 1024 * 1024;

    /** a photo larger than this is refused before it is decoded (memory) */
    public const MAX_PIXELS = 50_000_000;

    /** the photos "Other" holds */
    public const OTHER_MAX = 4;

    /** the folder under the shop's uploads */
    public const FOLDER = 'item_scan';

    public function __construct(private object $db, private string $dir, private int $person_id)
    {
    }

    /** The shop's own scan photo folder, outside the website (tenants/<slug>/uploads/item_scan) */
    public static function default_dir(): string
    {
        return (defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : APPPATH . 'storage') . '/uploads/' . self::FOLDER;
    }

    /** Whether the shop file has the table (migration 0051) */
    public static function ready(object $db): bool
    {
        /** @var \WeakMap<\PDO, bool>|null $ready per connection (a WeakMap: a freed PDO's object id is reused, so an id key could answer for another file) */
        static $ready = null;
        $ready ??= new \WeakMap();
        $key = $db->pdo();

        return $ready[$key] ??= $db->driver() === 'sqlite'
            && $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :n", ['n' => trim(\Db::table('rpos_item_scan_photos'), '`')]) !== null;
    }

    /**
     * The item's photos (not removed), the sides in KINDS order, then oldest first
     * @return list<array<string, mixed>>
     */
    public function photos(int $item_id): array
    {
        $rows = $this->db->select(
            'SELECT photo_id, item_id, kind, source, file, width, height, model, created_by, created_at FROM {rpos_item_scan_photos}
             WHERE item_id = :item AND deleted = 0 ORDER BY photo_id',
            ['item' => $item_id]
        );
        $order = array_flip(array_keys(self::KINDS));
        usort($rows, static fn (array $a, array $b): int => [$order[$a['kind']] ?? 99, (int) $a['photo_id']] <=> [$order[$b['kind']] ?? 99, (int) $b['photo_id']]);

        return $rows;
    }

    /** @return array<string, mixed>|null a photo that is not removed */
    public function photo(int $photo_id): ?array
    {
        return $this->db->row('SELECT * FROM {rpos_item_scan_photos} WHERE photo_id = :id AND deleted = 0', ['id' => $photo_id]);
    }

    /** The photo's file on disk, or null when it is not there (a name that leaves the folder: null) */
    public function path(array $photo): ?string
    {
        $file = (string) ($photo['file'] ?? '');
        if (!preg_match('#^[0-9]{4}/[0-9]{2}/[0-9a-f]{32}\.jpg$#D', $file)) {
            return null;
        }
        $path = $this->dir . '/' . $file;

        return is_file($path) ? $path : null;
    }

    /**
     * Keep an uploaded photo of $kind for the item: the photo row, or the language key of the problem (nothing kept).
     * A named side that has a photo already gets this one instead (the old one removed); "Other" refuses one past
     * OTHER_MAX.
     * @return array<string, mixed>|string
     */
    public function add(int $item_id, string $kind, string $tmp, int $error, string $now): array|string
    {
        if (\Radiance\Demo::on()) {
            return 'rpos_demo_no_upload';
        }
        if (!isset(self::KINDS[$kind])) {
            return 'rpos_items_scan_bad_kind';
        }
        $item = $this->db->row('SELECT item_id, name FROM {items} WHERE item_id = :id AND deleted = 0', ['id' => $item_id]);
        if ($item === null) {
            return 'items_cannot_find_item';
        }
        $current = array_values(array_filter($this->photos($item_id), static fn (array $p): bool => $p['kind'] === $kind));
        if ($kind === 'other' && count($current) >= self::OTHER_MAX) {
            return 'rpos_items_scan_other_full';
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return 'rpos_items_scan_too_big';
        }
        if ($error !== UPLOAD_ERR_OK || !is_file($tmp)) {
            return 'rpos_items_scan_failed';
        }
        $size = (int) filesize($tmp);
        if ($size <= 0) {
            return 'rpos_items_scan_failed';
        }
        if ($size > self::MAX_BYTES) {
            return 'rpos_items_scan_too_big';
        }
        $written = $this->write($tmp, $now);
        if (is_string($written)) {
            return $written;
        }
        $row = [
            'item_id' => $item_id,
            'kind' => $kind,
            'source' => 'form',
            'file' => $written['file'],
            'width' => $written['width'],
            'height' => $written['height'],
            'model' => '',
            'created_by' => $this->person_id,
            'created_at' => $now,
            'deleted' => 0,
        ];
        try {
            $photo_id = $this->db->transaction(function () use ($row, $kind, $current, $item, $now): int {
                $replaced = $kind !== 'other' ? array_map(static fn (array $p): int => (int) $p['photo_id'], $current) : [];
                if ($replaced !== []) {
                    $this->db->exec('UPDATE {rpos_item_scan_photos} SET deleted = 1 WHERE photo_id IN (' . implode(',', $replaced) . ')');
                }
                $photo_id = $this->db->insert('rpos_item_scan_photos', $row);
                \Radiance\Activity::log($this->db, 'item.scan_photo_added', 'items', (int) $item['item_id'],
                    (string) $item['name'] . ' · ' . \Radiance\Lang::line('rpos_items_scan_kind_' . $kind) . ($replaced !== [] ? ' · ' . \Radiance\Lang::line('rpos_items_scan_replaced') : ''),
                    $replaced !== [] ? ['photo_ids' => $replaced] : null, ['photo_id' => $photo_id, 'kind' => $kind], $this->person_id);

                return $photo_id;
            });
        } catch (Throwable $e) {
            @unlink($this->dir . '/' . $written['file']);
            error_log('radiance-pos item scan photo: ' . $e->getMessage());

            return 'rpos_items_scan_failed';
        }

        return ['photo_id' => $photo_id] + $row;
    }

    /** Remove a photo (deleted 1; its file kept): the removed row, or null when there is none to remove */
    public function remove(int $photo_id): ?array
    {
        $photo = $this->photo($photo_id);
        if ($photo === null) {
            return null;
        }
        $name = (string) ($this->db->value('SELECT name FROM {items} WHERE item_id = :id', ['id' => (int) $photo['item_id']]) ?? '');
        $this->db->transaction(function () use ($photo, $name): void {
            $this->db->exec('UPDATE {rpos_item_scan_photos} SET deleted = 1 WHERE photo_id = :id', ['id' => (int) $photo['photo_id']]);
            \Radiance\Activity::log($this->db, 'item.scan_photo_removed', 'items', (int) $photo['item_id'],
                $name . ' · ' . \Radiance\Lang::line('rpos_items_scan_kind_' . $photo['kind']), ['photo_id' => (int) $photo['photo_id'], 'kind' => $photo['kind']], null, $this->person_id);
        });

        return $photo;
    }

    /**
     * The upload decoded and written again under the folder: upright, no metadata, at most EDGE px, JPEG
     * @return array{file: string, width: int, height: int}|string
     */
    private function write(string $tmp, string $now): array|string
    {
        if (!function_exists('imagecreatefromstring')) {
            return 'rpos_items_scan_failed';
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $info = @getimagesize($tmp);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !is_array($info) || ($info['mime'] ?? '') !== $mime || $info[0] < 1 || $info[1] < 1) {
            return 'rpos_items_scan_type';
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            return 'rpos_items_scan_too_big';
        }
        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($tmp),
            'image/png' => @imagecreatefrompng($tmp),
            default => @imagecreatefromwebp($tmp),
        };
        if (!$src instanceof GdImage) {
            return 'rpos_items_scan_type';
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $turned = match ((int) (@exif_read_data($tmp)['Orientation'] ?? 1)) {
                3 => imagerotate($src, 180, 0),
                6 => imagerotate($src, -90, 0),
                8 => imagerotate($src, 90, 0),
                default => null,
            };
            if ($turned instanceof GdImage) {
                $src = $turned;
            }
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::EDGE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $folder = date('Y/m', strtotime($now) ?: time());
        if (!is_dir($this->dir . '/' . $folder) && !@mkdir($this->dir . '/' . $folder, 0750, true) && !is_dir($this->dir . '/' . $folder)) {
            return 'rpos_items_scan_failed';
        }
        $file = $folder . '/' . bin2hex(random_bytes(16)) . '.jpg';
        if (!imagejpeg($out, $this->dir . '/' . $file, 85)) {
            @unlink($this->dir . '/' . $file);

            return 'rpos_items_scan_failed';
        }
        @chmod($this->dir . '/' . $file, 0640);

        return ['file' => $file, 'width' => $nw, 'height' => $nh];
    }
}
