<?php
use PHPUnit\Framework\TestCase;

/*
 * engine/Core.php serves vendor and module assets only from inside their directory (Aikido, Path Traversal): a
 * directory whose name only starts the same ("../vendor-old" beside "../vendor") is outside it.
 */
if (!class_exists('Core', false)) {
    require_once __DIR__ . '/../engine/Core.php';
}

final class EngineAssetPathTest extends TestCase
{
    private static function inside(string $path, string|false $base): bool
    {
        $method = new ReflectionMethod('Core', 'is_inside');

        return (bool) $method->invoke(null, $path, $base);
    }

    public function test_a_path_is_inside_its_directory_only_by_whole_directory_names(): void
    {
        $s = DIRECTORY_SEPARATOR;
        $base = $s . 'srv' . $s . 'app' . $s . 'vendor';
        $this->assertTrue(self::inside($base . $s . 'lib' . $s . 'a.css', $base));
        $this->assertTrue(self::inside($base, $base), 'the directory itself');
        $this->assertTrue(self::inside($base . $s . 'a.css', $base . $s), 'a base given with its separator');
        $this->assertFalse(self::inside($s . 'srv' . $s . 'app' . $s . 'vendor-old' . $s . 'secret.php', $base), 'a sibling with the same start');
        $this->assertFalse(self::inside($s . 'srv' . $s . 'app' . $s . 'vendorx', $base));
        $this->assertFalse(self::inside($s . 'etc' . $s . 'passwd', $base));
        $this->assertFalse(self::inside($base . $s . 'a.css', false), 'no base directory (realpath failed) lets nothing through');
        $this->assertFalse(self::inside($base . $s . 'a.css', ''));
    }
}
