-- radiance-pos migration 0014: a completed sale is never changed, a mistake is voided with a reason, and every action
-- is logged (owner, 2026-10-25, to "Completed sales can be edited and deleted with no trail (BIR's biggest software
-- risk). What should happen to a sale once completed?": "Void with reason" = no edits after completion; a mistake is
-- voided with a reason and its own void number, then rung again; every action logged; #97). BIR: RMC 5-2021 Annex B
-- 10(c) "The transaction can be voided, but not modified once posted", 11(i) audit trails protected from modification,
-- 11(s) "Database record modification is logged"; RMO 24-2023 IV(5)(b) tamper-free, IV(5)(c) the activity log.
-- Additive: two columns on radiance-pos's own rpos_voids, one new table, indexes and triggers; no row of any table is
-- written or changed, so every sale, figure and void already saved stays exactly as it is. OSPOS never reads any of
-- this, and tools/export-mysql.php copies table rows only (the triggers stay here).

-- 1. The reason of a void (Daily Sales > the sale > Void). NULL: a void recorded before this migration, or the cancel of
--    something that was no invoice yet (a suspended sale, a quote, a work order discarded at the register).
--      reason_code  wrong_item | wrong_price | wrong_customer | customer_cancelled | duplicate | other
--      reason_text  what the person typed (required for "other"; '' when none)
ALTER TABLE "rpos_voids" ADD COLUMN "reason_code" TEXT;
ALTER TABLE "rpos_voids" ADD COLUMN "reason_text" TEXT NOT NULL DEFAULT '';

-- 2. The activity log (the audit trail): one row per action, appended by core/Activity.php and never changed or
--    removed (the triggers below). Kept for good: nothing prunes it (BIR's retention is at least 10 years for a shop on
--    a provider's system: RMO 9-2021 V.6, the Joint Sworn Statement).
--      at           when ('Y-m-d H:i:s', the shop's time)
--      person_id    who (people.person_id; 0: nobody signed in, e.g. a refused sign-in or a tool)
--      action       what was done ("sale.voided", "settings.saved", ...: core/Activity, the screen names each one)
--      what_table   the record's table ("sales", "app_config", ...) and what_id its id ('' when none)
--      summary      one line in plain words and figures (never a password or a secret)
--      before_json  the record before (JSON) where it matters, after_json after it (NULL: not kept)
--      ip           the address the request came from (REMOTE_ADDR)
--      device       the browser (its user agent, cut to 255 characters)
--      machine_id   the BIR machine this device is (rpos_machines, #86), NULL: none
CREATE TABLE IF NOT EXISTS "rpos_activity" (
    "activity_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "at" TEXT NOT NULL,
    "person_id" INTEGER NOT NULL DEFAULT 0,
    "action" TEXT NOT NULL,
    "what_table" TEXT NOT NULL DEFAULT '',
    "what_id" TEXT NOT NULL DEFAULT '',
    "summary" TEXT NOT NULL DEFAULT '',
    "before_json" TEXT,
    "after_json" TEXT,
    "ip" TEXT NOT NULL DEFAULT '',
    "device" TEXT NOT NULL DEFAULT '',
    "machine_id" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_activity__at" ON "rpos_activity" ("at");
CREATE INDEX IF NOT EXISTS "rpos_activity__person" ON "rpos_activity" ("person_id", "at");
CREATE INDEX IF NOT EXISTS "rpos_activity__action" ON "rpos_activity" ("action", "at");
CREATE INDEX IF NOT EXISTS "rpos_activity__what" ON "rpos_activity" ("what_table", "what_id");

-- 3. Append-only, in the file itself (Annex B 11(i)): the log, the voids and the machine's issued numbers are never
--    changed or removed, by the app or by anything else that opens the file.
CREATE TRIGGER IF NOT EXISTS "rpos_activity__no_update" BEFORE UPDATE ON "rpos_activity"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: the activity log is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_activity__no_delete" BEFORE DELETE ON "rpos_activity"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: the activity log is never removed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_voids__no_update" BEFORE UPDATE ON "rpos_voids"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a void is final (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_voids__no_delete" BEFORE DELETE ON "rpos_voids"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a void is final (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_machine_sales__no_update" BEFORE UPDATE ON "rpos_machine_sales"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: an issued number is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_machine_sales__no_delete" BEFORE DELETE ON "rpos_machine_sales"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: an issued number is never removed (#97)'); END;

-- 4. A completed sale (sale_status 0) and a voided or canceled one (2) are never changed (Annex B 10(c)): the only change
--    left is a completed sale becoming voided (0 -> 2, SaveRows::delete_sale). Its lines, payments and taxes are never
--    changed or removed, nor the special-discount buyer it was given to (#85). A suspended sale, a quote or an open work
--    order (1) is not an invoice yet and stays editable. New rows (a sale being completed) are not touched here.
CREATE TRIGGER IF NOT EXISTS "rpos_sales__locked_update" BEFORE UPDATE ON "sales"
WHEN OLD."sale_status" IN (0, 2) AND (
    (NEW."sale_status" IS NOT OLD."sale_status" AND NOT (OLD."sale_status" = 0 AND NEW."sale_status" = 2))
    OR NEW."sale_time" IS NOT OLD."sale_time" OR NEW."customer_id" IS NOT OLD."customer_id"
    OR NEW."employee_id" IS NOT OLD."employee_id" OR NEW."comment" IS NOT OLD."comment"
    OR NEW."invoice_number" IS NOT OLD."invoice_number" OR NEW."quote_number" IS NOT OLD."quote_number"
    OR NEW."work_order_number" IS NOT OLD."work_order_number" OR NEW."sale_type" IS NOT OLD."sale_type"
    OR NEW."dinner_table_id" IS NOT OLD."dinner_table_id" OR NEW."sale_id" IS NOT OLD."sale_id")
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed; void it with a reason (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales__locked_delete" BEFORE DELETE ON "sales" WHEN OLD."sale_status" IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never removed (#97)'); END;

CREATE TRIGGER IF NOT EXISTS "rpos_sales_items__locked_update" BEFORE UPDATE ON "sales_items"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_items__locked_delete" BEFORE DELETE ON "sales_items"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_payments__locked_update" BEFORE UPDATE ON "sales_payments"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_payments__locked_delete" BEFORE DELETE ON "sales_payments"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_taxes__locked_update" BEFORE UPDATE ON "sales_taxes"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_taxes__locked_delete" BEFORE DELETE ON "sales_taxes"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_items_taxes__locked_update" BEFORE UPDATE ON "sales_items_taxes"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sales_items_taxes__locked_delete" BEFORE DELETE ON "sales_items_taxes"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_discount_buyers__locked_update" BEFORE UPDATE ON "rpos_discount_buyers"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: the buyer of a completed sale is never changed (#97)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_discount_buyers__locked_delete" BEFORE DELETE ON "rpos_discount_buyers"
WHEN (SELECT "sale_status" FROM "sales" WHERE "sale_id" = OLD."sale_id") IN (0, 2)
BEGIN SELECT RAISE(ABORT, 'radiance-pos: the buyer of a completed sale is never changed (#97)'); END;
