-- radiance-pos migration 0078: the receipt's Return policy choice (#414; owner, 2026-11-18: "3 pagpipilian, legal lahat").
-- app_config gets 'return_policy_mode' (custom | no_change_of_mind | exchange_only | none) and 'return_policy_custom'
-- (the shop's own text). A shop that has a return_policy text gets mode 'custom' and that text as its own text; a shop
-- with none gets 'none'. The 'return_policy' row itself is left as it is (it is the text the receipts and the paired
-- devices print), so nothing prints differently until the shop's owner picks another option in Settings. A mode or own
-- text already there is kept (a second run changes nothing). The sync triggers (0041) log each new row for the devices.
INSERT INTO "app_config" ("key", "value")
SELECT 'return_policy_mode', CASE WHEN trim(coalesce((SELECT "value" FROM "app_config" WHERE "key" = 'return_policy'), '')) <> '' THEN 'custom' ELSE 'none' END
WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'return_policy_mode');

INSERT INTO "app_config" ("key", "value")
SELECT 'return_policy_custom', "value" FROM "app_config"
WHERE "key" = 'return_policy' AND NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'return_policy_custom');
