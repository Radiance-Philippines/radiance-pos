<?php
/**
 * Radiance Academy's exports (radianceph docs/ACADEMY.md §API 3):
 *   php tools/academy-export.php content [--timings=<dir>[,<dir>...]] > content.json
 * prints the Academy's content (format "radiance-academy-content", v 1: the tutorials, Help, Certified Radiance, each
 * video's length and voice, each step's start) for `php artisan academy:import-content <file>` in the admin. The work
 * is radianceph admin/scripts/academy/export-content.php, kept here unchanged as tools/academy/export-content.php
 * (copy it again when the admin's changes). The timings default to tools/tutorials/timings, where the recording
 * pipeline keeps each published take's <id>.json (tools/tutorials/keep-timings.php).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (($argv[1] ?? '') !== 'content') {
    fwrite(STDERR, "usage: php tools/academy-export.php content [--timings=<dir>[,<dir>...]]\n");
    exit(2);
}
$repo = dirname(__DIR__);
$rest = array_slice($argv, 2);
if (!array_filter($rest, static fn (string $a): bool => str_starts_with($a, '--timings='))) {
    $rest[] = '--timings=' . $repo . '/tools/tutorials/timings';
}
$argv = array_merge([__DIR__ . '/academy/export-content.php', $repo], $rest);
$argc = count($argv);
require __DIR__ . '/academy/export-content.php';
