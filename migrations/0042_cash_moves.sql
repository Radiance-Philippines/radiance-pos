-- radiance-pos migration 0042: the drawer's own cash in and out, recorded move by move from the register (#249; owner,
-- 2026-11-08: "bakit kelangan pa pumunta ng cash counts para lang makapag cash in or out eh modal lang naman yun hindi
-- yun pede i call from register???"; his dialog: "Drawer cash in/out sa register", "Cashier sa sariling shift"), and the
-- last sale a shift took in, for the handover second (#248). Additive: one new table and one column with a default;
-- no row of a shop is changed or removed, so every sale and closed cash count reads exactly as before.
--   rpos_cash_moves   one row a move of the drawer's own cash during a shift (cashup_id): In (a change fund, "pondo")
--                     or Out (cash picked up, a safe drop), its amount in centavos (always above 0; the direction says
--                     which way), its reason (fund / pickup / other), a note, who and when. Append-only: a mistake is
--                     voided while its shift is open (voided_at, voided_by, void_reason), never deleted. A shift's
--                     expected cash adds the moves not voided (core: modules/cashups/lib/Cash_moves.php)
--   rpos_cash_shifts.last_sale_id   the last sale a shift took in, written as it closes; a shift opened in the same
--                     second takes only the sales after it, so a sale rung in the handover second is counted once
--                     (0: a shift closed before this, its own times as before)

CREATE TABLE IF NOT EXISTS "rpos_cash_moves" (
    "move_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "cashup_id" INTEGER NOT NULL,
    "direction" TEXT NOT NULL CHECK ("direction" IN ('in', 'out')),
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "reason" TEXT NOT NULL DEFAULT 'other' CHECK ("reason" IN ('fund', 'pickup', 'other')),
    "note" TEXT NOT NULL DEFAULT '',
    "person_id" INTEGER NOT NULL,
    "created_at" TEXT NOT NULL,
    "voided_at" TEXT,
    "voided_by" INTEGER,
    "void_reason" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_cash_moves__cashup" ON "rpos_cash_moves" ("cashup_id");

ALTER TABLE "rpos_cash_shifts" ADD COLUMN "last_sale_id" INTEGER NOT NULL DEFAULT 0;
