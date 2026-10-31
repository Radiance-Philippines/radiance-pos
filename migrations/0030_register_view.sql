-- radiance-pos migration 0030: a person's own Sales register view (#188; owner, 2026-10-31: "in the settings page allow
-- tile mode an owner / admin can set default view. a person can set its own view."; dialog: "Item tiles to tap", "the
-- list / tiles is on the user profile"). Additive: one column with a default, nothing else changes; OSPOS's own columns
-- are as they were and OSPOS never reads this one. core/RegisterView.
--   employees.register_view: the person's choice in their Profile: '' use the shop's default (app_config
--     rpos_register_view, Configuration > General, written only when a shop saves it; none = List), 'list', 'tiles'
ALTER TABLE "employees" ADD COLUMN "register_view" TEXT NOT NULL DEFAULT '';
