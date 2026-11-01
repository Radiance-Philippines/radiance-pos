-- radiance-pos migration 0037: a notice that says where to go opens that place (#207; owner, 2026-11-01: "dapat yung
-- mga gantong notice rekta may link na daretso eh"). Additive: two nullable columns, nothing else changes; no notice is
-- rewritten. A notice made before this has none, and the Notice Board reads the place its own text names where it
-- knows it (modules/notices/lib/Notice_links).
--   notices.target_route: the place the notice is about, one of Notice_links::PLACES ('phones', 'timesheet',
--     'receiving_drafts/show', 'receivings/receipt', 'items'); NULL for a notice about no place (a memo)
--   notices.target_id: the record there (the phone, the DR, the receiving, the item); NULL for the page itself
ALTER TABLE "notices" ADD COLUMN "target_route" TEXT DEFAULT NULL;
ALTER TABLE "notices" ADD COLUMN "target_id" INTEGER DEFAULT NULL;
