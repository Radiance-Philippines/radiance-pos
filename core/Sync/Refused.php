<?php
namespace Radiance\Sync;

/**
 * A device's entry the server will not apply (radiance-pos-apps docs/SYNC.md section 9): the word the device is told
 * (table, online_only, id_block, insert_only, column, key, body, database) and what it was about.
 */
final class Refused extends \RuntimeException
{
    public function __construct(public readonly string $word, public readonly string $about = '')
    {
        parent::__construct($word . ($about !== '' ? ': ' . $about : ''));
    }
}
