<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/golden/GoldenReplay.php';

/**
 * The golden master: every recorded the reference app scenario (tests/golden) played through the money engine (core/Pos)
 * must show and save what the reference app showed and saved. A failure lists the first paths that differ, e.g.
 * "steps/3(complete)/reprint/display/payments/0: expected "Cash -₱0.00", got "Cash ₱0.00"".
 */
final class GoldenTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function scenarios(): array
    {
        $out = [];
        foreach (GoldenReplay::ids() as $id) {
            $out[$id] = [$id];
        }

        return $out;
    }

    #[DataProvider('scenarios')]
    public function test_the_engine_matches_the_recording(string $id): void
    {
        $diffs = GoldenReplay::run($id);
        $this->assertSame([], $diffs, "$id differs from the reference app:\n  " . implode("\n  ", array_slice($diffs, 0, 12)));
    }
}
