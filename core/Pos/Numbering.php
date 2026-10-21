<?php
namespace Radiance\Pos;

/**
 * Invoice, quote and work order numbers from the shop's formats (OSPOS Token_lib): "%" date codes first (strftime,
 * the sale's date), then {TOKEN} or {TOKEN:width} (zero padded):
 *   {CO}   invoices saved so far (so the first invoice is 0, behaviour 29)   {SCO}  suspended invoices
 *   {YCO}  invoices saved this year                                         {QCO}  quotes this year
 *   {ISEQ} / {QSEQ} / {WSEQ}  the next invoice / quote / work order sequence, taken (last_used_* + 1, saved)
 *   {CU}   the customer's name
 * Each token is worked out once per number, even if it appears twice.
 */
final class Numbering
{
    public function __construct(private Store $store, private \DateTimeImmutable $now)
    {
    }

    /** Token_lib::render() */
    public function render(string $format, ?array $customer = null): string
    {
        $text = str_contains($format, '%') ? self::strftime($format, $this->now) : $format;
        preg_match_all('/\{([^\s\{\}:]+)(?::([^\s\{\}:]+))?\}/', $text, $m);
        if ($m[0] === []) {
            return $text;
        }
        $tree = [];
        foreach ($m[1] as $i => $token) {
            $tree[$token][$m[2][$i]] = $m[0][$i];
        }
        $search = [];
        $replace = [];
        foreach ($tree as $token => $specs) {
            $value = $this->value((string) $token, $customer);
            foreach ($specs as $width => $spec) {
                $search[] = $spec;
                $replace[] = !empty($width) ? str_pad($value, (int) $width, '0', STR_PAD_LEFT) : $value;
            }
        }

        return str_replace($search, $replace, $text);
    }

    private function value(string $token, ?array $customer): string
    {
        switch ($token) {
            case 'CU':
                return $customer === null ? '' : trim($customer['first_name'] . ' ' . $customer['last_name']);
            case 'CO':
                return (string) $this->count(fn ($s) => $s['invoice_number'] !== null);
            case 'SCO':
                return (string) $this->count(fn ($s) => $s['invoice_number'] !== null && (int) $s['sale_status'] === SaveRows::SUSPENDED);
            case 'YCO':
                return (string) $this->count(fn ($s) => $s['invoice_number'] !== null && substr((string) $s['sale_time'], 0, 4) === $this->now->format('Y'));
            case 'QCO':
                return (string) $this->count(fn ($s) => $s['quote_number'] !== null && substr((string) $s['sale_time'], 0, 4) === $this->now->format('Y'));
            case 'ISEQ':
                return (string) $this->next('last_used_invoice_number');
            case 'QSEQ':
                return (string) $this->next('last_used_quote_number');
            case 'WSEQ':
                return (string) $this->next('last_used_work_order_number');
            default:
                return '';
        }
    }

    private function count(callable $match): int
    {
        return count(array_filter($this->store->rows('sales'), $match));
    }

    /** Appconfig::acquire_save_next_*_sequence() */
    private function next(string $key): int
    {
        $next = (int) ($this->store->config()[$key] ?? '0') + 1;
        if ($this->store->rows('app_config', ['key' => $key]) === []) {
            $this->store->insert('app_config', ['key' => $key, 'value' => (string) $next]);
        } else {
            $this->store->update('app_config', ['key' => $key], ['value' => (string) $next]);
        }

        return $next;
    }

    /** The strftime() codes a number format may use, on the sale's date */
    public static function strftime(string $format, \DateTimeInterface $at): string
    {
        $map = [
            '%Y' => 'Y', '%y' => 'y', '%m' => 'm', '%d' => 'd', '%e' => 'j', '%H' => 'H', '%I' => 'h', '%M' => 'i',
            '%S' => 's', '%j' => 'z', '%b' => 'M', '%h' => 'M', '%B' => 'F', '%a' => 'D', '%A' => 'l', '%p' => 'A',
            '%C' => null, '%G' => 'o', '%g' => null, '%u' => 'N', '%w' => 'w', '%V' => 'W',
        ];

        return (string) preg_replace_callback('/%([A-Za-z%])/', function ($m) use ($map, $at) {
            $code = '%' . $m[1];
            if ($code === '%%') {
                return '%';
            }
            if ($code === '%j') {
                return str_pad((string) ((int) $at->format('z') + 1), 3, '0', STR_PAD_LEFT);
            }
            if ($code === '%e') {
                return str_pad($at->format('j'), 2, ' ', STR_PAD_LEFT);
            }
            if ($code === '%C') {
                return substr($at->format('Y'), 0, 2);
            }
            if ($code === '%g') {
                return substr($at->format('o'), -2);
            }

            return isset($map[$code]) ? $at->format($map[$code]) : $m[0];
        }, $format);
    }
}
