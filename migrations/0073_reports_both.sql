-- radiance-pos migration 0073: Reports on the main menu AND in Office (owner, 2026-11-18, #390: "Pareho: main menu +
-- Office", after the #177 upgrade moved it into Office at every shop: "baka magulat ang mga tao"). core/Grants::MENU_MAP
-- says 'both' from this release on (like Home); this writes the stored group of the Reports module's own grant to match,
-- so the paired devices, which read it, show the same. Only the grant whose permission_id is 'reports' and whose group
-- differs is changed (its parts and branch grants, '--', are left); nothing else. The grants table's sync triggers (0041)
-- log each change, and a shop's devices take it on their next pull.
UPDATE "grants" SET "menu_group" = 'both' WHERE "permission_id" = 'reports' AND "menu_group" IS NOT 'both';
