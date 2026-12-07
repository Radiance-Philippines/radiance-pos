<?php
/**
 * The BIR group of the Reports page (owner, 2026-10-25: "add BIR Forms" -> "POS books BIR asks for", "Tax return
 * worksheets", "2307 for suppliers", "Everything that may help"; #74): each form, the grant that opens it and the
 * columns its CSV and print follow. A form needs the grant of the records it reads, so nobody sees in a BIR form what
 * their reports do not already show them: sales -> reports_sales, receivings -> reports_receivings, stock ->
 * reports_inventory. The sales forms are the shop's sales, so they also need "See the whole shop's sales" (#96), but
 * the X-Reading, which BIR makes per cashier: without it a person opens their own. BIR's own labels stay in English in both languages (as the BIR receipt's legal wording,
 * DECISIONS Q21); the wording around them follows the language (language/*\/rpos_bir_lang.php).
 * Plain PHP, unit-tested.
 */
final class Bir_catalog
{
    /**
     * page => [grant, title key, what BIR calls it, the stock-location module (null: the whole shop)]
     * @var array<string, array{perm: string, title: string, source: string, locations: string|null}>
     */
    public const PAGES = [
        'sales_summary' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_sales_summary', 'source' => 'RMO No. 24-2023 Annex E-1', 'locations' => 'sales'],
        'sales_book' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_sales_book', 'source' => 'RMO No. 24-2023 Annexes E-2 to E-5', 'locations' => 'sales'],
        'x_reading' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_x_reading', 'source' => 'RMO No. 24-2023 Annex D-1', 'locations' => 'sales'],
        'z_reading' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_z_reading', 'source' => 'RMO No. 24-2023 Annex D-2', 'locations' => 'sales'],
        'vat_return' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_vat_return', 'source' => 'BIR Form No. 2550Q, April 2024 (ENCS)', 'locations' => null],
        'percentage_tax' => ['perm' => 'reports_sales', 'title' => 'rpos_bir_percentage_tax', 'source' => 'BIR Form No. 2551Q, January 2018 (ENCS)', 'locations' => null],
        'certificates' => ['perm' => 'reports_receivings', 'title' => 'rpos_bir_certificates', 'source' => 'BIR Form No. 2307, January 2018 (ENCS)', 'locations' => null],
        'inventory_list' => ['perm' => 'reports_inventory', 'title' => 'rpos_bir_inventory_list', 'source' => 'RMC No. 8-2023 Annex A', 'locations' => 'items'],
    ];

    /** The sales books (Annexes E-2 to E-5): book => [title key, BIR's title, the buyer's discount code (DiscountBuyer)] */
    public const BOOKS = [
        'sc' => ['title' => 'rpos_bir_book_sc', 'bir' => 'Senior Citizen Sales Book/Report', 'code' => 'SC'],
        'pwd' => ['title' => 'rpos_bir_book_pwd', 'bir' => 'Persons with Disability Sales Book/Report', 'code' => 'PWD'],
        'naac' => ['title' => 'rpos_bir_book_naac', 'bir' => 'National Athletes and Coaches Sales Book/Report', 'code' => 'NAAC'],
        'sp' => ['title' => 'rpos_bir_book_sp', 'bir' => 'Solo Parent Sales Book/Report', 'code' => 'SP'],
    ];

    /**
     * Annex E-1's columns in its order: key => [BIR's label, BIR's column number ('' where the template has none),
     * the group over it ('' none)]
     */
    public const SUMMARY_COLUMNS = [
        'day' => ['Date', '1', ''],
        'beg_si' => ['Beginning SI/OR No.', '2', ''],
        'end_si' => ['Ending SI/OR No.', '3', ''],
        'acc_end' => ['Grand Accum. Sales Ending Balance', '4', ''],
        'acc_beg' => ['Grand Accum. Beg.Balance', '5', ''],
        'manual' => ['Sales Issued w/ Manual SI/OR (per RR 16-2018)', '', ''],
        'gross' => ['Gross Sales for the Day', '6', ''],
        'vatable' => ['VATable Sales', '7', ''],
        'vat' => ['VAT Amount', '8', ''],
        'exempt' => ['VAT-Exempt Sales', '9', ''],
        'zero' => ['Zero-Rated Sales', '10', ''],
        'sc_disc' => ['Discount: SC', '11', 'Deductions'],
        'pwd_disc' => ['Discount: PWD', '12', 'Deductions'],
        'naac_disc' => ['Discount: NAAC', '', 'Deductions'],
        'sp_disc' => ['Discount: Solo Parent', '', 'Deductions'],
        'other_disc' => ['Discount: Others', '13', 'Deductions'],
        'returns' => ['Returns', '14', 'Deductions'],
        'voids' => ['Voids', '15', 'Deductions'],
        'deductions' => ['Total Deductions', '16', 'Deductions'],
        'sc_vat' => ['Discount: SC', '17', 'Adjustment on VAT'],
        'pwd_vat' => ['Discount: PWD', '18', 'Adjustment on VAT'],
        'other_vat' => ['Discount: Others', '19', 'Adjustment on VAT'],
        'return_vat' => ['VAT on Returns', '20', 'Adjustment on VAT'],
        'others_vat' => ['Others', '21', 'Adjustment on VAT'],
        'vat_adjustment' => ['Total VAT Adjustment', '22', 'Adjustment on VAT'],
        'vat_payable' => ['VAT Payable', '23', ''],
        'net' => ['Net Sales', '24', ''],
        'overrun' => ['Sales Overrun /Overflow', '25', ''],
        'income' => ['Total Income', '26', ''],
        'reset' => ['Reset Counter', '27', ''],
        'z' => ['Z -Counter', '28', ''],
        'remarks' => ['Remarks', '29', ''],
    ];

    /** The E-1 columns that are amounts (the rest: text, counters) */
    public const SUMMARY_MONEY = ['acc_end', 'acc_beg', 'manual', 'gross', 'vatable', 'vat', 'exempt', 'zero', 'sc_disc', 'pwd_disc', 'naac_disc', 'sp_disc',
        'other_disc', 'returns', 'voids', 'deductions', 'sc_vat', 'pwd_vat', 'other_vat', 'return_vat', 'others_vat', 'vat_adjustment', 'vat_payable', 'net', 'overrun', 'income'];

    /** The E-1 amounts added up in the totals line (not the running balances) */
    public const SUMMARY_TOTALS = ['gross', 'vatable', 'vat', 'exempt', 'zero', 'sc_disc', 'pwd_disc', 'naac_disc', 'sp_disc', 'other_disc', 'returns', 'voids',
        'deductions', 'sc_vat', 'pwd_vat', 'other_vat', 'return_vat', 'others_vat', 'vat_adjustment', 'vat_payable', 'net'];

    /**
     * Annexes E-2 (SC) and E-3 (PWD) in their order; 'Remarks' is radiance-pos's own last column (what a row's figures
     * mean when the sale was not the plain VAT-exempt one the annex shows)
     */
    public const BOOK_COLUMNS = [
        'day' => ['Date', '1'],
        'name' => ['Name of %s', '2'],
        'id_no' => ['%s ID No.', '3'],
        'tin' => ['%s TIN', ''],
        'number' => ['SI/OR Number', '4'],
        'sales' => ['Sales (inclusive of VAT)', '5'],
        'vat' => ['VAT Amount', '6'],
        'exempt' => ['VAT Exempt Sales', '7=5-6'],
        'disc5' => ['Discount 5%', '8'],
        'disc20' => ['Discount 20%', '8'],
        'net' => ['Net Sales', '9=7-8'],
        'remarks' => ['Remarks', ''],
    ];

    /** The books' wording per book: "Name of Senior Citizen (SC)", "OSCA ID No./ SC ID No.", "SC TIN" */
    public const BOOK_WORDS = [
        'sc' => ['name' => 'Senior Citizen (SC)', 'id_no' => 'OSCA ID No./ SC', 'tin' => 'SC'],
        'pwd' => ['name' => 'Person with Disability (PWD)', 'id_no' => 'PWD', 'tin' => 'PWD'],
    ];

    /**
     * Annex E-4 (National Athletes and Coaches) in its order: BIR's own numbering, which has no [6] or [7]. An NAAC sale
     * keeps its VAT (RR 13-2020), so the book has no VAT columns: Gross Sales/Receipts is the shelf value, VAT included.
     */
    public const NAAC_COLUMNS = [
        'day' => ['Date', '1'],
        'name' => ['Name of National Athlete/Coach', '2'],
        'id_no' => ['PNSTM ID No.', '3'],
        'number' => ['SI / OR Number', '4'],
        'sales' => ['Gross Sales/Receipts', '5'],
        'discount' => ['Sales Discount', '8'],
        'net' => ['Net Sales', '9=7-8'],
        'remarks' => ['Remarks', ''],
    ];

    /**
     * Annex E-5 (Solo Parent) in its order, with the child the goods are for. BIR's template has no VAT columns though
     * the sale is VAT-exempt (RR 1-2023): VAT Amount and VAT Exempt Sales are radiance-pos's own, as in E-2, unnumbered.
     */
    public const SP_COLUMNS = [
        'day' => ['Date', '1'],
        'name' => ['Name of Solo Parent', '2'],
        'id_no' => ['SPIC No.', '3'],
        'child' => ['Name of child', ''],
        'child_birth' => ['Birth Date of child', ''],
        'child_age' => ['Age of child', ''],
        'number' => ['SI / OR Number', '4'],
        'sales' => ['Gross Sales', '5'],
        'vat' => ['VAT Amount', ''],
        'exempt' => ['VAT Exempt Sales', ''],
        'discount' => ['Discount', '8'],
        'net' => ['Net Sales', '9=7-8'],
        'remarks' => ['Remarks', ''],
    ];

    /** The books' amount columns (right-aligned, added up in the totals line) */
    public const BOOK_MONEY = ['sales', 'vat', 'exempt', 'disc5', 'disc20', 'discount', 'net'];

    /** A book's columns: key => [BIR's label with the book's words, its column number ('' none)] */
    public static function book_columns(string $book): array
    {
        $columns = match ($book) {
            'naac' => self::NAAC_COLUMNS,
            'sp' => self::SP_COLUMNS,
            default => self::BOOK_COLUMNS,
        };
        $words = self::BOOK_WORDS[$book] ?? [];
        foreach ($columns as $key => [$label, $n]) {
            $columns[$key] = [isset($words[$key]) ? sprintf($label, $words[$key]) : $label, $n];
        }

        return $columns;
    }

    /** RMC 8-2023 Annex A "For Retail / Manufacturing Industry", in its order */
    public const INVENTORY_COLUMNS = [
        'code' => 'PRODUCT / INVENTORY CODE',
        'name' => 'ITEM DESCRIPTION',
        'address' => 'LOCATION (Note 1) ADDRESS',
        'location_code' => 'LOCATION (Note 1) CODE',
        'remarks' => 'LOCATION (Note 1) REMARKS',
        'method' => 'INVENTORY VALUATION METHOD (Note 2)',
        'cost' => 'UNIT PRICE',
        'quantity' => 'QUANTITY IN STOCKS',
        'unit' => 'UNIT OF MEASUREMENT (In weight or volume) e.g., kilos, grams, liters, etc.)',
        'weight' => 'TOTAL WEIGHT / VOLUME',
        'total' => 'TOTAL COST',
    ];

    /** The inventory valuation method as Annex A's Note 2 names it */
    public const METHOD_NAMES = ['weighted_average' => 'Weighted Average', 'fifo' => 'FIFO', 'standard' => 'Standard Costing', 'specific' => 'Specific Identification'];

    public static function page(string $page): ?array
    {
        return self::PAGES[$page] ?? null;
    }

    /**
     * Whether a person with these grants opens a form: its grant, and for a sales form (reports_sales) also "See the
     * whole shop's sales" (#96, $shop_sales: core/Grants::shop_sales), except the X-Reading, which a person who may not
     * see the shop's sales opens for their own sales only (Bir_page's context 'employee')
     * @param list<string> $grants
     */
    public static function may_open(string $page, array $grants, bool $shop_sales): bool
    {
        $def = self::page($page);
        if ($def === null || !in_array($def['perm'], $grants, true)) {
            return false;
        }

        return $shop_sales || $def['perm'] !== 'reports_sales' || $page === 'x_reading';
    }

    /**
     * The Reports page's BIR card: [address, language key] of each form the person may open (the books: SC, PWD, NAAC,
     * Solo Parent), in the order BIR's checklist lists them; empty when none. Without the shop's sales (#96): of the
     * sales forms only the X-Reading (their own).
     * @param list<string> $grants
     * @return list<array{0: string, 1: string}>
     */
    public static function listing(array $grants, bool $shop_sales = true): array
    {
        // a free shop has no BIR books or readings (core/Plan, owner 2026-12-07: BIR only on a paid plan)
        if (\Radiance\Plan::free()) {
            return [];
        }
        $has = static fn (string $page): bool => in_array(self::PAGES[$page]['perm'], $grants, true);
        $out = [];
        if (!$shop_sales && $has('x_reading')) {
            $out[] = ['bir/x_reading', 'rpos_bir_x_reading'];
        }
        if ($shop_sales && $has('sales_summary')) {
            $out[] = ['bir/sales_summary', 'rpos_bir_sales_summary'];
            $out[] = ['bir/sales_book?book=sc', 'rpos_bir_book_sc'];
            $out[] = ['bir/sales_book?book=pwd', 'rpos_bir_book_pwd'];
            $out[] = ['bir/sales_book?book=naac', 'rpos_bir_book_naac'];
            $out[] = ['bir/sales_book?book=sp', 'rpos_bir_book_sp'];
            $out[] = ['bir/x_reading', 'rpos_bir_x_reading'];
            $out[] = ['bir/z_reading', 'rpos_bir_z_reading'];
            $out[] = ['bir/vat_return', 'rpos_bir_vat_return'];
            $out[] = ['bir/percentage_tax', 'rpos_bir_percentage_tax'];
        }
        if ($has('certificates')) {
            $out[] = ['bir/certificates', 'rpos_bir_certificates'];
        }
        if ($has('inventory_list')) {
            $out[] = ['bir/inventory_list', 'rpos_bir_inventory_list'];
        }

        return $out;
    }

    /** "[11]" / "" */
    public static function number(string $n): string
    {
        return $n === '' ? '' : '[' . $n . ']';
    }
}
