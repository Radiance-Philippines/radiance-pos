-- radiance-pos migration 0025: GCash checked at a shift's closing (#166; owner's dialog 2026-10-29: "Yes, check GCash
-- too (Recommended)"). Additive: one column on radiance-pos's own table; OSPOS never reads it. At the closing the
-- cashier types what the GCash app shows received during the shift; Cash count shows GCash short / over beside the
-- drawer's (Cashup_store::reconcile).
--   gcash_counted  the GCash received as the cashier read it from the app, in centavos; NULL when it was not asked
--                  (a shift from before, a shop that takes no GCash)
ALTER TABLE "rpos_cash_shifts" ADD COLUMN "gcash_counted" INTEGER DEFAULT NULL;
