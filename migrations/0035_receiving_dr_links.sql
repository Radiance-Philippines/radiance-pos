-- radiance-pos migration 0035: the DR belongs to its receiving (#205; owner, 2026-11-01: "dapat ang DR ay hindi per
-- supplier or sa supplier i-attach, dapat per receiving sya"; the supplier stays recorded on the receiving). Additive:
-- one new table (IF NOT EXISTS), one new column of the drafts with its default, and the links of the drafts already
-- approved. Nothing is rewritten or taken away; the DRs filed in Supplier papers before stay there, readable.
--
-- A receiving and a DR (a receiving draft: rpos_receiving_drafts) are linked many to many: one DR can stand behind
-- several receivings (old shops keyed one item per receiving), and a receiving can carry more than one DR.
--   receiving_id  receivings.receiving_id; draft_id  rpos_receiving_drafts.draft_id
--   how           'approved'   the receiving was made by approving the draft (Upload DR -> approve)
--                 'attached'   the DR was attached to a receiving made by hand, afterwards (no stock moved)
--                 'historical' a past DR loaded for the Investigation (tools/attach-historical-drs.php)
--   linked_by / linked_at  who linked it and when (the shop's time)
CREATE TABLE IF NOT EXISTS "rpos_receiving_dr_links" (
    "link_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "receiving_id" INTEGER NOT NULL,
    "draft_id" INTEGER NOT NULL,
    "how" TEXT NOT NULL DEFAULT 'approved',
    "linked_by" INTEGER NOT NULL DEFAULT 0,
    "linked_at" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_receiving_dr_links__receiving" ON "rpos_receiving_dr_links" ("receiving_id", "draft_id");
CREATE INDEX IF NOT EXISTS "rpos_receiving_dr_links__draft" ON "rpos_receiving_dr_links" ("draft_id", "receiving_id");

-- A draft being attached to a receiving that already exists ("Attach its DR" on the receiving): that receiving's id
-- (0 = a DR to receive, the Upload DR of #196). Such a draft is never submitted or approved and never moves stock;
-- it is saved as status 'attached' and linked with how = 'attached'.
ALTER TABLE "rpos_receiving_drafts" ADD COLUMN "attach_to" INTEGER NOT NULL DEFAULT 0;

-- the drafts approved before this migration: linked to the receiving each one made
INSERT INTO "rpos_receiving_dr_links" ("receiving_id", "draft_id", "how", "linked_by", "linked_at")
SELECT d."receiving_id", d."draft_id", 'approved', d."approved_by", d."approved_at"
FROM "rpos_receiving_drafts" d
WHERE d."status" = 'approved' AND d."receiving_id" > 0
  AND NOT EXISTS (SELECT 1 FROM "rpos_receiving_dr_links" x WHERE x."receiving_id" = d."receiving_id" AND x."draft_id" = d."draft_id");
