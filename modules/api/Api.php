<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Phones;

require_once dirname(__DIR__) . '/items/Item_store.php';
require_once dirname(__DIR__) . '/items/Item_rules.php';

/**
 * Radiance POS V3 for Android (#172; docs/android/DESIGN.md): the phone's JSON API, /api/v1/<what>. No session, no
 * CSRF token and no sign-in (modules/guard lets "api" through): the phone links once with a one-time code the owner
 * shows (core/Phones), and every later request is signed by the phone's own hardware key and checked here first. The
 * person's own grants decide everything, as on their pages; the shop's mode (maintenance, closed) and linked mode
 * apply as they do there.
 *
 *   GET  api/v1/link?code=   a short page for a camera that opened the QR without the app
 *   POST api/v1/link         {code, public_key, chain[], model, android, app_version} → {phone_id, person, shop, attested}
 *   GET  api/v1/me           the person, the shop, their branches and what they may do here
 *   POST api/v1/scan         {code, to: register|receiving} → the code goes to that screen on their PC (#47's queue)
 *   GET  api/v1/item?code=   the item of a barcode: name, price, stock in their branches
 *   POST api/v1/count        {location_id, lines: [{item_id, counted}], note} → Update stock's own change for each line
 * Answers: 200 {"ok":true,...}; a refusal {"ok":false,"error":"<word>","message":"<the shop's language>"} with 400,
 * 401 (not linked or not signed), 403 (a grant), 404, 409, 423 (linked mode), 503 (maintenance).
 */
class Api extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;
    /** @var array<string, mixed> */
    private array $phone = [];

    public function v1(): void
    {
        // no session for the phone: no cookie set, no session file kept
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        header_remove('Set-Cookie');
        header('Cache-Control: no-store');
        $this->db = new Db();
        AppConfig::load($this->db);
        date_default_timezone_set(AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        Lang::use(Lang::code() ?: 'en-US');
        Lang::load('rpos_api');
        $what = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $stop = \Radiance\ShopMode::stop(\Radiance\ShopMode::current());
        if ($stop !== null) {
            $this->refuse($stop === 'ban' ? 403 : 503, 'shop_' . $stop);
        }
        if ($what === 'link') {
            $method === 'POST' ? $this->link() : $this->link_page();

            return;
        }
        $body = (string) file_get_contents('php://input');
        $check = Phones::verify($this->db, $method, (string) ($_SERVER['REQUEST_URI'] ?? ''), $body, [
            'phone' => $_SERVER['HTTP_X_RPOS_PHONE'] ?? '',
            'time' => $_SERVER['HTTP_X_RPOS_TIME'] ?? '',
            'sig' => $_SERVER['HTTP_X_RPOS_SIG'] ?? '',
        ], time());
        if (!$check['ok']) {
            $this->refuse(401, (string) $check['error']);
        }
        $this->phone = $check['phone'];
        $this->person_id = (int) $this->phone['person_id'];
        Lang::use(\Guard::language_code($this->db, $this->person_id));
        Lang::load('rpos_api');
        $json = $body === '' ? [] : json_decode($body, true);
        if (!is_array($json)) {
            $this->refuse(400, 'body');
        }
        match ($method . ' ' . $what) {
            'GET me' => $this->me(),
            'POST scan' => $this->scan($json),
            'GET item' => $this->item(),
            'POST count' => $this->count($json),
            default => $this->refuse(404, 'unknown'),
        };
    }

    private function link_page(): void
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . rpos_t('rpos_api_link_title') . '</title>'
            . '<body style="font: 16px/1.5 system-ui, sans-serif; max-width: 32em; margin: 3em auto; padding: 0 1em; color: #1e293b">'
            . '<h1 style="font-size: 20px">' . rpos_t('rpos_api_link_title') . '</h1><p>' . rpos_t('rpos_api_link_page') . '</p></body>';
    }

    private function link(): void
    {
        $json = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($json)) {
            $this->refuse(400, 'body');
        }
        $live = defined('ENV') && ENV === 'live' && !\Radiance\Demo::on() && (!defined('RPOS_TENANT') || RPOS_TENANT !== 'test');
        $r = Phones::link($this->db, $json, Phones::signers($live), new DateTimeImmutable('now'));
        if (!$r['ok']) {
            $this->refuse(in_array($r['error'], ['code_used', 'code_expired'], true) ? 409 : 400, (string) $r['error']);
        }
        $person = $this->person((int) $r['person_id']);
        \Radiance\Activity::log($this->db, 'phone.linked', 'rpos_phones', (string) $r['phone_id'],
            trim($person['name'] . ' · ' . mb_substr(trim((string) ($json['model'] ?? '')), 0, 80) . ' · ' . ($r['attested'] !== '' ? $r['attested'] : 'not proven: ' . $r['reason'])), null, null, (int) $r['person_id']);
        $this->answer([
            'phone_id' => $r['phone_id'],
            'person' => $person,
            'shop' => $this->shop(),
            'attested' => $r['attested'],
            'attestation' => $r['attested'] === '' ? $r['reason'] : 'ok',
        ]);
    }

    private function me(): void
    {
        $this->answer([
            'person' => $this->person($this->person_id),
            'shop' => $this->shop(),
            'branches' => $this->branches(),
            'can' => [
                'scan_register' => Grants::has_module($this->db, $this->person_id, 'sales'),
                'scan_receiving' => Grants::has_module($this->db, $this->person_id, 'receivings'),
                'price_check' => Grants::has_module($this->db, $this->person_id, 'sales') || Grants::has_module($this->db, $this->person_id, 'items'),
                'count' => Grants::has_module($this->db, $this->person_id, 'items') && $this->count_locations() !== [],
            ],
            'phone' => ['phone_id' => (int) $this->phone['phone_id'], 'attested' => (string) $this->phone['attested']],
        ]);
    }

    /** The code goes to the person's register or receiving screen on their PC, as a scanner's Enter does there */
    private function scan(array $json): void
    {
        $code = trim((string) (is_scalar($json['code'] ?? null) ? $json['code'] : ''));
        $to = in_array($json['to'] ?? null, ['register', 'receiving'], true) ? (string) $json['to'] : 'register';
        if ($code === '' || mb_strlen($code) > 128 || preg_match('/[\x00-\x1f\x7f]/', $code) === 1) {
            $this->refuse(400, 'code');
        }
        if (!Grants::has_module($this->db, $this->person_id, $to === 'register' ? 'sales' : 'receivings')) {
            $this->refuse(403, 'grant');
        }
        $n = \Radiance\Events::emit($this->db, [$this->person_id], 'scan', ['code' => $code, 'to' => $to, 'phone' => (int) $this->phone['phone_id'], 'at' => time()], date('Y-m-d H:i:s'));
        if ($n === 0) {
            $this->refuse(409, 'not_sent');
        }
        $this->answer(['sent' => true, 'to' => $to]);
    }

    private function item(): void
    {
        if (!Grants::has_module($this->db, $this->person_id, 'sales') && !Grants::has_module($this->db, $this->person_id, 'items')) {
            $this->refuse(403, 'grant');
        }
        $code = trim((string) ($_GET['code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 128) {
            $this->refuse(400, 'code');
        }
        $item = $this->db->row('SELECT item_id, name, item_number, category, unit_price, stock_type FROM {items} WHERE item_number = :c AND deleted = 0 ORDER BY item_id LIMIT 1', ['c' => $code]);
        if ($item === null) {
            $this->refuse(404, 'no_item');
        }
        $stock = [];
        if ((int) $item['stock_type'] === 0) {
            foreach ($this->branches() as $b) {
                $q = (int) ($this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :i AND location_id = :l', ['i' => $item['item_id'], 'l' => $b['location_id']]) ?? 0);
                $stock[] = ['location_id' => $b['location_id'], 'name' => $b['name'], 'quantity' => $q / 1000, 'text' => \Radiance\Money::format_quantity($q)];
            }
        }
        $this->answer([
            'item' => [
                'item_id' => (int) $item['item_id'],
                'name' => (string) $item['name'],
                'barcode' => (string) $item['item_number'],
                'category' => (string) $item['category'],
                'price' => (int) $item['unit_price'] / 100,
                'price_text' => \Radiance\Money::format((int) $item['unit_price']),
                'stock' => $stock,
                'counted' => (int) $item['stock_type'] === 0,
            ],
        ]);
    }

    /**
     * Counted on the phone: for each line, Update stock's own change (counted − on hand now) through Item_store::adjust,
     * as the inventory dialog makes it (#57: stock changes only by receiving or Update stock); the Items grant and the
     * branch's, as there; refused in linked mode, as there
     */
    private function count(array $json): void
    {
        if (\Guard::linked_refusal($GLOBALS['rpos_env'] ?? [], 'items', 'save_inventory') !== null) {
            $this->refuse(423, 'linked');
        }
        if (!Grants::has_module($this->db, $this->person_id, 'items')) {
            $this->refuse(403, 'grant');
        }
        $location_id = (int) ($json['location_id'] ?? 0);
        if (!isset($this->count_locations()[$location_id])) {
            $this->refuse(403, 'location');
        }
        $lines = is_array($json['lines'] ?? null) ? array_slice($json['lines'], 0, 200) : [];
        if ($lines === []) {
            $this->refuse(400, 'lines');
        }
        $model = mb_substr((string) $this->phone['model'], 0, 40);
        $note = mb_substr(trim((string) (is_scalar($json['note'] ?? null) ? $json['note'] : '')), 0, 200);
        $comment = Lang::line('rpos_api_count_comment', $model !== '' ? $model : 'Android') . ($note !== '' ? ' · ' . $note : '');
        $store = new Item_store($this->db, $this->person_id);
        $done = [];
        foreach ($lines as $line) {
            $item_id = (int) (is_array($line) ? ($line['item_id'] ?? 0) : 0);
            $counted = is_array($line) && is_numeric($line['counted'] ?? null) ? (string) $line['counted'] : null;
            $item = $item_id > 0 ? $store->item($item_id) : null;
            if ($item === null || (int) $item['deleted'] !== 0 || (int) $item['stock_type'] !== 0 || $counted === null || (float) $counted < 0) {
                $done[] = ['item_id' => $item_id, 'ok' => false, 'error' => 'line'];
                continue;
            }
            $now = (int) ($this->db->value('SELECT quantity FROM {item_quantities} WHERE item_id = :i AND location_id = :l', ['i' => $item_id, 'l' => $location_id]) ?? 0);
            $want = (int) round((float) $counted * 1000);
            $change = $want - $now;
            if ($change === 0) {
                $done[] = ['item_id' => $item_id, 'ok' => true, 'before' => $now / 1000, 'after' => $now / 1000, 'change' => 0];
                continue;
            }
            // the change exactly, in thousandths ("-3.000"), not the shop's display rounding
            $text = ($change < 0 ? '-' : '') . intdiv(abs($change), 1000) . '.' . str_pad((string) (abs($change) % 1000), 3, '0', STR_PAD_LEFT);
            $result = $store->adjust($item_id, $location_id, $text, $comment);
            $done[] = $result === null
                ? ['item_id' => $item_id, 'ok' => false, 'error' => 'line']
                : ['item_id' => $item_id, 'ok' => true, 'before' => $result['old'] / 1000, 'after' => $result['total'] / 1000, 'change' => $result['change'] / 1000];
        }
        $this->answer(['lines' => $done]);
    }

    /** @return array{id: int, name: string, first_name: string} */
    private function person(int $id): array
    {
        $row = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :id', ['id' => $id]) ?? [];

        return ['id' => $id, 'name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')), 'first_name' => (string) ($row['first_name'] ?? '')];
    }

    /** @return array{name: string, slug: string, language: string} */
    private function shop(): array
    {
        return ['name' => AppConfig::get('company'), 'slug' => defined('RPOS_TENANT') ? RPOS_TENANT : '', 'language' => Lang::code()];
    }

    /**
     * The branches (not archived) where the person sells or keeps the items
     * @return list<array{location_id: int, name: string}>
     */
    private function branches(): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT sl.location_id, sl.location_name FROM {stock_locations} sl
             JOIN {permissions} p ON p.location_id = sl.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND (p.permission_id LIKE 'items%' OR p.permission_id LIKE 'sales%' OR p.permission_id LIKE 'receivings%') AND sl.deleted = 0
             ORDER BY sl.location_id",
            ['person' => $this->person_id]
        );

        return array_map(static fn (array $r): array => ['location_id' => (int) $r['location_id'], 'name' => (string) $r['location_name']], $rows);
    }

    /** The branches whose stock the person may change: Items' own rule (modules/items Items::locations) */
    private function count_locations(): array
    {
        $rows = $this->db->select(
            "SELECT DISTINCT sl.location_id, sl.location_name FROM {stock_locations} sl
             JOIN {permissions} p ON p.location_id = sl.location_id
             JOIN {grants} g ON g.permission_id = p.permission_id
             WHERE g.person_id = :person AND p.permission_id LIKE 'items%' AND sl.deleted = 0",
            ['person' => $this->person_id]
        );

        return array_column($rows, 'location_name', 'location_id');
    }

    private function answer(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function refuse(int $status, string $error): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $key = 'rpos_api_error_' . $error;
        $text = Lang::line($key);
        echo json_encode(['ok' => false, 'error' => $error, 'message' => $text === $key ? Lang::line('rpos_api_error_other') : $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
