<?php
/**
 * A report figure as RadOSPOS prints it, from the engine's answer (reports/README.md): money, quantities and
 * percents come as whole numbers at their column's scale, already the figure OSPOS shows (rounded as its ICU
 * formatting rounds), so this only writes them out: to_currency / to_currency_tax (the shop's symbol, thousands
 * grouped, "-₱22.50"), to_quantity_decimals (grouped), MySQL's plain text ("105.00", "12.0000"), "98.36%", a line
 * discount ("10.00%" for a percent discount, else money), dates in the shop's date (and time) format. A NULL figure
 * prints nothing, as to_currency(NULL) did. Plain PHP, unit-tested.
 */
final class Report_format
{
    /** @param array<string, string> $config the shop's settings (currency_symbol, thousands_separator, dateformat, timeformat) */
    public function __construct(private array $config)
    {
    }

    public static function from_app_config(): self
    {
        $config = [];
        foreach (['currency_symbol' => '₱', 'thousands_separator' => '1', 'dateformat' => 'm/d/Y', 'timeformat' => 'h:i:s A'] as $key => $default) {
            $config[$key] = \Radiance\AppConfig::get($key, $default);
        }

        return new self($config);
    }

    /** The shop's currency symbol (the dashboards' axis amounts, Report_dashboard) */
    public function symbol(): string
    {
        return (string) ($this->config['currency_symbol'] ?? '₱');
    }

    private function grouping(): bool
    {
        $separator = (string) ($this->config['thousands_separator'] ?? '1');

        return $separator !== '0' && $separator !== '';
    }

    /** A scaled whole number as decimal text ("-1234.50"), $group: with thousands commas */
    public function decimal(int|string $value, int $scale, bool $group = false): string
    {
        $text = (string) $value;
        $negative = str_starts_with($text, '-');
        $digits = ltrim($negative ? substr($text, 1) : $text, '+');
        if (!ctype_digit($digits)) {
            return $text;
        }
        $digits = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $int = $scale > 0 ? substr($digits, 0, -$scale) : $digits;
        $int = ltrim($int, '0') === '' ? '0' : ltrim($int, '0');
        if ($group) {
            $int = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $int);
        }
        $zero = trim($digits, '0') === '';

        return ($negative && !$zero ? '-' : '') . $int . ($scale > 0 ? '.' . substr($digits, -$scale) : '');
    }

    /** to_currency(): "₱1,234.56", "-₱22.50" */
    public function currency(int|string $value, int $scale): string
    {
        $text = $this->decimal($value, $scale, $this->grouping());
        $symbol = (string) ($this->config['currency_symbol'] ?? '₱');

        return str_starts_with($text, '-') ? '-' . $symbol . substr($text, 1) : $symbol . $text;
    }

    /** PHP's text of a float: trailing zeros (and the point) dropped ("15529", "12.5") */
    public function float_text(int|string $value, int $scale): string
    {
        $text = $this->decimal($value, $scale);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * One cell as text (not escaped)
     * @param array{key: string, kind: string, scale?: int, format?: string} $column the engine's column
     * @param array<string, mixed> $row the engine's row (a discount reads its row's discount_type)
     */
    public function cell(array $column, mixed $value, array $row = []): string
    {
        if ($value === null) {
            return '';
        }
        $scale = (int) ($column['scale'] ?? 0);
        $format = (string) ($column['format'] ?? 'text');
        if (is_bool($value)) {
            $value = $value ? 1 : 0;
        }
        if (is_float($value)) {
            $value = (string) $value;
        }
        if ($column['kind'] === 'date' || $format === 'date' || $format === 'datetime') {
            return $this->date((string) $value, $format === 'datetime');
        }
        if (!in_array($column['kind'], ['money', 'quantity', 'percent', 'int'], true) || !is_numeric($value)) {
            return (string) $value;
        }

        return match ($format) {
            'currency', 'currency_tax' => $this->currency($value, $scale),
            'quantity' => $this->decimal($value, $scale, $this->grouping()),
            'percent' => $this->decimal($value, $scale) . '%',
            'discount' => (int) ($row['discount_type'] ?? 0) === 0 ? $this->decimal($value, $scale) . '%' : $this->currency($value, $scale),
            'float' => $this->float_text($value, $scale),
            default => $this->decimal($value, $scale),
        };
    }

    /** to_date() / to_datetime(): the shop's date format (and time format) */
    public function date(string $iso, bool $with_time): string
    {
        $time = strtotime($iso);
        if ($time === false) {
            return $iso;
        }
        $format = (string) ($this->config['dateformat'] ?? 'm/d/Y') . ($with_time ? ' ' . (string) ($this->config['timeformat'] ?? 'h:i:s A') : '');

        return date($format, $time);
    }

    /**
     * A summary figure under the table (tabular.php: to_currency, except Total quantity, which RadOSPOS printed as
     * the model's float)
     * @param array{key: string, kind: string, scale?: int, format?: string} $column
     */
    public function summary(array $column, mixed $value): string
    {
        if ($column['key'] === 'total_quantity' && is_numeric($value)) {
            return $this->float_text((string) $value, (int) ($column['scale'] ?? 0));
        }
        if ($value === null) {
            return $this->currency(0, (int) ($column['scale'] ?? 2));
        }

        return $this->cell($column + ['format' => 'currency'], $value);
    }
}
