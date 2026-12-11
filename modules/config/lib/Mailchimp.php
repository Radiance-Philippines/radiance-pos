<?php
namespace RposConfig;

/**
 * Mailchimp's audience lists for an API key (Config::_mailchimp with Mailchimp_lib::getLists): GET /3.0/lists at the
 * key's data centre (the part after "-"). Fixed: the data centre must look like one ("us21"); putting whatever
 * follows the "-" into the address would let a crafted key send the request, key included, to any host. The host is
 * built from "us" and the number read as an integer, never from the key's own text (SonarCloud S5144).
 */
final class Mailchimp
{
    public const TIMEOUT = 10;

    /** @return array<string, string> list id => "name [members]" */
    public static function lists(string $api_key, ?callable $get = null): array
    {
        $parts = explode('-', $api_key);
        if ($api_key === '' || count($parts) !== 2 || !preg_match('/^us(\d{1,3})$/', $parts[1], $centre) || !preg_match('/^[A-Za-z0-9]+$/', $parts[0])) {
            return [];
        }
        // every Mailchimp data centre is "us" and a number
        $url = 'https://us' . (int) $centre[1] . '.api.mailchimp.com/3.0/lists?' . http_build_query(['fields' => 'lists.id,lists.name,lists.stats.member_count,lists.stats.merge_field_count']);
        $body = $get !== null ? $get($url, $api_key) : self::get($url, $api_key);
        $data = is_string($body) ? json_decode($body, true) : null;
        $lists = [];
        foreach (is_array($data['lists'] ?? null) ? $data['lists'] : [] as $list) {
            if (isset($list['id'], $list['name']) && is_scalar($list['id']) && is_scalar($list['name'])) {
                $lists[(string) $list['id']] = $list['name'] . ' [' . (int) ($list['stats']['member_count'] ?? 0) . ']';
            }
        }

        return $lists;
    }

    private static function get(string $url, string $api_key): ?string
    {
        if (\Radiance\Staging::refuse('mailchimp') || !function_exists('curl_init')) {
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
        ]);
        $body = curl_exec($ch);

        return is_string($body) ? $body : null;
    }
}
