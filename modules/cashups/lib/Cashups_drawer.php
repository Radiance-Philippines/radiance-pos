<?php
/*
 * The drawer's own cash in and out from the register (#249; owner, 2026-11-08: "bakit kelangan pa pumunta ng cash counts
 * para lang makapag cash in or out eh modal lang naman yun hindi yun pede i call from register???"; his dialog: "Drawer
 * cash in/out sa register", "Cashier sa sariling shift"). Taken off the register on 2026-11-09 (owner: "para san yung
 * cash in/out sa drawer na nasa sales register???", "end of day lang dapat mag tatally / balance"): no page opens it now;
 * the moves stored before stay counted (the closing, the slip, the BIR readings), and the day is balanced at the Cash
 * count's closing. The routes, for a move already made:
 *   GET  cashups/drawer            the shift open at this register's drawer, the form and the shift's moves so far
 *   POST cashups/drawer            one move saved (lib/Cash_moves.php), a toast, the form again with the move listed
 *   POST cashups/drawer_void/{id}  a move of the open shift voided, with its reason
 * The cashier who opened the shift on their own shift; the owner or a manager (the Settings grant) on any; none without
 * an open shift ("open the cash count first"). Each move and each void is in the activity log.
 */
trait Cashups_drawer
{
    public function drawer(): void
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $this->open($post);
        $open = $this->store()->open_count(null, $this->branch());
        if ($open !== null && !$this->drawer_may($open)) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_drawer_not_yours'));
        }
        $values = ['direction' => 'in', 'amount' => '', 'reason' => 'fund', 'note' => ''];
        $errors = [];
        if ($post && $open === null) {
            $errors['_'] = ['rpos_cashups_drawer_open_first', []];
        } elseif ($post) {
            $reason = Office_rules::text($_POST, 'reason');
            $values = [
                'direction' => Office_rules::text($_POST, 'direction') === 'out' ? 'out' : 'in',
                'amount' => trim(Office_rules::text($_POST, 'amount')),
                'reason' => in_array($reason, Cash_moves::REASONS, true) ? $reason : 'other',
                'note' => trim(Office_rules::text($_POST, 'note')),
            ];
            $amount = Office_rules::amount($values['amount'], true);
            if (($error = Office_rules::amount_error($amount, 'rpos_cashups_drawer_amount', 'rpos_cashups_drawer_amount_required', 'cashups_amount_number')) !== null) {
                $errors['amount'] = $error;
            } elseif ($amount <= 0) {
                $errors['amount'] = ['rpos_cashups_drawer_amount_required', []];
            }
            if ($values['reason'] === 'other' && $values['note'] === '') {
                $errors['note'] = ['rpos_cashups_drawer_note_needed', []];
            } elseif (Office_rules::too_long($values['note'])) {
                $errors['note'] = Office_rules::too_long_error('rpos_cashups_drawer_note');
            }
            if ($errors === []) {
                $this->store()->moves()->add((int) $open['cashup_id'], $values['direction'], (int) $amount, $values['reason'], $values['note'], $this->person_id, date('Y-m-d H:i:s'));
                $this->trigger([
                    'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line($values['direction'] === 'in' ? 'rpos_cashups_drawer_saved_in' : 'rpos_cashups_drawer_saved_out', $this->currency((int) $amount))],
                    'rpos-cashup-today' => true,
                ]);
                $values = ['direction' => $values['direction'], 'amount' => '', 'reason' => $values['reason'], 'note' => ''];
            }
        }
        echo $this->drawer_view($open, $values, $errors);
    }

    public function drawer_void(): void
    {
        $this->open(true);
        $id = (int) ($this->segment_id() ?? 0);
        $moves = $this->store()->moves();
        $move = $moves->move($id);
        $open = $this->store()->open_count(null, $this->branch());
        $errors = [];
        if ($move === null || $open === null || (int) $move['cashup_id'] !== (int) $open['cashup_id']) {
            $errors['_'] = ['rpos_cashups_drawer_void_closed', []];
        } elseif (!$this->drawer_may($open)) {
            $this->refuse(\Radiance\Lang::line('rpos_cashups_drawer_not_yours'));
        } else {
            $why = trim(Office_rules::text($_POST, 'void_reason'));
            if ($why === '') {
                $errors['void_' . $id] = ['rpos_cashups_drawer_void_reason_needed', []];
            } elseif ($moves->void($id, $this->person_id, $why, date('Y-m-d H:i:s'))) {
                $this->trigger(['rpos-toast' => ['type' => 'info', 'message' => \Radiance\Lang::line('rpos_cashups_drawer_voided_toast', $this->currency((int) $move['amount']))], 'rpos-cashup-today' => true]);
            }
        }
        echo $this->drawer_view($open, ['direction' => 'in', 'amount' => '', 'reason' => 'fund', 'note' => ''], $errors);
    }

    /** The cashier who opened the shift, or the owner or a manager */
    private function drawer_may(array $open): bool
    {
        return $this->corrects() || $this->mine($open);
    }

    private function drawer_view(?array $open, array $values, array $errors): string
    {
        $id = $open !== null ? (int) $open['cashup_id'] : 0;

        return $this->render('drawer_form', [
            'open' => $open, 'values' => $values, 'errors' => $errors,
            'moves' => $this->store()->moves()->list($id), 'total' => $this->store()->moves()->total($id),
            'shift' => $open !== null ? $this->store()->shift_number($open) : 0,
            'money' => fn (int $c): string => $this->currency($c), 'currency_symbol' => \Radiance\AppConfig::get('currency_symbol', '₱'), 'currency_after' => $this->currency_after(),
        ]);
    }
}
