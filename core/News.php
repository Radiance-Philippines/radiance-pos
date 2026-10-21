<?php
namespace Radiance;

/**
 * radianceph.com's news on the sign-in page (RadOSPOS helpers/radiance_news_helper.php, the same rules):
 * https://radianceph.com/news.json is asked again every 10 minutes with If-Modified-Since (an unchanged feed is a
 * 304 with no body), kept in the shop's folder, and when the site does not answer the old copy (or the OSPOS
 * retirement post) is shown, so signing in never waits more than the 2-second timeout.
 */
final class News
{
    public const URL = 'https://radianceph.com/news.json';
    public const TTL = 600;

    /** @return array<int, array{title: string, summary: string, date: string, url: string}> */
    public static function posts(string $cache_dir, int $limit = 3): array
    {
        $file = rtrim($cache_dir, '/') . '/radiance-news.json';
        if (!is_file($file) || time() - (int) @filemtime($file) > self::TTL) {
            $since = is_file($file . '.modified') ? (int) @file_get_contents($file . '.modified') : 0;
            $fresh = self::fetch(is_file($file) ? $since : 0);
            if ($fresh !== null) {
                if (!is_dir($cache_dir)) {
                    @mkdir($cache_dir, 0750, true);
                }
                @file_put_contents($file, $fresh['body'], LOCK_EX);
                @file_put_contents($file . '.modified', (string) $fresh['modified'], LOCK_EX);
            } elseif (is_file($file)) {
                @touch($file);
            }
        }
        $posts = is_file($file) ? self::parse((string) @file_get_contents($file)) : [];
        if ($posts === []) {
            $posts = [[
                'title' => 'Our hosted OSPOS retires after December 31, 2026',
                'summary' => 'Radiance Innovation Centers in the Philippines is retiring the Open Source Point of Sale we host for our clients. It runs as usual until December 31, 2026, and starting January 2027 every client moves to Radiance Store.',
                'date' => 'October 20, 2026',
                'url' => 'https://radianceph.com/news/ospos-retires-december-2026/',
            ]];
        }

        return array_slice($posts, 0, $limit);
    }

    /** @return array{body: string, modified: int}|null */
    public static function fetch(int $since = 0): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $modified = 0;
        $ch = curl_init(self::URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'RadiancePOS/news',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$modified): int {
                if (stripos($header, 'Last-Modified:') === 0) {
                    $modified = (int) strtotime(trim(substr($header, 14)));
                }

                return strlen($header);
            },
        ]);
        if ($since > 0) {
            curl_setopt($ch, CURLOPT_TIMECONDITION, CURL_TIMECOND_IFMODSINCE);
            curl_setopt($ch, CURLOPT_TIMEVALUE, $since);
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($code !== 200 || !is_string($body) || self::parse($body) === []) {
            return null;
        }

        return ['body' => $body, 'modified' => $modified];
    }

    /** Posts from the feed; only https://radianceph.com/ links are kept */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['posts']) || !is_array($data['posts'])) {
            return [];
        }
        $posts = [];
        foreach ($data['posts'] as $post) {
            if (!is_array($post) || empty($post['title']) || !is_string($post['url'] ?? null) || strpos($post['url'], 'https://radianceph.com/') !== 0) {
                continue;
            }
            $date = isset($post['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $post['date']) ? date('F j, Y', strtotime($post['date'])) : '';
            $posts[] = ['title' => (string) $post['title'], 'summary' => (string) ($post['summary'] ?? ''), 'date' => $date, 'url' => $post['url']];
        }

        return $posts;
    }
}
