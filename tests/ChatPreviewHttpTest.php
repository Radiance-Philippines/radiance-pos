<?php
use PHPUnit\Framework\TestCase;

/*
 * The chat's document preview through the web server (#125; owner, 2026-10-27: "this is download only no preview"):
 * chat/preview/{id} is the page of the sandboxed frame, only to the people of the file's conversation, for documents
 * only, with its own origin (CSP sandbox), only its own scripts (the nonce on every one) and only the libraries of
 * its kind; the conversation's document cards open it. A new shop on the built-in server (dev/router.php), its chat
 * rows written here.
 */
require_once __DIR__ . '/../tools/new-shop.php';

final class ChatPreviewHttpTest extends TestCase
{
    private static ?array $server = null;
    private static string $slug = '';
    private static string $dir = '';
    private static int $port = 0;
    /** @var array<string, int> file_id by what it is */
    private static array $files = [];
    private static int $thread = 0;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            return;
        }
        self::$slug = 'rpos-preview-test-' . bin2hex(random_bytes(3));
        self::$dir = dirname(__DIR__) . '/dev/tenants/' . self::$slug;
        mkdir(self::$dir . '/chat_files/2026/10', 0700, true);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        file_put_contents(self::$dir . '/.env', 'BASE_URL=http://127.0.0.1:' . self::$port . '/' . self::$slug . "/\nENV=local\nDB_DRIVER=sqlite\n");
        rpos_new_shop_build(self::$dir . '/pos.sqlite', ['company' => 'Preview Test', 'address' => 'Lipa', 'phone' => '', 'email' => '', 'location' => '',
            'admin_username' => 'manager', 'admin_password_hash' => password_hash('manager-password', PASSWORD_BCRYPT, ['cost' => 4])], dirname(__DIR__));
        $db = new PDO('sqlite:' . self::$dir . '/pos.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec("UPDATE app_config SET value = 'en-US' WHERE key = 'language_code'");
        $db->exec("UPDATE app_config SET value = 'english' WHERE key = 'language'");
        $me = (int) $db->query("SELECT person_id FROM employees WHERE username = 'manager'")->fetchColumn();
        // the manager's conversation with person 1, and one between person 1 and someone else (not the manager's)
        $now = '2026-10-27 09:00:00';
        $thread = static function (int $a, int $b) use ($db, $now): int {
            $db->prepare("INSERT INTO rpos_chat_threads (kind, person_low, person_high, created_at) VALUES ('direct', ?, ?, ?)")->execute([min($a, $b), max($a, $b), $now]);

            return (int) $db->lastInsertId();
        };
        self::$thread = $thread(1, $me);
        $other = $thread(1, $me + 100);
        $file = static function (int $thread, int $by, string $key, string $kind, string $name, string $mime, string $bytes) use ($db, $now): void {
            $db->prepare('INSERT INTO rpos_chat_messages (thread_id, person_id, body, created_at) VALUES (?, ?, ?, ?)')->execute([$thread, $by, '', $now]);
            $message = (int) $db->lastInsertId();
            $path = '2026/10/' . bin2hex(random_bytes(8)) . '.' . pathinfo($name, PATHINFO_EXTENSION);
            file_put_contents(self::$dir . '/chat_files/' . $path, $bytes);
            $db->prepare('INSERT INTO rpos_chat_files (message_id, thread_id, kind, name, path, thumb, mime, size, width, height, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NULL, NULL, ?)')
                ->execute([$message, $thread, $kind, $name, $path, $mime, strlen($bytes), $now]);
            self::$files[$key] = (int) $db->lastInsertId();
            $db->prepare('UPDATE rpos_chat_threads SET last_message_id = ?, last_message_at = ? WHERE thread_id = ?')->execute([$message, $now, $thread]);
        };
        $file(self::$thread, 1, 'docx', 'document', 'Notice.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'PK-docx');
        $file(self::$thread, $me, 'xlsx', 'document', 'Orders.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'PK-xlsx');
        $file(self::$thread, $me, 'pdf', 'document', 'Price list.pdf', 'application/pdf', '%PDF-1.4');
        $file(self::$thread, $me, 'md', 'document', 'Notes.md', 'text/markdown', "# Paalala\n");
        $file(self::$thread, $me, 'picture', 'image', 'Shelf.png', 'image/png', 'png');
        $file($other, 1, 'not_mine', 'document', 'Theirs.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'PK-theirs');
        $db = null;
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
        if (self::$dir !== '' && is_dir(self::$dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir(self::$dir);
        }
        foreach (glob(sys_get_temp_dir() . '/rpos-preview-jar-*') ?: [] as $jar) {
            @unlink($jar);
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped('needs proc_open and curl');
        }
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function request(string $jar, string $path, bool $htmx = false): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $htmx ? ['HX-Request: true'] : [],
            CURLOPT_HEADERFUNCTION => function ($ch, $h) use (&$got) {
                $p = strpos($h, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1));
                }

                return strlen($h);
            },
        ]);
        $body = (string) curl_exec($ch);

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $got, $body];
    }

    private static function post(string $jar, string $path, array $post): int
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/' . self::$slug . '/' . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
        curl_exec($ch);

        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    private static function manager(): string
    {
        $jar = sys_get_temp_dir() . '/rpos-preview-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($jar, 'login');
        preg_match('/name="csrf_token" value="([0-9a-f]+)"/', $page, $m);
        TestCase::assertSame(302, self::post($jar, 'login/submit', ['username' => 'manager', 'password' => 'manager-password', 'csrf_token' => $m[1] ?? '']), 'signed in');

        return $jar;
    }

    public function test_the_preview_page_is_sandboxed_and_loads_only_its_kinds_libraries(): void
    {
        $jar = self::manager();
        $want = [
            'docx' => ['docx', ['jszip.min.js', 'docx-preview.min.js']],
            'xlsx' => ['xlsx', ['xlsx.mini.min.js']],
            'pdf' => ['pdf', ['pdf.min.js', 'pdf.worker.min.js']],
            'md' => ['md', ['marked.umd.js', 'purify.min.js']],
        ];
        $every = ['jszip.min.js', 'docx-preview.min.js', 'xlsx.mini.min.js', 'pdf.min.js', 'pdf.worker.min.js', 'marked.umd.js', 'purify.min.js'];
        foreach ($want as $key => [$kind, $libs]) {
            [$status, $headers, $page] = self::request($jar, 'chat/preview/' . self::$files[$key]);
            $this->assertSame(200, $status, $key);
            $csp = $headers['content-security-policy'] ?? '';
            $this->assertStringStartsWith('sandbox allow-scripts allow-modals;', $csp, $key . ': its own origin, no forms, no popups, no top navigation; modals for Print only');
            $this->assertMatchesRegularExpression("/script-src 'nonce-([A-Za-z0-9+\\/=]+)';/", $csp);
            preg_match("/'nonce-([A-Za-z0-9+\\/=]+)'/", $csp, $n);
            $this->assertStringContainsString("default-src 'none'", $csp, 'nothing fetched');
            $this->assertStringContainsString("frame-ancestors 'self'", $csp, 'framed by the POS only');
            $this->assertSame('no-referrer', $headers['referrer-policy'] ?? '');
            $this->assertStringContainsString('no-store', $headers['cache-control'] ?? '');
            preg_match_all('#<script nonce="([^"]+)" src="[^"]*/js/(?:lib/preview/)?([a-z.-]+\.js)\?v=[0-9a-f]+"#', $page, $scripts, PREG_SET_ORDER);
            $this->assertSame(array_merge($libs, ['rpos-chat-preview.js']), array_column($scripts, 2), $key . ': its libraries, then the renderer');
            $this->assertSame([$n[1]], array_values(array_unique(array_column($scripts, 1))), 'every script carries the nonce');
            $this->assertSame(count($scripts), substr_count($page, '<script nonce='), 'no script without it');
            foreach (array_diff($every, $libs) as $other) {
                $this->assertStringNotContainsString($other, $page, $key . ': not ' . $other);
            }
            preg_match('#<script type="application/json" id="rpos-preview">(.*?)</script>#s', $page, $j);
            $this->assertSame($kind, json_decode($j[1] ?? 'null', true)['kind'] ?? null);
            foreach ($libs as $lib) {
                $this->assertFileExists(dirname(__DIR__) . '/public/js/lib/preview/' . $lib);
            }
        }
        // a fresh nonce every time
        [, $a] = self::request($jar, 'chat/preview/' . self::$files['docx']);
        [, $b] = self::request($jar, 'chat/preview/' . self::$files['docx']);
        $this->assertNotSame($a['content-security-policy'], $b['content-security-policy']);
    }

    public function test_only_the_conversations_people_and_only_documents(): void
    {
        $jar = self::manager();
        $this->assertSame(404, self::request($jar, 'chat/preview/' . self::$files['not_mine'])[0], 'another conversation\'s file');
        $this->assertSame(404, self::request($jar, 'chat/file/' . self::$files['not_mine'])[0], 'nor its download');
        $this->assertSame(404, self::request($jar, 'chat/preview/' . self::$files['picture'])[0], 'a picture has its own viewer');
        $this->assertSame(404, self::request($jar, 'chat/preview/999999')[0]);
        $this->assertSame(404, self::request($jar, 'chat/preview/abc')[0]);
        $this->assertSame(200, self::request($jar, 'chat/file/' . self::$files['docx'])[0], 'the download is as before');
        $nobody = sys_get_temp_dir() . '/rpos-preview-jar-' . bin2hex(random_bytes(4));
        [, , $page] = self::request($nobody, 'chat/preview/' . self::$files['docx']);
        $this->assertStringNotContainsString('id="rpos-preview"', $page, 'signed out: no preview');
    }

    public function test_the_conversations_document_cards_open_the_preview(): void
    {
        $jar = self::manager();
        [$status, , $html] = self::request($jar, 'chat/open_thread/t' . self::$thread, true);
        $this->assertSame(200, $status);
        foreach (['docx' => 'Notice.docx', 'xlsx' => 'Orders.xlsx', 'pdf' => 'Price list.pdf', 'md' => 'Notes.md'] as $key => $name) {
            $this->assertMatchesRegularExpression('#<a class="rpos-chat-doc" href="[^"]*/chat/file/' . self::$files[$key] . '" target="_blank" rel="noopener" title="Preview" data-rpos-chat-preview="[^"]*/chat/preview/' . self::$files[$key] . '" data-name="' . preg_quote($name, '#') . '">#', $html, $key);
        }
        $this->assertStringContainsString('data-rpos-chat-doc-download title="Download"', $html, 'the arrow still downloads');
        $this->assertStringNotContainsString('chat/preview/' . self::$files['picture'], $html, 'pictures keep their viewer');
    }
}
