-- radiance-pos migration 0016: what each shop decided about the items that look VAT-exempt by law (owner, 2026-10-25:
-- "add a notice to the item when opened or a chip when this item should be vat exempted. to inform the users to turn
-- off VAT here. everything is suggestive, but include a CTA."; #101). Medicines on the FDA's list (NIRC Sec. 109(1)(AA);
-- RR 4-2021; RMC No. 87-2026) are suggested in Items; nothing changes unless someone presses "Make it VAT-exempt".
-- Additive: one new table, IF NOT EXISTS; OSPOS never reads it, so a copy back to OSPOS is unchanged. One row per item
-- the shop answered:
--   item_id       the item (items.item_id); no foreign key: an item is never removed (deleting one only marks it deleted)
--   state         'dismissed' ("Not this one": the suggestion stops) or 'exempted' (made VAT-exempt with the button)
--   entry         the list entry it matched, as one line ("D.123 Losartan Potassium 50 mg Film-Coated Tablet")
--   source        the list it came from ("RMC No. 87-2026")
--   price_choice  'keep' (the shelf price, now with no VAT inside) or 'lower' (less the VAT that was inside); '' for dismissed
--   price_before / price_after   the item's price in centavos before and after the button (the same when kept)
--   tax_before    what the item was charged before, JSON: {"tax_category_id":1} (destination tax, null = the default
--                 category) or {"taxes":[["VAT",12000]]} (the item's own taxes, percent in thousandths)
--   person_id     who answered; changed_at when ('Y-m-d H:i:s', the shop's time)
-- Nothing here turns the suggestions on: they show only in a shop whose own setting rpos_vat_exempt_hints is '1'.
CREATE TABLE IF NOT EXISTS "rpos_vat_exempt_items" (
    "item_id" INTEGER NOT NULL PRIMARY KEY,
    "state" TEXT NOT NULL DEFAULT '',
    "entry" TEXT NOT NULL DEFAULT '',
    "source" TEXT NOT NULL DEFAULT '',
    "price_choice" TEXT NOT NULL DEFAULT '',
    "price_before" INTEGER NOT NULL DEFAULT 0,
    "price_after" INTEGER NOT NULL DEFAULT 0,
    "tax_before" TEXT NOT NULL DEFAULT '',
    "person_id" INTEGER NOT NULL DEFAULT 0,
    "changed_at" TEXT NOT NULL DEFAULT ''
) STRICT;
