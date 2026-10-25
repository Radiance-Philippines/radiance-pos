<?php
namespace Radiance\Pos;

/**
 * One payment of the sale being rung up, keyed by its type ("Cash", "GCash", "Gift Card:1001", "Reward Points",
 * "Cash Adjustment"): paying again with the same type adds to it. A cash adjustment is the cash rounding
 * difference (cash_adjustment 1): it is not counted as paid, and is added with every Cash payment (behaviour 15).
 */
final class Payment
{
    public const CASH = 'Cash';
    public const CASH_ADJUSTMENT = 'Cash Adjustment';
    public const GIFT_CARD = 'Gift Card';
    public const REWARDS = 'Reward Points';
    public const DUE = 'Due';
    /**
     * The creditable withholding tax a buyer keeps and pays to BIR with a 2307 instead of to the shop (owner,
     * 2026-10-25: "do all that"; RR 6-2026: the invoice shows it as "Less: Withholding Tax"; #84): part of the sale's
     * payment, not money in the drawer, so the cash-up leaves it out
     */
    public const WITHHOLDING = 'Withholding Tax';

    /**
     * OSPOS held the amount as decimal text ("0.00" read back, a bcmath sum) rather than a typed float: shown
     * negated on the page, a zero amount then prints "-₱0.00" (ICU keeps the sign of -0.0)
     */
    public bool $decimal_text = false;

    public function __construct(
        public string $payment_type,
        public Num $payment_amount,
        public Num $cash_refund,
        public int $cash_adjustment = 0,
    ) {
    }

    public function is_cash(): bool
    {
        return $this->payment_type === self::CASH || $this->payment_type === self::CASH_ADJUSTMENT;
    }
}
