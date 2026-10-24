<?php
namespace Radiance;

/**
 * Radiance's news on the sign-in page and Home (RadOSPOS helpers/radiance_news_helper.php, the same rules).
 * - The feed is the admin's (https://admin.radianceph.com/api/news.json: the posts written in the admin plus the
 *   site's hand-written ones, radianceph#6), or radianceph.com's own news.json when the admin does not answer.
 * - It is asked again every 10 minutes, with If-Modified-Since to the feed the copy came from (an unchanged feed is a
 *   304 with no body), and kept in the shop's folder.
 * - When no feed answers, the old copy (or the OSPOS retirement post) is shown, so signing in never waits more than
 *   the 2-second timeout per feed.
 */
final class News
{
    public const URLS = ['https://admin.radianceph.com/api/news.json', 'https://radianceph.com/news.json'];
    public const TTL = 600;

    /**
     * @param (callable(string $url, int $since): (array{body: string, modified: int}|string|null))|null $fetch the
     *   tests' own; a string 'unchanged' is a 304
     * @return array<int, array{title: string, summary: string, date: string, url: string}>
     */
    public static function posts(string $cache_dir, int $limit = 3, ?callable $fetch = null): array
    {
        $fetch ??= [self::class, 'fetch'];
        $file = rtrim($cache_dir, '/') . '/radiance-news.json';
        if (!is_file($file) || time() - (int) @filemtime($file) > self::TTL) {
            $since = is_file($file . '.modified') ? (int) @file_get_contents($file . '.modified') : 0;
            $source = is_file($file . '.source') ? trim((string) @file_get_contents($file . '.source')) : self::URLS[1];
            $kept = false;
            foreach (self::URLS as $url) {
                $fresh = $fetch($url, is_file($file) && $url === $source ? $since : 0);
                if ($fresh === 'unchanged') {
                    break;
                }
                if (is_array($fresh)) {
                    if (!is_dir($cache_dir)) {
                        @mkdir($cache_dir, 0750, true);
                    }
                    @file_put_contents($file, $fresh['body'], LOCK_EX);
                    @file_put_contents($file . '.modified', (string) $fresh['modified'], LOCK_EX);
                    @file_put_contents($file . '.source', $url, LOCK_EX);
                    $kept = true;
                    break;
                }
            }
            if (!$kept && is_file($file)) {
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

    /** @return array{body: string, modified: int}|string|null the feed, 'unchanged' (304), or null (no answer) */
    public static function fetch(string $url, int $since = 0): array|string|null
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $modified = 0;
        $ch = curl_init($url);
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
        if ($code === 304 && $since > 0) {
            return 'unchanged';
        }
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
