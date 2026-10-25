<?php
use PHPUnit\Framework\TestCase;
use Radiance\Lang;
use Radiance\ServerFile;

/*
 * A shop's server file (.env) from admin.radianceph.com (owner, 2026-10-25: the server file behind an extra
 * confirmation, Radiance only; #98): secrets are only ever "set" or "not set", only the allow-list changes, ENV never
 * becomes anything but live (ENV=dev signs anyone in), a change needs the shop's address typed again, a BASE_URL that
 * would break the shop is refused, and a refused request changes nothing.
 */
final class ServerFileTest extends TestCase
{
    private const FILE = "# lr on radiance-pos\nBASE_URL=https://posv3.radianceph.com/lr/\nENV=live\nDB_DRIVER=sqlite\n\n"
        . "# the shop's own key\nENCRYPTION_KEY=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef\n"
        . "MYSQL_PASSWORD='p@ss#word'\nRADIANCE_SYNC_SECRET=s3cr3t-s3cr3t-s3cr3t-s3cr3t-s3cr3t\nDEV_SIGNIN=owner1:a-password\nSOMETHING_NEW=hello\n"
        . "LIVE_HUB=on\nexport LIVE_HUB=on\n";

    private static array $kept = [];

    public static function setUpBeforeClass(): void
    {
        foreach (['lines', 'loaded', 'code'] as $prop) {
            self::$kept[$prop] = (new ReflectionProperty(Lang::class, $prop))->getValue();
        }
        (new ReflectionProperty(Lang::class, 'lines'))->setValue(null, []);
        (new ReflectionProperty(Lang::class, 'loaded'))->setValue(null, []);
        Lang::use('en-US');
        Lang::load('rpos_admin');
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$kept as $prop => $value) {
            (new ReflectionProperty(Lang::class, $prop))->setValue(null, $value);
        }
    }

    private static function apply(array $changes, array $seen = [], string $confirm = 'lr', ?array $hosts = null): array
    {
        return ServerFile::apply(self::FILE, $changes, $seen, $confirm, 'lr', $hosts);
    }

    public function test_secrets_are_only_set_or_not_and_every_key_is_listed(): void
    {
        $keys = array_column(ServerFile::export(self::FILE), null, 'key');
        $this->assertSame(['BASE_URL', 'ENV', 'DB_DRIVER', 'ENCRYPTION_KEY', 'MYSQL_PASSWORD', 'RADIANCE_SYNC_SECRET', 'DEV_SIGNIN', 'SOMETHING_NEW', 'LIVE_HUB',
            'RADIANCE_LINKED', 'RADIANCE_SYNC_ENABLED', 'RADIANCE_SYNC_ALLOW_IPS'], array_keys($keys), 'the file\'s order, then the changeable keys it lacks');
        foreach (['ENCRYPTION_KEY', 'MYSQL_PASSWORD', 'RADIANCE_SYNC_SECRET', 'DEV_SIGNIN', 'SOMETHING_NEW'] as $secret) {
            $this->assertSame([null, true, true, false], [$keys[$secret]['value'], $keys[$secret]['secret'], $keys[$secret]['set'], $keys[$secret]['editable']], $secret);
        }
        $json = json_encode(ServerFile::export(self::FILE));
        foreach (['0123456789abcdef', 'p@ss', 's3cr3t', 'a-password', 'hello'] as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
        $this->assertSame(['https://posv3.radianceph.com/lr/', true, 'address'], [$keys['BASE_URL']['value'], $keys['BASE_URL']['editable'], $keys['BASE_URL']['kind']]);
        $this->assertSame(['sqlite', false, false], [$keys['DB_DRIVER']['value'], $keys['DB_DRIVER']['secret'], $keys['DB_DRIVER']['editable']]);
        $this->assertSame(['live'], $keys['ENV']['choices']);
        $this->assertSame([null, false, ['true', 'false']], [$keys['RADIANCE_LINKED']['value'], $keys['RADIANCE_LINKED']['present'], $keys['RADIANCE_LINKED']['choices']]);
        // a key written twice is what the shop reads: the last one
        $this->assertSame('on', $keys['LIVE_HUB']['value']);
        foreach ($keys as $key => $entry) {
            $this->assertStringNotContainsString('rpos_admin_', $entry['about'], "$key says what it is");
        }
    }

    public function test_env_is_only_ever_live(): void
    {
        foreach (['dev', 'local', 'LIVE', 'production', ''] as $value) {
            $r = self::apply(['ENV' => $value]);
            $this->assertSame(Lang::line('rpos_admin_env_live_only'), $r['errors']['ENV'] ?? null, $value);
            $this->assertSame(self::FILE, $r['text']);
        }
        $r = ServerFile::apply(str_replace('ENV=live', 'ENV=local', self::FILE), ['ENV' => 'live'], [], 'lr', 'lr');
        $this->assertSame([], $r['errors']);
        $this->assertSame('live', Radiance\Env::parse($r['text'])['ENV']);
    }

    public function test_a_change_needs_the_shops_address_typed_again(): void
    {
        foreach (['', 'LR', 'lr ', 'pgt'] as $typed) {
            $r = self::apply(['LIVE_HUB' => 'off'], [], $typed);
            $this->assertArrayHasKey('confirm', $r['errors'], var_export($typed, true));
            $this->assertSame(self::FILE, $r['text'], 'nothing written');
            $this->assertSame([], $r['changes']);
        }
        $this->assertArrayHasKey('changes', self::apply([])['errors']);
    }

    public function test_only_the_allow_list_changes(): void
    {
        $r = self::apply(['ENCRYPTION_KEY' => 'x', 'MYSQL_PASSWORD' => 'x', 'DB_PATH' => '/tmp/other.sqlite', 'DB_DRIVER' => 'mysql', 'LIVE_STREAMS' => '99', 'RPOS_MAIL_CAPTURE' => '/tmp', 'DEV_SIGNIN' => 'a:b', 'LIVE_HUB' => 'off']);
        $this->assertSame(Lang::line('rpos_admin_env_secret', 'ENCRYPTION_KEY'), $r['errors']['ENCRYPTION_KEY']);
        $this->assertSame(Lang::line('rpos_admin_env_secret', 'DEV_SIGNIN'), $r['errors']['DEV_SIGNIN']);
        $this->assertSame(Lang::line('rpos_admin_env_not_editable', 'DB_PATH'), $r['errors']['DB_PATH']);
        foreach (['DB_DRIVER', 'LIVE_STREAMS', 'RPOS_MAIL_CAPTURE', 'MYSQL_PASSWORD'] as $key) {
            $this->assertArrayHasKey($key, $r['errors']);
        }
        $this->assertSame(self::FILE, $r['text'], 'one refusal refuses the whole request');
        $this->assertSame(['ENV', 'BASE_URL', 'LIVE_HUB', 'RADIANCE_LINKED', 'RADIANCE_SYNC_ENABLED', 'RADIANCE_SYNC_ALLOW_IPS'], array_keys(ServerFile::EDITABLE));
    }

    public function test_base_url_must_stay_the_shops_https_address(): void
    {
        foreach (['http://posv3.radianceph.com/lr/', 'https://posv3.radianceph.com/pgt/', 'https://posv3.radianceph.com/', 'https://evil.example/lr/', 'https://radianceph.com.evil.example/lr/',
            'https://posv3.radianceph.com:8443/lr/', 'https://user@posv3.radianceph.com/lr/', 'https://posv3.radianceph.com/lr/?x=1', 'https://posv3.radianceph.com/lr/#a', 'https://POSV3.radianceph.com/lr/',
            'https://posv3.radianceph.com/lr/extra/', 'posv3.radianceph.com/lr/', 'https://posv3.radianceph.com/lr x/', 'javascript:alert(1)'] as $bad) {
            $r = self::apply(['BASE_URL' => $bad]);
            $this->assertArrayHasKey('BASE_URL', $r['errors'], $bad);
            $this->assertSame(self::FILE, $r['text'], $bad);
        }
        $r = self::apply(['BASE_URL' => 'https://stay.radianceph.com/lr']);
        $this->assertSame([], $r['errors']);
        $this->assertSame([['key' => 'BASE_URL', 'old' => 'https://posv3.radianceph.com/lr/', 'new' => 'https://stay.radianceph.com/lr/']], $r['changes']);
        // a website without the shop's folder would break it
        $r = self::apply(['BASE_URL' => 'https://stay.radianceph.com/lr/'], [], 'lr', ['posv3.radianceph.com']);
        $this->assertSame(Lang::line('rpos_admin_env_base_url_host', 'stay.radianceph.com', 'lr', 'posv3.radianceph.com'), $r['errors']['BASE_URL']);
        $this->assertSame([], self::apply(['BASE_URL' => 'https://stay.radianceph.com/lr/'], [], 'lr', ['posv3.radianceph.com', 'stay.radianceph.com'])['errors']);
    }

    public function test_values_are_checked_and_written_in_place(): void
    {
        foreach ([['LIVE_HUB', 'maybe'], ['LIVE_HUB', 'on # comment'], ['RADIANCE_LINKED', 'TRUE'], ['RADIANCE_LINKED', '1'], ['RADIANCE_SYNC_ALLOW_IPS', '10.0.0.300'],
            ['RADIANCE_SYNC_ALLOW_IPS', 'example.com'], ['LIVE_HUB', "on\nENV=dev"], ['RADIANCE_SYNC_ALLOW_IPS', '"10.0.0.1"']] as [$key, $value]) {
            $r = self::apply([$key => $value]);
            $this->assertArrayHasKey($key, $r['errors'], "$key=$value");
            $this->assertSame(self::FILE, $r['text']);
        }
        $r = self::apply(['LIVE_HUB' => 'off', 'RADIANCE_LINKED' => 'true', 'RADIANCE_SYNC_ALLOW_IPS' => ' 10.0.0.1, 2001:db8::1 ,'], ['LIVE_HUB' => 'on', 'RADIANCE_LINKED' => null]);
        $this->assertSame([], $r['errors']);
        $env = Radiance\Env::parse($r['text']);
        $this->assertSame(['off', 'true', '10.0.0.1,2001:db8::1'], [$env['LIVE_HUB'], $env['RADIANCE_LINKED'], $env['RADIANCE_SYNC_ALLOW_IPS']]);
        // every line of a key is rewritten (the shop reads the last); comments, secrets and the rest stay as they were
        $this->assertSame(2, substr_count($r['text'], 'LIVE_HUB=off'));
        $this->assertStringContainsString("\nexport LIVE_HUB=off\n", $r['text']);
        $this->assertStringContainsString("# the shop's own key\nENCRYPTION_KEY=0123456789abcdef", $r['text']);
        $this->assertStringContainsString("MYSQL_PASSWORD='p@ss#word'\n", $r['text']);
        $this->assertSame(Radiance\Env::parse(self::FILE)['MYSQL_PASSWORD'], $env['MYSQL_PASSWORD']);
        $this->assertSame(['LIVE_HUB', 'RADIANCE_LINKED', 'RADIANCE_SYNC_ALLOW_IPS'], array_column($r['changes'], 'key'));
        // the same value again is no change
        $this->assertSame([], self::apply(['LIVE_HUB' => 'on'])['changes']);
    }

    public function test_a_value_changed_on_the_server_since_is_not_overwritten(): void
    {
        $r = self::apply(['LIVE_HUB' => 'off'], ['LIVE_HUB' => 'off']);
        $this->assertSame(Lang::line('rpos_admin_changed_since', 'LIVE_HUB', 'on'), $r['errors']['LIVE_HUB']);
        $r = self::apply(['RADIANCE_LINKED' => 'true'], ['RADIANCE_LINKED' => 'false']);
        $this->assertArrayHasKey('RADIANCE_LINKED', $r['errors'], 'shown as set, but the file has none');
    }
}
