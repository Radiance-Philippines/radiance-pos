<?php
use Radiance\Pos\Num;

/**
 * The receivings module's plain rules (no database, no session; tests/ReceivingsRulesTest.php): the notices a saved
 * receiving posts, the ship-pack choices of a line, how amounts are shown in
 * the cart's boxes, the receiving's date in the Edit dialog, and the text limits of the shop's columns.
 */
final class Receivings_rules
{
    /** The shop's column sizes (varchar): a longer value is refused, never cut (DECISIONS, "Over-long values") */
    public const MAX_DESCRIPTION = 30;
    public const MAX_SERIAL = 30;
    public const MAX_REFERENCE = 32;

    /** Receiving::get_payment_options(): the payment types a receiving offers (stored as the English label) */
    public const PAYMENT_KEYS = ['sales_cash', 'sales_check', 'sales_debit', 'sales_credit', 'sales_due'];

    /** A receiving's date is locked this long after it was made (#199): only the owner or an admin changes it then */
    public const DATE_LOCK_SECONDS = 86400;

    /**
     * The notices of a saved receiving, as Receiving::save() builds them (C-048), in the order it creates them: one per
     * stock location in the order the lines reach it ("RECV n INVENTORY UPDATES", acknowledgeable, type RECEIVING),
     * then one for every location (-1, "RECV n SRP UPDATES") when an SRP changed. A line whose prices changed gets a
     * location line only when its SRP changed (a cost-only change is in no notice). Each entry ends with a line
     * break and the entries are joined with one. The item and location names are escaped: the notice
     * is shown as HTML (C-112), and only the notice's own <b> and the receipt link are markup.
     * @param list<array{item_id: int, location: int, name: string, received: Num, srp_before: Num, srp: Num, prices_changed: bool}> $saved
     * @param callable(Num): string $currency to_currency()
     * @param array<int, string> $location_names
     * @return list<array{stock_location: int, title: string, message: string, acknowledgeable: int, acknowledgement_type: string}>
     */
    public static function notices(array $saved, int $receiving_id, string $receipt_url, callable $currency, array $location_names): array
    {
        $by_location = [];
        foreach ($saved as $line) {
            $location = (int) $line['location'];
            $name = '<b>' . self::html((string) $line['name']) . '</b>';
            $place = self::html($location_names[$location] ?? '');
            $received = self::received_text($line['received']);
            if ($line['prices_changed']) {
                if (!$line['srp_before']->eq($line['srp'])) {
                    $from = $currency($line['srp_before']);
                    $to = $currency($line['srp']);
                    $by_location[$location][] = "{$line['item_id']} | {$name} | Updated SRP from {$from} to {$to} | Received quantity [{$received}] on [{$place}]\n";
                    $by_location[-1][] = "{$line['item_id']} | {$name} | Updated SRP from {$from} to {$to}\n";
                }
            } else {
                $by_location[$location][] = "{$line['item_id']} | {$name} | Received quantity [{$received}] on [{$place}]\n";
            }
        }
        $notices = [];
        foreach ($by_location as $location => $entries) {
            $all = $location === -1;
            $notices[] = [
                'stock_location' => $location,
                'title' => '<a href="' . self::html($receipt_url) . '" target="_blank" rel="noopener noreferrer" data-receiving-id="' . $receiving_id . '">'
                    . 'RECV ' . $receiving_id . ' ' . ($all ? 'SRP' : 'INVENTORY') . ' UPDATES</a>',
                'message' => implode("\n", $entries),
                'acknowledgeable' => $all ? 0 : 1,
                'acknowledgement_type' => $all ? 'NONE' : 'RECEIVING',
            ];
        }

        return $notices;
    }

    /** "{$items_received}": the quantity as a PHP 7.4 float prints (20, -3, 1.5) */
    public static function received_text(Num $received): string
    {
        return $received->float14()->text();
    }

    /**
     * The ship-pack choices of a line (Receiving_lib::add_item): x1, or the item's pack and x1. The value is the pack
     * itself (never the pack as shown, so at 0 quantity decimals a pack of 2.5 stays 2.5); the line's own pack
     * stays a choice (a returned receiving's line keeps the pack it was received in).
     * @return array<string, string> value => label
     */
    public static function pack_choices(Num $item_pack, Num $line_pack, callable $quantity): array
    {
        $choices = [];
        if (!$item_pack->is_zero() && !$item_pack->eq(1)) {
            $choices[$item_pack->text()] = 'x' . $quantity($item_pack);
        }
        $choices['1'] = 'x1';
        if (!$line_pack->is_zero() && !isset($choices[$line_pack->text()])) {
            $choices = [$line_pack->text() => 'x' . $quantity($line_pack)] + $choices;
        }

        return $choices;
    }

    /**
     * An amount as a cart box shows it for editing (to_currency_no_money / to_quantity_decimals): the shop's decimals
     * and thousands separator, never fewer decimals than the value has (1.5 packs never show as "2" at 0 quantity
     * decimals, so the next edit of the line never receives 2, as the item form does)
     */
    public static function input_amount(Num $value, int $decimals, bool $grouping): string
    {
        $text = $value->text(max(0, $decimals, $value->scale));
        if ($grouping) {
            $parts = explode('.', ltrim($text, '-'));
            $parts[0] = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = ($value->sign() < 0 ? '-' : '') . implode('.', $parts);
        }

        return $text;
    }

    /**
     * The Edit dialog's date (Receivings::save: dateformat + timeformat) as MySQL's DATETIME text, or null when it does
     * not read as a date in that format (refused, never a PHP error)
     */
    public static function parse_datetime(string $text, string $format): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat($format, $text);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format('Y-m-d H:i:s');
    }

    /**
     * Whether a receiving's date is locked (#199; the JVM investigation, 2026-11-01: receivings were backdated weeks
     * later): more than DATE_LOCK_SECONDS after it was made ($made_at, the shop's time: Receivings_store::made_at), only
     * the owner or an admin may change it. A time that does not read is locked.
     */
    public static function date_locked(string $made_at, \DateTimeImmutable $now): bool
    {
        $made = strtotime($made_at);

        return $made === false || $now->getTimestamp() - $made > self::DATE_LOCK_SECONDS;
    }

    /**
     * The Edit dialog's posted date: the stored time when the box still shows it as the dialog drew it (a shop time
     * format without seconds never moves the stored seconds), else the typed one read in the format, or null
     */
    public static function posted_time(string $text, string $stored, string $format): ?string
    {
        $shown = date($format, strtotime($stored) ?: 0);

        return trim($text) === $shown ? $stored : self::parse_datetime($text, $format);
    }

    /** A date box's value (YYYY-MM-DD, the native date picker) in the shop's date format, as the engine reads it */
    public static function picked_date(string $value, string $dateformat): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return '';
        }

        return $date->format($dateformat);
    }

    /** The line's expiry (in the shop's date format) as the native date picker's value (YYYY-MM-DD), or '' */
    public static function date_value(string $text, string $dateformat): string
    {
        if (trim($text) === '') {
            return '';
        }
        $date = \DateTimeImmutable::createFromFormat('!' . $dateformat, trim($text));

        return $date === false ? '' : $date->format('Y-m-d');
    }

    /** A text longer than its column (characters, as MySQL utf8 counts them) */
    public static function too_long(?string $text, int $max): bool
    {
        return $text !== null && mb_strlen($text, 'UTF-8') > $max;
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
