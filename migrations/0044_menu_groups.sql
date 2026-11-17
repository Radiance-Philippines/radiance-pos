-- radiance-pos migration 0044: every module grant's menu group as #177 placed it (owner, 2026-10-31: "Automatic", the
-- same for everyone; core/Grants::MENU_MAP). #177 wrote the placement only when a person's permissions were saved, so a
-- grant saved before it, or brought in from an old shop (the /test build), kept its old group: Expense types, Settings,
-- Notices, Employees and Taxes showed on the main menu (owner, 2026-11-09: "bakit ganon yung expense types dapat nasa
-- office yun eh", "naka ilang sabe na ako"). The web's menus place by MENU_MAP from this release on (core/Grants::menu);
-- this writes the stored groups to match, so the paired devices, which read them, show the same. Only a module's own
-- grant whose group differs is changed (a part's or a branch's grant, '--', is left); nothing else. A shop with devices
-- logs each change (the grants table's sync triggers, 0041), and its devices take it on their next pull.
-- Office itself (#177's AUTOMATIC: given with any module that shows in Office) is given to whoever holds one of those
-- modules without it, so a module that leaves the main menu is still reached, through Office.

-- First: grants of an employee or a permission that no longer exists (left by an import or by a delete made with foreign
-- keys off) grant nothing, but the UPDATE below re-checks each changed row's foreign keys and would fail on them. They go
-- first (2026-11-18: a closed account's file had two, and its failed migration held back every paying shop's release).
DELETE FROM "grants" WHERE "person_id" NOT IN (SELECT "person_id" FROM "employees")
    OR "permission_id" NOT IN (SELECT "permission_id" FROM "permissions");

UPDATE "grants" SET "menu_group" = CASE "permission_id"
        WHEN 'home' THEN 'both'
        WHEN 'office' THEN 'home'
        WHEN 'sales' THEN 'home'
        WHEN 'cashups' THEN 'home'
        WHEN 'giftcards' THEN 'home'
        WHEN 'customers' THEN 'home'
        WHEN 'items' THEN 'home'
        WHEN 'item_kits' THEN 'home'
        WHEN 'suppliers' THEN 'home'
        WHEN 'receivings' THEN 'home'
        WHEN 'expenses' THEN 'home'
        WHEN 'messages' THEN 'home'
        WHEN 'reports' THEN 'office'
        WHEN 'employees' THEN 'office'
        WHEN 'config' THEN 'office'
        WHEN 'taxes' THEN 'office'
        WHEN 'notices' THEN 'office'
        WHEN 'expenses_categories' THEN 'office'
        WHEN 'attributes' THEN 'office'
    END
WHERE "permission_id" IN ('home', 'office', 'sales', 'cashups', 'giftcards', 'customers', 'items', 'item_kits', 'suppliers', 'receivings', 'expenses', 'messages', 'reports', 'employees', 'config', 'taxes', 'notices', 'expenses_categories', 'attributes')
  AND "menu_group" IS NOT (CASE "permission_id"
        WHEN 'home' THEN 'both'
        WHEN 'office' THEN 'home'
        WHEN 'sales' THEN 'home'
        WHEN 'cashups' THEN 'home'
        WHEN 'giftcards' THEN 'home'
        WHEN 'customers' THEN 'home'
        WHEN 'items' THEN 'home'
        WHEN 'item_kits' THEN 'home'
        WHEN 'suppliers' THEN 'home'
        WHEN 'receivings' THEN 'home'
        WHEN 'expenses' THEN 'home'
        WHEN 'messages' THEN 'home'
        WHEN 'reports' THEN 'office'
        WHEN 'employees' THEN 'office'
        WHEN 'config' THEN 'office'
        WHEN 'taxes' THEN 'office'
        WHEN 'notices' THEN 'office'
        WHEN 'expenses_categories' THEN 'office'
        WHEN 'attributes' THEN 'office'
    END);

INSERT INTO "grants" ("permission_id", "person_id", "menu_group")
SELECT 'office', g."person_id", 'home'
FROM "grants" g
WHERE g."permission_id" IN ('reports', 'employees', 'config', 'taxes', 'notices', 'expenses_categories', 'attributes')
  AND EXISTS (SELECT 1 FROM "permissions" p WHERE p."permission_id" = 'office')
  AND NOT EXISTS (SELECT 1 FROM "grants" o WHERE o."person_id" = g."person_id" AND o."permission_id" = 'office')
GROUP BY g."person_id";
