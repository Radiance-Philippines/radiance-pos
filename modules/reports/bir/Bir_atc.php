<?php
/**
 * The alphanumeric tax codes (ATC) a pharmacy or store withholds on its suppliers when it is a Top Withholding Agent
 * (BIR Form 2307 January 2018 schedule; RR 31-2020; RR 24-2025 and RMO 46-2025 for the medicine codes), each with its
 * rate in hundredths of a percent (100 = 1%), who it is for (WI = an individual payee, WC = a corporation), its words
 * on screen (a language key) and on the 2307 (English, as the form; a short form of the schedule's description).
 *   WI158 / WC158  1%    goods from regular suppliers
 *   WI160 / WC160  2%    services from regular suppliers
 *   WI850 / WC850  1/2%  medicine / pharmaceutical products from manufacturers and direct importers, for wholesale,
 *                        from October 10, 2025 (RR 24-2025); a receiving before that date is withheld at the 1% of
 *                        WI158 / WC158, the code in force then (INTERPRETATION, DECISIONS.md)
 * Plain PHP, unit-tested.
 */
final class Bir_atc
{
    public const CODES = [
        'WI158' => ['rate' => 100, 'payee' => 'I', 'kind' => 'rpos_bir_atc_goods', 'bir' => 'Income payments by top withholding agents to their local/resident supplier of goods'],
        'WC158' => ['rate' => 100, 'payee' => 'C', 'kind' => 'rpos_bir_atc_goods', 'bir' => 'Income payments by top withholding agents to their local/resident supplier of goods'],
        'WI160' => ['rate' => 200, 'payee' => 'I', 'kind' => 'rpos_bir_atc_services', 'bir' => 'Income payments by top withholding agents to their local/resident supplier of services'],
        'WC160' => ['rate' => 200, 'payee' => 'C', 'kind' => 'rpos_bir_atc_services', 'bir' => 'Income payments by top withholding agents to their local/resident supplier of services'],
        'WI850' => ['rate' => 50, 'payee' => 'I', 'kind' => 'rpos_bir_atc_medicine', 'bir' => 'Payments by top withholding agents to manufacturers or direct importers of medicine/pharmaceutical products for wholesale', 'from' => '2025-10-10', 'before' => 'WI158'],
        'WC850' => ['rate' => 50, 'payee' => 'C', 'kind' => 'rpos_bir_atc_medicine', 'bir' => 'Payments by top withholding agents to manufacturers or direct importers of medicine/pharmaceutical products for wholesale', 'from' => '2025-10-10', 'before' => 'WC158'],
    ];

    public static function exists(string $code): bool
    {
        return isset(self::CODES[$code]);
    }

    /** The code in force for a receiving on $day ('Y-m-d') */
    public static function on(string $code, string $day): string
    {
        $def = self::CODES[$code] ?? null;
        if ($def === null) {
            return $code;
        }

        return isset($def['from']) && $day < $def['from'] ? $def['before'] : $code;
    }

    /** Hundredths of a percent (1% = 100) */
    public static function rate(string $code): int
    {
        return self::CODES[$code]['rate'] ?? 0;
    }

    /** "1%", "2%", "0.5%" */
    public static function rate_text(string $code): string
    {
        $rate = self::rate($code);

        return rtrim(rtrim(number_format($rate / 100, 2, '.', ''), '0'), '.') . '%';
    }

    /** The tax withheld on $centavos at the code's rate, rounded half up to the centavo */
    public static function tax(int $centavos, string $code): int
    {
        return \Radiance\Money::round_div($centavos * self::rate($code), 10000);
    }

    /** The code fits the payee: WI for an individual ('I'), WC for a corporation ('C') */
    public static function fits(string $code, string $payee_type): bool
    {
        return isset(self::CODES[$code]) && ($payee_type === '' || self::CODES[$code]['payee'] === $payee_type);
    }
}
