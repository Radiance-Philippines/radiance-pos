-- radiance-pos migration 0003: live notices and staff chat over server-sent events (owner, 2026-10-23: "plan SSE for
-- internal messaging", scope "Notice Board live + staff chat"; #27, #28). Additive and safe on a shop file that already
-- has data: new tables only, every statement IF NOT EXISTS, nothing in the OSPOS tables changes. OSPOS never reads
-- these tables, and tools/export-mysql.php leaves them out.

-- what the live stream sends (core/Events.php): one row per person it is for, so the stream only ever reads the
-- signed-in person's own rows. event_id only grows (AUTOINCREMENT: never reused after the nightly prune of rows older
-- than 7 days), so a browser that reconnects with Last-Event-ID gets exactly what it missed.
CREATE TABLE IF NOT EXISTS "rpos_events" (
    "event_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "type" TEXT NOT NULL,
    "payload" TEXT NOT NULL,          -- JSON
    "created_at" TEXT NOT NULL        -- the shop's own time, Y-m-d H:i:s
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_events__person" ON "rpos_events" ("person_id", "event_id");
CREATE INDEX IF NOT EXISTS "rpos_events__created" ON "rpos_events" ("created_at");

-- the newest notice each person has seen on the Notice board: the top bar's Notice badge counts the ones after it
CREATE TABLE IF NOT EXISTS "rpos_notice_seen" (
    "person_id" INTEGER NOT NULL PRIMARY KEY,
    "notice_id" INTEGER NOT NULL
) STRICT, WITHOUT ROWID;

-- staff chat (modules/chat): a conversation is between two people (direct: person_low < person_high) or a branch's
-- channel (location: everyone holding a sales or items permission on that stock location)
CREATE TABLE IF NOT EXISTS "rpos_chat_threads" (
    "thread_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('direct', 'location')),
    "location_id" INTEGER,
    "person_low" INTEGER,
    "person_high" INTEGER,
    "last_message_id" INTEGER NOT NULL DEFAULT 0,
    "last_message_at" TEXT,
    "created_at" TEXT NOT NULL,
    CHECK (("kind" = 'direct' AND "person_low" < "person_high" AND "location_id" IS NULL)
        OR ("kind" = 'location' AND "location_id" IS NOT NULL AND "person_low" IS NULL AND "person_high" IS NULL))
) STRICT;
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_chat_threads__direct" ON "rpos_chat_threads" ("person_low", "person_high") WHERE "kind" = 'direct';
CREATE UNIQUE INDEX IF NOT EXISTS "rpos_chat_threads__location" ON "rpos_chat_threads" ("location_id") WHERE "kind" = 'location';

CREATE TABLE IF NOT EXISTS "rpos_chat_messages" (
    "message_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "thread_id" INTEGER NOT NULL REFERENCES "rpos_chat_threads" ("thread_id"),
    "person_id" INTEGER NOT NULL,
    "body" TEXT NOT NULL,
    "created_at" TEXT NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_chat_messages__thread" ON "rpos_chat_messages" ("thread_id", "message_id");

-- the last message each person has read in a conversation (the unread counts)
CREATE TABLE IF NOT EXISTS "rpos_chat_reads" (
    "thread_id" INTEGER NOT NULL,
    "person_id" INTEGER NOT NULL,
    "message_id" INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY ("thread_id", "person_id")
) STRICT, WITHOUT ROWID;
