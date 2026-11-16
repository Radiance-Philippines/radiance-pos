<?php
namespace Radiance;

/**
 * An account change Radiance ID did not take at a Retired shop (core/RadianceIdAccount, §API (P3) 5 step 6): nothing was written.
 * `reason` is `later` (refused, no answer, unsigned, skipped: "try again in a minute") or `username_taken` (the form's own
 * words). `done` is how many of a list of deletions went before it stopped. The message never holds a value.
 */
final class RadianceIdAccountRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason = 'later', public int $done = 0, public readonly bool $unanswered = false)
    {
        parent::__construct('radiance-pos: Radiance ID did not take the account change (' . $reason . ')');
    }
}
