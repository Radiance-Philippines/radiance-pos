<?php
namespace Radiance\Pos;

/**
 * The shop's money settings ({app_config} rows, as text), read the way OSPOS reads them: the helpers
 * totals_decimals() / tax_decimals() / cash_decimals() / quantity_decimals() treat an empty or "0" setting as 0, and
 * bcmath works at scale max(2, currency + tax decimals) (hooks/load_config.php).
 */
final class Shop
{
    public readonly int $currency_decimals;
    public readonly int $tax_decimals;
    public readonly int $cash_decimals;
    public readonly int $quantity_decimals;
    /** bcscale: the working scale of every cart amount */
    public readonly int $scale;
    public readonly bool $tax_included;
    public readonly bool $destination_tax;
    public readonly int $cash_rounding_code;

    /** @param array<string, string> $config */
    public function __construct(private array $config)
    {
        $this->currency_decimals = self::decimals($config['currency_decimals'] ?? '');
        $this->tax_decimals = self::decimals($config['tax_decimals'] ?? '');
        $this->cash_decimals = self::decimals($config['cash_decimals'] ?? '');
        $this->quantity_decimals = self::decimals($config['quantity_decimals'] ?? '');
        $this->scale = max(2, $this->currency_decimals + $this->tax_decimals);
        $this->tax_included = self::truthy($config['tax_included'] ?? '');
        $this->destination_tax = self::truthy($config['use_destination_based_tax'] ?? '');
        $this->cash_rounding_code = (int) ($config['cash_rounding_code'] ?? '0');
    }

    public function get(string $key, string $default = ''): string
    {
        return $this->config[$key] ?? $default;
    }

    /** PHP truthiness of a setting ("0" and "" are off) */
    public function on(string $key): bool
    {
        return self::truthy($this->config[$key] ?? '');
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->config;
    }

    /**
     * Sale_lib::reset_cash_rounding(): the shop rounds cash when cash has fewer decimals than the currency, or
     * always with "half five" (to 0.05)
     */
    public function cash_rounding(): bool
    {
        return $this->cash_decimals < $this->currency_decimals || $this->cash_rounding_code === Rounding::HALF_FIVE;
    }

    /** Payments are covered within half a unit of the last currency decimal (0.005 at 2 decimals) */
    public function cover_threshold(): Num
    {
        return Num::bc_div(Num::scaled(1, $this->currency_decimals), 2, $this->currency_decimals + 1);
    }

    private static function decimals(string $value): int
    {
        return self::truthy($value) ? (int) $value : 0;
    }

    private static function truthy(string $value): bool
    {
        return $value !== '' && $value !== '0';
    }
}
