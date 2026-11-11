<?php
use PHPUnit\Framework\TestCase;

/*
 * Upload DR and its approval (#195, #196, modules/receiving_drafts) through the web server: the receiving screen offers
 * it; a receiver uploads a DR photo (a draft and its page; #205: not filed in Supplier papers), the browser's
 * reader sends the page's lines (read by the shop's DR parser), the check step picks the items and the DR is submitted;
 * nothing is in the stock yet; the receiver cannot approve (no grant: 403) and someone without receivings cannot even
 * open it (403); the owner approves and the stock moves through a receiving with the DR's supplier and number, and
 * that receiving carries its DR (#205: linked; its number, page and draft under its receipt). Synthetic figures, a
 * made-up supplier.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ReceivingDraftsHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static ?PDO $db = null;

    private const DR = [
        'SAMPLE DISTRIBUTION INC', 'Order No.: 2045001', 'Date: 03/18/2026', 'Instruction: PO 3', 'QTY DESCRIPTION LOT EXPIRE PRICE AMOUNT',
        '100 TAB SAMPLEGESIC 500MG TAB L0001 2027/11 4.50 450.00',
        '2 X 6 SAMPLE BALM 10G B0002 2027/09 216.00 432.00',
        'Page Total: 882.00', 'VAT Inclusive Running Total (PhP): 882.00',
    ];

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !function_exists('imagepng')) {
            return;
        }
        self::$slug = 'rpos-drafts-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Drafts Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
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

    /** ivan (3) receives at the shop's branch, kim (4) sells only; a supplier (20); two items */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $person = static function (int $id, string $first, string $last) use ($row): void {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        };
        foreach ([3 => ['Ivan', 'Santos', 'ivan'], 4 => ['Kim', 'Cruz', 'kim']] as $id => [$first, $last, $user]) {
            $person($id, $first, $last);
            $row('employees', ['username' => $user, 'password' => password_hash($user . '-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        foreach ([[3, 'receivings'], [3, 'receivings_stock'], [4, 'sales'], [4, 'sales_stock']] as [$id, $permission]) {
            $db->prepare("INSERT INTO grants (permission_id, person_id, menu_group) SELECT ?, ?, 'home' WHERE EXISTS (SELECT 1 FROM permissions WHERE permission_id = ?)")->execute([$permission, $id, $permission]);
        }
        $person(20, 'Pedro', 'Garcia');
        $row('suppliers', ['person_id' => 20, 'company_name' => 'SAMPLE DISTRIBUTION INC', 'agency_name' => '', 'account_number' => null, 'deleted' => 0, 'category' => 0]);
        foreach ([1 => ['SAMPLEGESIC 500MG TABLET', 450, 600], 2 => ['SAMPLE BALM 10G', 3600, 4500]] as $id => [$name, $cost, $srp]) {
            $row('items', ['item_id' => $id, 'name' => $name, 'category' => 'MED', 'description' => '', 'cost_price' => $cost, 'unit_price' => $srp, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0, 'receiving_quantity' => 1000]);
        }
    }

    public function test_a_dr_uploaded_read_checked_submitted_then_approved_by_the_owner_only(): void
    {
        [$ivan, $ivan_csrf] = self::sign_in('ivan', 'ivan-password');
        // the receiving screen offers it; the badge answers with the buttons
        [$status, , $register] = self::request($ivan, 'GET', 'receivings');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('receiving_drafts/badge', $register);
        [$status, , $badge] = self::request($ivan, 'GET', 'receiving_drafts/badge', [], true);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Upload DR', $badge);
        // the empty list says what to do next
        [, , $list] = self::request($ivan, 'GET', 'receiving_drafts');
        $this->assertStringContainsString('No DR has been uploaded yet.', html_entity_decode($list, ENT_QUOTES));
        [$status, , $upload] = self::request($ivan, 'GET', 'receiving_drafts/upload');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('name="photos[]"', $upload);

        // upload -> a draft with its page; the DR belongs to its receiving (#205), never filed in Supplier papers
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/create', ['csrf_token' => $ivan_csrf, 'location_id' => '1', 'supplier_id' => '20', 'photos[0]' => self::photo()]);
        $this->assertSame(302, $status);
        $id = (int) self::$db->query('SELECT MAX(draft_id) FROM rpos_receiving_drafts')->fetchColumn();
        $this->assertGreaterThan(0, $id);
        $this->assertStringContainsString('receiving_drafts/edit/' . $id . '?step=lines', $headers['location'] ?? '');
        $draft = self::$db->query('SELECT * FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['draft', 3, 20, 1], [$draft['status'], (int) $draft['created_by'], (int) $draft['supplier_id'], (int) $draft['location_id']]);
        $this->assertSame(0, (int) $draft['paper_id']);
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM rpos_supplier_papers')->fetchColumn());
        $page = (int) self::$db->query('SELECT page_id FROM rpos_receiving_draft_pages WHERE draft_id = ' . $id)->fetchColumn();
        [$status, $headers, $png] = self::request($ivan, 'GET', 'receiving_drafts/page_file/' . $page);
        $this->assertSame([200, 'image/png'], [$status, $headers['content-type'] ?? '']);
        $this->assertStringStartsWith("\x89PNG", $png);
        [$status, , $lines_step] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=lines');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('data-rpos-drafts-ocr', $lines_step);
        $this->assertMatchesRegularExpression('#data-bundle="[^"]*js/lib/ocr/rpos-ocr\.min\.js\?v=[0-9a-f]+" data-base="/rpos-ocr/v6-tiny/"#', $lines_step);

        // the browser's reader sends the page's lines: the shop's parser makes them the draft's
        // (boxes that do not read are left aside: the lines are read as they are)
        [$status, $headers, $json] = self::request($ivan, 'POST', 'receiving_drafts/read/' . $id, ['csrf_token' => $ivan_csrf, 'page' => '1', 'lines' => self::DR, 'boxes' => '[[["x", "a"]]]'], true);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('application/json', $headers['content-type'] ?? '');
        $this->assertSame(2, json_decode($json, true)['lines']);
        $this->assertStringContainsString('2 X 6 SAMPLE BALM 10G', json_decode($json, true)['text'], 'the text read, for the box under the photo');
        $this->assertSame(['2045001', '2026-03-18'], self::$db->query('SELECT dr_no, dr_date FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetch(PDO::FETCH_NUM));

        // the check step: the suggestions offered, then each line's item picked
        [$status, , $check] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=check');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('SAMPLE BALM 10G · best match', html_entity_decode($check, ENT_QUOTES));
        $post = ['csrf_token' => $ivan_csrf, 'go' => 'next', 'page' => [1 => ['page_total' => '882.00', 'running_total' => '882.00']]];
        foreach (self::$db->query('SELECT * FROM rpos_receiving_draft_lines WHERE draft_id = ' . $id . ' ORDER BY line')->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $post['line'][$l['line_id']] = ['n' => $l['line'], 'dr_qty_text' => $l['dr_qty_text'], 'dr_text' => $l['dr_text'], 'lot' => $l['lot'], 'expiry' => '2027/11',
                'price' => number_format($l['price'] / 100, 2, '.', ''), 'amount' => number_format($l['amount'] / 100, 2, '.', ''), 'item_id' => $l['dr_text'] === 'SAMPLE BALM 10G' ? '2' : '1',
                'factor' => '1', 'qty_here' => $l['dr_text'] === 'SAMPLE BALM 10G' ? '1' : '100', 'qty_other' => ''];
        }
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/save_lines/' . $id, $post);
        $this->assertSame(302, $status);
        $this->assertStringContainsString('step=submit', $headers['location'] ?? '');
        // one box here, one for the other branches
        $this->assertSame([1000, 1000], array_map('intval', self::$db->query("SELECT qty_here, qty_other FROM rpos_receiving_draft_lines WHERE dr_text = 'SAMPLE BALM 10G'")->fetch(PDO::FETCH_NUM)));
        // the other steps draw: the photos with the page, the submit step with nothing left to fix
        [$status, , $photos] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=photos');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('receiving_drafts/page_file/' . $page, $photos);
        [$status, , $submit] = self::request($ivan, 'GET', 'receiving_drafts/edit/' . $id . '?step=submit');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Everything adds up. It is ready to submit.', $submit);
        $this->assertStringNotContainsString('Historical DR, no stock', $submit, 'a past DR is the owner\'s or an admin\'s');
        [$status, $headers] = self::request($ivan, 'POST', 'receiving_drafts/header/' . $id, ['csrf_token' => $ivan_csrf, 'step' => 'submit', 'go' => 'submit', 'dr_no' => '2045001', 'dr_date' => '2026-03-18', 'instruction' => 'PO 3']);
        $this->assertSame(302, $status);
        $this->assertStringContainsString('receiving_drafts/show/' . $id, $headers['location'] ?? '');
        $this->assertSame('submitted', self::$db->query('SELECT status FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetchColumn());
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM receivings')->fetchColumn(), 'no stock until approved');

        // the receiver has no Approve receivings: refused, nothing moves; someone without receivings never gets in
        [$status, , $refused] = self::request($ivan, 'POST', 'receiving_drafts/approve/' . $id, ['csrf_token' => $ivan_csrf]);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('Approve receivings', html_entity_decode($refused, ENT_QUOTES));
        [$kim, $kim_csrf] = self::sign_in('kim', 'kim-password');
        $this->assertSame(403, self::request($kim, 'GET', 'receiving_drafts')[0]);
        $this->assertSame(403, self::request($kim, 'POST', 'receiving_drafts/approve/' . $id, ['csrf_token' => $kim_csrf])[0]);
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM receivings')->fetchColumn());

        // the owner (Settings, so Approve receivings by migration 0031) reviews and approves it
        [$owner, $owner_csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $list] = self::request($owner, 'GET', 'receiving_drafts');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('receiving_drafts/show/' . $id, $list);
        $this->assertStringContainsString('Review', $list);
        // the receiver sees it waiting, with no Approve button
        [, , $mine] = self::request($ivan, 'GET', 'receiving_drafts/show/' . $id);
        $this->assertStringNotContainsString('id="rpos-drafts-approve"', $mine);
        [$status, , $show] = self::request($owner, 'GET', 'receiving_drafts/show/' . $id);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-drafts-approve"', $show);
        [$status] = self::request($owner, 'POST', 'receiving_drafts/approve/' . $id, ['csrf_token' => $owner_csrf]);
        $this->assertSame(302, $status);
        $draft = self::$db->query('SELECT * FROM rpos_receiving_drafts WHERE draft_id = ' . $id)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['approved', 2], [$draft['status'], (int) $draft['approved_by']]);
        $r = self::$db->query('SELECT * FROM receivings WHERE receiving_id = ' . (int) $draft['receiving_id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame([20, '2045001', 3], [(int) $r['supplier_id'], $r['reference'], (int) $r['employee_id']]);
        $this->assertStringContainsString('received by Ivan Santos', $r['comment']);
        $stock = self::$db->query('SELECT item_id, quantity FROM item_quantities WHERE location_id = 1 ORDER BY item_id')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame([1 => 100000, 2 => 6000], array_map('intval', $stock), '100 tablets and the one box of 6 kept here');
        [, , $show] = self::request($owner, 'GET', 'receiving_drafts/show/' . $id);
        $this->assertStringContainsString('Approved: RECV ' . (int) $draft['receiving_id'] . ' was received.', html_entity_decode($show, ENT_QUOTES));
        $this->assertSame(2, (int) self::$db->query('SELECT COUNT(*) FROM rpos_supplier_item_aliases WHERE supplier_id = 20')->fetchColumn(), 'the wording remembered');
        // #205: the receiving carries its DR: linked, and under its receipt its number, its page (small, opening full size)
        $recv = (int) $draft['receiving_id'];
        $links = self::$db->query('SELECT receiving_id, draft_id, how, linked_by FROM rpos_receiving_dr_links')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([[$recv, $id, 'approved', 2]], array_map(static fn (array $r): array => [(int) $r['receiving_id'], (int) $r['draft_id'], (string) $r['how'], (int) $r['linked_by']], $links));
        [$status, , $receipt] = self::request($owner, 'GET', 'receivings/receipt/' . $recv);
        $this->assertSame(200, $status);
        $this->assertStringContainsString('id="rpos-dr-panel"', $receipt);
        $this->assertStringContainsString('<strong>2045001</strong>', $receipt);
        $this->assertStringContainsString('Received from Upload DR', $receipt);
        $this->assertStringContainsString('receiving_drafts/page_file/' . $page . '?thumb=1', $receipt);
        $this->assertStringContainsString('receiving_drafts/show/' . $id, $receipt);
        $this->assertStringNotContainsString('id="rpos-dr-panel-empty"', $receipt);
        [$status, $headers, $thumb] = self::request($owner, 'GET', 'receiving_drafts/page_file/' . $page . '?thumb=1');
        $this->assertSame([200, 'image/png'], [$status, $headers['content-type'] ?? '']);
        $this->assertStringStartsWith("\x89PNG", $thumb);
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
        $jar = sys_get_temp_dir() . '/rpos-drafts-jar-' . bin2hex(random_bytes(4));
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
