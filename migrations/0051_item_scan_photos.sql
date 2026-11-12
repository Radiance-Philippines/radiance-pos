-- radiance-pos migration 0051: an item's photos for the scan by photo (#337, step A #338; owner, 2026-11-12: "simple lang
-- naman image processing taga identify lang talagga ng item para pag ka scan ng item add to cart agad for recieving /
-- sales", "local first ha"; dialogs: "Photo section muna sa item form", "Wag muna isama ang loose tablets"). Additive: one
-- new table, IF NOT EXISTS. Apart from items.pic_filename (the tile picture keeps its own limits and its one file): an
-- item has a few of these, taken from each side the scan may see, and the scan (step C) matches a camera frame against
-- them on the device. The server's alone for now (core/Sync/Tables SKIP and COPY_EMPTY): a device takes the shop's
-- photos' vectors from items/scan_gallery (step C / radiance-pos-apps#24), not through the sync log.
--   photo_id    the photo
--   item_id     items.item_id
--   kind        which side: box_front, box_back, banig_front, banig_back (a blister strip), open (an opened box or pack),
--               other (anything else: a bottle, a baby item, a sachet)
--   source      'form' taken in the item form; 'counter' kept at the register or a receiving when the person picked the
--               item the scan offered (step C)
--   file        the JPEG under the shop's folder (uploads/item_scan/<file>), written again by Item_scan_photos (upright, no
--               metadata, at most 640 px on its long side)
--   width / height  its size in px
--   vector      the photo's embedding (step C: made in the browser with `model`); NULL until then
--   model       the model and its version the vector was made with ('' with no vector)
--   created_by / created_at  who took it and when (the shop's time, 'Y-m-d H:i:s'); deleted 1 = removed (the row and
--               its file are kept, as the shop's other rows are)
CREATE TABLE IF NOT EXISTS "rpos_item_scan_photos" (
    "photo_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "item_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('box_front', 'box_back', 'banig_front', 'banig_back', 'open', 'other')),
    "source" TEXT NOT NULL DEFAULT 'form' CHECK ("source" IN ('form', 'counter')),
    "file" TEXT NOT NULL,
    "width" INTEGER NOT NULL DEFAULT 0,
    "height" INTEGER NOT NULL DEFAULT 0,
    "vector" BLOB,
    "model" TEXT NOT NULL DEFAULT '',
    "created_by" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL DEFAULT '',
    "deleted" INTEGER NOT NULL DEFAULT 0 CHECK ("deleted" IN (0, 1))
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_item_scan_photos__item" ON "rpos_item_scan_photos" ("item_id", "deleted");
