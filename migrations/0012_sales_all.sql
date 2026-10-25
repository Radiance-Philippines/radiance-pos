-- radiance-pos migration 0012: "See the whole shop's sales" (#96; owner, 2026-10-25, of the cashiers on jvmpharmacy's
-- Home: "WHY DO THEY HAVE THE PERMISSION TO SEE THIS???", "they should only be able to see their own sales at all
-- times"). Without this permission a person sees only the sales they rang up (sales.employee_id): Home, Daily Sales,
-- the reports, the BIR X-Reading, a co-worker's card. The super user always sees everything (core/Grants::shop_sales).
--
-- Additive: one permission row (if it is not there yet) and grants added, never one changed or taken away. It is given
-- to every employee who holds Reports > Transactions (reports_sales) AND manages the shop (holds a permission of the
-- Settings or the Employees module, as core/Grants::has_module reads it: permissions.module_id), so nothing changes for
-- the shop's managers; everyone else sees only their own sales from this release on. A new shop runs it after OSPOS's
-- install rows (tools/new-shop.php), so its admin and super are given it the same way.
-- The permission belongs to the Reports module: everyone given it already holds a Reports grant, so it opens no module
-- for anyone. OSPOS reads the row as it is (no wording there, so its Reports page lists nothing for it).

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'reports_sales_all', 'reports', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'reports')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'reports_sales_all');

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT 'reports_sales_all', g."person_id", '--'
FROM "grants" g
WHERE g."permission_id" = 'reports_sales'
  AND EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'reports_sales_all')
  AND EXISTS (SELECT 1 FROM "employees" e WHERE e."person_id" = g."person_id")
  AND EXISTS (
      SELECT 1 FROM "grants" m JOIN "permissions" p ON p."permission_id" = m."permission_id"
      WHERE m."person_id" = g."person_id" AND p."module_id" IN ('config', 'employees')
  )
  AND NOT EXISTS (SELECT 1 FROM "grants" x WHERE x."person_id" = g."person_id" AND x."permission_id" = 'reports_sales_all');
