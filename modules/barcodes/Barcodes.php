<?php
require_once __DIR__ . '/lib/Store.php';

use Radiance\AppConfig;
use Radiance\Lang;
use Radiance\Pos\Display;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use RposBarcodes\Sheet;
use RposBarcodes\Store;

/**
 * Generate Barcodes (RadOSPOS Items::generate_barcodes, Item_kits::generate_barcodes, views/barcodes/barcode_sheet.php,
 * libraries/Barcode_lib.php): the barcode sheet of the ticked items or kits, laid out by Settings > Barcode, opened in
 * a new tab from the list's toolbar (public/js/rpos-barcodes.js).
 *
 *   POST barcodes/items       ids[]: the items' sheet (the "items" grant), at the items list's stock location; an
 *                             item with no item number gets one first when Settings > Barcode says "generate if empty"
 *   POST barcodes/item_kits   ids[]: the kits' sheet (the "item_kits" grant), "KIT <id>", always Code 39 or Code 128
 *
 * A POST with the CSRF token (modules/guard), not RadOSPOS's GET items/generate_barcodes/1:2:3: making the sheet can
 * write item numbers (lib/Store.php: in batches, never a number another item has).
 */
class Barcodes extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    /** Session key of the stock location the items list shows (modules/items: Item_lib::get_item_location) */
    private const LOCATION_KEY = 'rpos_item_location';

    public function index(): void
    {
        http_response_code(404);
    }

    public function items(): void
    {
        $this->open('items');
        $config = Sheet::config(static fn (string $key): string => AppConfig::get($key));
        $store = new Store($this->db(), $this->person_id);
        $rows = $store->items($this->posted_ids(), $this->item_location());
        $not_saved = $store->give_numbers($rows, $config);
        $this->sheet($config, array_map(static fn (array $row): array => Store::item_label_row($row), $rows), $not_saved);
    }

    public function item_kits(): void
    {
        $this->open('item_kits');
        $config = Sheet::config(static fn (string $key): string => AppConfig::get($key));
        // EAN cannot hold "KIT 12": anything but Code 39 prints the kits in Code 128 (Item_kits::generate_barcodes)
        if ($config['barcode_type'] !== 'Code39' && $config['barcode_type'] !== 'Code128') {
            $config['barcode_type'] = 'Code128';
        }
        $rows = (new Store($this->db(), $this->person_id))->kits($this->posted_ids(), new Shop($this->money_config()));
        $this->sheet($config, $rows, []);
    }

    /** The sheet page (barcode_sheet.php): its own document, as RadOSPOS opens it in a new tab */
    private function sheet(array $config, array $rows, array $not_saved): void
    {
        $display = new Display(new Shop($this->money_config()));
        $labels = [];
        foreach ($rows as $row) {
            $labels[] = Sheet::label($row, $config, [Lang::class, 'line'], static fn (Num $amount): string => $display->currency($amount));
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        require __DIR__ . '/views/sheet.php';
    }

    /** ids[] as positive whole numbers, each once, in the order sent */
    private function posted_ids(): array
    {
        $ids = [];
        foreach ((array) ($_POST['ids'] ?? []) as $id) {
            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * The items list's stock location (modules/items: the one chosen in its toolbar, kept in the session, if the
     * person still has it; else their first)
     */
    private function item_location(): int
    {
        $rows = $this->db()->select(
            "SELECT DISTINCT sl.location_id FROM {stock_locations} sl
             JOIN {permissions} p ON p.location_id = sl.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND p.permission_id LIKE 'items%' AND sl.deleted = 0
             ORDER BY sl.location_id",
            ['person' => $this->person_id]
        );
        $locations = array_map('intval', array_column($rows, 'location_id'));
        $chosen = (int) ($_SESSION[self::LOCATION_KEY] ?? 0);

        return in_array($chosen, $locations, true) ? $chosen : ($locations[0] ?? 0);
    }

    private function money_config(): array
    {
        $config = [];
        foreach (['currency_decimals', 'tax_decimals', 'cash_decimals', 'quantity_decimals', 'currency_symbol', 'thousands_separator', 'tax_included'] as $key) {
            $config[$key] = AppConfig::get($key, $key === 'currency_symbol' ? '₱' : ($key === 'thousands_separator' ? '1' : ''));
        }

        return $config;
    }

    /** A POST, by an employee with the module's grant (Secure_Controller('items') / ('item_kits')) */
    private function open(string $module): void
    {
        foreach (['items', 'item_kits', 'error', 'rpos_extra'] as $file) {
            Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, $module)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo \Radiance\Refusal::no_permission(Lang::line('module_' . $module), $this->db(), $this->person_id);
            exit;
        }
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }
}
