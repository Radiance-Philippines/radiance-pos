<?php
namespace Radiance\Pos;

/**
 * The special-discount buyers (owner, 2026-10-25: "do all that" to "Record each SC/PWD buyer's ID number, name and TIN
 * per sale? Add NAAC and Solo Parent discount codes?"; #85): the customer's discount code, the discount it gives and
 * whether the sale loses its VAT, in one place for the customer form, the register, the receipts and the BIR books.
 *
 *   SC    Senior Citizen (RA 9994, RR 7-2010): 20%, VAT-exempt
 *   PWD   Person with Disability (RA 10754, RR 5-2017): 20%, VAT-exempt
 *   NAAC  National Athletes and Coaches (RA 10699, RR 13-2020): 20%, NOT VAT-exempt ("Purchases by national athletes
 *         and coaches are not VAT-exempt", the VAT stays on the price: RR 13-2020 Sec. 5)
 *   SP    Solo Parent (RA 11861, RR 1-2023): 10%, VAT-exempt on the child's goods the cashier rings
 * A VAT-exempt code takes the VAT off only when the shop exempts these sales (Settings > Tax sc_pwd_vat_exempt).
 *
 * The ID each one shows is named as BIR's invoice names it (RR 7-2024 Sec. 6(B)(18): "SC ID No. ... /PWD ID No./
 * Philippine National Sports Team (PNSTM) ID No./Solo Parent ID No."), in English in both languages like the BIR
 * receipt's other legal wording (DECISIONS Q21). A sale keeps its buyer in rpos_discount_buyers (migrations/0009).
 */
final class DiscountBuyer
{
    /** code => the discount it gives, in hundredths of a percent (customers.discount is decimal(15,2): 20.00) */
    public const PERCENT = ['SC' => 2000, 'PWD' => 2000, 'NAAC' => 2000, 'SP' => 1000];

    /** The codes whose sale is VAT-exempt when the shop exempts them (NAAC is not: RR 13-2020) */
    public const VAT_EXEMPT = ['SC', 'PWD', 'SP'];

    /** code => the ID's name on the invoice (RR 7-2024 Sec. 6(B)(18)) */
    public const ID_LABELS = ['SC' => 'SC ID No.', 'PWD' => 'PWD ID No.', 'NAAC' => 'PNSTM ID No.', 'SP' => 'Solo Parent ID No.'];

    /** The longest ID number, name, TIN (customers.tax_id is varchar(32)) and child's name kept */
    public const ID_MAX = 40;
    public const NAME_MAX = 255;
    public const TIN_MAX = 32;

    /** A stored discount code as one of the four ('' none: blank, or a code the books do not know such as BNPC) */
    public static function code(?string $stored): string
    {
        $code = strtoupper(trim((string) $stored));

        return isset(self::PERCENT[$code]) ? $code : '';
    }

    public static function vat_exempt(?string $code): bool
    {
        return in_array(self::code($code), self::VAT_EXEMPT, true);
    }

    /** "SC ID No.", "PNSTM ID No." ('' for no code) */
    public static function id_label(?string $code): string
    {
        return self::ID_LABELS[self::code($code)] ?? '';
    }

    /**
     * What a typed buyer field may hold: trimmed, at most $max characters; null when it is longer (the field's
     * maxlength stops a cashier, so only a crafted post is that long: it is refused, never cut)
     */
    public static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return mb_strlen($text) <= $max ? $text : null;
    }

    /** A child's birth date as the date field sends it (Y-m-d), '' for none, null when it is not a real date */
    public static function date(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return is_string($value) ? '' : null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return $date !== false && $date->format('Y-m-d') === trim($value) ? trim($value) : null;
    }
}
