<?php
/**
 * Why stock was cut or added by hand (#199; the JVM investigation, 2026-11-01: hand cuts were left blank or kept the
 * default text of a manual quantity edit, so nobody could tell a count from a loss). Update stock asks for one of
 * CODES (its remarks optional, needed for Other); the phone count is COUNT, the CSV import IMPORT, a new item's first
 * stock rows NEW_ITEM, never picked by a person.
 *
 * The stock move's comment (inventory.trans_comment) is "<label>: <remarks>", or the label alone, always in English:
 * it is saved into the shop's data and read later in any language (the Investigation counts every move that is not
 * "POS n", "RECV n" or "Deleting receiving n" as a hand change, and one with an empty comment as one without a reason;
 * none of these labels starts so, and none is empty). What a person reads is the label in their own language
 * (rpos_items_reason_<code>). Pure: tests/StockReasonsTest.php.
 */
final class Stock_reasons
{
    /**
     * The reasons a person picks: code => [the label written into the stock move, the way it moves the stock: 'out' a
     * cut only, 'in' an add only, '' either]
     */
    public const CODES = [
        'lacking' => ['Lacking', 'out'],
        'over' => ['Over', 'in'],
        'expired' => ['Expired / damaged', 'out'],
        'transfer' => ['Transfer / pull-out', ''],
        'wrong_entry' => ['Wrong entry', ''],
        'switch' => ['Switch', ''],
        'staff' => ['Charged to staff', 'out'],
        'supplier' => ['Returned to supplier', 'out'],
        'other' => ['Other', ''],
    ];

    /** the reason that needs its remarks: what happened, in the person's words */
    public const NEEDS_NOTE = 'other';

    /** the reasons given by the screen itself, never picked: code => label */
    public const COUNT = 'count';
    public const IMPORT = 'import';
    public const NEW_ITEM = 'new_item';
    public const GIVEN = [self::COUNT => 'Count', self::IMPORT => 'Import', self::NEW_ITEM => 'New item'];

    /** the longest remarks a person types (characters) */
    public const NOTE_MAX = 255;

    /** the picked reasons as Update stock groups them: the way they move the stock => codes, in the list's order */
    public static function groups(): array
    {
        $out = ['out' => [], 'in' => [], '' => []];
        foreach (self::CODES as $code => [, $way]) {
            $out[$way][] = $code;
        }

        return $out;
    }

    /** A reason's label as written into the stock move, null for a code that is none */
    public static function label(string $code): ?string
    {
        return self::CODES[$code][0] ?? self::GIVEN[$code] ?? null;
    }

    /** The stock move's comment: "<label>: <remarks>" (the remarks on one line), or the label alone */
    public static function comment(string $code, string $note = ''): string
    {
        $label = self::label($code) ?? throw new InvalidArgumentException('not a stock reason: ' . $code);
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));

        return $note === '' ? $label : $label . ': ' . $note;
    }

    /**
     * What is wrong with a reason for a change of $change thousandths, as a language key (null: nothing): one picked,
     * remarks for Other, a cut reason on a cut and Over on an add, remarks not too long. A reason the screen gives
     * itself (GIVEN) passes only when $given allows it.
     */
    public static function problem(string $code, string $note, int $change, bool $given = false): ?string
    {
        if ($given && isset(self::GIVEN[$code])) {
            return null;
        }
        if (!isset(self::CODES[$code])) {
            return 'rpos_items_reason_required';
        }
        $note = trim($note);
        if ($code === self::NEEDS_NOTE && $note === '') {
            return 'rpos_items_reason_note_required';
        }
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX) {
            return 'rpos_items_reason_note_too_long';
        }
        $way = self::CODES[$code][1];
        if ($way === 'out' && $change > 0) {
            return 'rpos_items_reason_cut_only';
        }
        if ($way === 'in' && $change < 0) {
            return 'rpos_items_reason_add_only';
        }

        return null;
    }
}
