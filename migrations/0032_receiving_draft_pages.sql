-- radiance-pos migration 0032: the pages of a receiving draft (#196, Upload DR; owner 2026-11-01). Additive: one new
-- table (IF NOT EXISTS) and two new columns of the draft's lines. A DR runs to several pages; each page is photographed and read on its own, and the DR's
-- arithmetic is checked page by page (the lines add up to the page's Page Total, the pages chain to the Running
-- Total). The draft's first photo is also kept as its supplier paper (rpos_supplier_papers, kind 'dr':
-- rpos_receiving_drafts.paper_id), so the paper and the receiving stay linked.
--   page_id        the page; draft_id its draft (rpos_receiving_drafts); page its number on the DR (1, 2, ...)
--   file*          its photo under the shop's supplier_papers folder (Chat_files' checks), its name as uploaded, type
--                  and size ('' when the page's lines were typed, no photo)
--   page_total     the page's Page Total as printed, centavos (0 = not read / not typed)
--   running_total  its VAT Inclusive Running Total as printed, centavos (0 = not read / not typed)
--   ocr_text       the lines the browser's reader gave (one per line), kept so the person can correct them and read
--                  them again
--   added_by / added_at  who added it and when (the shop's time); deleted 1 = removed (the file stays for the record)
CREATE TABLE IF NOT EXISTS "rpos_receiving_draft_pages" (
    "page_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "draft_id" INTEGER NOT NULL,
    "page" INTEGER NOT NULL DEFAULT 1,
    "file" TEXT NOT NULL DEFAULT '',
    "file_name" TEXT NOT NULL DEFAULT '',
    "file_type" TEXT NOT NULL DEFAULT '',
    "file_size" INTEGER NOT NULL DEFAULT 0,
    "page_total" INTEGER NOT NULL DEFAULT 0,
    "running_total" INTEGER NOT NULL DEFAULT 0,
    "ocr_text" TEXT NOT NULL DEFAULT '',
    "added_by" INTEGER NOT NULL DEFAULT 0,
    "added_at" TEXT NOT NULL DEFAULT '',
    "deleted" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_receiving_draft_pages__draft" ON "rpos_receiving_draft_pages" ("draft_id", "page");

-- Two more facts of a draft's line (applied once, as every migration: tools/migrate.php keeps the ledger):
--   section  the DR's section heading the line is printed under ("Fourth Floor"; '' = none)
--   matched  how its item was found: 'alias' (the supplier's wording remembered), 'picked' (the person chose it), ''
ALTER TABLE "rpos_receiving_draft_lines" ADD COLUMN "section" TEXT NOT NULL DEFAULT '';
ALTER TABLE "rpos_receiving_draft_lines" ADD COLUMN "matched" TEXT NOT NULL DEFAULT '';
