<?php
namespace Radiance;

/**
 * The receipt's return policy (#414; owner, 2026-11-18: "3 pagpipilian, legal lahat"). Four choices, app_config
 * 'return_policy_mode':
 *   custom             the shop's own text ('return_policy_custom'; before #414 it was the 'return_policy' row)
 *   no_change_of_mind  "No refund or exchange for change of mind", the fixed lawful wording
 *   exchange_only      "Exchange only, no refund, for change of mind", the fixed lawful wording
 *   none               nothing printed
 * "No return, no exchange" is never offered and never printed: the Consumer Act (RA 7394) forbids it, and a store may
 * only refuse a return for a change of mind when the item has no defect (hence the fixed wordings say so).
 *
 * This is the ONE place that turns the choice into text. The receipts (Sales_receipt, Receivings) call for_shop();
 * Settings (modules/config Rules::return_policy) also stores effective() English text in the 'return_policy' row on
 * every save, which is the row the paired devices already read and sync: they print the same text with no change of
 * their own.
 */
final class ReturnPolicy
{
    public const MODES = ['custom', 'no_change_of_mind', 'exchange_only', 'none'];

    /** The fixed wordings' language keys (language/<code>/rpos_setup_lang.php) */
    private const KEYS = [
        'no_change_of_mind' => 'rpos_setup_return_policy_text_no_change_of_mind',
        'exchange_only' => 'rpos_setup_return_policy_text_exchange_only',
    ];

    /**
     * The mode a shop is on: the stored one, else 'custom' when it has a stored text (a shop from before #414), else 'none'
     * @param array<string, string> $config app_config as key => value
     */
    public static function mode(array $config): string
    {
        $mode = (string) ($config['return_policy_mode'] ?? '');
        if (in_array($mode, self::MODES, true)) {
            return $mode;
        }

        return trim((string) ($config['return_policy'] ?? '')) !== '' ? 'custom' : 'none';
    }

    /**
     * What a receipt prints: the fixed wording of a mode in $code's language (receipts print in English), the own text
     * as typed, '' for none
     */
    public static function effective(string $mode, string $custom, string $code = 'en-US'): string
    {
        return match ($mode) {
            'custom' => $custom,
            'no_change_of_mind', 'exchange_only' => Lang::in($code, 'rpos_setup', self::KEYS[$mode]),
            default => '',
        };
    }

    /** This shop's effective text, from its app_config: what a receipt, an email footer or a print prints */
    public static function for_shop(string $code = 'en-US'): string
    {
        $legacy = AppConfig::get('return_policy');
        $mode = self::mode(['return_policy_mode' => AppConfig::get('return_policy_mode'), 'return_policy' => $legacy]);

        return self::effective($mode, AppConfig::get('return_policy_custom', $legacy), $code);
    }

    /**
     * Whether an own text says "no return" and "no exchange" together (any case; English or Filipino): the DTI calls
     * that a deceptive sales act under RA 7394. Settings warns, it never blocks the save.
     */
    public static function is_illegal_wording(string $text): bool
    {
        $t = mb_strtolower($text);

        return (preg_match('/\bno\s+returns?\b/u', $t) === 1 && preg_match('/\bno\s+exchanges?\b/u', $t) === 1)
            || (preg_match('/walang\s+(balik|ibalik|return)/u', $t) === 1 && preg_match('/walang\s+(palit|exchange)/u', $t) === 1);
    }
}
