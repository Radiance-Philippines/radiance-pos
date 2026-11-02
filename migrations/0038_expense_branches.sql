-- radiance-pos migration 0038: expenses get a branch, and each cash count keeps the rule its expenses were taken off
-- with (#211; owner, 2026-11-02: "on the reports theres no option to include the expenses???", dialog: "Expenses get a
-- branch", "only real cash expenses come off the drawer"). Additive: two nullable columns and one new table; no row is
-- written, changed or removed, so every expense from before stays the whole shop's and every closed cash count keeps
-- its figures.
--   expenses.location_id               the branch (stock_locations.location_id) the expense is for; NULL: the whole
--                                      shop (every expense from before this column, or one recorded as shop-wide)
--   rpos_expense_schedules.location_id the same for a recurring expense (#167); the expense recorded from it takes it
--   rpos_cash_rules                    one row per cash count closed from this release on: expense_rule, which expenses
--                                      came off its drawer ("cash": only the payment type Cash), and set_at, when it
--                                      was closed so. A count closed before has no row
--                                      and keeps the rule it was closed with (any payment type containing "Cash", so
--                                      GCash too: Cashup_store), so its SHORT / OVER and the BIR readings never change.
ALTER TABLE "expenses" ADD COLUMN "location_id" INTEGER DEFAULT NULL;
ALTER TABLE "rpos_expense_schedules" ADD COLUMN "location_id" INTEGER DEFAULT NULL;
CREATE TABLE IF NOT EXISTS "rpos_cash_rules" (
    "cashup_id" INTEGER PRIMARY KEY,
    "expense_rule" TEXT NOT NULL DEFAULT 'cash',
    "set_at" TEXT NOT NULL DEFAULT ''
) STRICT;
