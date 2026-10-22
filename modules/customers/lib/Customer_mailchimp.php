<?php
require_once dirname(__DIR__, 2) . '/config/lib/Crypt.php';

/**
 * A shop's MailChimp audience for its customers (RadOSPOS libraries/Mailchimp_lib.php as Customers uses it):
 * the member and their e-mail activity for the form's MailChimp tab, add-or-update on save and on CSV import, remove
 * on delete. On only when Settings > Integrations holds an API key and a list (stored encrypted, RposConfig\Crypt).
 * Calls are made after the database work has been saved, never inside a transaction.
 *
 * Fixed on purpose: the key's data centre must look like one ("us21") and the list id like an id, so a crafted key
 * cannot send the request (key included) to another host (OSPOS put whatever followed the "-" into the address);
 * a customer without an email is not sent; the form sends the status and VIP flag only when its MailChimp tab showed
 * them (OSPOS sent status null and VIP false otherwise, clearing VIP); the CSV import sends the last name as the last
 * name (OSPOS passed it as the status, with an empty last name) and keeps an existing member's status.
 */
final class Customer_mailchimp
{
    public const TIMEOUT = 10;

    /** @var callable(string, string, string, ?array): ?string method, url, api key, body => response body */
    private $http;

    public function __construct(private string $api_key, private string $list_id, private string $data_centre, ?callable $http = null)
    {
        $this->http = $http ?? [self::class, 'request'];
    }

    /**
     * The shop's MailChimp, or null when it has none (no key, no list, no ENCRYPTION_KEY to read them, or not valid)
     * @param callable|null $http for tests
     */
    public static function from_settings(?callable $http = null, ?string $encryption_key = null): ?self
    {
        $key = $encryption_key ?? \RposConfig\Crypt::key();
        $api_key = \RposConfig\Crypt::decrypt(\Radiance\AppConfig::get('mailchimp_api_key'), $key) ?? '';
        $list_id = \RposConfig\Crypt::decrypt(\Radiance\AppConfig::get('mailchimp_list_id'), $key) ?? '';

        return self::make($api_key, $list_id, $http);
    }

    /** null unless the key reads "<key>-<dc>" with a real-looking data centre and the list id is an id */
    public static function make(string $api_key, string $list_id, ?callable $http = null): ?self
    {
        $parts = explode('-', $api_key);
        if (count($parts) !== 2 || !preg_match('/^[A-Za-z0-9]+$/', $parts[0]) || !preg_match('/^[a-z]{2,4}\d{1,3}$/', $parts[1]) || !preg_match('/^[A-Za-z0-9]+$/', $list_id)) {
            return null;
        }

        return new self($api_key, $list_id, $parts[1], $http);
    }

    /** getMemberInfo: the member's record (status, vip, member_rating, email_client, ...), or null */
    public function member(string $email): ?array
    {
        return $email === '' ? null : $this->call('GET', 'lists/' . $this->list_id . '/members/' . md5(strtolower($email)));
    }

    /**
     * getMemberActivity summed as Customers::view does: sent (unopened), opened, clicked, total, and the day of the
     * latest open or click
     * @return array{total: int, open: int, unopen: int, click: int, lastopen: string}|null
     */
    public function activity(string $email): ?array
    {
        $data = $email === '' ? null : $this->call('GET', 'lists/' . $this->list_id . '/members/' . md5(strtolower($email)) . '/activity');

        return is_array($data) && is_array($data['activity'] ?? null) ? self::summary($data['activity']) : null;
    }

    /** @param list<array<string, mixed>> $activities */
    public static function summary(array $activities): array
    {
        $summary = ['total' => 0, 'open' => 0, 'unopen' => 0, 'click' => 0, 'lastopen' => ''];
        foreach ($activities as $activity) {
            $action = is_array($activity) ? (string) ($activity['action'] ?? '') : '';
            if ($action === 'sent') {
                $summary['unopen']++;
            } elseif ($action === 'open' || $action === 'click') {
                if ($summary['lastopen'] === '') {
                    $summary['lastopen'] = substr((string) ($activity['timestamp'] ?? ''), 0, 10);
                }
                $summary[$action]++;
            }
            $summary['total']++;
        }

        return $summary;
    }

    /** addOrUpdateMember (PUT): $status / $vip null leave the member's own */
    public function save_member(string $email, string $first_name, string $last_name, ?string $status, ?bool $vip): bool
    {
        if ($email === '') {
            return false;
        }
        $body = ['email_address' => $email, 'status_if_new' => 'subscribed', 'merge_fields' => ['FNAME' => $first_name, 'LNAME' => $last_name]];
        if ($status !== null) {
            $body['status'] = $status;
        }
        if ($vip !== null) {
            $body['vip'] = $vip;
        }

        return $this->call('PUT', 'lists/' . $this->list_id . '/members/' . md5(strtolower($email)), $body) !== null;
    }

    /** removeMember (DELETE) */
    public function remove_member(string $email): bool
    {
        return $email !== '' && $this->call('DELETE', 'lists/' . $this->list_id . '/members/' . md5(strtolower($email))) !== null;
    }

    private function call(string $method, string $path, ?array $body = null): ?array
    {
        $url = 'https://' . $this->data_centre . '.api.mailchimp.com/3.0/' . $path;
        try {
            $response = ($this->http)($method, $url, $this->api_key, $body);
        } catch (\Throwable $e) {
            error_log('radiance-pos mailchimp: ' . $e->getMessage());

            return null;
        }
        if (!is_string($response)) {
            return null;
        }
        if ($response === '') {
            return []; // DELETE answers 204 with no body
        }
        $data = json_decode($response, true);
        if (!is_array($data) || (isset($data['detail']) && is_int($data['status'] ?? null))) {
            return null; // an API error ({"status": 404, "detail": ...})
        }

        return $data;
    }

    /** The HTTP call (cURL), as MailchimpConnector: Basic auth "user:<key>", JSON, 10 s */
    public static function request(string $method, string $url, string $api_key, ?array $body): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_USERPWD => 'user:' . $api_key,
            CURLOPT_USERAGENT => 'PHP-MCAPI/3.0',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CUSTOMREQUEST => $method,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return is_string($response) && $status >= 200 && $status < 300 ? $response : null;
    }
}
