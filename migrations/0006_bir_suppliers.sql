-- radiance-pos migration 0006: what BIR Form 2307 and the 2550Q worksheet need to know about a supplier (owner,
-- 2026-10-25: "add BIR Forms", "2307 for suppliers"; #74). Additive: one new table, IF NOT EXISTS, so a copy
-- back to MySQL (tools/export-mysql.php) is unchanged. One row per supplier, written by the supplier form (Suppliers > BIR);
-- a supplier without a row has nothing set. The supplier's TIN stays in suppliers.tax_id ("Tax Id" on the form).
-- No foreign key: suppliers are never removed (deleting one only marks it deleted).
--   payee_type          '' not set, 'I' individual, 'C' corporation / non-individual (2307 item 3; WI or WC codes)
--   vat_status          '' not set, 'V' VAT-registered, 'N' non-VAT (2550Q items 44 and 48)
--   atc                 '' none, or the alphanumeric tax code withheld on this supplier's receivings (WC158 ...)
--   registered_name     the name on the supplier's BIR registration, '' = the company name
--   registered_address  the registered address, '' = the address on the form
--   zip                 the registered address's ZIP code, '' = the ZIP on the form
CREATE TABLE IF NOT EXISTS "rpos_bir_suppliers" (
    "person_id" INTEGER NOT NULL PRIMARY KEY,
    "payee_type" TEXT NOT NULL DEFAULT '',
    "vat_status" TEXT NOT NULL DEFAULT '',
    "atc" TEXT NOT NULL DEFAULT '',
    "registered_name" TEXT NOT NULL DEFAULT '',
    "registered_address" TEXT NOT NULL DEFAULT '',
    "zip" TEXT NOT NULL DEFAULT ''
) STRICT;
