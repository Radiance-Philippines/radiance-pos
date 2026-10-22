<?php
use PHPUnit\Framework\TestCase;

/*
 * The person fields every people form posts (modules/people/lib/People_rules.php): required names, name-casing, the
 * email lowercased and (suppliers, employees) checked, gender, and over-long text refused, never cut.
 */
require_once __DIR__ . '/../modules/people/lib/People_rules.php';

final class PeopleRulesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        \Radiance\Lang::use('en-US');
        foreach (['common', 'customers', 'rpos_people'] as $file) {
            \Radiance\Lang::load($file);
        }
    }

    public function testNamesAreRequiredAndNameCased(): void
    {
        $parsed = People_rules::parse(['first_name' => '  ', 'last_name' => ''], false);
        $this->assertSame(['first_name' => ['common_first_name_required', []], 'last_name' => ['common_last_name_required', []]], $parsed['errors']);

        $parsed = People_rules::parse(['first_name' => 'MARIA', 'last_name' => "o'neil-santos"], false);
        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['Maria', "O'Neil-Santos"], [$parsed['person']['first_name'], $parsed['person']['last_name']]);
    }

    public function testEveryOtherFieldIsKeptAsTyped(): void
    {
        $post = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'Ana@Shop.PH', 'phone_number' => ' 0917 123 4567 ', 'address_1' => '<b>Unit 1</b>', 'address_2' => '', 'city' => 'Bago', 'state' => 'Negros', 'zip' => '6101', 'country' => 'PH', 'comments' => "a\r\nb"];
        $person = People_rules::parse($post, false)['person'];
        $this->assertSame('ana@shop.ph', $person['email']);
        $this->assertSame(' 0917 123 4567 ', $person['phone_number']);
        $this->assertSame('<b>Unit 1</b>', $person['address_1']);
        $this->assertSame("a\r\nb", $person['comments']);
        $this->assertNull($person['gender']);
        // a field posted as an array is no text at all
        $this->assertSame('', People_rules::parse(['first_name' => ['x'], 'city' => ['y']], false)['person']['city']);
    }

    public function testGender(): void
    {
        $this->assertSame(1, People_rules::parse(['gender' => '1'], false)['person']['gender']);
        $this->assertSame(0, People_rules::parse(['gender' => '0'], false)['person']['gender']);
        $this->assertNull(People_rules::parse(['gender' => '2'], false)['person']['gender']);
        $this->assertNull(People_rules::parse([], false)['person']['gender']);
    }

    public function testTheEmailFormatOnlyWhenAsked(): void
    {
        $post = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'not an email'];
        $this->assertArrayNotHasKey('email', People_rules::parse($post, false)['errors']);
        $this->assertSame(['common_email_invalid_format', []], People_rules::parse($post, true)['errors']['email']);
        $this->assertArrayNotHasKey('email', People_rules::parse(['email' => 'a.b+c@mail.example.ph'] + $post, true)['errors']);
        $this->assertArrayNotHasKey('email', People_rules::parse(['email' => ''] + $post, true)['errors']);
    }

    public function testLongerThanTheColumnIsRefusedNeverCut(): void
    {
        $post = ['first_name' => 'A', 'last_name' => 'B', 'city' => str_repeat('ñ', 255)];
        $this->assertSame([], People_rules::parse($post, false)['errors']);
        $parsed = People_rules::parse(['city' => str_repeat('ñ', 256)] + $post, false);
        $this->assertSame(['rpos_people_too_long', ['common_city', '255']], $parsed['errors']['city']);
        $this->assertSame(str_repeat('ñ', 256), $parsed['person']['city']);
        $this->assertSame('City is too long (255 characters at most).', People_rules::message($parsed['errors']['city']));
        // comments are a TEXT column: 65,535 bytes
        $this->assertArrayNotHasKey('comments', People_rules::parse(['comments' => str_repeat('a', 65535)] + $post, false)['errors']);
        $this->assertSame(['rpos_people_text_too_long', ['common_comments']], People_rules::parse(['comments' => str_repeat('a', 65536)] + $post, false)['errors']['comments']);
    }
}
