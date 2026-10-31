<?php
use Radiance\Lang;

/**
 * What Sinag says over each check of the Investigation page (#147; owner, 2026-10-28: "per section kekwento ni sinag
 * ano yung issue, pano nangyare yon, known bug ba sya, pano aayusing"): four short parts, in the page's language.
 *   what  what was found here, from the check's own numbers (how many, whose most, what they add up to)
 *   how   how a record like this comes about
 *   bug   whether the POS itself is at fault: the known limits said plainly (the early cancels kept no record of who,
 *         the activity log only since October 2026, a cost that looks like a pack's); else what the records show
 *   fix   what to look at and what to change (a setting, a permission, a habit)
 * The how / bug / fix words are each check's own (language/<code>/rpos_investigation_lang.php: <check>_how|_bug|_fix);
 * nothing here accuses anyone: patterns to look at, never proof.
 */
final class Investigation_explain
{
    /**
     * @param string $summary the check's count line (Investigation::summary): its parts after the count are reused
     * @return array{found: int, what: string, how: string, bug: string, fix: string}
     */
    public static function of(string $check, array $result, string $summary): array
    {
        $rows = $result['rows'] ?? [];
        $found = match ($check) {
            'below_cost' => (int) ($result['counts']['main'] ?? count($rows)),
            'cash_shifts' => count($rows),
            // a delivery with no receiving, or a receiving with no paper: either is something to look at
            'supplier_papers' => (int) ($result['total'] ?? 0) + (int) ($result['no_paper'] ?? 0),
            default => (int) ($result['total'] ?? count($rows)),
        };
        $key = 'rpos_investigation_' . $check;
        if ($found === 0) {
            return ['found' => 0, 'what' => Lang::line('rpos_investigation_explain_none'), 'how' => '', 'bug' => '', 'fix' => ''];
        }
        // the records of the check itself (a supplier's paper: the deliveries with no receiving; the receivings with no
        // paper are said after it)
        $listed = $check === 'supplier_papers' ? (int) ($result['total'] ?? 0) : $found;
        $what = $listed > 0 ? Lang::line('rpos_investigation_explain_found', number_format($listed)) : '';
        // whose most: the person on most of the records shown, when one has most of them
        $who = array_count_values(array_filter(array_map(static fn (array $r): string => trim((string) ($r['who'] ?? $r['lowered_by'] ?? '')), $rows), static fn (string $w): bool => $w !== ''));
        arsort($who);
        if ($who !== [] && count($rows) >= 3 && reset($who) * 2 > count($rows)) {
            $what .= ' ' . Lang::line('rpos_investigation_explain_most', (string) key($who), (string) reset($who), (string) count($rows));
        }
        $parts = explode(' · ', $summary);
        array_shift($parts);
        if ($parts !== []) {
            $rest = rtrim(implode(' · ', $parts), '.') . '.';
            $what = trim($what . ' ' . mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1));
        }
        $bug = Lang::line($key . '_bug');
        if ($check === 'voids') {
            $old = count(array_filter($rows, static fn (array $r): bool => !empty($r['no_record'])));
            if ($old > 0) {
                $bug .= ' ' . Lang::line('rpos_investigation_voids_unrecorded', (string) $old);
            }
        } elseif ($check === 'below_cost' && (int) ($result['counts']['suspect'] ?? 0) > 0) {
            $bug .= ' ' . Lang::line('rpos_investigation_below_cost_bug_suspect', (string) (int) $result['counts']['suspect']);
        }

        return ['found' => $found, 'what' => $what, 'how' => Lang::line($key . '_how'), 'bug' => $bug, 'fix' => Lang::line($key . '_fix')];
    }
}
