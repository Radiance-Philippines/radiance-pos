-- radiance-pos migration 0034: a phone is linked by its own person and approved by an owner or admin (#194; owner,
-- 2026-11-01: "dapat sa sarili nilang account sila mag lilink phone", "tas yung owner / admin mag aapprove"). Additive:
-- four columns with defaults, nothing else changes. Every phone already linked keeps working (waiting = 0 by default;
-- no row is rewritten). core/Phones.
--   rpos_phones.waiting: 1 while the phone waits for an owner's or admin's approval (it can do nothing for the shop
--     until then: no scans, no time clock, no alerts)
--   rpos_phones.approved_at, approved_by: when and by whom it was approved (the person themself when the shop had no
--     one else who could, noted in the activity log)
--   rpos_phones.rejected: 1 when an owner or admin turned it down (it is revoked as well)
ALTER TABLE "rpos_phones" ADD COLUMN "waiting" INTEGER NOT NULL DEFAULT 0;
ALTER TABLE "rpos_phones" ADD COLUMN "approved_at" TEXT DEFAULT NULL;
ALTER TABLE "rpos_phones" ADD COLUMN "approved_by" INTEGER DEFAULT NULL;
ALTER TABLE "rpos_phones" ADD COLUMN "rejected" INTEGER NOT NULL DEFAULT 0;
