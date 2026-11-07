<?php
use PHPUnit\Framework\TestCase;

/*
 * The Not found page (#60): one design for the site root (deploy/site/not-found.html, served by ErrorDocument) and
 * inside a shop (modules/templates/views/error_404.php), where the way out is the shop's home, not radianceph.com.
 */
final class NotFoundPageTest extends TestCase
{
    public function testTheSitePageStandsAlone(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__) . '/deploy/site/not-found.html');
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringContainsString('lang="tl"', $html, 'English and Tagalog');
        $this->assertStringContainsString('https://radianceph.com/', $html);
        // nothing it needs can itself be missing: no stylesheet, script or image from elsewhere; Sinag is written in (#220)
        $this->assertDoesNotMatchRegularExpression('#<link[^>]+stylesheet|<script[^>]+src=|<img(?![^>]*\ssrc="data:image/webp;base64,)#i', $html);
        $this->assertSame(1, preg_match('#<img class="nf-sun" src="data:image/webp;base64,([A-Za-z0-9+/=]+)"#', $html, $sun));
        $this->assertSame(file_get_contents(dirname(__DIR__) . '/public/images/sinag/sinag-160.webp'), base64_decode($sun[1], true), 'the plain whole Sinag');
        $this->assertStringContainsString('ErrorDocument 404 /not-found.html', (string) file_get_contents(dirname(__DIR__) . '/deploy/site/htaccess'));
    }

    public function testInsideAShopTheWayOutIsTheShopsHome(): void
    {
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        ob_start();
        require dirname(__DIR__) . '/modules/templates/views/error_404.php';
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('href="' . BASE_URL . '"', $html);
        $this->assertStringContainsString('Bumalik sa home ng tindahan', $html);
        $this->assertStringNotContainsString('Go to radianceph.com', $html);
        $this->assertStringNotContainsString('<!--primary-->', $html);
        $this->assertStringNotContainsString('ErrorDocument', $html, 'the maintainers\' comment is left out');
        $this->assertStringContainsString('We can\'t find this page.', $html);
    }
}
