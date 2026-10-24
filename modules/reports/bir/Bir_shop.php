<?php
/**
 * The shop as the BIR forms name it (owner, 2026-10-25: "add BIR Forms", #74): what Settings > Buwis holds, read from
 * the shop's settings ({app_config} as text). The existing BIR receipt settings (business_tin, business_min,
 * business_sn, provider_ptu_no) are used as they are; the bir_* settings are the ones the forms add (registered name,
 * VAT or non-VAT, branch code, RDO code, ZIP, taxpayer class, top withholding agent, signatory, terminal number, PTU
 * date, inventory valuation method, income tax option). An empty setting stays empty on every form: nothing is
 * invented, the page says where to set it.
 * Plain PHP (no framework, no connection), unit-tested.
 */
final class Bir_shop
{
    public const VAT = 'vat';
    public const NON_VAT = 'non_vat';

    /** Settings > Buwis choices (value => language key) */
    public const VAT_STATUSES = ['' => 'rpos_bir_not_set', self::VAT => 'rpos_bir_vat_registered', self::NON_VAT => 'rpos_bir_non_vat'];
    public const CLASSES = ['' => 'rpos_bir_not_set', 'micro' => 'rpos_bir_class_micro', 'small' => 'rpos_bir_class_small', 'medium' => 'rpos_bir_class_medium', 'large' => 'rpos_bir_class_large'];
    public const METHODS = ['' => 'rpos_bir_not_set', 'weighted_average' => 'rpos_bir_method_weighted_average', 'fifo' => 'rpos_bir_method_fifo', 'standard' => 'rpos_bir_method_standard', 'specific' => 'rpos_bir_method_specific'];
    public const INCOME_TAX = ['' => 'rpos_bir_not_set', 'graduated' => 'rpos_bir_income_graduated', 'eight_percent' => 'rpos_bir_income_eight_percent'];

    /** Settings > Buwis keys the forms add, in the order the tab shows them */
    public const KEYS = ['bir_registered_name', 'bir_vat_status', 'bir_branch_code', 'bir_rdo_code', 'bir_zip_code', 'bir_taxpayer_class',
        'bir_income_tax_option', 'bir_terminal_no', 'bir_ptu_date', 'bir_twa', 'bir_twa_since', 'bir_signatory_name', 'bir_signatory_title',
        'bir_signatory_tin', 'bir_inventory_method'];

    /** @param array<string, string> $config the shop's settings */
    public function __construct(private array $config, private string $software = '')
    {
    }

    public function get(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }

    /** The registered name (bir_registered_name), else the shop's name (Settings > Impormasyon) */
    public function registered_name(): string
    {
        return $this->get('bir_registered_name') !== '' ? $this->get('bir_registered_name') : $this->get('company');
    }

    /** The trade name when it differs from the registered name, else '' */
    public function trade_name(): string
    {
        return $this->get('company') !== $this->registered_name() ? $this->get('company') : '';
    }

    /** The shop's address on one line (Settings > Impormasyon keeps it on several) */
    public function address(): string
    {
        return self::one_line($this->get('address'));
    }

    public function vat_status(): string
    {
        return $this->get('bir_vat_status');
    }

    /** The shop's [9-digit TIN, 5-digit branch code] (tin_parts()): the branch from bir_branch_code when set */
    public function own_tin_parts(): array
    {
        return self::tin_parts($this->get('business_tin'), $this->get('bir_branch_code'));
    }

    /** "123-456-789-00000", or the setting as typed when it has fewer than 9 digits, '' when empty */
    public function tin(): string
    {
        return self::format_tin($this->get('business_tin'), $this->get('bir_branch_code'));
    }

    /** The invoice's statement (RR 7-2024 Sec. 6(B)(2)): "VAT REG TIN" / "NON-VAT REG TIN", plain "TIN" while not set */
    public function tin_label(): string
    {
        return match ($this->vat_status()) {
            self::VAT => 'VAT REG TIN',
            self::NON_VAT => 'NON-VAT REG TIN',
            default => 'TIN',
        };
    }

    /** What the forms print for the software (RMO 24-2023 Annex E-1 header line 4) */
    public function software(): string
    {
        return $this->software;
    }

    /** The top withholding agent setting (Settings > Buwis), and from when it withholds ('' = not set) */
    public function withholding_agent(): bool
    {
        return $this->get('bir_twa') === '1';
    }

    /**
     * A TIN as typed ("201-277-095-00298", "005 688 783 000", "946184796-0003") in its parts: the first 9 digits, then
     * the branch code: the given override, else the digits after the ninth, either padded on the left to the 5 digits
     * BIR uses now (RMC 36-2026 widened branch codes from 3 to 5: "000" -> "00000"; INTERPRETATION, DECISIONS.md).
     * Fewer than 9 digits: [null, null]; no branch digits: [tin, null].
     * @return array{0: string|null, 1: string|null}
     */
    public static function tin_parts(string $tin, string $branch = ''): array
    {
        $digits = preg_replace('/\D/', '', $tin) ?? '';
        if (strlen($digits) < 9) {
            return [null, null];
        }
        $rest = preg_replace('/\D/', '', $branch) ?: substr($digits, 9);
        if ($rest === '' || $rest === false) {
            return [substr($digits, 0, 9), null];
        }

        return [substr($digits, 0, 9), str_pad(substr($rest, -5), 5, '0', STR_PAD_LEFT)];
    }

    /** "201-277-095-00298" (no branch known: "201-277-095"); a TIN of fewer than 9 digits is shown as typed */
    public static function format_tin(string $tin, string $branch = ''): string
    {
        [$nine, $code] = self::tin_parts($tin, $branch);
        if ($nine === null) {
            return trim($tin);
        }

        return substr($nine, 0, 3) . '-' . substr($nine, 3, 3) . '-' . substr($nine, 6, 3) . ($code !== null ? '-' . $code : '');
    }

    /** Several lines (an address typed in a textarea) as one, parts joined by ", " */
    public static function one_line(string $text): string
    {
        $parts = array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static fn (string $p): bool => $p !== '');

        return implode(', ', $parts);
    }
}
