-- radiance-pos migration 0008: SC/PWD sales are VAT-exempt by default (owner, 2026-10-25: "do all that" to "make the
-- exemption the default?"; #83). Settings > Tax "SC/PWD Sales VAT-exempt" (sc_pwd_vat_exempt) was off unless a shop
-- ticked it, as in OSPOS; BIR's rule for VAT-registered sellers is the exemption. A shop that has the setting saved
-- keeps its choice (ticked or not); only a shop that never saved it is switched on, and every new shop starts on.
-- Going forward only: a saved sale keeps the taxes it was rung with. A shop that charges no VAT sees no change.
INSERT INTO "app_config" ("key", "value")
SELECT 'sc_pwd_vat_exempt', '1'
WHERE NOT EXISTS (SELECT 1 FROM "app_config" WHERE "key" = 'sc_pwd_vat_exempt');
