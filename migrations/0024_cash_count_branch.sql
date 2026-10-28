-- radiance-pos migration 0024: the branch of a cash count's shift (#165; found seeding the demo, #164; owner's dialog
-- 2026-10-29: "One count per branch (Recommended)"). Additive: one column on radiance-pos's own table; OSPOS never
-- reads it. In a shop with two branches or more each branch's drawer has its own shifts (Cashup_store): a shift keeps
-- the branch it was opened at.
--   location_id  the branch (stock_locations.location_id) whose drawer the shift counts; 0 for a shift from before
--                this column (it belongs to the whole shop, as it did) or opened where the branch was not known
ALTER TABLE "rpos_cash_shifts" ADD COLUMN "location_id" INTEGER NOT NULL DEFAULT 0;
