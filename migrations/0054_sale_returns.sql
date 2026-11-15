-- radiance-pos migration 0054: every return names its original receipt and its reason (#350; owner, 2026-11-15 dialog
-- "Cashiers keep Return + alert"). Cashiers keep Return, with no new permission; each return (Return mode, or a minus line
-- in a sale or invoice) is completed only with a reason and the receipt it returns, checked on the server against that
-- receipt (core/Pos/Returns), logged (sale.returned names both) and told to the owner's phone as a void is. Additive: one
-- new table, IF NOT EXISTS; no row of before is written (a return rung before this release has none).
--   sale_id      the return (sales.sale_id, "POS n"): a Return, or a sale or invoice with a minus line; one row a return
--   return_of    the original sale (sales.sale_id) it returns; NULL only for a paired device's return that named none
--   reason_code  why: wrong_item, defective (defective or expired), changed_mind, exchange, other (core/Pos/Returns::REASONS);
--                NULL only for a paired device's return that sent none
--   reason_text  the words typed (required for other; at most 255 characters)
--   source       'register' rung on the web register; 'device' pushed by a paired Windows or Android app (core/Sync/Push):
--                accepted as it came, never refused, so no entry is held on the device (docs/RETURNS.md)
--   device_id    the paired device that pushed it (rpos_devices.device_id), NULL from the register
--   created_by / created_at  who rang it and when (the shop's time, 'Y-m-d H:i:s')
-- The server's own for now (core/Sync/Tables SKIP): the apps don't send it yet; docs/RETURNS.md is their contract. A row is
-- final, as the sale it belongs to (#97): the file refuses to change or remove it.
CREATE TABLE IF NOT EXISTS "rpos_sale_returns" (
    "sale_id" INTEGER NOT NULL PRIMARY KEY,
    "return_of" INTEGER,
    "reason_code" TEXT CHECK ("reason_code" IS NULL OR "reason_code" IN ('wrong_item', 'defective', 'changed_mind', 'exchange', 'other')),
    "reason_text" TEXT NOT NULL DEFAULT '',
    "source" TEXT NOT NULL DEFAULT 'register' CHECK ("source" IN ('register', 'device')),
    "device_id" INTEGER,
    "created_by" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_sale_returns__of" ON "rpos_sale_returns" ("return_of");

CREATE TRIGGER IF NOT EXISTS "rpos_sale_returns__no_update" BEFORE UPDATE ON "rpos_sale_returns"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a return''s receipt and reason are never changed (#350)'); END;
CREATE TRIGGER IF NOT EXISTS "rpos_sale_returns__no_delete" BEFORE DELETE ON "rpos_sale_returns"
BEGIN SELECT RAISE(ABORT, 'radiance-pos: a return''s receipt and reason are never removed (#350)'); END;
