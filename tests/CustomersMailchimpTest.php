<?php
use PHPUnit\Framework\TestCase;

/*
 * The customers' MailChimp sync (modules/customers/lib/Customer_mailchimp.php), with a fake HTTP call: only a key whose
 * data centre looks like one, the member URL by md5 of the email, add-or-update without a status unless the form
 * showed it, the activity summed as Customers::view, nothing sent for a customer without an email.
 */
require_once __DIR__ . '/../modules/customers/lib/Customer_mailchimp.php';

final class CustomersMailchimpTest extends TestCase
{
    /** @var list<array{0: string, 1: string, 2: string, 3: ?array}> */
    private array $calls = [];

    private function chimp(?string $answer = '{"id":"x","email_address":"a@b.ph","status":"subscribed"}'): Customer_mailchimp
    {
        $chimp = Customer_mailchimp::make('abc123def-us21', 'list42', function (string $method, string $url, string $key, ?array $body) use ($answer): ?string {
            $this->calls[] = [$method, $url, $key, $body];

            return $answer;
        });
        $this->assertNotNull($chimp);

        return $chimp;
    }

    public function testOnlyARealLookingKeyAndList(): void
    {
        foreach ([['', 'list'], ['abc123', 'list'], ['abc-evil.example.com', 'list'], ['abc-us21/x', 'list'], ['abc-us21', ''], ['abc-us21', 'l/../x'], ['a-b-us21', 'list']] as [$key, $list]) {
            $this->assertNull(Customer_mailchimp::make($key, $list), $key . ' ' . $list);
        }
        $this->assertNotNull(Customer_mailchimp::make('abc123-us21', 'a1b2c3'));
    }

    public function testNotConfiguredWithoutTheSettingsOrTheKey(): void
    {
        \Radiance\AppConfig::set_all(['mailchimp_api_key' => '', 'mailchimp_list_id' => '']);
        $this->assertNull(Customer_mailchimp::from_settings(null, 'a-shop-key'));
        $key = 'a-shop-encryption-key';
        \Radiance\AppConfig::set_all(['mailchimp_api_key' => \RposConfig\Crypt::encrypt('abc123-us21', $key), 'mailchimp_list_id' => \RposConfig\Crypt::encrypt('list42', $key)]);
        $this->assertNotNull(Customer_mailchimp::from_settings(null, $key));
        $this->assertNull(Customer_mailchimp::from_settings(null, 'another-key'));
        $this->assertNull(Customer_mailchimp::from_settings(null, ''));
    }

    public function testAddOrUpdate(): void
    {
        $this->assertTrue($this->chimp()->save_member('Ana@B.ph', 'Ana', 'Cruz', null, null));
        [$method, $url, $key, $body] = $this->calls[0];
        $this->assertSame(['PUT', 'https://us21.api.mailchimp.com/3.0/lists/list42/members/' . md5('ana@b.ph'), 'abc123def-us21'], [$method, $url, $key]);
        $this->assertSame(['email_address' => 'Ana@B.ph', 'status_if_new' => 'subscribed', 'merge_fields' => ['FNAME' => 'Ana', 'LNAME' => 'Cruz']], $body);

        $this->chimp()->save_member('a@b.ph', 'A', 'B', 'unsubscribed', false);
        $this->assertSame(['status' => 'unsubscribed', 'vip' => false], array_intersect_key($this->calls[1][3], ['status' => 1, 'vip' => 1]));

        $this->assertFalse($this->chimp()->save_member('', 'No', 'Email', null, null));
        $this->assertCount(2, $this->calls);
    }

    public function testMemberActivityAndRemove(): void
    {
        $this->assertSame('subscribed', $this->chimp()->member('a@b.ph')['status']);
        $this->assertSame('GET', $this->calls[0][0]);
        $this->assertNull($this->chimp('{"status":404,"detail":"not found"}')->member('a@b.ph'));
        $this->assertNull($this->chimp(null)->member('a@b.ph'));
        $this->assertNull($this->chimp()->member(''));

        $activity = '{"activity":[{"action":"open","timestamp":"2026-10-20T08:00:00+00:00"},{"action":"sent","timestamp":"2026-10-19T08:00:00+00:00"},{"action":"click","timestamp":"2026-10-18T08:00:00+00:00"},{"action":"bounce"}]}';
        $this->assertSame(['total' => 4, 'open' => 1, 'unopen' => 1, 'click' => 1, 'lastopen' => '2026-10-20'], $this->chimp($activity)->activity('a@b.ph'));
        $this->assertStringEndsWith('/members/' . md5('a@b.ph') . '/activity', end($this->calls)[1]);

        $this->assertTrue($this->chimp('')->remove_member('a@b.ph'));
        $this->assertSame('DELETE', end($this->calls)[0]);
        $this->assertFalse($this->chimp('')->remove_member(''));
    }
}
