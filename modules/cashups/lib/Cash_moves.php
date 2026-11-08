<?php
/*
 * The drawer's own cash in and out during a shift (#249, migrations/0042): a change fund put in ("pondo"), cash picked
 * up or dropped in the safe, anything else with a note. Recorded from the register (Cashups::drawer), move by move,
 * with who and when; a shift's expected cash adds the moves not voided (Cashup_store::closing), its closing slip lists
 * them. Append-only: a mistake is voided while its shift is open, with a reason, never deleted.
 */
final class Cash_moves
{
    public const REASONS = ['fund', 'pickup', 'other'];
    /** each reason's words, in rpos_cashups_lang.php */
    public const REASON_LINES = ['fund' => 'rpos_cashups_drawer_reason_fund', 'pickup' => 'rpos_cashups_drawer_reason_pickup', 'other' => 'rpos_cashups_drawer_reason_other'];
    /** In and Out, as the dialog says them */
    public const DIRECTION_LINES = ['in' => 'rpos_cashups_drawer_in', 'out' => 'rpos_cashups_drawer_out'];

    private ?bool $ready = null;

    public function __construct(private object $db)
    {
    }

    /** The table is there (a shop file migrated to 0042) */
    public function ready(): bool
    {
        if ($this->ready === null) {
            try {
                $this->db->value('SELECT 1 FROM {rpos_cash_moves} LIMIT 1');
                $this->ready = true;
            } catch (\PDOException $e) {
                $this->ready = false;
            }
        }

        return $this->ready;
    }

    /**
     * One move into the shift's drawer (in) or out of it (out); its id
     * @param string $now 'Y-m-d H:i:s', the shop's time
     */
    public function add(int $cashup_id, string $direction, int $amount, string $reason, string $note, int $person_id, string $now): int
    {
        if (!in_array($direction, ['in', 'out'], true) || $amount <= 0 || !in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException('a cash move needs in or out, an amount above 0 and a known reason');
        }

        return $this->db->transaction(function (object $db) use ($cashup_id, $direction, $amount, $reason, $note, $person_id, $now): int {
            $id = $db->insert('rpos_cash_moves', [
                'cashup_id' => $cashup_id, 'direction' => $direction, 'amount' => $amount, 'reason' => $reason,
                'note' => mb_substr(trim($note), 0, 255), 'person_id' => $person_id, 'created_at' => $now,
            ]);
            \Radiance\Activity::log($db, $direction === 'in' ? 'cashup.cash_in' : 'cashup.cash_out', 'cash_up', $cashup_id,
                ($direction === 'in' ? '+' : '-') . \Radiance\Money::format($amount) . ' · ' . $reason . (trim($note) !== '' ? ' · ' . mb_substr(trim($note), 0, 60) : ''),
                null, ['move_id' => $id, 'direction' => $direction, 'amount' => $amount, 'reason' => $reason], $person_id);

            return $id;
        });
    }

    /** A move voided (while its shift is open: the caller checks), with its reason; false when it was voided already */
    public function void(int $move_id, int $person_id, string $reason, string $now): bool
    {
        return $this->db->transaction(function (object $db) use ($move_id, $person_id, $reason, $now): bool {
            $move = $this->move($move_id);
            if ($move === null || $move['voided_at'] !== null) {
                return false;
            }
            $db->exec('UPDATE {rpos_cash_moves} SET voided_at = :at, voided_by = :by, void_reason = :why WHERE move_id = :id AND voided_at IS NULL',
                ['at' => $now, 'by' => $person_id, 'why' => mb_substr(trim($reason), 0, 255), 'id' => $move_id]);
            \Radiance\Activity::log($db, 'cashup.cash_move_voided', 'cash_up', (int) $move['cashup_id'],
                ($move['direction'] === 'in' ? '+' : '-') . \Radiance\Money::format((int) $move['amount']) . ' · ' . trim($reason), null, ['move_id' => $move_id], $person_id);

            return true;
        });
    }

    public function move(int $move_id): ?array
    {
        return $this->ready() ? $this->db->row('SELECT * FROM {rpos_cash_moves} WHERE move_id = :id', ['id' => $move_id]) : null;
    }

    /** A shift's moves, oldest first (the voided ones too, marked) */
    public function list(int $cashup_id): array
    {
        if ($cashup_id <= 0 || !$this->ready()) {
            return [];
        }

        return $this->db->select('SELECT m.*, TRIM(p.first_name || \' \' || p.last_name) AS person FROM {rpos_cash_moves} m LEFT JOIN {people} p ON p.person_id = m.person_id
            WHERE m.cashup_id = :c ORDER BY m.move_id', ['c' => $cashup_id]);
    }

    /** What a shift's moves add to its drawer (in minus out, not voided), in centavos */
    public function total(int $cashup_id): int
    {
        if ($cashup_id <= 0 || !$this->ready()) {
            return 0;
        }

        return (int) $this->db->value("SELECT COALESCE(SUM(CASE direction WHEN 'in' THEN amount ELSE -amount END), 0) FROM {rpos_cash_moves} WHERE cashup_id = :c AND voided_at IS NULL", ['c' => $cashup_id]);
    }
}
