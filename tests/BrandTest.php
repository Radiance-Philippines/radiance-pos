<?php
use PHPUnit\Framework\TestCase;
use Radiance\Brand;

/*
 * core/Brand (#79): the customer email's colour comes from the shop's logo. The logo's strong colour (not its white
 * background, black outline or see-through parts), always dark enough for white text; Radiance's blue otherwise.
 * The logos here are drawn for the test, not any shop's.
 */
final class BrandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rpos-brand-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** A 120 x 60 logo: a white field, a colour block, black text-like bars; optionally see-through around it */
    private function logo(string $name, array $color, bool $transparent = false, int $bar = 30): string
    {
        $im = imagecreatetruecolor(120, 60);
        imagesavealpha($im, true);
        $bg = $transparent ? imagecolorallocatealpha($im, 0, 0, 0, 127) : imagecolorallocate($im, 255, 255, 255);
        imagealphablending($im, false);
        imagefilledrectangle($im, 0, 0, 119, 59, $bg);
        imagealphablending($im, true);
        imagefilledrectangle($im, 10, 10, 10 + $bar, 50, imagecolorallocate($im, ...$color));
        imagefilledrectangle($im, 60, 25, 110, 30, imagecolorallocate($im, 10, 10, 10));
        $file = $this->dir . '/' . $name . '.png';
        imagepng($im, $file);

        return $file;
    }

    public function testTheLogosStrongColourReadableUnderWhite(): void
    {
        $green = Brand::from_logo($this->logo('green', [22, 163, 74]));
        $this->assertNotNull($green);
        [$r, $g, $b] = Brand::rgb($green);
        $this->assertTrue($g > $r && $g > $b, "green stays green: $green");
        $this->assertGreaterThanOrEqual(4.5, Brand::contrast_with_white(Brand::rgb($green)));
        // a light yellow is darkened until white text reads on it, keeping its hue
        $yellow = Brand::from_logo($this->logo('yellow', [250, 204, 21]));
        $this->assertGreaterThanOrEqual(4.5, Brand::contrast_with_white(Brand::rgb($yellow)));
        [$r, $g, $b] = Brand::rgb($yellow);
        $this->assertTrue($r >= $g && $g > $b, "still a yellow-brown: $yellow");
        // see-through around a red mark: red
        [$r, $g, $b] = Brand::rgb((string) Brand::from_logo($this->logo('red', [220, 38, 38], true)));
        $this->assertTrue($r > $g + 60 && $r > $b + 60);
    }

    public function testNoColourOrNoLogo(): void
    {
        // black and grey only: its dark grey
        $mono = Brand::from_logo($this->logo('mono', [60, 60, 60], false, 40));
        [$r, $g, $b] = Brand::rgb((string) $mono);
        $this->assertTrue(abs($r - $g) < 8 && abs($g - $b) < 8 && $r < 90, "a dark grey: $mono");
        // all white: nothing to read
        $im = imagecreatetruecolor(20, 20);
        imagefilledrectangle($im, 0, 0, 19, 19, imagecolorallocate($im, 255, 255, 255));
        imagepng($im, $this->dir . '/white.png');
        $this->assertNull(Brand::from_logo($this->dir . '/white.png'));
        $this->assertSame(Brand::DEFAULT, Brand::color($this->dir . '/white.png'));
        $this->assertSame(Brand::DEFAULT, Brand::color($this->dir . '/missing.png'));
        file_put_contents($this->dir . '/not.png', 'not a picture');
        $this->assertSame(Brand::DEFAULT, Brand::color($this->dir . '/not.png'));
    }

    public function testReadOncePerLogo(): void
    {
        $file = $this->logo('green', [22, 163, 74]);
        $cache = $this->dir . '/cache';
        $first = Brand::color($file, $cache);
        $this->assertCount(1, glob($cache . '/brand-*.txt'));
        $this->assertSame($first, Brand::color($file, $cache), 'from the cache');
        $this->assertSame('#ecf5ef', Brand::tint('#15803d'), 'a soft tint for backgrounds: 92% white');
    }
}
