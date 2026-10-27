-- radiance-pos migration 0022: the suppliers' papers (owner, 2026-10-28: "dapat ba pag uploadin ko si owner ng mga
-- receiving papers from supplier???", dialog: both a delivery's DR / invoice and the monthly statement; the owner or an
-- admin only; a receiving stays optional but flagged; #140). Additive: two new tables, IF NOT EXISTS; OSPOS never reads
-- them. A paper is what the supplier handed over, kept with its picture or PDF, so the Investigation page can say which
-- delivery never reached the stock (a paper with no receiving) and which receiving no paper shows.
--   paper_id     the paper
--   kind         'dr' a delivery receipt or invoice (one delivery), 'statement' a supplier's statement (many DRs)
--   supplier_id  suppliers.person_id, 0 when the shop did not pick one (the matching then looks at every receiving)
--   reference    the DR / invoice number as printed (a statement: its own number, if it has one)
--   ref_key      the same, for matching: letters and digits only, upper case, a number's leading zeros dropped
--                ("DR# 000123" and "dr-123" are both DR123)
--   paper_date   the paper's date ('Y-m-d'); a statement: the first day it covers
--   period_to    a statement: the last day it covers ('' for a DR)
--   total        the paper's total in centavos (0 when not typed)
--   file*        the picture or PDF under the shop's folder (Papers_files), its name as uploaded, type and size
--   note         the owner's own words
--   added_by / added_at  who added it and when (the shop's time); deleted 1 = removed (kept, as OSPOS keeps its rows)
CREATE TABLE IF NOT EXISTS "rpos_supplier_papers" (
    "paper_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "kind" TEXT NOT NULL DEFAULT 'dr',
    "supplier_id" INTEGER NOT NULL DEFAULT 0,
    "reference" TEXT NOT NULL DEFAULT '',
    "ref_key" TEXT NOT NULL DEFAULT '',
    "paper_date" TEXT NOT NULL DEFAULT '',
    "period_to" TEXT NOT NULL DEFAULT '',
    "total" INTEGER NOT NULL DEFAULT 0,
    "file" TEXT NOT NULL DEFAULT '',
    "file_name" TEXT NOT NULL DEFAULT '',
    "file_type" TEXT NOT NULL DEFAULT '',
    "file_size" INTEGER NOT NULL DEFAULT 0,
    "note" TEXT NOT NULL DEFAULT '',
    "added_by" INTEGER NOT NULL DEFAULT 0,
    "added_at" TEXT NOT NULL DEFAULT '',
    "deleted" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_supplier_papers__date" ON "rpos_supplier_papers" ("paper_date");
CREATE INDEX IF NOT EXISTS "rpos_supplier_papers__ref" ON "rpos_supplier_papers" ("ref_key");

-- A statement's lines: each delivery it lists (its DR number, date and amount), matched to the receivings like a DR.
CREATE TABLE IF NOT EXISTS "rpos_supplier_paper_lines" (
    "line_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "paper_id" INTEGER NOT NULL,
    "reference" TEXT NOT NULL DEFAULT '',
    "ref_key" TEXT NOT NULL DEFAULT '',
    "line_date" TEXT NOT NULL DEFAULT '',
    "amount" INTEGER NOT NULL DEFAULT 0
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_supplier_paper_lines__paper" ON "rpos_supplier_paper_lines" ("paper_id");
CREATE INDEX IF NOT EXISTS "rpos_supplier_paper_lines__ref" ON "rpos_supplier_paper_lines" ("ref_key");
