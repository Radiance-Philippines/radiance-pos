<?php
namespace Radiance\Pos;

/**
 * Amounts as the register shows them and typed amounts as the register reads them, the way OSPOS's locale helpers
 * did with ICU (number_locale en_PH): to_currency() rounds half to EVEN to currency decimals (15.425 shows 15.42),
 * groups thousands unless the shop switched the separator off, and writes negatives as "-₱32.14"; parse_decimals()
 * reads "1,234.50" as 1234.5, or as 1 when the thousands separator is off (behaviour 13).
 */
final class Display
{
    public function __construct(private Shop $shop)
    {
    }

    /** to_currency(); $negative_zero: the value is OSPOS's -0.0 (decimal text "0.00" times -1), shown "-₱0.00" */
    public function currency(Num $value, bool $negative_zero = false): string
    {
        $text = $this->format($value, $this->shop->currency_decimals, $this->shop->get('currency_symbol', '₱'));

        return $negative_zero && $value->is_zero() ? '-' . $text : $text;
    }

    /** to_currency_no_money() */
    public function currency_no_money(Num $value): string
    {
        return $this->format($value, $this->shop->currency_decimals, '');
    }

    /** to_currency_tax(): tax amounts at tax decimals when prices include tax */
    public function currency_tax(Num $value): string
    {
        $decimals = $this->shop->get('tax_included') === '1' ? $this->shop->tax_decimals : $this->shop->currency_decimals;

        return $this->format($value, $decimals, $this->shop->get('currency_symbol', '₱'));
    }

    /** to_quantity_decimals() */
    public function quantity(Num $value): string
    {
        return $this->format($value, $this->shop->quantity_decimals, '');
    }

    /** to_decimals($value) with no setting named: 2 decimals */
    public function decimals(Num $value, ?int $decimals = null): string
    {
        return $this->format($value, $decimals ?? 2, '');
    }

    /**
     * parse_decimals(): a typed amount, or null when nothing usable was typed (OSPOS: false, which fails the form);
     * "" stays "" in OSPOS (returned as an empty Num here with $empty set)
     */
    public function parse(?string $text): ?Num
    {
        if ($text === null || $text === '' || $text === '0') {
            return $text === null ? null : Num::zero();
        }
        if (Num::of($text)->gt('100000000000000')) {
            return null;
        }
        $grouping = $this->shop->get('thousands_separator') !== '' && $this->shop->get('thousands_separator') !== '0';
        if (!preg_match('/^\s*([+-]?)((?:\d' . ($grouping ? '|,(?=\d)' : '') . ')*)(?:\.(\d*))?/', $text, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        $int = str_replace(',', '', $m[2]);
        $value = Num::parse_text($m[1] . ($int === '' ? '0' : $int) . (isset($m[3]) && $m[3] !== '' ? '.' . $m[3] : ''));

        return $value?->float14();
    }

    /** ICU DECIMAL / CURRENCY formatting with min = max fraction digits */
    private function format(Num $value, int $decimals, string $symbol): string
    {
        $rounded = $decimals >= 0 ? $value->round($decimals, Num::HALF_EVEN) : $value->round($decimals, Num::HALF_EVEN);
        $text = $rounded->abs()->text(max(0, $decimals));
        $grouping = $this->shop->get('thousands_separator') !== '' && $this->shop->get('thousands_separator') !== '0';
        if ($grouping) {
            $parts = explode('.', $text);
            $parts[0] = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $text = implode('.', $parts);
        }

        return ($value->sign() < 0 ? '-' : '') . $symbol . $text;
    }
}
