<?php
use Radiance\AppConfig;
use Radiance\Grants;
use Radiance\Lang;
use Radiance\Phones;

require_once dirname(__DIR__) . '/items/Item_store.php';
require_once dirname(__DIR__) . '/items/Item_rules.php';
require_once dirname(__DIR__) . '/notices/lib/Notice_links.php';

/**
 * Radiance Kasama, the phone app (#172; docs/android/DESIGN.md): its JSON API, /api/v1/<what>. No session, no
 * CSRF token and no sign-in (modules/guard lets "api" through): the phone links once with a one-time code its own
 * person shows in their Profile (core/Phones, #194), an owner or admin approves it, and every later request is signed
 * by the phone's own hardware key and checked here first. A phone still waiting for approval is refused everything
 * (403 phone_waiting). The person's own grants decide everything, as on their pages; the shop's mode (maintenance,
 * closed) and linked mode apply as they do there.
 *
 *   GET  api/v1/link?code=   a short page for a camera that opened the QR without the app
 *   POST api/v1/link         {code, public_key, chain[], model, android, app_version} → {phone_id, person, shop, attested,
 *                            waiting}: while it waits, the owners and admins get a notice and a phone alert to approve it
 *   GET  api/v1/me           the person, the shop, their branches and what they may do here; can.time_clock: whether
 *                            the shop's time clock is on (#210, Settings > Time clock), so the app shows its Time clock
 *   POST api/v1/scan         {code, to: register|receiving} → the code goes to that screen on their PC (#47's queue)
 *   GET  api/v1/item?code=   the item of a barcode: name, price, stock in their branches
 *   POST api/v1/count        {location_id, lines: [{item_id, counted}], note} → Update stock's own change for each line
 *   GET  api/v1/today        Home's Today for this person, as Home shows it (their own sales, or the shop's; the week;
 *                            low stock; unread notices and chat), from Home's own figures (modules/home)
 *   GET  api/v1/clock        the time clock (#173): what the next punch is, today's punches, the branches with a clock
 *   POST api/v1/punch        {qr, kind?, lat, lng, accuracy, age, mock} → a time in or out (core/TimeClock checks it all)
 *   POST api/v1/clock_spot   {location_id, lat, lng, accuracy, radius?} → the branch's spot, from a phone standing there
 *                            (the Settings grant)
 *                            The shop's time clock off (#210): clock, punch and clock_spot refused, 409 clock_off; the
 *                            admin's Time clock off for the shop (#326, core/Features): 403 feature_off {feature} first.
 *                            me says features.off: the features the admin has off, as the sync's pull
 * Answers: 200 {"ok":true,...}; a refusal {"ok":false,"error":"<word>","message":"<the shop's language>"} with 400,
 * 401 (not linked or not signed), 403 (a grant), 404, 409, 410 (retired), 423 (linked mode), 503 (maintenance).
 * Radiance Kasama retired (#344, core/Phones::RETIRED): every route, linking too, signed or not, answers 410
 * {"ok":false,"error":"kasama_retired","message":"<the shop's language>"} before anything else, and nothing is read
 * or kept; the app shows that message on its Home (and on its Link screen) with Try again. A camera that opens a link
 * QR gets the same words as a page.
 */
class Api extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;
    /** @var array<string, mixed> */
    private array $phone = [];

    public function v1(): void
    {
        // no session for the phone: no cookie set, no session file kept; a browser's own session on this shop is only
        // let go unwritten (session_abort), never destroyed, so a link to /api/v1/... never signs a cashier out
        if (session_status() === PHP_SESSION_ACTIVE) {
            $sent = $_COOKIE[session_name()] ?? null;
            if (is_string($sent) && $sent === session_id()) {
                session_abort();
            } else {
                session_destroy();
            }
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
        header('Cache-Control: no-store');
        $this->db = new Db();
        AppConfig::load($this->db);
        date_default_timezone_set(AppConfig::get('timezone', 'Asia/Manila') ?: 'Asia/Manila');
        Lang::use(Lang::code() ?: 'en-US');
        Lang::load('rpos_api');
        $what = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        // Radiance Kasama is retired (#344): every route refuses plainly, before the shop's mode, the signature or the body
        if (Phones::RETIRED) {
            $this->retired($method === 'GET' && $what === 'link');
        }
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
        // a phone waiting for an owner's or admin's approval (#194) does nothing for the shop yet
        if ((int) ($this->phone['waiting'] ?? 0) === 1) {
            $this->refuse(403, 'phone_waiting');
        }
        $json = $body === '' ? [] : json_decode($body, true);
        if (!is_array($json)) {
            $this->refuse(400, 'body');
        }
        match ($method . ' ' . $what) {
            'GET me' => $this->me(),
            'POST scan' => $this->scan($json),
            'GET item' => $this->item(),
            'POST count' => $this->count($json),
            'GET today' => $this->today(),
            'GET clock' => $this->clock(),
            'POST punch' => $this->punch($json),
            'POST clock_spot' => $this->clock_spot($json),
            'POST push' => $this->push($json),
            default => $this->refuse(404, 'unknown'),
        };
    }

    /**
     * Radiance Kasama is retired (#344, core/Phones::RETIRED): 410 kasama_retired, the app's JSON; a camera that opened a
     * link QR (GET link, $page) the same words as a short page
     */
    private function retired(bool $page): never
    {
        // in the shop's language: modules/guard sets none for the API, and Lang::load() reads a file once, in the language
        // of its first load, so Lang::in()
        $code = \Guard::language_code($this->db, 0);
        $text = Lang::in($code, 'rpos_api', 'rpos_api_error_kasama_retired');
        http_response_code(410);
        if (!$page) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'kasama_retired', 'message' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $title = rpos_e(Lang::in($code, 'rpos_api', 'rpos_api_link_title'));
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . $title . '</title>'
            . '<body style="font: 16px/1.5 system-ui, sans-serif; max-width: 32em; margin: 3em auto; padding: 0 1em; color: #1e293b">'
            . '<h1 style="font-size: 20px">' . $title . '</h1><p data-rpos-api-retired>' . rpos_e($text) . '</p></body>';
        exit;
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
        $db = $this->db;
        $r = Phones::link($this->db, $json, Phones::signers($live), new DateTimeImmutable('now'), null, null, $live ? [Phones::PACKAGE] : [Phones::PACKAGE, Phones::PACKAGE . '.debug'],
            static fn (int $person_id): bool => Phones::needs_approval($db, $person_id));
        if (!$r['ok']) {
            $this->refuse(in_array($r['error'], ['code_used', 'code_expired'], true) ? 409 : 400, (string) $r['error']);
        }
        $person = $this->person((int) $r['person_id']);
        $model = mb_substr(trim((string) ($json['model'] ?? '')), 0, 80);
        \Radiance\Activity::log($this->db, 'phone.linked', 'rpos_phones', (string) $r['phone_id'],
            trim($person['name'] . ' · ' . $model . ' · ' . ($r['attested'] !== '' ? $r['attested'] : 'not proven: ' . $r['reason'])), null, null, (int) $r['person_id']);
        if ($r['waiting']) {
            $this->tell_approvers((int) $r['phone_id'], (int) $r['person_id'], $person['name'], $model);
        } else {
            // an owner or admin with no one else to approve it (the owner's dialog): approved at once, noted here
            \Radiance\Activity::log($this->db, 'phone.approved_alone', 'rpos_phones', (string) $r['phone_id'], trim($person['name'] . ' · ' . $model, ' ·'), null, null, (int) $r['person_id']);
        }
        $this->answer([
            'phone_id' => $r['phone_id'],
            'person' => $person,
            'shop' => $this->shop(),
            'attested' => $r['attested'],
            'attestation' => $r['attested'] === '' ? $r['reason'] : 'ok',
            'waiting' => $r['waiting'],
        ]);
    }

    /**
     * A phone waits for approval (#194; the owner's dialog: "Notice + phone alert"): a notice to the people who may
     * approve it (the Employees permission, never the person themself or Radiance support), live on their board, and
     * an alert on their own phones. One notice in the shop's language; each alert in its reader's own. The notice
     * carries its place (#207, Notice_links): its button opens Office > Phones with this phone's person ringed.
     */
    private function tell_approvers(int $phone_id, int $person_id, string $name, string $model): void
    {
        $approvers = Phones::approvers($this->db, $person_id);
        if ($approvers === []) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $shop = AppConfig::get('language_code', 'en-US') ?: 'en-US';
        $title = Lang::in($shop, 'rpos_phones', 'rpos_phones_notice_title', $name);
        $message = Lang::in($shop, 'rpos_phones', 'rpos_phones_notice_message', $name, $model !== '' ? $model : '?');
        $this->db->transaction(static function (object $db) use ($approvers, $phone_id, $name, $title, $message, $now): void {
            $notice_id = $db->insert('notices', [
                'category' => 'SYSTEM', 'title' => mb_substr($title, 0, 255), 'message' => $message, 'stock_location' => -1,
                'acknowledgeable' => 0, 'acknowledgement_type' => 'NONE', 'created_at' => $now, 'updated_at' => $now,
            ] + Notice_links::target('phones', $phone_id));
            foreach ($approvers as $id) {
                $db->insert('notice_persons', ['notice_id' => $notice_id, 'person_id' => $id]);
            }
            \Radiance\Events::emit_with_badges($db, $approvers, 'notice', ['notice_id' => $notice_id, 'title' => \Radiance\Events::plain($title), 'new' => true], $now);
            \Radiance\Push::add($db, $approvers, 'phone_waiting', static fn (string $l): array => [
                Lang::in($l, 'rpos_push', 'rpos_push_phone_waiting_title'), Lang::in($l, 'rpos_push', 'rpos_push_phone_waiting_body', $name),
            ], 'phones', 'phone-waiting-' . $phone_id, $now);
        });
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
                // the shop's time clock on (#210): the app's Time clock is shown only then (never while the admin has it off, #326)
                'time_clock' => \Radiance\TimeClock::on($this->db),
            ],
            // the features the admin has off for the shop (#326, core/Features), as the sync's pull says them
            'features' => ['off' => \Radiance\Features::off_list()],
            // the branches whose stock they may count (Items' own rule)
            'count_branches' => array_map(static fn (int|string $id, string $name): array => ['location_id' => (int) $id, 'name' => $name], array_keys($this->count_locations()), array_values($this->count_locations())),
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
     * as the inventory dialog makes it (#57: stock changes only by receiving or Update stock), with the reason Count and
     * the phone and its note as remarks ("Count: Counted on the phone (Pixel 9) · shelf A", #199); the Items grant and
     * the branch's, as there; refused in linked mode, as there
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
            $result = $store->adjust($item_id, $location_id, $text, Stock_reasons::COUNT, $comment);
            $done[] = $result === null
                ? ['item_id' => $item_id, 'ok' => false, 'error' => 'line']
                : ['item_id' => $item_id, 'ok' => true, 'before' => $result['old'] / 1000, 'after' => $result['total'] / 1000, 'change' => $result['change'] / 1000];
        }
        $this->answer(['lines' => $done]);
    }

    /** Home's Today for this person, the panels they have there (Home_dashboard::panels), figures as Home makes them */
    private function today(): void
    {
        require_once dirname(__DIR__) . '/home/lib/Home_dashboard.php';
        require_once dirname(__DIR__) . '/home/lib/Home_remittance.php';
        $today = date('Y-m-d');
        $decimals = (int) AppConfig::get('currency_decimals', '2');
        $peso = static fn (int $centavos): string => \Radiance\Money::format($centavos);
        $panels = Home_dashboard::panels($this->db, $this->person_id);
        $out = ['date' => $today, 'panels' => $panels];
        if (in_array('today', $panels, true)) {
            $remittance = new Home_remittance($this->db);
            $total = (int) array_sum(array_column($remittance->branches($this->person_id, $today, $today, $decimals), 'sale_price'));
            $out['mine'] = ['amount' => $total, 'text' => $peso($total), 'sales' => count(array_unique(array_column($remittance->sales($this->person_id, $today, $today), 'sale_id')))];
        }
        if (in_array('shop_today', $panels, true) || in_array('sales_week', $panels, true)) {
            try {
                $week = Home_dashboard::week_sales(\Radiance\Reports::run('summary_sales', ['start_date' => Home_dashboard::first_day($today), 'end_date' => $today, 'sale_type' => 'complete', 'location_id' => 'all']), $today);
                $last = end($week) ?: ['amount' => 0, 'sales' => 0];
                $out['shop'] = ['amount' => (int) $last['amount'], 'text' => $peso((int) $last['amount']), 'sales' => (int) $last['sales']];
                $out['week'] = array_map(static fn (array $d): array => $d + ['text' => $peso((int) $d['amount'])], $week);
            } catch (\RuntimeException $e) {
                $out['shop'] = null;
            }
        } elseif (in_array('my_week', $panels, true)) {
            $out['week'] = array_map(static fn (array $d): array => $d + ['text' => $peso((int) $d['amount'])], Home_dashboard::my_week(new Home_remittance($this->db), $this->person_id, $today, $decimals));
        }
        if (in_array('low_stock', $panels, true)) {
            $low = (new Home_dashboard($this->db))->low_stock();
            $out['low_stock'] = ['count' => $low['count'], 'items' => array_map(static fn (array $r): array => ['name' => $r['name'], 'quantity' => \Radiance\Money::format_quantity($r['quantity']), 'branch' => $r['location_name']], array_slice($low['rows'], 0, 5))];
        }
        $out['unread'] = \Radiance\Badges::counts($this->db, $this->person_id);
        $this->answer($out);
    }

    /** The time clock for this person: the next punch, today's, and the branches that have a clock */
    private function clock(): void
    {
        $this->clock_on();
        $now = time();
        $today = [];
        foreach ($this->db->select('SELECT p.kind, p.at, l.location_name FROM {rpos_punches} p LEFT JOIN {stock_locations} l ON l.location_id = p.location_id WHERE p.person_id = :p AND p.at >= :day ORDER BY p.punch_id', ['p' => $this->person_id, 'day' => date('Y-m-d 00:00:00', $now)]) as $r) {
            $today[] = ['kind' => (string) $r['kind'], 'at' => (string) $r['at'], 'time' => date(str_replace(':s', '', AppConfig::get('timeformat', 'h:i A')), strtotime((string) $r['at'])), 'branch' => (string) $r['location_name']];
        }
        $branches = [];
        foreach ($this->db->select('SELECT l.location_id, l.location_name, s.radius FROM {stock_locations} l LEFT JOIN {rpos_clock_spots} s ON s.location_id = l.location_id WHERE l.deleted = 0 ORDER BY l.location_id') as $r) {
            $branches[] = ['location_id' => (int) $r['location_id'], 'name' => (string) $r['location_name'], 'clock' => \Radiance\TimeClock::has_pc($this->db, (int) $r['location_id'], $now), 'spot' => $r['radius'] !== null];
        }
        $this->answer([
            'proven' => in_array($this->phone['attested'], ['tee', 'strongbox'], true),
            'next' => \Radiance\TimeClock::next_kind($this->db, $this->person_id, $now),
            'today' => $today,
            'branches' => $branches,
            'can_set_spot' => Grants::has_module($this->db, $this->person_id, 'config'),
        ]);
    }

    private function punch(array $json): void
    {
        $this->clock_on();
        $key = \Radiance\TimeClock::key();
        if ($key === '') {
            $this->refuse(409, 'no_clock');
        }
        // the phone's public address: the Wi-Fi proof when it has no usable location (#203)
        $r = \Radiance\TimeClock::punch($this->db, defined('RPOS_TENANT') ? RPOS_TENANT : '', $this->phone, $json, time(), $key, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!$r['ok']) {
            $this->cheat_alert((string) $r['error'], (int) ($r['location_id'] ?? 0), isset($r['distance']) ? (int) $r['distance'] : null);
            $this->refuse(403, (string) $r['error'], isset($r['distance']) ? [\Radiance\TimeClock::far((int) $r['distance'])] : []);
        }
        \Radiance\Activity::log($this->db, $r['kind'] === 'in' ? 'clock.punch_in' : 'clock.punch_out', 'rpos_punches', (string) $r['punch_id'], $this->person($this->person_id)['name'] . ' · ' . $r['at'], null, null, $this->person_id);
        $branch = (string) ($this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l', ['l' => $r['location_id']]) ?? '');
        $this->answer([
            'kind' => $r['kind'],
            'at' => $r['at'],
            'time' => date(str_replace(':s', '', AppConfig::get('timeformat', 'h:i A')), strtotime($r['at'])),
            'branch' => $branch,
            'proof' => $r['proof'] ?? 'location',
            'message' => Lang::line($r['kind'] === 'in' ? 'rpos_api_punched_in' : 'rpos_api_punched_out', date(str_replace(':s', '', AppConfig::get('timeformat', 'h:i A')), strtotime($r['at'])), $branch)
                . (($r['proof'] ?? 'location') === 'wifi' ? ' ' . Lang::line('rpos_api_punched_wifi') : ''),
        ]);
    }

    /**
     * The phone's Firebase token for the alerts (#175, core/Push; "" stops them); {"test": true} also sends this phone
     * a test alert
     */
    private function push(array $json): void
    {
        $token = is_string($json['token'] ?? null) ? $json['token'] : null;
        if ($token === null || !\Radiance\Push::token($this->db, (int) $this->phone['phone_id'], $token)) {
            $this->refuse(400, 'push_token');
        }
        $queued = 0;
        if ($token !== '' && !empty($json['test'])) {
            $queued = \Radiance\Push::add($this->db, [$this->person_id], 'test', static fn (string $l): array => [Lang::in($l, 'rpos_push', 'rpos_push_test_title'), Lang::in($l, 'rpos_push', 'rpos_push_test_body')], '', 'test', date('Y-m-d H:i:s'));
        }
        $this->answer(['alerts' => $token !== '', 'test' => $queued > 0]);
    }

    /**
     * The phone alert of a refused punch that looks like cheating (#175; owner, 2026-10-31: "Time-clock cheating
     * tries"): far from the shop, an old or forged QR, a fake location, a phone that can't prove its key; not a weak
     * or late GPS fix. To the people with Employees (the timesheet's), once per person per 10 minutes.
     */
    private function cheat_alert(string $error, int $location_id, ?int $distance): void
    {
        $cheats = ['far', 'qr_expired', 'qr', 'mock', 'not_proven'];
        if (!in_array($error, $cheats, true)) {
            return;
        }
        $args = ['p' => $this->person_id, 'since' => date('Y-m-d H:i:s', time() - 600)];
        foreach ($cheats as $i => $c) {
            $args['c' . $i] = $c;
        }
        // this refusal is in the table already: one more in the 10 minutes means an alert went out for it
        if ((int) $this->db->value('SELECT COUNT(*) FROM {rpos_punch_refusals} WHERE person_id = :p AND at >= :since AND reason IN (:c0, :c1, :c2, :c3, :c4)', $args) > 1) {
            return;
        }
        $to = \Radiance\Push::with_grant($this->db, 'employees', [$this->person_id]);
        if ($to === []) {
            return;
        }
        $name = $this->person($this->person_id)['name'];
        $branch = (string) ($this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l', ['l' => $location_id]) ?? '');
        $far = $distance === null ? '' : \Radiance\TimeClock::far($distance);
        \Radiance\Push::add($this->db, $to, 'clock_cheat', static fn (string $l): array => [
            Lang::in($l, 'rpos_push', 'rpos_push_clock_title', $name),
            Lang::in($l, 'rpos_push', 'rpos_push_clock_' . $error, ...($error === 'far' ? [$far, $branch] : [$branch])),
        ], 'timesheet', 'clock_cheat-' . $this->person_id, date('Y-m-d H:i:s'));
    }

    /** The branch's spot, set from the phone of the owner or an admin standing there (a fix within 50 m) */
    private function clock_spot(array $json): void
    {
        $this->clock_on();
        if (!Grants::has_module($this->db, $this->person_id, 'config')) {
            $this->refuse(403, 'grant');
        }
        $location_id = (int) ($json['location_id'] ?? 0);
        if ((int) $this->db->value('SELECT COUNT(*) FROM {stock_locations} WHERE location_id = :l AND deleted = 0', ['l' => $location_id]) === 0) {
            $this->refuse(404, 'location');
        }
        $lat = is_numeric($json['lat'] ?? null) ? (float) $json['lat'] : null;
        $lng = is_numeric($json['lng'] ?? null) ? (float) $json['lng'] : null;
        $accuracy = is_numeric($json['accuracy'] ?? null) ? (float) $json['accuracy'] : 999.0;
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || !empty($json['mock'])) {
            $this->refuse(400, 'no_location');
        }
        if ($accuracy > 50) {
            $this->refuse(409, 'weak_location');
        }
        $radius = (int) ($json['radius'] ?? \Radiance\TimeClock::RADIUS);
        \Radiance\TimeClock::set_spot($this->db, $location_id, $lat, $lng, $radius, $this->person_id, date('Y-m-d H:i:s'));
        \Radiance\Activity::log($this->db, 'clock.spot_set', 'stock_locations', (string) $location_id, round($lat, 5) . ', ' . round($lng, 5) . ' · ' . max(30, min(1000, $radius)) . ' m', null, null, $this->person_id);
        $this->answer(['location_id' => $location_id, 'radius' => max(30, min(1000, $radius))]);
    }

    /**
     * The shop's time clock is off (#210, Settings > Time clock): the phone's time clock is refused, said plainly, and
     * nothing is kept (no punch, no refusal, no spot)
     */
    private function clock_on(): void
    {
        // the admin has the time clock off for the shop (#326, core/Features): it isn't the shop's at all
        if (!\Radiance\Features::on('time_clock')) {
            $this->refuse(403, 'feature_off', [\Radiance\Features::name('time_clock')], ['feature' => 'time_clock']);
        }
        if (!\Radiance\TimeClock::on($this->db)) {
            $this->refuse(409, 'clock_off');
        }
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

    /** @param array<string, mixed> $extra fields sent with the refusal (feature_off: which feature) */
    private function refuse(int $status, string $error, array $args = [], array $extra = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $key = 'rpos_api_error_' . $error;
        $text = Lang::line($key, ...$args);
        echo json_encode(['ok' => false, 'error' => $error, 'message' => $text === $key ? Lang::line('rpos_api_error_other') : $text] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
