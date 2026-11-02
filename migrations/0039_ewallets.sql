-- radiance-pos migration 0039: GCash and other e-wallets under Cash count (#212; owner, 2026-11-02: "nauso na sa
-- pilipinas ang cash in and cash out service tapos chachargean nalang. kaya dapat kasama den ang gcash management";
-- his dialog: optional, off by default, a Settings switch "Track GCash / e-wallets"). Additive: three new tables, one
-- nullable column, one permission and its grants; no row of a shop is changed or removed, so every sale, expense and
-- closed cash count reads exactly as before. Nothing shows anywhere until the owner or an admin turns the switch on
-- (app_config rpos_ewallets = '1'; no value is off).
--   rpos_wallets          the shop's e-wallets (Settings > E-wallets): name, provider (gcash / maya / other), the sales
--                         payment type it holds ("GCash", "Maya"), takes_sales (this branch's sales paid with that type
--                         land in it), location_id (0: the whole shop), the number's last 4 digits, partner_outlet (a
--                         GCash Pera Outlet / Maya Center wallet), services (JSON: cash_in / cash_out, each on, a percent
--                         with a minimum or a fee per step, how a cash-out's fee is usually paid), fee_editable (a
--                         cashier may change a fee for one customer, logged), service_slip (the customer's slip prints),
--                         archived (never deleted)
--   rpos_wallet_entries   every cash-in, cash-out and owner's move (append-only: never deleted; a mistake is voided,
--                         with its reason, while its shift is open): amount, fee and how it was paid, wallet_delta and
--                         drawer_delta (signed, the fee left out: it is a sale, its payment moves the drawer or the
--                         wallet), the shift it moved (cashup_id), the fee's invoice (sale_id), the reference no. (one
--                         use per wallet among entries not voided), the customer's last 4 digits
--   rpos_wallet_counts    the balance read from the wallet's app: at its start, at a shift's opening and at its closing,
--                         with the figure it was checked against (expected, stored, so a later change never moves it)
--                         and the last entry and sale it took in (a cash-in or sale in the same second as the count
--                         belongs to the window after it only when it came after it)
--   expenses.wallet_id    the wallet an expense was paid from ("Paid from wallet"); NULL: not a shop wallet (every
--                         expense from before)
--   cashups_ewallet       "Cash-in and cash-out" (Employees > Permissions > Selling): given to everyone who holds the
--                         Cash count and a Sales grant (grants are only added; the owner takes it off per person)

CREATE TABLE IF NOT EXISTS "rpos_wallets" (
    "wallet_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "name" TEXT NOT NULL,
    "provider" TEXT NOT NULL DEFAULT 'gcash',
    "payment_type" TEXT NOT NULL DEFAULT 'GCash',
    "takes_sales" INTEGER NOT NULL DEFAULT 0,
    "location_id" INTEGER NOT NULL DEFAULT 0,
    "number_last4" TEXT NOT NULL DEFAULT '',
    "partner_outlet" INTEGER NOT NULL DEFAULT 0,
    "services" TEXT NOT NULL DEFAULT '{}',
    "fee_editable" INTEGER NOT NULL DEFAULT 1,
    "service_slip" INTEGER NOT NULL DEFAULT 1,
    "archived" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL DEFAULT '',
    "created_by" INTEGER NOT NULL DEFAULT 0
) STRICT;

CREATE TABLE IF NOT EXISTS "rpos_wallet_entries" (
    "entry_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "wallet_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL,
    "amount" INTEGER NOT NULL DEFAULT 0,
    "fee" INTEGER NOT NULL DEFAULT 0,
    "fee_paid" TEXT NOT NULL DEFAULT '',
    "wallet_delta" INTEGER NOT NULL DEFAULT 0,
    "drawer_delta" INTEGER NOT NULL DEFAULT 0,
    "cashup_id" INTEGER DEFAULT NULL,
    "sale_id" INTEGER DEFAULT NULL,
    "reference" TEXT NOT NULL DEFAULT '',
    "customer_last4" TEXT NOT NULL DEFAULT '',
    "reason" TEXT NOT NULL DEFAULT '',
    "employee_id" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL,
    "voided_at" TEXT DEFAULT NULL,
    "voided_by" INTEGER DEFAULT NULL,
    "void_reason" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_wallet_entries__reference" ON "rpos_wallet_entries" ("wallet_id", "reference") WHERE "voided_at" IS NULL AND "reference" <> '';
CREATE INDEX IF NOT EXISTS "rpos_wallet_entries__cashup" ON "rpos_wallet_entries" ("cashup_id");
CREATE INDEX IF NOT EXISTS "rpos_wallet_entries__wallet" ON "rpos_wallet_entries" ("wallet_id", "created_at");
CREATE INDEX IF NOT EXISTS "rpos_wallet_entries__sale" ON "rpos_wallet_entries" ("sale_id");
-- an entry is never deleted, and once saved only its void is written (once)
CREATE TRIGGER IF NOT EXISTS "rpos_wallet_entries__locked_delete" BEFORE DELETE ON "rpos_wallet_entries"
BEGIN
    SELECT RAISE(ABORT, 'radiance-pos: an e-wallet entry is never deleted (void it)');
END;
CREATE TRIGGER IF NOT EXISTS "rpos_wallet_entries__locked_update" BEFORE UPDATE ON "rpos_wallet_entries"
WHEN OLD."voided_at" IS NOT NULL OR NEW."wallet_id" IS NOT OLD."wallet_id" OR NEW."kind" IS NOT OLD."kind" OR NEW."amount" IS NOT OLD."amount"
    OR NEW."fee" IS NOT OLD."fee" OR NEW."fee_paid" IS NOT OLD."fee_paid" OR NEW."wallet_delta" IS NOT OLD."wallet_delta"
    OR NEW."drawer_delta" IS NOT OLD."drawer_delta" OR NEW."cashup_id" IS NOT OLD."cashup_id" OR NEW."sale_id" IS NOT OLD."sale_id"
    OR NEW."reference" IS NOT OLD."reference" OR NEW."employee_id" IS NOT OLD."employee_id" OR NEW."created_at" IS NOT OLD."created_at"
BEGIN
    SELECT RAISE(ABORT, 'radiance-pos: a saved e-wallet entry is only voided, once');
END;

CREATE TABLE IF NOT EXISTS "rpos_wallet_counts" (
    "count_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "wallet_id" INTEGER NOT NULL,
    "cashup_id" INTEGER DEFAULT NULL,
    "moment" TEXT NOT NULL,
    "counted" INTEGER NOT NULL,
    "expected" INTEGER NOT NULL,
    "employee_id" INTEGER NOT NULL DEFAULT 0,
    "counted_at" TEXT NOT NULL,
    "remark" TEXT NOT NULL DEFAULT '',
    "last_entry_id" INTEGER NOT NULL DEFAULT 0,
    "last_sale_id" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_wallet_counts__wallet" ON "rpos_wallet_counts" ("wallet_id", "counted_at");
CREATE INDEX IF NOT EXISTS "rpos_wallet_counts__cashup" ON "rpos_wallet_counts" ("cashup_id");

ALTER TABLE "expenses" ADD COLUMN "wallet_id" INTEGER DEFAULT NULL;

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'cashups_ewallet', 'cashups', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'cashups')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'cashups_ewallet');

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT DISTINCT 'cashups_ewallet', g."person_id", '--'
FROM "grants" g
WHERE g."permission_id" = 'cashups'
  AND EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'cashups_ewallet')
  AND EXISTS (SELECT 1 FROM "employees" e WHERE e."person_id" = g."person_id")
  AND EXISTS (SELECT 1 FROM "grants" s JOIN "permissions" p ON p."permission_id" = s."permission_id"
              WHERE s."person_id" = g."person_id" AND p."module_id" = 'sales')
  AND NOT EXISTS (SELECT 1 FROM "grants" x WHERE x."person_id" = g."person_id" AND x."permission_id" = 'cashups_ewallet');
