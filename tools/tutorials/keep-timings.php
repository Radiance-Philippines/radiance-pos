<?php
/**
 * Each published take's timing, kept (radianceph docs/ACADEMY.md §API 4; PM, 2026-11-10: only 37 of the 57 tutorials
 * had step times, the other takes' <raw>/<id>.json lost):
 *   php tools/tutorials/keep-timings.php <raw dir> [<raw dir> ...]
 * For every video in public/images/tutorials (<id>.mp4 Taglish, <id>.en.mp4 English), the recording's <id>.json that
 * made it, chosen as Radiance Academy chooses it (tools/academy/export-content.php step_times: as many spoken steps as
 * the tutorial's words, a length within 1.5 s of the video's after the lead the encoder cut, then the most steps worded
 * the same, then the newest), is copied to tools/tutorials/timings/, which competes too, so a kept one is replaced only
 * by a better one. Run it after every publish with the take's raw folder (README.md), and once over the old folders.
 * Reads the videos' length with ffprobe (ribs02). Prints what it kept and which videos still have none.
 */
if (PHP_SAPI !== 'cli' || $argc < 2) {
    fwrite(STDERR, "usage: php tools/tutorials/keep-timings.php <raw dir> [<raw dir> ...]\n");
    exit(2);
}
$repo = dirname(__DIR__, 2);
require $repo . '/core/Tutorials.php';
$kept = $repo . '/tools/tutorials/timings';
$dirs = array_merge([$kept], array_values(array_filter(array_slice($argv, 1), 'is_dir')));
$words = [];
foreach (['tl' => 'tl-PH', 'en' => 'en-US'] as $lang => $code) {
    $lang_lines = [];
    $lang_file = $repo . '/language/' . $code . '/rpos_tutorials_lang.php';
    (static function () use ($lang_file, &$lang_lines): void {
        $lang = [];
        include $lang_file;
        $lang_lines = $lang;
    })();
    $words[$lang] = $lang_lines;
}
$seconds = static function (string $file): ?float {
    $out = trim((string) shell_exec('ffprobe -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($file) . ' 2>/dev/null'));

    return is_numeric($out) ? (float) $out : null;
};
$steps_of = static fn (string $line): array => array_values(array_filter(array_map('trim', explode('|', $line)), static fn (string $p): bool => $p !== ''));
$copied = 0;
$have = 0;
$none = [];
foreach (array_keys(\Radiance\Tutorials::ALL) as $id) {
    foreach (['tl' => '', 'en' => '.en'] as $lang => $mark) {
        $video = $repo . '/public/images/tutorials/' . $id . $mark . '.mp4';
        if (!is_file($video)) {
            continue;
        }
        $length = $seconds($video);
        $steps = $steps_of((string) ($words[$lang][\Radiance\Tutorials::key($id) . '_steps'] ?? ''));
        $best = null;
        $best_score = null;
        foreach ($dirs as $dir) {
            $file = $dir . '/' . $id . $mark . '.json';
            $meta = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($meta) || !is_array($meta['lines'] ?? null)) {
                continue;
            }
            $lead = (float) ($meta['lead'] ?? 0);
            $until = isset($meta['until']) ? (float) $meta['until'] : null;
            $lines = array_values(array_filter($meta['lines'], static fn ($l): bool => is_array($l) && ($l['kind'] ?? '') === 'step'));
            if ($lines === [] || count($lines) !== count($steps) || $length === null || $until === null || abs(($until - $lead) - $length) > 1.5) {
                continue;
            }
            $same = 0;
            foreach ($lines as $i => $line) {
                $same += trim((string) ($line['text'] ?? '')) === $steps[$i] ? 1 : 0;
            }
            $score = [abs(($until - $lead) - $length), -$same, -filemtime($file)];
            if ($best_score === null || $score < $best_score) {
                [$best, $best_score] = [$file, $score];
            }
        }
        if ($best === null) {
            $none[] = $id . $mark;
            continue;
        }
        $have++;
        $target = $kept . '/' . $id . $mark . '.json';
        if (realpath($best) !== realpath($target)) {
            copy($best, $target);
            touch($target, (int) filemtime($best));
            $copied++;
            echo 'kept ', $id . $mark, '.json from ', $best, "\n";
        }
    }
}
echo $have, ' videos have their timing (', $copied, ' copied now); none for ', count($none), ($none !== [] ? ': ' . implode(' ', $none) : ''), "\n";
