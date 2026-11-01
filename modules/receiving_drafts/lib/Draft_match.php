<?php
/**
 * A DR line's wording matched to the shop's items (#196): the suggestions the person confirms, never a match made for
 * them. Ported from the JVM investigation's checked matcher (its tokens, nicknames and variant conflicts, its scores):
 *
 * - tokens(): upper case, the supplier's abbreviations spelled out (SYR -> SYRUP, RM -> RITEMED), sizes written one way
 *   (60 ML -> 60ML, 7.50ML -> 7.5ML), plurals made singular; nicknames rewritten first (E/S -> ES, EYE MO -> EYEMO);
 * - a suggestion counts only when the brand (the first word) agrees, no variant words conflict (ES / EXTREME,
 *   ISOPROPYL / ETHYL, STICK / INHALER / SPRAY / ROLL / OINTMENT, ADULT / KIDS / PEDIA, FORTE / PLUS / LITE, X2 / X3,
 *   FRESHBURST / COOLMINT) and the sizes agree (500MG is not 250MG, 60ML is not 120ML);
 * - score(): the shared words over all words, + the brand, + the size;
 * - the price check: a suggestion whose price per shop unit is more than PRICE_SPREAD off the item's cost (the last
 *   receiving's: the engine writes it on the item) is marked, and never the one offered first ("1 X 12" priced per box
 *   must not quietly become 1 piece of a box-priced item).
 * Pure: the items come in as arrays (tests/ReceivingDraftsRulesTest.php).
 */
final class Draft_match
{
    /** a suggestion whose price per shop unit is further than this from the item's cost is marked */
    public const PRICE_SPREAD = 0.40;
    /** the lowest score shown; HIGH and MARGIN make it the first offered */
    public const MIN_SCORE = 0.5;
    public const HIGH = 1.0;
    public const MARGIN = 0.25;

    private const ABBR = [
        'SYR' => 'SYRUP', 'SYRP' => 'SYRUP', 'SUSP' => 'SUSPENSION', 'DRP' => 'DROPS', 'DRPS' => 'DROPS', 'DROP' => 'DROPS',
        'TAB' => 'TABLET', 'TABS' => 'TABLET', 'TABLETS' => 'TABLET', 'CAP' => 'CAPSULE', 'CAPS' => 'CAPSULE', 'CAPSULES' => 'CAPSULE',
        'GRAN' => 'GRANULES', 'LOT' => 'LOTION', 'CRM' => 'CREAM', 'OINT' => 'OINTMENT', 'SOL' => 'SOLUTION', 'SACH' => 'SACHET',
        'PEDIA' => 'PEDIATRIC', 'ORNG' => 'ORANGE', 'GRN' => 'GREEN', 'STRAW' => 'STRAWBERRY', 'CHEW' => 'CHEWABLE',
        'BTL' => '', 'BOT' => '', 'PCS' => '', 'PC' => '', 'W' => '', 'WITH' => '', 'AND' => '', 'THE' => '', 'OF' => '', 'FOR' => '',
        'RM' => 'RITEMED', 'NO' => '', 'FLAV' => 'FLAVOR', 'FLAVOUR' => 'FLAVOR',
    ];
    private const UNIT = '/^(\d+(?:\.\d+)?)(ML|MG|G|GM|MCG|L|KG|IU|S)$/';
    /** the shops' own nicknames -> the supplier's wording */
    private const NICK = [
        ['/TEMPRA\s*\(1-5\)/', 'TEMPRA SYRUP'], ['/TEMPRA\s*6\s*\+/', 'TEMPRA FORTE SYRUP'],
        ['/RDL\s*NO\.?\s*(\d)/', 'RDL BABYFACE $1'], ['/\bSEBO\b/', 'CEBO'], ['/CALPOL\s*6\s*\+/', 'CALPOL 6 PLUS'],
        ['/BIOGESIC\s*\(7-12\)/', 'BIOGESIC 250MG'], ['/BIOGESIC\s*\(2-6\)/', 'BIOGESIC 120MG'],
        ['/\bVIVALYT\b/', 'VIVALYTE'], ['/\bPILLS\b/', 'PILL'],
        ['/\bEYE\s*MO\b/', 'EYEMO'], ['/E\/S\b/', 'ES'], ['/\bEXTRA\b/', 'ES'], ['/\bXTREME\b/', 'EXTREME'], ['/\bISO\b/', 'ISOPROPYL'],
        ['/EFFICASCENT OIL (?=\d)/', 'EFFICASCENT REGULAR '], ['/(\d+G)\s*X\s*(\d)\b/', '$1 X$2'], ['/\b(\d) IN 1\b/', 'X$1'],
        ['/KATINKO\s+SML/', 'KATINKO OINTMENT'], ['/KATINKO\s+BIG/', 'KATINKO OINTMENT'],
    ];
    /** words that name different variants: one on each side is a mismatch */
    private const CONFLICT = [['ES', 'EXTREME', 'REGULAR'], ['ISOPROPYL', 'ETHYL'], ['STICK', 'INHALER', 'SPRAY', 'ROLL', 'OINTMENT'],
        ['ADULT', 'KID', 'KIDS', 'PEDIA', 'PEDIATRIC', 'INFANT'], ['FORTE', 'PLUS', 'LITE'], ['X2', 'X3'], ['FRESHBURST', 'COOLMINT', 'ORIGINAL']];

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $s = mb_strtoupper($text, 'UTF-8');
        foreach (self::NICK as [$rx, $rep]) {
            $s = (string) preg_replace($rx, $rep, $s);
        }
        $s = str_replace(['**', "'S", '’S'], [' ', 'S ', 'S '], $s);
        $s = (string) preg_replace('/(\d)\s+(ML|MG|G|GM|MCG|IU)\b/', '$1$2', $s);
        $s = (string) preg_replace('/(\d)\.(\d)/', '$1DOT$2', $s);
        $s = str_replace('DOT', '.', (string) preg_replace('/[\/(),.\-+#*&]/', ' ', $s));
        $out = [];
        foreach (preg_split('/[^A-Z0-9.]+/', $s) ?: [] as $t) {
            $t = trim($t, '.');
            if ($t === '') {
                continue;
            }
            $t = self::ABBR[$t] ?? $t;
            if ($t === '') {
                continue;
            }
            if (preg_match(self::UNIT, $t, $m) === 1) {
                $u = str_replace('GM', 'G', $m[2]);
                $num = str_contains($m[1], '.') ? rtrim(rtrim($m[1], '0'), '.') : $m[1];
                $t = $num . $u;
            }
            if (strlen($t) > 4 && str_ends_with($t, 'S') && !ctype_digit(substr($t, 0, -1)) && preg_match(self::UNIT, $t) !== 1 && !in_array($t, ['PLUS', 'GLASS'], true)) {
                $t = substr($t, 0, -1);
            }
            $out[] = $t;
        }

        return $out;
    }

    /** @return array<string, true> the volumes and weights (60ML, 10G), a concentration's 5ML left out when a pack size is there */
    private static function vol(array $tk): array
    {
        $v = [];
        foreach ($tk as $t) {
            if (preg_match(self::UNIT, $t) === 1 && (str_ends_with($t, 'ML') || (str_ends_with($t, 'G') && !str_ends_with($t, 'MG')))) {
                $v[$t] = true;
            }
        }
        if (count($v) > 1) {
            $kept = array_filter($v, static fn ($x, string $t): bool => !(str_ends_with($t, 'ML') && (float) substr($t, 0, -2) <= 5), ARRAY_FILTER_USE_BOTH);
            $v = $kept !== [] ? $kept : $v;
        }

        return $v;
    }

    /** @return array<string, true> */
    private static function mg(array $tk): array
    {
        $v = [];
        foreach ($tk as $t) {
            if (preg_match(self::UNIT, $t) === 1 && str_ends_with($t, 'MG')) {
                $v[$t] = true;
            }
        }

        return $v;
    }

    /** the brand agrees: the first word, or "RM X" (RITEMED) and the item has X */
    public static function same_brand(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }

        return $a[0] === $b[0] || ($a[0] === 'RITEMED' && isset($a[1]) && in_array($a[1], $b, true));
    }

    /** the variant words and the sizes do not contradict each other ('' = they agree, else the reason) */
    public static function conflict(array $a, array $b): string
    {
        $sa = array_fill_keys($a, true);
        $sb = array_fill_keys($b, true);
        foreach (self::CONFLICT as $group) {
            $ga = array_intersect_key($sa, array_flip($group));
            $gb = array_intersect_key($sb, array_flip($group));
            if ($ga !== [] && $gb !== [] && array_intersect_key($ga, $gb) === []) {
                return 'variant';
            }
        }
        $ma = self::mg($a);
        $mb = self::mg($b);
        if ($ma !== [] && $mb !== [] && array_intersect_key($ma, $mb) === []) {
            return 'strength';
        }
        $va = self::vol($a);
        $vb = self::vol($b);
        if ($va !== [] && $vb !== [] && array_intersect_key($va, $vb) === []) {
            return 'size';
        }

        return '';
    }

    /** how alike a DR's wording and an item's name are (a4_match's score: words shared, the brand, the sizes) */
    public static function score(string $dr, string $item): float
    {
        return self::score_tokens(self::tokens($dr), self::tokens($item));
    }

    public static function score_tokens(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $sa = array_fill_keys($a, true);
        $sb = array_fill_keys($b, true);
        $word = static fn (string $t): bool => preg_match(self::UNIT, $t) !== 1 && !(ctype_digit($t) && strlen($t) > 2);
        $wa = array_filter(array_keys($sa), $word);
        $wb = array_filter(array_keys($sb), $word);
        $union = count(array_unique(array_merge($wa, $wb)));
        $s = count(array_intersect($wa, $wb)) / max(1, $union);
        if (self::same_brand($a, $b)) {
            $s += 0.35;
        }
        $va = self::vol($a);
        $vb = self::vol($b);
        if ($va !== [] && $vb !== []) {
            $s += array_intersect_key($va, $vb) !== [] ? 0.4 : -0.6;
        }
        $ma = self::mg($a);
        $mb = self::mg($b);
        if ($ma !== [] && $mb !== []) {
            $s += array_intersect_key($ma, $mb) !== [] ? 0.25 : -0.8;
        }
        foreach (self::CONFLICT as $group) {
            $ga = array_intersect_key($sa, array_flip($group));
            $gb = array_intersect_key($sb, array_flip($group));
            if ($ga !== [] && $gb !== [] && array_intersect_key($ga, $gb) === []) {
                $s -= 0.8;
            }
        }

        return round($s, 3);
    }

    /**
     * The items worth suggesting for a DR line: same brand, no conflict, best first; a suggestion whose price per shop
     * unit is too far from the item's cost is marked 'price_off' and comes after the others
     * @param list<array{item_id: int, name: string, cost: int, tokens?: list<string>}> $items the shop's items (cost: centavos per shop unit, 0 = none)
     * @param ?float $unit_cost the line's price per shop unit in centavos (amount / shop units), null when unknown
     * @return list<array{item_id: int, name: string, score: float, price_off: bool, first: bool}>
     */
    public static function suggest(string $dr_text, array $items, ?float $unit_cost, int $limit = 3): array
    {
        $a = self::tokens($dr_text);
        if ($a === []) {
            return [];
        }
        $found = [];
        foreach ($items as $item) {
            $b = $item['tokens'] ?? self::tokens((string) $item['name']);
            if (!self::same_brand($a, $b) || self::conflict($a, $b) !== '') {
                continue;
            }
            $score = self::score_tokens($a, $b);
            if ($score < self::MIN_SCORE) {
                continue;
            }
            $found[] = ['item_id' => (int) $item['item_id'], 'name' => (string) $item['name'], 'score' => $score, 'price_off' => !self::price_ok($unit_cost, (int) $item['cost']), 'first' => false];
        }
        usort($found, static fn (array $x, array $y): int => [$x['price_off'], -$x['score'], $x['item_id']] <=> [$y['price_off'], -$y['score'], $y['item_id']]);
        $found = array_slice($found, 0, $limit);
        if ($found !== [] && !$found[0]['price_off'] && $found[0]['score'] >= self::HIGH && (!isset($found[1]) || $found[0]['score'] - $found[1]['score'] >= self::MARGIN)) {
            $found[0]['first'] = true;
        }

        return $found;
    }

    /** the price per shop unit is within PRICE_SPREAD of the item's cost (true when either is not known) */
    public static function price_ok(?float $unit_cost, int $item_cost): bool
    {
        if ($unit_cost === null || $unit_cost <= 0 || $item_cost <= 0) {
            return true;
        }
        $off = abs($unit_cost - $item_cost) / $item_cost;

        return $off <= self::PRICE_SPREAD + 1e-9;
    }

    /** the brand's word, for finding the items worth scoring (the first token; "RM X" also X) */
    public static function brand_keys(string $dr_text): array
    {
        $a = self::tokens($dr_text);
        if ($a === []) {
            return [];
        }

        return $a[0] === 'RITEMED' && isset($a[1]) ? ['RITEMED', $a[1]] : [$a[0]];
    }
}
