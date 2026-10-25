-- radiance-pos migration 0018: Reports > Graphical > "Operations heatmap" (#112; owner, 2026-10-25: "mag add ng
-- operational heatmap. para sa suggested opening and closing time. i sama ang historical data."): when the shop sells by
-- day of the week and hour, and the suggested opening and closing time (modules/reports/Report_operations_page.php).
--
-- Additive: one permission row (if it is not there yet) and grants added, never one changed or taken away. Like every
-- graphical report it has its own grant (Employees > Permissions > Reports, with a plain-words line under it), and it
-- also needs "See the whole shop's sales" (reports_sales_all, 0012: it is the whole shop's trade). It is given to every
-- employee who holds both Reports > Transactions (reports_sales) and reports_sales_all: the people who already read
-- the shop's sales reports. A new shop runs it after 0012 (tools/new-shop.php), so its admin and super are given it.
-- The permission belongs to the Reports module (everyone given it holds a Reports grant already); OSPOS has no wording
-- for it, so OSPOS's Reports page lists nothing for it.

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'reports_operations', 'reports', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'reports')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'reports_operations');

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT 'reports_operations', g."person_id", '--'
FROM "grants" g
WHERE g."permission_id" = 'reports_sales'
  AND EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'reports_operations')
  AND EXISTS (SELECT 1 FROM "employees" e WHERE e."person_id" = g."person_id")
  AND EXISTS (SELECT 1 FROM "grants" a WHERE a."person_id" = g."person_id" AND a."permission_id" = 'reports_sales_all')
  AND NOT EXISTS (SELECT 1 FROM "grants" x WHERE x."person_id" = g."person_id" AND x."permission_id" = 'reports_operations');
