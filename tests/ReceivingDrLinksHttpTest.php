<?php
use PHPUnit\Framework\TestCase;

/*
 * A receiving's DR (#205; owner, 2026-11-01: "dapat per receiving sya") through the web server: under a receiving's
 * receipt, its DR panel; none yet: the empty state, with Attach its DR for whoever may (the person who made it in its
 * first 24 hours, the owner / admin, whoever may change receivings) and who can for anyone else; the refusals (someone
 * else's receiving, an old one, no receivings, no such receiving, no CSRF token); then Attach its DR step by step (the
 * photos, the lines skipped, its number and date from the receiving), never sent for approval, saved on the receiving
 * with NO stock moving, and the receipt showing it: its number, its page small and full size, its draft; the Edit
 * dialog's DR line. Synthetic figures, a made-up supplier.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ReceivingDrLinksHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;
    /** RECV 1's day (made by ivan an hour ago) */
    private static string $day = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !function_exists('imagepng')) {
            return;
        }
        date_default_timezone_set('Asia/Manila');
        self::$slug = 'rpos-drlinks-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'DR Links Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $db->exec("UPDATE app_config SET value = 'Asia/Manila' WHERE key = 'timezone'");
        self::$db = $db;
        self::seed($db);
        self::$server = [proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/dev/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        ), $pipes];
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server[0]);
            proc_close(self::$server[0]);
        }
        self::$db = null;
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open, curl and GD');
        }
    }

    /**
     * ivan (3) and rita (5) receive at the shop's branch, kim (4) sells only; a supplier (20); RECV 1 made by ivan an
     * hour ago, RECV 2 made by ivan three days ago, both by hand (no DR)
     */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $person = static function (int $id, string $first, string $last) use ($row): void {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        };
        foreach ([3 => ['Ivan', 'Santos', 'ivan'], 4 => ['Kim', 'Cruz', 'kim'], 5 => ['Rita', 'Reyes', 'rita']] as $id => [$first, $last, $user]) {
            $person($id, $first, $last);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        foreach ([[3, 'receivings'], [3, 'receivings_stock'], [5, 'receivings'], [5, 'receivings_stock'], [4, 'sales'], [4, 'sales_stock']] as [$id, $permission]) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT ?, ?, 'home' WHERE EXISTS (SELECT 1 FROM permissions WHERE permission_id = ?)")->execute([$permission, $id, $permission]);
        }
        $person(20, 'Pedro', 'Garcia');
        $row('suppliers', ['person_id' => 20, 'company_name' => 'SAMPLE DISTRIBUTION INC', 'agency_name' => '', 'account_number' => null, 'deleted' => 0, 'category' => 0]);
        $row('items', ['item_id' => 1, 'name' => 'SAMPLEGESIC 500MG TABLET', 'category' => 'MED', 'description' => '', 'cost_price' => 450, 'unit_price' => 600, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'receiving_quantity' => 1000]);
        $row('item_quantities', ['item_id' => 1, 'location_id' => 1, 'quantity' => 20000]);
        foreach ([1 => time() - 3600, 2 => time() - 3 * 86400] as $id => $at) {
            $when = date('Y-m-d H:i:s', $at);
            self::$day = $id === 1 ? substr($when, 0, 10) : self::$day;
            $row('receivings', ['receiving_id' => $id, 'receiving_time' => $when, 'supplier_id' => 20, 'employee_id' => 3, 'comment' => '', 'payment_type' => 'Cash', 'reference' => '20457' . $id . '7']);
            $row('receivings_items', ['receiving_id' => $id, 'item_id' => 1, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => 10000, 'item_cost_price' => 450,
                'item_unit_price' => 600, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
            $row('inventory', ['trans_items' => 1, 'trans_user' => 3, 'trans_date' => $when, 'trans_comment' => 'RECV ' . $id, 'trans_location' => 1, 'trans_inventory' => 10000]);
        }
    }

    public function test_the_receipt_shows_its_dr_panel_and_who_may_attach_its_dr(): void
    {
        [$ivan] = self::sign_in('ivan', 'ivan-password');
        // RECV 1, made by ivan an hour ago: none yet, and the next step for him is to attach it
        [$status, , $receipt] = self::request($ivan, 'GET', 'receivings/receipt/1');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-dr-panel"', $receipt);
        $this->assertStringContainsString('id="rpos-dr-panel-empty"', $receipt);
        $this->assertStringContainsString('No DR is on this receiving yet.', $receipt);
        $this->assertMatchesRegularExpression('#<a href="[^"]*receiving_drafts/attach/1" class="tw-btn tw-btn-primary" id="rpos-dr-panel-attach"><span class="glyphicon glyphicon-paperclip rpos-icon" aria-hidden="true"></span>Attach its DR</a>#', $receipt);
        $this->assertStringContainsString('id="rpos-recv-attach-dr"', $receipt, 'the button at the top too');
        $this->assertStringNotContainsString('supplier_papers/add', $receipt, 'no longer filed in Supplier papers');
        // RECV 2, three days old: he may not; the panel says who can
        [, , $old] = self::request($ivan, 'GET', 'receivings/receipt/2');
        $this->assertStringContainsString('id="rpos-dr-panel-empty"', $old);
        $this->assertStringNotContainsString('receiving_drafts/attach/2', $old);
        $this->assertStringContainsString('or the person who made this receiving (within its first 24 hours) can attach its DR.', $old);
        // rita did not make it
        [$rita] = self::sign_in('rita', 'rita-password');
        [, , $hers] = self::request($rita, 'GET', 'receivings/receipt/1');
        $this->assertStringNotContainsString('receiving_drafts/attach/1', $hers);
        // the owner may, any time; the Edit dialog says it has none and offers it
        [$owner] = self::sign_in('manager', 'manager-password');
        [, , $mine] = self::request($owner, 'GET', 'receivings/receipt/2');
        $this->assertStringContainsString('receiving_drafts/attach/2', $mine);
        [$status, , $dialog] = self::request($owner, 'GET', 'receivings/edit/2', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="receiving_dr"', $dialog);
        $this->assertStringContainsString('receiving_drafts/attach/2', $dialog);
    }

    public function test_attaching_is_refused_to_who_may_not(): void
    {
        [$ivan, $ivan_csrf] = self::sign_in('ivan', 'ivan-password');
        [$status, , $page] = self::request($ivan, 'GET', 'receiving_drafts/attach/2');
        $this->assertSame(403, $status, 'his own, but past its first 24 hours');
        $this->assertStringContainsString('or the person who made RECV 2 (within its first 24 hours) can attach its DR.', html_entity_decode($page, ENT_QUOTES));
        $this->assertSame(403, self::request($ivan, 'POST', 'receiving_drafts/create', ['csrf_token' => $ivan_csrf, 'attach_to' => '2', 'supplier_id' => '20'])[0]);
        $this->assertSame(404, self::request($ivan, 'GET', 'receiving_drafts/attach/99')[0], 'no such receiving');
        $this->assertSame(403, self::request($ivan, 'POST', 'receiving_drafts/create', ['attach_to' => '1', 'supplier_id' => '20'])[0], 'no CSRF token');
        [$rita, $rita_csrf] = self::sign_in('rita', 'rita-password');
        $this->assertSame(403, self::request($rita, 'GET', 'receiving_drafts/attach/1')[0], 'someone else\'s receiving');
        $this->assertSame(403, self::request($rita, 'POST', 'receiving_drafts/create', ['csrf_token' => $rita_csrf, 'attach_to' => '1', 'supplier_id' => '20'])[0]);
        [$kim] = self::sign_in('kim', 'kim-password');
        $this->assertSame(403, self::request($kim, 'GET', 'receiving_drafts/attach/1')[0], 'no receivings at all');
        $this->assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM rpos_receiving_drafts WHERE attach_to IN (1, 2) AND status <> 'attached'")->fetchColumn(), 'nothing started');
    }

    public function test_ivan_attaches_its_dr_to_the_receiving_he_made_and_no_stock_moves(): void
    {
        $count = static fn (string $sql): int => (int) self::$db->query($sql)->fetchColumn();
        $before = [$count('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1'), $count('SELECT COUNT(*) FROM receivings'), $count('SELECT COUNT(*) FROM inventory')];
        [$ivan, $csrf] = self::sign_in('ivan', 'ivan-password');
        [$status, , $start] = self::request($ivan, 'GET', 'receiving_drafts/attach/1');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Attach its DR · RECV 1', html_entity_decode($start, ENT_QUOTES));
        $this->assertStringContainsString('name="attach_to" value="1"', $start);
        $this->assertMatchesRegularExpression('/<option value="20" selected/', $start, "the receiving's supplier");
        $this->assertStringNotContainsString('name="location_id"', $start, "the receiving's branch");
        $this->assertStringContainsString('Number, date, attach', $start, 'the last step');

        // the photos: a draft to attach, started from the receiving's reference and day
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/create', ['csrf_token' => $csrf, 'attach_to' => '1', 'supplier_id' => '20', 'photos[0]' => self::photo()]);
        $this->assertSame(302, $status);
        $id = $count("SELECT MAX(draft_id) FROM rpos_receiving_drafts WHERE attach_to = 1");
        $this->assertStringContainsString('receiving_drafts/edit/' . $id . '?step=lines', $headers['location'] ?? '');
        $draft = self::$db->query('SELECT * FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['draft', 1, '2045717', self::$day, 1, 3, 0], [$draft['status'], (int) $draft['location_id'], $draft['dr_no'], $draft['dr_date'], (int) $draft['attach_to'], (int) $draft['created_by'], (int) $draft['paper_id']]);
        $page = $count('SELECT page_id FROM rpos_receiving_draft_pages WHERE draft_id = ' . $id);
        // Attach its DR again continues the one started
        [$status, $headers] = self::request($ivan, 'GET', 'receiving_drafts/attach/1');
        $this->assertSame(302, $status);
        $this->assertStringContainsString('receiving_drafts/edit/' . $id . '?step=photos', $headers['location'] ?? '');
        // the lines may be skipped
        [, , $lines] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=lines');
        $this->assertMatchesRegularExpression('#href="[^"]*receiving_drafts/edit/' . $id . '\?step=submit" class="tw-btn tw-btn-default" id="rpos-drafts-skip-lines">#', $lines);
        // its number and date: ready to attach, never offered for approval
        [$status, , $last] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=submit');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-drafts-attach"', $last);
        $this->assertStringContainsString('Attach to RECV 1', $last);
        $this->assertStringContainsString('It is ready to attach.', $last);
        $this->assertStringContainsString('Attaching moves no stock and needs no approval', $last);
        $this->assertStringNotContainsString('name="go" value="submit"', $last);
        $this->assertMatchesRegularExpression('/name="dr_no"[^>]*value="2045717"/', $last);
        // sent for approval anyway (an old page): refused, it stays to attach
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/submit/' . $id, ['csrf_token' => $csrf]);
        $this->assertSame(302, $status);
        $this->assertStringContainsString('step=submit', $headers['location'] ?? '');
        $this->assertSame('draft', self::$db->query('SELECT status FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetchColumn());

        // attached: on the receipt, no stock moved
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/header/' . $id, ['csrf_token' => $csrf, 'step' => 'submit', 'go' => 'attach', 'dr_no' => '2045717', 'dr_date' => self::$day, 'instruction' => '']);
        $this->assertSame(302, $status);
        $this->assertStringEndsWith('receivings/receipt/1#rpos-dr-panel', $headers['location'] ?? '');
        $this->assertSame(['attached', 3], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, self::$db->query('SELECT status, submitted_by FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetch(PDO::FETCH_NUM)));
        $this->assertSame([['1', (string) $id, 'attached', '3']], array_map(static fn (array $r): array => array_map('strval', $r), self::$db->query('SELECT receiving_id, draft_id, how, linked_by FROM rpos_receiving_dr_links')->fetchAll(PDO::FETCH_NUM)));
        $this->assertSame($before, [$count('SELECT quantity FROM item_quantities WHERE item_id = 1 AND location_id = 1'), $count('SELECT COUNT(*) FROM receivings'), $count('SELECT COUNT(*) FROM inventory')], 'no stock moved, no receiving made');
        $this->assertSame(1, $count("SELECT COUNT(*) FROM rpos_activity WHERE action = 'receiving.draft.attached' AND person_id = 3"));
        [$status, , $receipt] = self::request($ivan, 'GET', 'receivings/receipt/1');
        $this->assertSame(200, $status);
        $text = html_entity_decode($receipt, ENT_QUOTES);
        $this->assertStringContainsString('DR 2045717 (SAMPLE DISTRIBUTION INC) is attached to RECV 1. No stock moved.', $text);
        $this->assertStringContainsString('<strong>2045717</strong>', $receipt);
        $this->assertStringContainsString('Attached afterwards', $receipt);
        $this->assertStringContainsString('SAMPLE DISTRIBUTION INC', $receipt);
        $this->assertMatchesRegularExpression('#<a href="[^"]*receiving_drafts/page_file/' . $page . '" target="_blank" rel="noopener"[^>]*>\s*<img src="[^"]*receiving_drafts/page_file/' . $page . '\?thumb=1"#', $receipt, 'small, opening full size');
        $this->assertStringContainsString('receiving_drafts/show/' . $id, $receipt);
        $this->assertStringContainsString('No lines were typed for this DR.', $receipt);
        $this->assertStringNotContainsString('id="rpos-dr-panel-empty"', $receipt);
        $this->assertStringNotContainsString('id="rpos-recv-attach-dr"', $receipt, 'it has its DR now');
        $this->assertStringContainsString('Attach another DR', $receipt);
        [, , $again] = self::request($ivan, 'GET', 'receivings/receipt/1');
        $this->assertStringNotContainsString('is attached to RECV 1', html_entity_decode($again, ENT_QUOTES), 'said once');
        [$status, $headers, $png] = self::request($ivan, 'GET', 'receiving_drafts/page_file/' . $page . '?thumb=1');
        $this->assertSame([200, 'image/png'], [$status, $headers['content-type'] ?? '']);
        $this->assertStringStartsWith("\x89PNG", $png);
        // the draft says what it is and opens its receiving; the drafts' list has it under its own tab
        [, , $show] = self::request($ivan, 'GET', 'receiving_drafts/show/' . $id);
        $this->assertStringContainsString('Attached, no stock', $show);
        $this->assertStringContainsString('receivings/receipt/1', $show);
        [, , $list] = self::request($ivan, 'GET', 'receiving_drafts?tab=attached');
        $this->assertStringContainsString('receiving_drafts/show/' . $id, $list);
        // the owner's Edit dialog names it
        [$owner] = self::sign_in('manager', 'manager-password');
        [, , $dialog] = self::request($owner, 'GET', 'receivings/edit/1', [], true);
        $this->assertMatchesRegularExpression('#receiving_drafts/show/' . $id . '"[^>]*>.*DR 2045717</a>#s', $dialog);
    }

    public function test_detailed_receivings_names_each_receivings_dr(): void
    {
        if (!is_executable(dirname(__DIR__) . '/bin/rpos-report')) {
            $this->markTestSkipped('no report engine at bin/rpos-report');
        }
        // a past DR loaded for RECV 2 (as tools/attach-historical-drs.php leaves it)
        self::$db->exec("INSERT INTO rpos_receiving_drafts (status, location_id, supplier_id, dr_no, ref_key, dr_date, created_by) VALUES ('historical', 1, 20, 'H-88', '88', '" . self::$day . "', 2)");
        $draft = (int) self::$db->lastInsertId();
        self::$db->exec("INSERT INTO rpos_receiving_dr_links (receiving_id, draft_id, how, linked_by, linked_at) VALUES (2, $draft, 'historical', 2, '" . date('Y-m-d H:i:s') . "')");
        [$owner] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($owner, 'GET', 'reports/detailed_receivings/' . date('Y-m-d', strtotime('-10 days')) . '/' . date('Y-m-d', strtotime('+1 day')) . '/all/all/0');
        $this->assertSame(200, $status, $page);
        $this->assertMatchesRegularExpression('#>2045727 <a href="[^"]*receiving_drafts/show/' . $draft . '" class="rpos-report-dr"[^>]*>DR H-88</a></td>#', $page, 'after its reference');
        $this->assertSame(1, substr_count($page, 'receiving_drafts/show/' . $draft . '"'));
    }

    private static function request(string $jar, string $method, string $path, array $post = [], bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $multipart = array_filter($post, static fn ($v): bool => $v instanceof CURLFile) !== [];
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
        }
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    /** [jar, CSRF token] of a person signed in */
    private static function sign_in(string $username, string $password): array
    {
        $jar = sys_get_temp_dir() . '/rpos-drlinks-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        [, , $home] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $t);

        return [$jar, $t[1] ?? ''];
    }

    /** a small PNG, as a phone's photo of a DR page would be */
    private static function photo(): CURLFile
    {
        $file = tempnam(sys_get_temp_dir(), 'rpos-dr-') . '.png';
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 240, 240, 230));
        imagepng($img, $file);

        return new CURLFile($file, 'image/png', 'DR page 1.png');
    }
}
