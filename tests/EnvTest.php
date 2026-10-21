<?php
use PHPUnit\Framework\TestCase;
use Radiance\Env;

final class EnvTest extends TestCase
{
    public function test_reads_the_keys_the_ospos_tenant_files_use(): void
    {
        $env = Env::parse("CI_ENV=production\nMYSQL_HOST_NAME=localhost\n# a comment\nMYSQL_PASSWORD='p@ss#word\$x'\nDB_PERSISTENT=true\n");
        $this->assertSame('production', $env['CI_ENV']);
        $this->assertSame('localhost', $env['MYSQL_HOST_NAME']);
        $this->assertSame('p@ss#word$x', $env['MYSQL_PASSWORD']); // single quotes are literal
        $this->assertSame('true', $env['DB_PERSISTENT']);
    }

    public function test_double_quotes_unescape_and_unquoted_values_stop_at_a_comment(): void
    {
        $env = Env::parse("A=\"say \\\"hi\\\" \\\\ \\\$5\"\nB=plain value # note\nexport C=1\nBAD KEY=x\n");
        $this->assertSame('say "hi" \\ $5', $env['A']);
        $this->assertSame('plain value', $env['B']);
        $this->assertSame('1', $env['C']);
        $this->assertArrayNotHasKey('BAD KEY', $env);
    }
}
