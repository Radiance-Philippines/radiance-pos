<?php
use PHPUnit\Framework\TestCase;
use Radiance\SupportPass;

/*
 * The suppliers' papers (#140, modules/supplier_papers) through the web server: the owner or an admin only (a person
 * without Settings gets a 404); a new paper is a monthly statement only (#205: a DR goes on its receiving, the form says
 * where and refuses a DR); the DRs filed before (written here as a shop has them) stay matched: one by its number, one
 * by its amount to one person's split receivings, one no receiving answers (the delivery never stocked in); a
 * statement with a line that does not read refused and then kept; the receivings no paper shows; the file served as it
 * was checked; the Investigation check saying the same; a paper removed (kept, marked). The shop's last month, so the
 * dates are real.
 */
require_once __DIR__ . '/../tools/new-shop.php';
require_once __DIR__ . '/fixtures/support_pass.php';

final class SupplierPapersHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    private static string $secret = '';
    private static ?PDO $db = null;
    /** the month the receivings and papers are in: last month (Y-m) */
    private static string $m = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init') || !function_exists('imagepng')) {
            return;
        }
        self::$m = date('Y-m', strtotime('first day of last month'));
        self::$slug = 'rpos-papers-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir, 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Papers Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        self::$db = $db;
        self::seed($db);
        $pair = sodium_crypto_sign_keypair();
        self::$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        file_put_contents(self::$dir . '/support-sso-dev.pub', base64_encode(sodium_crypto_sign_publickey($pair)) . "\n");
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

    /** a supplier (20), kim (3, no Settings), ivan (5) who receives; the last month's receivings */
    private static function seed(PDO $db): void
    {
        $row = static function (string $table, array $values) use ($db): void {
            $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
        };
        $person = static function (int $id, string $first, string $last) use ($row): void {
            $row('people', ['person_id' => $id, 'first_name' => $first, 'last_name' => $last, 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        };
        foreach ([3 => ['Kim', 'Cruz', 'kim'], 5 => ['Ivan', 'Santos', 'ivan']] as $id => [$first, $last, $user]) {
            $person($id, $first, $last);
            $row('employees', ['username' => $user, 'password' => password_hash('kim-password', PASSWORD_BCRYPT, ['cost' => 4]), 'person_id' => $id, 'deleted' => 0, 'hash_version' => 2, 'language' => '', 'language_code' => '']);
        }
        $db->exec("INSERT INTO grants (permission_id, person_id, menu_group) VALUES ('sales', 3, 'home')");
        $person(20, 'Pedro', 'Garcia');
        $row('suppliers', ['person_id' => 20, 'company_name' => 'SAMPLE Pharma', 'agency_name' => '', 'account_number' => null, 'deleted' => 0, 'category' => 0]);
        $row('items', ['item_id' => 1, 'name' => 'Vitamin C', 'category' => 'MED', 'description' => '', 'cost_price' => 500, 'unit_price' => 900, 'allow_alt_description' => 0, 'is_serialized' => 0, 'stock_type' => 0, 'item_type' => 0, 'deleted' => 0]);
        $recv = static function (int $id, string $day, ?int $supplier, string $reference, int $qty, int $cost, int $who = 5) use ($row): void {
            $row('receivings', ['receiving_id' => $id, 'receiving_time' => self::$m . '-' . $day . ' 10:00:00', 'supplier_id' => $supplier, 'employee_id' => $who, 'comment' => '', 'payment_type' => 'Cash', 'reference' => $reference]);
            $row('receivings_items', ['receiving_id' => $id, 'item_id' => 1, 'description' => '', 'serialnumber' => '', 'line' => 1, 'quantity_purchased' => $qty * 1000, 'item_cost_price' => $cost,
                'item_unit_price' => 900, 'discount' => 0, 'discount_type' => 0, 'item_location' => 1, 'receiving_quantity' => 1000]);
        };
        // DR 010457's delivery, under its number
        $recv(1, '05', 20, '10457', 10, 500);
        // a delivery of 48.00 put in one line at a time by ivan, two days after its paper
        $recv(2, '12', null, '', 2, 500);
        $recv(3, '12', null, '', 3, 600);
        $recv(4, '12', null, '', 4, 500);
        // stock with no paper behind it
        $recv(5, '20', null, '', 18, 500);
    }

    /**
     * #205 (was #159's File its DR): a receiving's receipt offers to attach its DR to the receiving itself, never to
     * file it in Supplier papers; an old page's link to the papers' form opens Attach its DR instead
     */
    public function testAReceivingsReceiptOffersToAttachItsDrNotToFileItInSupplierPapers(): void
    {
        [$owner] = self::sign_in('manager', 'manager-password');
        [$status, , $receipt] = self::request($owner, 'GET', 'receivings/receipt/1');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('receiving_drafts/attach/1', $receipt);
        $this->assertStringContainsString('Attach its DR', $receipt);
        $this->assertStringNotContainsString('supplier_papers/add', $receipt);
        [$status, $headers] = self::request($owner, 'GET', 'supplier_papers/add?receiving=1', [], true);
        $this->assertSame(204, $status);
        $this->assertStringEndsWith('receiving_drafts/attach/1', $headers['hx-redirect'] ?? '');
        // a person without Settings gets no such button
        [$kim] = self::sign_in('kim', 'kim-password');
        [, , $receipt] = self::request($kim, 'GET', 'receivings/receipt/1');
        $this->assertStringNotContainsString('receiving_drafts/attach', $receipt);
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

    private static function jar(): string
    {
        return sys_get_temp_dir() . '/rpos-papers-jar-' . bin2hex(random_bytes(4));
    }

    /** [jar, CSRF token] of a person signed in */
    private static function sign_in(string $username, string $password): array
    {
        $jar = self::jar();
        [, , $page] = self::request($jar, 'GET', 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        self::request($jar, 'POST', 'login/submit', ['username' => $username, 'password' => $password, 'csrf_token' => $m[1] ?? '']);
        [, , $home] = self::request($jar, 'GET', 'home');
        preg_match('/<meta name="csrf-token" content="([0-9a-f]+)"/', $home, $t);

        return [$jar, $t[1] ?? ''];
    }

    /** Signed in as Radiance support with a fresh pass (the shop's dev key) */
    private static function support(): string
    {
        $claims = ['v' => 1, 'aud' => 'rpos-support', 'shop' => self::$slug, 'email' => 'villenabassi@gmail.com', 'name' => 'Bassi', 'iat' => time(), 'exp' => time() + 60, 'nonce' => bin2hex(random_bytes(16))];
        $body = SupportPass::b64url_encode((string) json_encode($claims));
        $pass = $body . '.' . SupportPass::b64url_encode(sodium_crypto_sign_detached(SupportPass::CONTEXT . $body, (string) base64_decode(self::$secret)));
        $jar = self::jar();
        rpos_test_support_post('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/', $jar, $pass);

        return $jar;
    }

    /** a small PNG, as a phone's photo of a DR would be */
    private static function photo(): CURLFile
    {
        $file = tempnam(sys_get_temp_dir(), 'rpos-dr-') . '.png';
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 240, 240, 230));
        imagepng($img, $file);

        return new CURLFile($file, 'image/png', 'DR photo.png');
    }

    private static function save(string $jar, string $csrf, array $fields, ?CURLFile $file = null): array
    {
        return self::request($jar, 'POST', 'supplier_papers/save', ['csrf_token' => $csrf] + $fields + ($file !== null ? ['paper_file' => $file] : []), true);
    }

    public function test_papers_matched_to_the_receivings_and_the_ones_no_receiving_answers(): void
    {
        $m = self::$m;
        [$kim, $kim_csrf] = self::sign_in('kim', 'kim-password');
        $this->assertSame(404, self::request($kim, 'GET', 'supplier_papers')[0], 'only the owner or an admin');
        [$jar, $csrf] = self::sign_in('manager', 'manager-password');
        [$status, , $page] = self::request($jar, 'GET', 'supplier_papers?months=3');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('Supplier papers', $page);
        $this->assertStringContainsString('No papers filed in these months yet.', $page);
        [, , $receivings] = self::request($jar, 'GET', 'receivings');
        $this->assertStringContainsString('id="rpos-supplier-papers"', $receivings, 'Receivings links it for the admin');

        // the DR reader (#144): the browser's OCR lines in, what they say out; nothing kept; the reader's files offered
        [, , $form] = self::request($jar, 'GET', 'supplier_papers/add', [], true);
        $this->assertMatchesRegularExpression('#data-src="[^"]*js/lib/ocr/rpos-ocr\.min\.js\?v=[0-9a-f]+" data-base="/rpos-ocr/v6-tiny/"#', $form);
        $this->assertStringContainsString('js/rpos-papers-ocr.js', $form);
        // #205: a new paper is a monthly statement; the form says where a DR goes now
        $this->assertStringContainsString('name="kind" value="statement" checked', $form);
        $this->assertStringNotContainsString('value="dr"', $form);
        $this->assertStringContainsString('id="rpos-papers-dr-moved"', $form);
        $this->assertStringContainsString('Attach its DR', html_entity_decode($form, ENT_QUOTES));
        [$status, $headers, $json] = self::request($jar, 'POST', 'supplier_papers/read', ['csrf_token' => $csrf, 'lines' => ['SAMPLE PHARMA', 'DELIVERY RECEIPT DR No. 0055021', 'Date: ' . date('m/d/Y', strtotime("$m-04")), 'TOTAL 50.00']], true);
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('application/json', $headers['content-type'] ?? '');
        $this->assertSame(['reference' => '0055021', 'date' => "$m-04", 'total' => '50.00', 'supplier_id' => 20], json_decode($json, true));
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM rpos_supplier_papers')->fetchColumn(), 'reading keeps nothing');
        $this->assertSame(404, self::request($kim, 'POST', 'supplier_papers/read', ['csrf_token' => $kim_csrf, 'lines' => ['x']], true)[0]);
        $this->assertSame(403, self::request($jar, 'POST', 'supplier_papers/read', ['lines' => ['x']], true)[0], 'no CSRF token, no read');

        // a file that is not a paper's is refused, the form back with the words kept
        $txt = tempnam(sys_get_temp_dir(), 'rpos-txt-') . '.txt';
        file_put_contents($txt, 'hello');
        [$status, , $form] = self::save($jar, $csrf, ['kind' => 'statement', 'supplier_id' => '20', 'reference' => 'DR# 010457', 'paper_date' => "$m-04", 'total' => '50.00'], new CURLFile($txt, 'text/plain', 'notes.txt'));
        $this->assertSame(200, $status);
        $this->assertStringContainsString('a photo (JPG, PNG, WebP), a PDF, an Excel or a CSV only', html_entity_decode($form, ENT_QUOTES));
        $this->assertStringContainsString('value="DR# 010457"', $form);
        // #205: a DR posted (an old form) is refused, saying where it goes; nothing kept
        [$status, , $form] = self::save($jar, $csrf, ['kind' => 'dr', 'supplier_id' => '20', 'reference' => 'DR# 010457', 'paper_date' => "$m-04", 'total' => '50.00'], self::photo());
        $this->assertSame(200, $status);
        $this->assertStringContainsString('A DR is no longer filed here: it goes on its receiving.', html_entity_decode($form, ENT_QUOTES));
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM rpos_supplier_papers')->fetchColumn());

        // the DRs filed before #205, as the shop keeps them (with the first one's photo): still read and matched
        mkdir(self::$dir . '/supplier_papers/old', 0700, true);
        $png = imagecreatetruecolor(40, 30);
        imagefill($png, 0, 0, (int) imagecolorallocate($png, 240, 240, 230));
        imagepng($png, self::$dir . '/supplier_papers/old/dr-1.png');
        $old = self::$db->prepare("INSERT INTO rpos_supplier_papers (kind, supplier_id, reference, ref_key, paper_date, total, file, file_name, file_type, file_size, added_by, added_at) VALUES ('dr', ?, ?, ?, ?, ?, ?, ?, ?, ?, 2, ?)");
        // by its number: DR# 010457 is receiving 1's 10457
        $old->execute([20, 'DR# 010457', '10457', "$m-04", 5000, 'old/dr-1.png', 'DR photo.png', 'image/png', (int) filesize(self::$dir . '/supplier_papers/old/dr-1.png'), "$m-04 12:00:00"]);
        // by its amount: 48.00, received in three parts by ivan
        $old->execute([0, '', '', "$m-10", 4800, '', '', '', 0, "$m-10 12:00:00"]);
        // no receiving answers it
        $old->execute([20, 'DR-9999', '9999', "$m-25", 7000, '', '', '', 0, "$m-25 12:00:00"]);
        // a statement: a line that does not read is refused, then its lines kept
        [$status, , $form] = self::save($jar, $csrf, ['kind' => 'statement', 'supplier_id' => '20', 'reference' => 'SOA-10', 'paper_date' => "$m-01", 'period_to' => date('Y-m-t', strtotime("$m-01")),
            'lines' => "DR-7781, $m-15, 30.00\nnot a line"], self::photo());
        $this->assertSame(200, $status);
        $this->assertStringContainsString('These lines do not read as DR number, date, amount: 2.', html_entity_decode($form, ENT_QUOTES));
        $this->assertSame(204, self::save($jar, $csrf, ['kind' => 'statement', 'supplier_id' => '20', 'reference' => 'SOA-10', 'paper_date' => "$m-01", 'period_to' => date('Y-m-t', strtotime("$m-01")),
            'lines' => "DR-7781\t" . date('n/j/Y', strtotime("$m-15")) . "\t30.00"], self::photo())[0]);
        $this->assertSame(4, (int) self::$db->query('SELECT COUNT(*) FROM rpos_supplier_papers')->fetchColumn());
        $this->assertSame([['7781', 3000]], self::$db->query('SELECT ref_key, amount FROM rpos_supplier_paper_lines')->fetchAll(PDO::FETCH_NUM));

        [, , $page] = self::request($jar, 'GET', 'supplier_papers?months=3');
        $text = preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($page, ENT_QUOTES)));
        $this->assertStringContainsString('DR# 010457 ₱50.00 By its number RECV 1', $text);
        $this->assertStringContainsString('₱48.00 Received in parts RECV 2 RECV 3 RECV 4', $text);
        $this->assertStringContainsString('DR-9999 ₱70.00 No receiving', $text);
        $this->assertStringContainsString('0 of 1 lines', $text);
        $this->assertStringContainsString('receivings with no paper (₱90.00)', $text);
        $this->assertMatchesRegularExpression('#<a href="[^"]*receivings/receipt/5">RECV 5</a>#', $page, 'the stock no paper shows');
        [, , $missing] = self::request($jar, 'GET', 'supplier_papers?months=3&show=missing');
        $this->assertStringContainsString('DR-9999', $missing);
        $this->assertStringNotContainsString('DR# 010457', $missing);

        // the paper and its file, served as it was checked
        [$status, , $show] = self::request($jar, 'GET', 'supplier_papers/show/1');
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('#<img src="[^"]*supplier_papers/file/1"#', $show);
        [$status, $headers, $png] = self::request($jar, 'GET', 'supplier_papers/file/1');
        $this->assertSame(200, $status);
        $this->assertSame('image/png', $headers['content-type'] ?? '');
        $this->assertSame('nosniff', $headers['x-content-type-options'] ?? '');
        $this->assertStringStartsWith("\x89PNG", $png);
        $this->assertSame(404, self::request($kim, 'GET', 'supplier_papers/file/1')[0]);

        // the Investigation page says the same
        $support = self::support();
        [$status, , $section] = self::request($support, 'GET', 'investigation/section/supplier_papers?range=all', [], true);
        $this->assertSame(200, $status);
        $section = preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($section, ENT_QUOTES)));
        $this->assertStringContainsString('DR-9999', $section);
        $this->assertStringContainsString('DR-7781', $section);
        $this->assertStringNotContainsString('010457', $section);
        $this->assertStringContainsString('receivings with no paper: 1 (₱90.00)', $section);
        $this->assertStringContainsString('Ivan Santos: 1 with no paper (₱90.00)', $section);

        // removed: kept, marked, gone from the list; both logged
        [$status, $headers] = self::request($jar, 'POST', 'supplier_papers/remove/3', ['csrf_token' => $csrf], true);
        $this->assertSame(204, $status);
        $this->assertSame(1, (int) self::$db->query('SELECT deleted FROM rpos_supplier_papers WHERE paper_id = 3')->fetchColumn());
        [, , $page] = self::request($jar, 'GET', 'supplier_papers?months=3');
        $this->assertStringNotContainsString('DR-9999', $page);
        $this->assertSame(404, self::request($jar, 'GET', 'supplier_papers/show/3')[0]);
        $this->assertSame(['papers.added' => 1, 'papers.removed' => 1], array_map('intval', self::$db->query("SELECT action, COUNT(*) FROM rpos_activity WHERE action LIKE 'papers.%' GROUP BY action")->fetchAll(PDO::FETCH_KEY_PAIR)), 'the statement and the removal');
    }
}
