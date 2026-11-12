<?php
require_once dirname(__DIR__) . '/cashups/lib/Wallet_store.php';

/**
 * The Sales register's tiles (#188, core/RegisterView "tiles"): which items show, a page at a time, at the register's
 * branch. Plain PHP on the shop's Db, unit-tested (tests/RegisterTilesTest.php); Sales::tiles() draws them
 * (views/tiles.php) and a tap adds the tile's value through sales/add, exactly as picking it from the search does.
 *
 *   best   Best sellers: the items sold most (quantity, completed sales, returns taken off) at this branch in the last
 *          30 days; while fewer than BEST_ENOUGH items sold there, the last 90 days, then the last 365. None: no tab.
 *   all    every item to sell, by name
 *   cat    the items of one category (items.category), by name
 *   kits   the item kits, by name (shown only in a shop that has some)
 * The e-wallet fee items (#212, Wallet_store::item_ids) are never tiles: their sale is rung by Cash-in / Cash-out.
 *   q      typed or scanned text: every item whose name or item number holds it (the search's own rule,
 *          Sales::item_suggestions), then the kits whose name or kit number holds it; whatever tab is open
 *
 * "Items to sell" are the search's: not deleted, item_type 0 (standard) or 2 (amount entry). A tile shows the item's
 * price and, for an item that keeps stock (stock_type 0), its quantity at the branch (none in item_quantities: 0).
 * PAGE tiles a page; Show more asks for the next (no huge page in a shop with thousands of items).
 */
final class Sales_tiles
{
    public const PAGE = 24;
    /** Best sellers: the windows tried, in days, newest first */
    public const BEST_WINDOWS = [30, 90, 365];
    /** a window with fewer items sold than this widens to the next */
    public const BEST_ENOUGH = 8;
    /** at most this many best sellers (one page) */
    public const BEST_MAX = 24;

    public const TABS = ['best', 'all', 'cat', 'kits'];
    /** a tile's picture: at most this many pixels each way (tile_file()) */
    public const TILE = 240;

    /** SQL: the e-wallet fee items (#212) left out of the tiles ('' when the shop has none) */
    private string $not = '';

    public function __construct(private Db $db, private int $location)
    {
        $ids = Wallet_store::item_ids($db);
        $this->not = $ids === [] ? '' : ' AND i.item_id NOT IN (' . implode(', ', array_map('intval', $ids)) . ')';
    }

    /** Whether the shop has any item to sell (none: the register says how to add one) */
    public function has_items(): bool
    {
        return $this->db->value('SELECT 1 FROM {items} i WHERE deleted = 0 AND item_type IN (0, 2)' . $this->not . ' LIMIT 1') !== null
            || $this->has_kits();
    }

    /** Whether the shop has kits to sell: some, and the admin has Item kits on for the shop (#326, core/Features) */
    public function has_kits(): bool
    {
        return \Radiance\Features::on('item_kits') && $this->db->value('SELECT 1 FROM {item_kits} LIMIT 1') !== null;
    }

    /**
     * The categories of the items to sell, by name (an empty category is left out)
     * @return list<string>
     */
    public function categories(): array
    {
        $out = [];
        foreach ($this->db->select("SELECT DISTINCT category FROM {items} i WHERE deleted = 0 AND item_type IN (0, 2) AND TRIM(category) != ''" . $this->not . ' ORDER BY category') as $row) {
            $out[] = (string) $row['category'];
        }

        return $out;
    }

    /**
     * The best sellers at the branch: item ids, most sold first, and the window they were taken from (days; 0: none)
     * @return array{ids: list<int>, days: int}
     */
    public function best(DateTimeImmutable $now): array
    {
        $found = [];
        $days = 0;
        foreach (self::BEST_WINDOWS as $window) {
            $found = [];
            $since = $now->modify('-' . $window . ' days')->format('Y-m-d H:i:s');
            // the window by sales__sale_time; "+" on the item's flags: they only filter, never drive
            foreach ($this->db->select(
                'SELECT si.item_id, SUM(si.quantity_purchased) AS sold FROM {sales} s
                 JOIN {sales_items} si ON si.sale_id = s.sale_id
                 JOIN {items} i ON i.item_id = si.item_id
                 WHERE s.sale_time >= :since AND s.sale_status = 0 AND si.item_location = :location
                   AND +i.deleted = 0 AND +i.item_type IN (0, 2)' . $this->not . '
                 GROUP BY si.item_id HAVING SUM(si.quantity_purchased) > 0
                 ORDER BY sold DESC, i.name, si.item_id LIMIT ' . self::BEST_MAX,
                ['since' => $since, 'location' => $this->location]
            ) as $row) {
                $found[] = (int) $row['item_id'];
            }
            $days = $window;
            if (count($found) >= self::BEST_ENOUGH) {
                break;
            }
        }

        return $found === [] ? ['ids' => [], 'days' => 0] : ['ids' => $found, 'days' => $days];
    }

    /**
     * One page of tiles
     * @param list<int> $best the best sellers' ids (best()), for the best tab
     * @return array{tiles: list<array<string, mixed>>, total: int, more: bool}
     */
    public function page(string $tab, string $category, string $q, int $page, array $best = []): array
    {
        $page = max(1, $page);
        $offset = ($page - 1) * self::PAGE;
        $q = trim($q);
        if ($q !== '') {
            return $this->search($q, $offset);
        }
        if ($tab === 'kits' && $this->has_kits()) {
            $total = (int) $this->db->value('SELECT COUNT(*) FROM {item_kits}');

            return $this->result($this->kits('', $offset, self::PAGE), $total, $offset);
        }
        if ($tab === 'best') {
            $ids = array_slice(array_values(array_map('intval', $best)), 0, self::BEST_MAX);
            if ($ids === []) {
                return ['tiles' => [], 'total' => 0, 'more' => false];
            }
            $rows = $this->items('i.item_id IN (' . implode(', ', $ids) . ')', [], '', 0, self::BEST_MAX);
            $order = array_flip($ids);
            usort($rows, static fn (array $a, array $b): int => $order[$a['item_id']] <=> $order[$b['item_id']]);

            return ['tiles' => $rows, 'total' => count($rows), 'more' => false];
        }
        if ($tab === 'cat') {
            $where = 'i.category = :category';
            $params = ['category' => $category];
        } else {
            $where = '1 = 1';
            $params = [];
        }
        $total = (int) $this->db->value('SELECT COUNT(*) FROM {items} i WHERE i.deleted = 0 AND i.item_type IN (0, 2)' . $this->not . ' AND ' . $where, $params);

        return $this->result($this->items($where, $params, '', $offset, self::PAGE), $total, $offset);
    }

    /** The search: items (an item number that is the text first, then names that start with it), then kits */
    private function search(string $q, int $offset): array
    {
        $like = '%' . self::escape($q) . '%';
        $where = "(i.name LIKE :like ESCAPE '!' OR i.item_number LIKE :like ESCAPE '!')";
        $params = ['like' => $like];
        $items = (int) $this->db->value('SELECT COUNT(*) FROM {items} i WHERE i.deleted = 0 AND i.item_type IN (0, 2)' . $this->not . ' AND ' . $where, $params);
        $kits = \Radiance\Features::on('item_kits') ? (int) $this->db->value("SELECT COUNT(*) FROM {item_kits} WHERE name LIKE :like ESCAPE '!' OR item_kit_number LIKE :like ESCAPE '!'", $params) : 0;
        $tiles = [];
        if ($offset < $items) {
            $order = "(COALESCE(i.item_number, '') = :exact COLLATE NOCASE) DESC, (i.name LIKE :prefix ESCAPE '!') DESC, ";
            $tiles = $this->items($where, $params + ['exact' => $q, 'prefix' => self::escape($q) . '%'], $order, $offset, self::PAGE);
        }
        if (count($tiles) < self::PAGE && $kits > 0) {
            $tiles = array_merge($tiles, $this->kits($like, max(0, $offset - $items), self::PAGE - count($tiles)));
        }

        return $this->result($tiles, $items + $kits, $offset);
    }

    private function result(array $tiles, int $total, int $offset): array
    {
        return ['tiles' => $tiles, 'total' => $total, 'more' => $offset + count($tiles) < $total];
    }

    /** Items as tiles: the item's own fields and its stock at the branch */
    private function items(string $where, array $params, string $order, int $offset, int $limit): array
    {
        $out = [];
        foreach ($this->db->select(
            'SELECT i.item_id, i.name, i.item_number, i.category, i.unit_price, i.stock_type, i.pic_filename, q.quantity
             FROM {items} i LEFT JOIN {item_quantities} q ON q.item_id = i.item_id AND q.location_id = :location
             WHERE i.deleted = 0 AND i.item_type IN (0, 2)' . $this->not . ' AND ' . $where . '
             ORDER BY ' . $order . 'i.name, i.item_id LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset),
            $params + ['location' => $this->location]
        ) as $row) {
            $out[] = [
                'kind' => 'item',
                'value' => (string) $row['item_id'],
                'item_id' => (int) $row['item_id'],
                'name' => (string) $row['name'],
                'item_number' => (string) ($row['item_number'] ?? ''),
                'category' => (string) $row['category'],
                'price' => $row['unit_price'],
                // an item that keeps no stock (a service) shows none
                'stock' => (int) $row['stock_type'] === 0 ? ($row['quantity'] ?? 0) : null,
                'pic' => (string) ($row['pic_filename'] ?? ''),
            ];
        }

        return $out;
    }

    /** Kits as tiles ("KIT 3", as the search offers them), with how many items each holds; $like '' = every kit */
    private function kits(string $like, int $offset, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        $where = $like === '' ? '' : " WHERE k.name LIKE :like ESCAPE '!' OR k.item_kit_number LIKE :like ESCAPE '!'";
        $out = [];
        foreach ($this->db->select(
            'SELECT k.item_kit_id, k.name, k.item_kit_number, (SELECT COUNT(*) FROM {item_kit_items} p WHERE p.item_kit_id = k.item_kit_id) AS parts
             FROM {item_kits} k' . $where . ' ORDER BY k.name, k.item_kit_id LIMIT ' . $limit . ' OFFSET ' . max(0, $offset),
            $like === '' ? [] : ['like' => $like]
        ) as $row) {
            $out[] = [
                'kind' => 'kit',
                'value' => 'KIT ' . (int) $row['item_kit_id'],
                'item_id' => 0,
                'name' => (string) $row['name'],
                'item_number' => (string) ($row['item_kit_number'] ?? ''),
                'category' => '',
                'price' => null,
                'stock' => null,
                'pic' => '',
                'parts' => (int) $row['parts'],
            ];
        }

        return $out;
    }

    /** A LIKE pattern's own characters taken literally (ESCAPE '!'), as the search does */
    public static function escape(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /**
     * The tab asked for, checked: best (only while there are best sellers), all, kits (only in a shop with kits), or a
     * category of the shop's; anything else: the first tab (best, else all)
     * @param list<string> $categories
     * @return array{0: string, 1: string} [tab, category]
     */
    public static function tab(string $asked, array $categories, bool $has_best, bool $has_kits): array
    {
        if (str_starts_with($asked, 'cat:')) {
            $category = substr($asked, 4);
            if (in_array($category, $categories, true)) {
                return ['cat', $category];
            }
        } elseif ($asked === 'all' || ($asked === 'best' && $has_best) || ($asked === 'kits' && $has_kits)) {
            return [$asked, ''];
        }

        return [$has_best ? 'best' : 'all', ''];
    }

    /** A soft colour for an item without a picture, the same for the same name (0 to 7, rpos-tiles.css) */
    public static function hue(string $name): int
    {
        return crc32(mb_strtolower(trim($name))) % 8;
    }

    /** The letter on such a tile: the name's first letter or digit, upper case ("#" when there is none) */
    public static function letter(string $name): string
    {
        return preg_match('/[\p{L}\p{N}]/u', $name, $m) === 1 ? mb_strtoupper($m[0]) : '#';
    }

    /**
     * The item's picture in the shop's folder (Items::picture_file: as saved, or an old name without its
     * extension), never the list's own thumbnail; null when there is none
     */
    public static function picture(string $dir, string $file): ?string
    {
        $file = basename($file);
        if ($file === '' || $file[0] === '.') {
            return null;
        }
        if (is_file($dir . '/' . $file) && preg_match('/\.(jpe?g|png|gif|webp)$/i', $file) === 1) {
            return $file;
        }
        if (pathinfo($file, PATHINFO_EXTENSION) === '') {
            foreach (glob($dir . '/' . str_replace(['*', '?', '['], '', $file) . '.*') ?: [] as $match) {
                if (preg_match('/\.(jpe?g|png|gif|webp)$/i', $match) === 1 && !preg_match('/_(thumb|tile)\.[a-z]+$/i', basename($match))) {
                    return basename($match);
                }
            }
        }

        return null;
    }

    /**
     * The tile's copy of a picture (TILE px at most each way, the same type), made once beside it
     * ("<name>_tile.<ext>"); the picture itself when it cannot be made (no GD)
     */
    public static function tile_file(string $dir, string $file): string
    {
        $source = $dir . '/' . $file;
        $target = $dir . '/' . pathinfo($file, PATHINFO_FILENAME) . '_tile.' . strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        if (is_file($target) && filemtime($target) >= filemtime($source)) {
            return $target;
        }
        if (!function_exists('imagecreatefromstring')) {
            return $source;
        }
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if ($image === false) {
            return $source;
        }
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(self::TILE / max(1, $w), self::TILE / max(1, $h), 1);
        if ($scale >= 1) {
            return $source;
        }
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($tw, $th);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $tw, $th, $w, $h);
        $ok = match (strtolower((string) pathinfo($target, PATHINFO_EXTENSION))) {
            'png' => @imagepng($out, $target),
            'gif' => @imagegif($out, $target),
            'webp' => @imagewebp($out, $target, 82),
            default => @imagejpeg($out, $target, 85),
        };

        return $ok && is_file($target) ? $target : $source;
    }
}
