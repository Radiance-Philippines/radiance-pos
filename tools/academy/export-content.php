<?php

use Radiance\Certification;
use Radiance\Help;
use Radiance\Tutorials;

/*
| Radiance Academy's content, exported from a radiance-pos checkout (docs/ACADEMY.md §3 and §API "content export").
| This is the reference for radiance-pos's `tools/academy-export.php content`: it reads the checkout, never changes it,
| and prints one JSON document (format "radiance-academy-content", v 1) that `php artisan academy:import-content`
| takes. `academy:import-content <checkout>` runs this script itself, in its own PHP process, so radiance-pos's code
| never loads inside the admin.
|
|   php scripts/academy/export-content.php <radiance-pos checkout> [--timings=<dir>[,<dir>…]] > content.json
|
| From the checkout: core/Tutorials::ALL and GROUPS (57 tutorials), core/Help::ALL, GROUPS and SIGNIN (61 + 4
| questions), core/Certification::ROLES and KEY (the courses), their words in language/{en-US,tl-PH}/rpos_*_lang.php,
| and each video and poster in public/images/tutorials (<id>.mp4 Taglish, <id>.en.mp4 English): its length and whether
| it has Sinag's voice, read from the MP4 itself.
|
| --timings: the tutorial pipeline's recording folders (tools/tutorials/record.cjs writes <raw>/<id>.json and
| <id>.en.json: when each spoken line starts). For each video the recording whose length matches it (within 1.5 s)
| and whose steps are as many as its words' gives each step's start in the video (the line's time less the lead the
| encoder cut, tools/tutorials/encode.sh). None found: the step has no time, and the player starts at 0.
*/

if ($argc < 2 || ! is_dir($argv[1].'/core') || ! is_file($argv[1].'/core/Tutorials.php')) {
    fwrite(STDERR, "usage: php export-content.php <radiance-pos checkout> [--timings=<dir>[,<dir>...]]\n");
    exit(2);
}

$pos = rtrim($argv[1], '/');
$timingDirs = [];
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--timings=')) {
        $timingDirs = array_values(array_filter(array_map('trim', explode(',', substr($arg, strlen('--timings=')))), 'is_dir'));
    }
}

require $pos.'/core/Tutorials.php';
require $pos.'/core/Help.php';
require $pos.'/core/Certification.php';

/** @return array<string, string> a language file's lines */
function lang_file(string $file): array
{
    $lang = [];
    if (is_file($file)) {
        include $file;
    }

    return $lang;
}

/** @return list<string> a line's parts, split at | */
function parts(string $line): array
{
    return array_values(array_filter(array_map('trim', explode('|', $line)), fn (string $p): bool => $p !== ''));
}

/** @return array{seconds: float|null, voiced: bool} an MP4's length (its mvhd box) and whether it has sound */
function mp4_info(string $file): array
{
    $head = (string) @file_get_contents($file, false, null, 0, 524288);
    $seconds = null;
    $at = strpos($head, 'mvhd');
    if ($at !== false) {
        $version = ord($head[$at + 4]);
        if ($version === 1) {
            $scale = unpack('N', substr($head, $at + 24, 4))[1];
            $duration = unpack('J', substr($head, $at + 28, 8))[1];
        } else {
            $scale = unpack('N', substr($head, $at + 16, 4))[1];
            $duration = unpack('N', substr($head, $at + 20, 4))[1];
        }
        $seconds = $scale > 0 ? round($duration / $scale, 2) : null;
    }

    return ['seconds' => $seconds, 'voiced' => preg_match('/hdlr.{8}soun/s', $head) === 1];
}

/**
 * Each step's start in the video, from the recording that matches it
 *
 * @param  list<string>  $dirs
 * @param  list<string>  $steps
 * @return list<float>|null
 */
function step_times(array $dirs, string $name, array $steps, ?float $seconds): ?array
{
    $best = null;
    $bestScore = null;
    foreach ($dirs as $dir) {
        $file = $dir.'/'.$name.'.json';
        $meta = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($meta) || ! is_array($meta['lines'] ?? null)) {
            continue;
        }
        $lead = (float) ($meta['lead'] ?? 0);
        $until = isset($meta['until']) ? (float) $meta['until'] : null;
        $lines = array_values(array_filter($meta['lines'], fn ($l): bool => is_array($l) && ($l['kind'] ?? '') === 'step'));
        if (count($lines) !== count($steps) || $lines === []) {
            continue;
        }
        $off = $seconds !== null && $until !== null ? abs(($until - $lead) - $seconds) : 99.0;
        if ($seconds !== null && $off > 1.5) {
            continue;
        }
        $same = 0;
        foreach ($lines as $i => $line) {
            $same += trim((string) ($line['text'] ?? '')) === $steps[$i] ? 1 : 0;
        }
        // the closest in length first, then the one whose words are the steps', then the newest
        $score = [$off, -$same, -filemtime($file)];
        if ($bestScore === null || $score < $bestScore) {
            $bestScore = $score;
            $best = array_map(fn (array $l): float => round(max(0, (float) $l['at'] - $lead), 2), $lines);
        }
    }

    return $best;
}

$words = [
    'en' => lang_file($pos.'/language/en-US/rpos_tutorials_lang.php') + lang_file($pos.'/language/en-US/rpos_help_lang.php') + lang_file($pos.'/language/en-US/rpos_cert_lang.php'),
    'tl' => lang_file($pos.'/language/tl-PH/rpos_tutorials_lang.php') + lang_file($pos.'/language/tl-PH/rpos_help_lang.php') + lang_file($pos.'/language/tl-PH/rpos_cert_lang.php'),
];
$media = $pos.'/public/images/tutorials';

$tutorials = [];
foreach (Tutorials::ALL as $id => [$module, $pages, $group]) {
    $key = Tutorials::key($id);
    $row = ['id' => $id, 'module' => $module, 'pages' => array_values($pages), 'group' => $group];
    foreach (['tl' => '', 'en' => '.en'] as $lang => $mark) {
        $video = is_file($media.'/'.$id.$mark.'.mp4') ? $id.$mark.'.mp4' : null;
        $info = $video !== null ? mp4_info($media.'/'.$video) : ['seconds' => null, 'voiced' => false];
        $steps = parts($words[$lang][$key.'_steps'] ?? '');
        $row[$lang] = [
            'title' => $words[$lang][$key.'_title'] ?? '',
            'lead' => $words[$lang][$key.'_lead'] ?? '',
            'steps' => $steps,
            'step_at' => $video !== null ? step_times($timingDirs, $id.$mark, $steps, $info['seconds']) : null,
            'video' => $video,
            'poster' => is_file($media.'/'.$id.$mark.'.jpg') ? $id.$mark.'.jpg' : null,
            'seconds' => $info['seconds'],
            'voiced' => $info['voiced'],
        ];
    }
    $tutorials[] = $row;
}

$help = [];
foreach (Help::ALL as $id => [$module, $group, $links]) {
    $key = Help::key($id);
    $row = ['id' => $id, 'module' => $module, 'group' => $group, 'tutorials' => array_values($links)];
    foreach (['en', 'tl'] as $lang) {
        $row[$lang] = ['q' => $words[$lang][$key.'_q'] ?? '', 'a' => parts($words[$lang][$key.'_a'] ?? '')];
    }
    $help[] = $row;
}

$signin = [];
foreach (Help::SIGNIN as $id) {
    $key = Help::signin_key($id);
    $row = ['id' => $id];
    foreach (['en', 'tl'] as $lang) {
        $row[$lang] = ['q' => $words[$lang][$key.'_q'] ?? '', 'a' => parts($words[$lang][$key.'_a'] ?? '')];
    }
    $signin[] = $row;
}

$courses = [];
foreach (Certification::ROLES as $role => $items) {
    $row = ['role' => $role, 'key' => Certification::KEY[$role], 'items' => array_values($items)];
    foreach (['en', 'tl'] as $lang) {
        $row[$lang] = str_replace('%1', $words[$lang]['rpos_cert_role_'.$role] ?? ucfirst($role), $words[$lang]['rpos_cert_badge'] ?? 'Certified Radiance %1');
    }
    $courses[] = $row;
}

$head = @file_get_contents($pos.'/.git/HEAD');
$commit = null;
if (is_string($head) && str_starts_with($head, 'ref: ')) {
    $ref = trim(substr($head, 5));
    $commit = is_file($pos.'/.git/'.$ref) ? trim((string) file_get_contents($pos.'/.git/'.$ref)) : null;
} elseif (is_string($head)) {
    $commit = trim($head);
}

echo json_encode([
    'kind' => 'radiance-academy-content',
    'v' => 1,
    'source' => ['repo' => 'radiance-pos', 'commit' => $commit, 'at' => gmdate('c')],
    'groups' => ['tutorials' => Tutorials::GROUPS, 'help' => Help::GROUPS],
    'tutorials' => $tutorials,
    'help' => $help,
    'signin' => $signin,
    'courses' => $courses,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
