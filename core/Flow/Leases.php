<?php
namespace Radiance\Flow;

/**
 * The leases already used (PROTOCOL §2), in a JSON object lease => when it was used, under flock
 * (run/flow-leases.json); a lease is accepted once. Each is kept until its signed request can no longer be sent again
 * (Run::SKEW each way, and a minute more), however many come meanwhile: a count limit let a flood of new leases push an
 * old one out while its request was still good (Aikido: Improper Authentication).
 */
final class Leases
{
    /** @return bool true the first time $lease is seen; false when it was used before (or the file cannot be locked) */
    public static function use(string $file, string $lease, int $now, int $keep_seconds): bool
    {
        // the book itself is the Radiance SDK's (core/lib/radiance-sdk), which took this file's format and window
        return (new \Radiance\Sdk\Flow\LeaseBook($file, $keep_seconds))->take($lease, $now);
    }
}
