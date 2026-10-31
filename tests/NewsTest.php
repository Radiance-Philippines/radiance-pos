<?php
use PHPUnit\Framework\TestCase;
use Radiance\News;

/*
 * core/News.php: the sign-in page's and Home's news. The admin's feed first (radianceph#6: posts written in the
 * admin), radianceph.com's own when the admin does not answer; a 304 keeps the copy; nothing answering keeps it too.
 */
final class NewsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-news-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function feed(string ...$titles): string
    {
        return (string) json_encode(['site' => 'https://radianceph.com', 'posts' => array_map(static fn (string $t): array => ['slug' => strtolower($t), 'url' => 'https://radianceph.com/news/' . strtolower($t) . '/', 'date' => '2026-10-24', 'title' => $t, 'summary' => 's'], $titles)]);
    }

    public function testTheAdminsFeedFirstThenTheSite(): void
    {
        $asked = [];
        $posts = News::posts($this->dir, 3, function (string $url, int $since) use (&$asked) {
            $asked[] = [$url, $since];

            return ['body' => self::feed('Admin', 'Older'), 'modified' => 1761300000];
        });
        $this->assertSame(['Admin', 'Older'], array_column($posts, 'title'));
        $this->assertSame([[News::URLS[0], 0]], $asked, 'the admin answered: the site is not asked');
        $this->assertSame('October 24, 2026', $posts[0]['date']);

        // ten minutes on: If-Modified-Since to the admin, which says unchanged; the copy stays
        touch($this->dir . '/radiance-news.json', time() - 700);
        $asked = [];
        $posts = News::posts($this->dir, 3, function (string $url, int $since) use (&$asked) {
            $asked[] = [$url, $since];

            return 'unchanged';
        });
        $this->assertSame([[News::URLS[0], 1761300000]], $asked);
        $this->assertSame(['Admin', 'Older'], array_column($posts, 'title'));

        // the admin is down: radianceph.com's own feed, asked in full (the copy came from the admin)
        touch($this->dir . '/radiance-news.json', time() - 700);
        $asked = [];
        $posts = News::posts($this->dir, 3, function (string $url, int $since) use (&$asked) {
            $asked[] = [$url, $since];

            return $url === News::URLS[1] ? ['body' => self::feed('Site'), 'modified' => 0] : null;
        });
        $this->assertSame([[News::URLS[0], 1761300000], [News::URLS[1], 0]], $asked);
        $this->assertSame(['Site'], array_column($posts, 'title'));

        // nothing answers: the copy is shown and not asked for again for ten minutes
        touch($this->dir . '/radiance-news.json', time() - 700);
        $this->assertSame(['Site'], array_column(News::posts($this->dir, 3, fn () => null), 'title'));
        $this->assertGreaterThan(time() - 5, filemtime($this->dir . '/radiance-news.json'));
    }

    public function testNoCopyAndNoFeedShowsRadiancesNewsPage(): void
    {
        // #184: Radiance POS V3's own (the old OSPOS retirement post is for OSPOS's shops)
        $posts = News::posts($this->dir, 3, fn () => null);
        $this->assertSame(['News from Radiance', 'https://radianceph.com/news/'], [$posts[0]['title'], $posts[0]['url']]);
    }

    public function testOnlyRadiancephLinks(): void
    {
        $json = json_encode(['posts' => [['title' => 'x', 'url' => 'https://evil.example/']]]);
        $this->assertSame([], News::parse((string) $json));
    }
}
