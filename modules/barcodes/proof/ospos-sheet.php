<?php
/*
 * RadOSPOS's own barcode sheet for given items, made WITHOUT writing anything: its real view
 * (application/views/barcodes/barcode_sheet.php), Barcode_lib, the emberlabs classes, character_limiter and to_currency,
 * on RadOSPOS's PHP (7.4), with a stand-in for CodeIgniter that reads the shop's settings and rows with SELECTs only.
 * Items::generate_barcodes would SAVE a generated item number; here it is only kept in memory (what RadOSPOS would
 * write is printed to stderr). Used to compare radiance-pos's sheet with RadOSPOS's side by side.
 *
 *   php74.sh ospos-sheet.php <RadOSPOS folder> <mysql socket> <database> items <id,id,…> [location] > sheet.html
 *   php74.sh ospos-sheet.php <RadOSPOS folder> <mysql socket> <database> kits '<json kits>' > sheet.html
 *   RPOS_CONFIG='{"barcode_type":"Ean13",…}' in the environment: Settings > Barcode values to use instead of the stored
 *     kits: [{"id":1,"name":"…","cost_price":"12.50","unit_price":"20.00"}, …] (totals as Item_kits computes them)
 */
[$script, $rel, $socket, $database, $what, $list] = $argv + [null, null, null, null, null, null];
$location = (int) ($argv[6] ?? 1);
define('BASEPATH', $rel . '/vendor/codeigniter/framework/system/');
define('APPPATH', $rel . '/application/');
require APPPATH . 'helpers/locale_helper.php';
require BASEPATH . 'helpers/text_helper.php';
require APPPATH . 'libraries/Barcode_lib.php';

$db = new mysqli('localhost', 'root', '', $database, 0, $socket);
$db->set_charset('utf8mb4');
$config = [];
foreach ($db->query('SELECT `key`, `value` FROM ospos_app_config')->fetch_all(MYSQLI_ASSOC) as $row) {
    $config[$row['key']] = $row['value'];
}
foreach (json_decode((string) getenv('RPOS_CONFIG'), true) ?: [] as $key => $value) {
    $config[$key] = (string) $value;
}
$lang = [];
foreach (['items', 'config', 'common'] as $file) {
    include APPPATH . 'language/' . ($config['language_code'] ?: 'en-US') . '/' . $file . '_lang.php';
}

final class Rpos_ci_config
{
    private $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public function item($key)
    {
        return $this->values[$key] ?? null;
    }
}

final class Rpos_ci_lang
{
    private $lines;

    public function __construct(array $lines)
    {
        $this->lines = $lines;
    }

    public function line($key)
    {
        return $this->lines[$key] ?? $key;
    }
}

final class Rpos_ci
{
    public $config;
    public $lang;
    public $barcode_lib;

    public function sheet(array $items, array $barcode_config): void
    {
        $data = ['items' => $items, 'barcode_config' => $barcode_config];
        extract($data);
        include APPPATH . 'views/barcodes/barcode_sheet.php';
    }
}

$CI = new Rpos_ci();
$CI->config = new Rpos_ci_config($config);
$CI->lang = new Rpos_ci_lang($lang);
function &get_instance()
{
    return $GLOBALS['CI'];
}
function base_url()
{
    // where css/barcode_font.css and fonts/ are served from (the same origin as the page, or the fonts do not load)
    return getenv('RPOS_BASE_URL') ?: 'https://127.0.0.1:8443/rel/public/';
}
$CI->barcode_lib = new Barcode_lib();

if ($what === 'items') {
    $ids = array_map('intval', explode(',', $list));
    // Item::get_multiple_info($item_ids, $location_id), the columns the sheet reads
    $result = $db->query('SELECT ospos_items.* FROM ospos_items LEFT JOIN ospos_item_quantities ON ospos_item_quantities.item_id = ospos_items.item_id
        WHERE location_id = ' . $location . ' AND ospos_items.item_id IN (' . implode(',', $ids) . ') GROUP BY ospos_items.item_id')->fetch_all(MYSQLI_ASSOC);
    $barcode_config = $CI->barcode_lib->get_barcode_config();
    // Items::generate_barcodes, without $this->Item->save()
    foreach ($result as &$item) {
        if (empty($item['item_number']) && $CI->config->item('barcode_generate_if_empty')) {
            $barcode_instance = Barcode_lib::barcode_instance($item, $barcode_config);
            $item['item_number'] = $barcode_instance->getData();
            fwrite(STDERR, 'RadOSPOS would save item ' . $item['item_id'] . ' item_number=' . $item['item_number'] . "\n");
        }
    }
    unset($item);
    $CI->sheet($result, $barcode_config);
} else {
    // Item_kits::generate_barcodes with the kits' totals given
    $result = [];
    foreach (json_decode($list, true) as $kit) {
        $id = 'KIT ' . $kit['id'];
        $result[] = ['name' => $kit['name'], 'item_id' => $id, 'item_number' => $id, 'cost_price' => (float) $kit['cost_price'], 'unit_price' => (float) $kit['unit_price']];
    }
    $barcode_config = $CI->barcode_lib->get_barcode_config();
    if ($barcode_config['barcode_type'] != 'Code39' && $barcode_config['barcode_type'] != 'Code128') {
        $barcode_config['barcode_type'] = 'Code128';
    }
    $CI->sheet($result, $barcode_config);
}
