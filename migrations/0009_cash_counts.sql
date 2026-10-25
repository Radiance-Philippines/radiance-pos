-- radiance-pos migration 0009: the drawer counted by denomination when a cash count is closed (owner, 2026-10-25:
-- "we should make the opening cash before operating.", "add in wizard setup. but we need a way to reconcile"; #94).
-- Additive: one new table, IF NOT EXISTS; OSPOS never reads it, so a copy back to OSPOS is unchanged, and cash_up
-- (what the BIR X / Z readings read) keeps OSPOS's own columns. One row per cash count closed with a count by
-- denomination (Cash count > close: P1000 ... P0.25); a cash count without a row was counted as one amount (Closed
-- Cash). No foreign key: a cash count is never removed (deleting one only marks it deleted).
--   cashup_id     the cash count (cash_up.cashup_id)
--   denominations JSON: the denomination in centavos => how many, e.g. {"100000":2,"2500":4}
--   counted       their sum in centavos (what Closed Cash was saved with)
--   employee_id   who saved the count
--   counted_at    when ('Y-m-d H:i:s', the shop's time)
-- Nothing here turns the opening cash on: Settings > General > Cash count (rpos_cash_open_required) stays off until a
-- shop ticks it.
CREATE TABLE IF NOT EXISTS "rpos_cash_counts" (
    "cashup_id" INTEGER NOT NULL PRIMARY KEY,
    "denominations" TEXT NOT NULL DEFAULT '{}',
    "counted" INTEGER NOT NULL DEFAULT 0,
    "employee_id" INTEGER NOT NULL DEFAULT 0,
    "counted_at" TEXT NOT NULL DEFAULT ''
) STRICT;
