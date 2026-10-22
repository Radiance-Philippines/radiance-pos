<?php
/**
 * A report as it was when its page opened. RadOSPOS put every row of a report into its page and bootstrap-table
 * paged and sorted them in the browser, so the figures on screen stayed those of the moment the page was made. A big
 * report does not fit in a page here (a year of detailed sales of a large shop is 79,000 sales and 300,000 lines),
 * so the engine's answer is kept for a while in the shop's cache folder (outside the website) and the page asks for
 * its pages and sorts from it: the same snapshot, without running the report again for each click.
 *
 *   p<person>-<token>.rows     PHP serialize: the answer without its details, its person, the details' index
 *   p<person>-<token>.details  one JSON line per sale / receiving (detailed reports), read by offset for the page shown
 *
 * A token is 32 random hex digits and only its owner (the signed-in person who made it) can read it. Snapshots older
 * than LIFETIME go when a new one is written, and a person keeps their KEEP newest (a 2-year detailed report of a
 * big shop is 160 MB on disk); a page that asks for a removed one runs the report again.
 */
final class Report_snapshot
{
    public const LIFETIME = 7200;
    public const KEEP = 4;

    public function __construct(private string $dir)
    {
    }

    /** RPOS_TENANT_DIR/cache/reports, or the system's temporary folder without a shop (tests) */
    public static function default_dir(): string
    {
        $base = defined('RPOS_TENANT_DIR') ? constant('RPOS_TENANT_DIR') . '/cache' : sys_get_temp_dir() . '/rpos-reports-cache';

        return $base . '/reports';
    }

    public static function valid_token(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{32}$/', $token) === 1;
    }

    /**
     * Keep an answer; returns its token and the snapshot as load() gives it back
     * @param array<string, mixed> $answer the engine's answer (its details are moved to the .details file)
     * @param array<string, mixed> $meta report, values, person
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function save(array $answer, array $meta): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('radiance-pos reports: cannot make the report cache folder ' . $this->dir);
        }
        $this->prune();
        $person = (int) ($meta['person'] ?? 0);
        $token = bin2hex(random_bytes(16));
        $index = [];
        if (isset($answer['details']) && is_array($answer['details'])) {
            $file = $this->path($token, 'details', $person);
            $out = fopen($file, 'wb');
            if ($out === false) {
                throw new RuntimeException('radiance-pos reports: cannot write ' . $file);
            }
            @chmod($file, 0600);
            $offset = 0;
            foreach ($answer['details'] as $id => $lines) {
                $line = json_encode([$lines, $answer['rewards'][$id] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                fwrite($out, $line);
                $index[(string) $id] = [$offset, strlen($line)];
                $offset += strlen($line);
            }
            fclose($out);
            unset($answer['details'], $answer['rewards']);
        }
        $answer['_meta'] = $meta + ['created' => time(), 'index' => $index];
        $file = $this->path($token, 'rows', $person);
        if (file_put_contents($file, serialize($answer), LOCK_EX) === false) {
            throw new RuntimeException('radiance-pos reports: cannot write ' . $file);
        }
        @chmod($file, 0600);
        $this->keep_newest($person, $token);

        return [$token, $answer];
    }

    /**
     * A snapshot of this person, or null (unknown, removed, someone else's)
     * @return array<string, mixed>|null
     */
    public function load(mixed $token, int $person_id): ?array
    {
        if (!self::valid_token($token)) {
            return null;
        }
        $file = $this->path($token, 'rows', $person_id);
        if (!is_file($file)) {
            return null;
        }
        $data = @unserialize((string) file_get_contents($file), ['allowed_classes' => false]);
        if (!is_array($data) || (int) ($data['_meta']['person'] ?? -1) !== $person_id) {
            return null;
        }
        @touch($file);
        if (is_file($this->path($token, 'details', $person_id))) {
            @touch($this->path($token, 'details', $person_id));
        }

        return $data;
    }

    /**
     * The details of the given rows (sale / receiving ids) of a snapshot: id => [lines, rewards]
     * @param list<int|string> $ids
     * @return array<string, array{0: list<array<string, mixed>>, 1: mixed}>
     */
    public function details(string $token, array $snapshot, array $ids): array
    {
        $index = $snapshot['_meta']['index'] ?? [];
        $file = $this->path($token, 'details', (int) ($snapshot['_meta']['person'] ?? 0));
        if ($index === [] || !self::valid_token($token) || !is_file($file)) {
            return [];
        }
        $in = fopen($file, 'rb');
        if ($in === false) {
            return [];
        }
        $out = [];
        foreach ($ids as $id) {
            $at = $index[(string) $id] ?? null;
            if ($at === null) {
                continue;
            }
            fseek($in, $at[0]);
            $decoded = json_decode((string) fread($in, $at[1]), true, 512, JSON_BIGINT_AS_STRING);
            if (is_array($decoded)) {
                $out[(string) $id] = [is_array($decoded[0]) ? $decoded[0] : [], $decoded[1] ?? null];
            }
        }
        fclose($in);

        return $out;
    }

    /** Snapshots older than LIFETIME go (a page still open on one runs its report again) */
    public function prune(?int $now = null): void
    {
        $now ??= time();
        foreach (array_merge(glob($this->dir . '/*.rows') ?: [], glob($this->dir . '/*.details') ?: []) as $file) {
            $time = @filemtime($file);
            if ($time !== false && $time < $now - self::LIFETIME) {
                @unlink($file);
            }
        }
    }

    /** A person's snapshots beyond the KEEP newest go (the one just written stays) */
    private function keep_newest(int $person, string $token): void
    {
        $files = glob($this->dir . '/p' . $person . '-*.rows') ?: [];
        if (count($files) <= self::KEEP) {
            return;
        }
        $times = [];
        foreach ($files as $file) {
            $times[$file] = (int) @filemtime($file);
        }
        arsort($times);
        foreach (array_slice(array_keys($times), self::KEEP) as $file) {
            if (str_contains($file, $token)) {
                continue;
            }
            @unlink($file);
            @unlink(substr($file, 0, -strlen('.rows')) . '.details');
        }
    }

    private function path(string $token, string $part, int $person): string
    {
        return $this->dir . '/p' . $person . '-' . $token . '.' . $part;
    }
}
