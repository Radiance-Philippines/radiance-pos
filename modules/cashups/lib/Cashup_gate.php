<?php
/**
 * The register's "Open the cash count first" (#94; owner, 2026-10-25: "we should make the opening cash before
 * operating."): when the register shows the small card that opens the cashier's cash count instead of the sale.
 * It never takes a sale away and never leaves the cashier without a way out:
 *   - only when the shop asks for it (Settings > General > Cash count, rpos_cash_open_required '1'; off by default);
 *   - never for Radiance's "super" account;
 *   - never while the sale has lines (a sale started before the setting was turned on, or before a cash count was
 *     closed, is finished first; a resumed suspended sale too);
 *   - never in Return mode (a return, and the receipt reprint, which is a page of its own, stay open);
 *   - only while the cashier has no cash count open (opened by them, not closed: Cashup_store::open_count). Opening one
 *     is one tap on the card, with the sales grant alone (it opens the cashier's own count, now, as the Cash count
 *     screen does).
 * Plain PHP, unit-tested (tests/CashupsTest.php).
 */
final class Cashup_gate
{
    /**
     * @param int $lines the lines in the sale
     * @param string $mode the register's mode (sale, sale_invoice, sale_quote, sale_work_order, return)
     * @param array|null $open the cashier's open cash count, null when none
     */
    public static function blocks(bool $required, bool $super, int $lines, string $mode, ?array $open): bool
    {
        return $required && !$super && $lines === 0 && $mode !== 'return' && $open === null;
    }

    /** Radiance's own "super" account (core/Auth, modules/guard: the one sign-in every switch lets in) */
    public static function is_super(object $db, int $person_id): bool
    {
        return $person_id > 0 && (string) $db->value('SELECT username FROM {employees} WHERE person_id = :id AND deleted = 0', ['id' => $person_id]) === 'super';
    }

    /**
     * Whether an open cash count was opened before $today ('Y-m-d'): the register then says it is still open (it does
     * not block: a night shift goes on past midnight)
     */
    public static function stale(?array $open, string $today): bool
    {
        return $open !== null && substr((string) $open['open_date'], 0, 10) < $today;
    }
}
