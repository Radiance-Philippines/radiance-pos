-- radiance-pos migration 0033: "Change or delete receivings" (#199; the JVM investigation, 2026-11-01: receivings
-- were changed and deleted by the people who received them). The Edit dialog of a saved receiving (its date, supplier,
-- employee, reference, remarks) and Delete need this permission of the Receivings module from now on; until now the
-- receivings report's grant (reports_receivings) opened them, and the built-in Inventory job holds that one.
--
-- Additive: one permission row (if it is not there yet) and grants added, never one changed or taken away. It is given
-- to every employee who holds the shop's Settings (config) and already holds a Receivings grant: the owner and the
-- admins (and Radiance support, who holds them all); so it opens the Receivings module for nobody new (core/Grants::
-- has_module reads permissions.module_id). The Inventory job keeps receiving and reading the report, and so loses Edit
-- and Delete without any grant being revoked. A new shop runs it like every migration (tools/new-shop.php), so its
-- admin and super are given it.

INSERT INTO "permissions" ("permission_id", "module_id", "location_id")
SELECT 'receivings_edit', 'receivings', NULL
WHERE EXISTS (SELECT 1 FROM "modules" WHERE "module_id" = 'receivings')
  AND NOT EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'receivings_edit');

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT DISTINCT 'receivings_edit', g."person_id", '--'
FROM "grants" g
WHERE g."permission_id" = 'config'
  AND EXISTS (SELECT 1 FROM "permissions" WHERE "permission_id" = 'receivings_edit')
  AND EXISTS (SELECT 1 FROM "employees" e WHERE e."person_id" = g."person_id")
  AND EXISTS (SELECT 1 FROM "grants" r JOIN "permissions" p ON p."permission_id" = r."permission_id"
              WHERE r."person_id" = g."person_id" AND p."module_id" = 'receivings'
                AND p."permission_id" NOT IN ('receivings_edit', 'receivings_approve'))
  AND NOT EXISTS (SELECT 1 FROM "grants" x WHERE x."person_id" = g."person_id" AND x."permission_id" = 'receivings_edit');
