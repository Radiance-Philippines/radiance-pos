-- radiance-pos migration 0029: the phone alerts waiting to be written out (#175; owner, 2026-10-31: voided sale +
-- short/over cash, the day closed, chat + notices, time-clock cheating tries). Additive: one new table, IF NOT EXISTS;
-- OSPOS never reads it. core/Push, docs/android/DESIGN.md section 5.
--   rpos_push_queue: one alert for one phone, written in the change's own transaction (so it exists exactly when the
--     change does), its title and body already in the person's language; after the request it goes to
--     run/push/out/<slug>/ for admin.radianceph.com to send, and its row goes
--     push_id, phone_id, person_id, kind, title, body, path (on the shop's address), tag, created_at
CREATE TABLE IF NOT EXISTS "rpos_push_queue" (
    "push_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "phone_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "body" TEXT NOT NULL DEFAULT '',
    "path" TEXT NOT NULL DEFAULT '',
    "tag" TEXT NOT NULL DEFAULT '',
    "created_at" TEXT NOT NULL
) STRICT;
