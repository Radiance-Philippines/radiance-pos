<?php
/**
 * The periods the BIR forms are made for: a range of days (the sales books, the readings) and a taxable quarter
 * (2550Q, 2551Q, 2307). Quarters follow the shop's taxable year: Settings > Wika at rehiyon's financial_year is the
 * month the year starts (1 = January, a calendar year); a fiscal year starting in July has its 1st quarter in
 * July to September. A quarter is named in addresses by its first month ("2026-07").
 * Plain PHP, unit-tested.
 */
final class Bir_period
{
    /** 'Y-m-d' when the text is a real date in that form, else null */
    public static function day(?string $text): ?string
    {
        if (!is_string($text) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text ? $text : null;
    }

    public static function next_day(string $day): string
    {
        return (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    }

    /** @return list<string> every day from $from to $to, both included */
    public static function days(string $from, string $to): array
    {
        $out = [];
        for ($d = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $d <= $end; $d = $d->modify('+1 day')) {
            $out[] = $d->format('Y-m-d');
        }

        return $out;
    }

    /** The months a quarter starts in, for a taxable year starting in $start_month (1..12) */
    public static function quarter_starts(int $start_month): array
    {
        $start_month = $start_month >= 1 && $start_month <= 12 ? $start_month : 1;
        $out = [];
        for ($i = 0; $i < 4; $i++) {
            $out[] = (($start_month - 1 + 3 * $i) % 12) + 1;
        }

        return $out;
    }

    /**
     * A quarter from its address ("2026-07"), when that month starts a quarter of the shop's taxable year
     * @return array{key: string, from: string, to: string, number: int, months: list<string>, year_end: string}|null
     *   from / to: its first and last day; number: 1..4 in the taxable year; months: 'Y-m' x 3; year_end: the month
     *   the taxable year ends ("12/2026"; 2550Q item 2, "Year Ended (MM/YYYY)")
     */
    public static function quarter(string $key, int $start_month): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $key, $m) || !in_array((int) $m[2], self::quarter_starts($start_month), true)) {
            return null;
        }
        $start_month = $start_month >= 1 && $start_month <= 12 ? $start_month : 1;
        $first = new DateTimeImmutable($m[1] . '-' . $m[2] . '-01');
        $number = intdiv((((int) $m[2]) - $start_month + 12) % 12, 3) + 1;
        $months = [];
        for ($i = 0; $i < 3; $i++) {
            $months[] = $first->modify('+' . $i . ' month')->format('Y-m');
        }
        // the taxable year ends with the month before its start month, in the year of the quarter's 4th quarter
        $year_end = $first->modify('+' . (3 * (4 - $number) + 2) . ' month');

        return [
            'key' => $key,
            'from' => $first->format('Y-m-d'),
            'to' => $first->modify('+3 month')->modify('-1 day')->format('Y-m-d'),
            'number' => $number,
            'months' => $months,
            'year_end' => $year_end->format('m/Y'),
        ];
    }

    /** The quarter a day falls in ("2026-07"): its own month or one of the two before it starts a quarter */
    public static function quarter_key_of(string $day, int $start_month): string
    {
        $date = new DateTimeImmutable($day);
        $starts = self::quarter_starts($start_month);
        for ($back = 0; $back < 3; $back++) {
            $probe = $date->modify('first day of this month')->modify('-' . $back . ' month');
            if (in_array((int) $probe->format('n'), $starts, true)) {
                return $probe->format('Y-m');
            }
        }

        return $date->format('Y-m');
    }

    /**
     * The quarters to choose from: the one holding $today and the 11 before it, newest first
     * @return array<string, array> key => quarter()
     */
    public static function recent_quarters(string $today, int $start_month, int $count = 12): array
    {
        $out = [];
        $key = self::quarter_key_of($today, $start_month);
        for ($i = 0; $i < $count; $i++) {
            $q = self::quarter($key, $start_month);
            if ($q === null) {
                break;
            }
            $out[$key] = $q;
            $key = (new DateTimeImmutable($q['from']))->modify('-3 month')->format('Y-m');
        }

        return $out;
    }

    /** The quarter holding $today's previous quarter (the one usually filed next) */
    public static function last_closed_quarter(string $today, int $start_month): string
    {
        $current = self::quarter(self::quarter_key_of($today, $start_month), $start_month);

        return (new DateTimeImmutable($current['from']))->modify('-3 month')->format('Y-m');
    }
}
