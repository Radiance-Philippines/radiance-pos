<?php
use PHPUnit\Framework\TestCase;
use Radiance\News;
use Radiance\Staging;

require_once dirname(__DIR__) . '/modules/sales/Sales_mail.php';
require_once dirname(__DIR__) . '/modules/config/lib/Mailchimp.php';
require_once dirname(__DIR__) . '/modules/customers/lib/Customer_mailchimp.php';

/*
 * RPOS_STAGING=1 (core/Staging, radiance-flow#16): nothing goes out. Each outbound path refuses with a log line, the
 * config forces mail capture, News makes no fetch, Radiance ID is off whatever the copied .env says, and every page
 * shows the STAGING ribbon.
 */
final class StagingTest extends TestCase
{
    private string $log;
    private string $previous_log;
    private mixed $env;

    protected function setUp(): void
    {
        $this->env = $GLOBALS['rpos_env'] ?? null;
        $this->log = sys_get_temp_dir() . '/rpos-staging-log-' . bin2hex(random_bytes(4));
        $this->previous_log = (string) ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previous_log);
        @unlink($this->log);
        if ($this->env === null) {
            unset($GLOBALS['rpos_env']);
        } else {
            $GLOBALS['rpos_env'] = $this->env;
        }
    }

    private function staging(bool $on = true): void
    {
        $GLOBALS['rpos_env'] = $on ? ['RPOS_STAGING' => '1'] : [];
    }

    private function logged(): string
    {
        return (string) @file_get_contents($this->log);
    }

    public function test_on_reads_the_env_and_only_a_yes(): void
    {
        $this->assertTrue(Staging::on(['RPOS_STAGING' => '1']));
        $this->assertTrue(Staging::on(['RPOS_STAGING' => ' true ']));
        $this->assertFalse(Staging::on(['RPOS_STAGING' => '0']));
        $this->assertFalse(Staging::on([]));
        $this->staging(false);
        $this->assertFalse(Staging::refuse('x'), 'a live shop is never refused');
        $this->assertSame('', $this->logged());
        $this->staging();
        $this->assertTrue(Staging::refuse('x'));
        $this->assertStringContainsString('refused outbound x', $this->logged());
    }

    public function test_news_makes_no_fetch_and_shows_the_built_in_post(): void
    {
        $this->staging();
        $dir = sys_get_temp_dir() . '/rpos-staging-news-' . bin2hex(random_bytes(4));
        $asked = 0;
        $posts = News::posts($dir, 3, function () use (&$asked) {
            $asked++;

            return null;
        });
        $this->assertSame(0, $asked);
        $this->assertCount(1, $posts);
        $this->assertNull(News::fetch('https://radianceph.com/news.json'));
        $this->assertStringContainsString('refused outbound news', $this->logged());
    }

    public function test_flow_client_refuses_to_post(): void
    {
        $this->staging();
        $this->assertSame([0, false], \Radiance\Flow\Client::send('http://127.0.0.1:9/x', '{}', [], 1));
        $this->assertStringContainsString('refused outbound flow', $this->logged());
    }

    public function test_recaptcha_google_mailchimp_and_radiance_id_refuse(): void
    {
        $this->staging();
        // Login (a Trongate controller) can't be loaded here: its guard is read from the source, the others are called
        $this->assertMatchesRegularExpression('/function recaptcha\\(string \\$response\\): bool\\s*\\{\\s*if \\(\\$response === \\\'\\\' \\|\\| \\\\Radiance\\\\Staging::refuse\\(\\\'recaptcha\\\'\\)/', (string) file_get_contents(dirname(__DIR__) . '/modules/login/Login.php'));
        $this->assertSame([0, [], ''], (new ReflectionMethod(\Radiance\RadianceId::class, 'curl'))->invoke(null, 'http://127.0.0.1:9/x', [], '{}', 1.0));
        $this->assertStringContainsString('refused outbound radiance-id', $this->logged());

        $this->assertNull((new ReflectionMethod(\RposConfig\Mailchimp::class, 'get'))->invoke(null, 'http://127.0.0.1:9/x', 'k'));
        $this->assertNull(Customer_mailchimp::request('GET', 'http://127.0.0.1:9/x', 'k', null));
        $this->assertStringContainsString('refused outbound mailchimp', $this->logged());
    }

    public function test_no_mail_path_connects_without_a_capture_folder(): void
    {
        $this->staging();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $mail = new Sales_mail(['email' => 'shop@example.test', 'company' => 'Shop', 'protocol' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_timeout' => '1', 'smtp_crypto' => '', 'smtp_user' => '', 'smtp_pass' => ''], null);
        $this->assertFalse($mail->send('buyer@example.test', 'Receipt', '<p>hi</p>'));
        $this->assertFalse(@stream_socket_accept($server, 0), 'nothing connected to the SMTP server');
        $this->assertStringContainsString('refused outbound mail to buyer@example.test', $this->logged());
        // a capture folder still takes the message (what config/config.php forces)
        $folder = sys_get_temp_dir() . '/rpos-staging-capture-' . bin2hex(random_bytes(4));
        $capture = new Sales_mail(['email' => 'shop@example.test', 'company' => 'Shop', 'protocol' => 'smtp'], static function (array $m) use ($folder): bool {
            @mkdir($folder);

            return file_put_contents($folder . '/m.eml', $m['body']) !== false;
        });
        $this->assertTrue($capture->send('buyer@example.test', 'Receipt', '<p>hi</p>'));
        exec('rm -rf ' . escapeshellarg($folder));
        fclose($server);
    }

    public function test_radiance_id_is_off_whatever_the_copied_env_says(): void
    {
        $jvm = ['RADIANCE_ID' => 'retired', 'RPOS_STAGING' => '1'];
        $this->assertSame('off', \Radiance\RadianceIdDecide::mode($jvm));
        $this->assertFalse(\Radiance\RadianceIdOutbox::switched_on($jvm));
        $this->assertSame('retired', \Radiance\RadianceIdDecide::mode(['RADIANCE_ID' => 'retired']), 'a live shop is unchanged');
        $this->assertTrue(\Radiance\RadianceIdOutbox::switched_on(['RADIANCE_ID' => 'retired']));
    }

    public function test_the_config_forces_mail_capture_into_the_shop_folder(): void
    {
        $dir = sys_get_temp_dir() . '/rpos-staging-config-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\nRPOS_STAGING=1\nRPOS_MAIL_CAPTURE=/tmp/elsewhere\n");
        $code = 'define("RPOS_TENANT", "s"); define("RPOS_TENANT_DIR", ' . var_export($dir, true) . '); require ' . var_export(dirname(__DIR__) . '/config/config.php', true) . '; echo $GLOBALS["rpos_env"]["RPOS_MAIL_CAPTURE"] ?? "";';
        $this->assertSame($dir . '/mail-capture', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1')));
        file_put_contents($dir . '/.env', "BASE_URL=https://x.example/s/\nENV=live\n");
        $this->assertSame('', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1')), 'a live shop is not forced');
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function test_the_ribbon_shows_on_staging_only(): void
    {
        $show = static function (): string {
            ob_start();
            require dirname(__DIR__) . '/modules/templates/views/staging_ribbon.php';

            return (string) ob_get_clean();
        };
        $this->staging(false);
        $this->assertSame('', trim($show()));
        $this->staging();
        $html = $show();
        $this->assertStringContainsString('STAGING', $html);
        $this->assertStringContainsString('border-radius:999px', $html, 'soft and rounded');
        $this->assertStringContainsString('<svg', $html, 'with an icon');
        foreach (['templates/views/radiance.php', 'login/views/signin.php'] as $view) {
            $this->assertStringContainsString('staging_ribbon.php', (string) file_get_contents(dirname(__DIR__) . '/modules/' . $view));
        }
    }

    public function test_the_marker_file_means_staging_with_no_env_loaded(): void
    {
        $home = sys_get_temp_dir() . '/rpos-staging-home-' . bin2hex(random_bytes(4));
        mkdir($home);
        $before = getenv('RPOS_HOME');
        try {
            $this->assertFalse(Staging::on([], $home));
            $this->assertFalse(Staging::marked($home));
            touch($home . '/STAGING');
            $this->assertTrue(Staging::marked($home));
            $this->assertTrue(Staging::on([], $home), 'fails closed: no RPOS_STAGING in any env, the marker is enough');
            $this->assertTrue(Staging::on(['RPOS_STAGING' => '0'], $home), 'a copied .env cannot switch it off');
            // the way the tools find the home: RPOS_HOME
            putenv('RPOS_HOME=' . $home);
            $this->assertTrue(Staging::on([]));
            $this->assertTrue(Staging::refuse('x'));
            unlink($home . '/STAGING');
            $this->assertFalse(Staging::on([]));
        } finally {
            $before === false ? putenv('RPOS_HOME') : putenv('RPOS_HOME=' . $before);
            @unlink($home . '/STAGING');
            @rmdir($home);
        }
    }

    public function test_live_forward_and_shop_index_make_no_call_where_the_marker_is(): void
    {
        require_once dirname(__DIR__) . '/tools/live-forward.php';
        require_once dirname(__DIR__) . '/tools/shop-index.php';
        $home = sys_get_temp_dir() . '/rpos-staging-home-' . bin2hex(random_bytes(4));
        mkdir($home);
        touch($home . '/STAGING');
        $before = getenv('RPOS_HOME');
        putenv('RPOS_HOME=' . $home);
        try {
            $this->staging(false); // no env says staging: only the marker
            $this->assertSame([0, false], rpos_forward_http('POST', 'http://127.0.0.1:9/push', '{}', [], 1));
            $this->assertSame([0, null], rpos_shop_ask('http://127.0.0.1:9/'));
            $this->assertStringContainsString('refused outbound live-forward http://127.0.0.1:9/push', $this->logged());
            $this->assertStringContainsString('refused outbound shop-index http://127.0.0.1:9/', $this->logged());
        } finally {
            $before === false ? putenv('RPOS_HOME') : putenv('RPOS_HOME=' . $before);
            @unlink($home . '/STAGING');
            @rmdir($home);
        }
    }
}
