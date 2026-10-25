<?php
namespace Radiance\Pos;

/**
 * Which goods a special discount covers (owner, 2026-10-25: "make sure that clients will never have a penalty on BIR.";
 * #99, migrations/0015). The law gives each code's discount, and the VAT exemption, only on certain goods:
 *
 *   SC    RA 9994, RR 7-2010 Sec. 4(a), 6(a)-(b): medicines (prescription and over the counter), vaccines, the listed
 *         medical supplies (eyeglasses, hearing aids, dentures, walkers, wheelchairs, adult diapers ...); vitamins only
 *         when prescribed in the senior's name; "do not include food"
 *   PWD   RA 10754, RR 5-2017: at a drugstore, generic and branded medicine only
 *   NAAC  RA 10699, RR 13-2020 Sec. 4.5: medicines and drugs, vaccines, vitamins prescribed by a physician (VAT kept)
 *   SP    RA 11861, RR 1-2023: the child's (6 or under) milk, food and micronutrient supplements, sanitary diapers, and
 *         medicines and vaccines prescribed for the child
 *
 * So each code has its own mark. A shop marks a whole category (Items > Categories) and an item may have its own mark
 * over its category's. With no mark an item is covered by every code: every item was, before #99, so nothing changes
 * for a shop until a manager unmarks something. The register gives the code's discount, and the VAT exemption, only on
 * the lines its code covers; a sale with an item its code does not cover keeps how each item was rung
 * (rpos_sale_coverage), so the receipts, a return and the BIR books follow the sale, not today's marks.
 */
final class Coverage
{
    /** The codes a shop marks goods for (DiscountBuyer::PERCENT's), in the order the screens show them */
    public const CODES = ['SC', 'PWD', 'NAAC', 'SP'];

    /** Where an item's coverage comes from */
    public const FROM_ITEM = 'item';
    public const FROM_CATEGORY = 'category';
    public const FROM_DEFAULT = 'default';
    /** a line of a saved sale: as it was rung */
    public const FROM_SALE = 'sale';

    /** A category as the marks keep it: the items' own text without trailing spaces (MySQL's collation ignored them) */
    public static function category(?string $text): string
    {
        return rtrim((string) $text, ' ');
    }

    /**
     * An item's coverage for one code from its own mark and its category's (null: none): the item's, else the
     * category's, else covered
     * @return array{covered: bool, source: string}
     */
    public static function resolve(?bool $item, ?bool $category): array
    {
        if ($item !== null) {
            return ['covered' => $item, 'source' => self::FROM_ITEM];
        }
        if ($category !== null) {
            return ['covered' => $category, 'source' => self::FROM_CATEGORY];
        }

        return ['covered' => true, 'source' => self::FROM_DEFAULT];
    }

    /** Whether $code is one a shop marks goods for */
    public static function code(?string $code): bool
    {
        return in_array($code, self::CODES, true);
    }
}
