-- radiance-pos migration 0005: people mentioned in staff chat (owner, 2026-10-25: "add people mentions"; #69).
-- Additive: one new table, IF NOT EXISTS; OSPOS never reads it.
-- A message's "@Name" of a co-worker of the conversation (modules/chat/lib/Chat_store::send checks that they are one
-- of its people and that the message says "@Name"); they are told (the live event's "mentioned", a toast) and the
-- name shows marked in the message. The name is kept as it was sent. Goes with its message (ON DELETE CASCADE, and
-- the retention deletes it with it, Chat_store::expire).
CREATE TABLE IF NOT EXISTS "rpos_chat_people" (
    "message_id" INTEGER NOT NULL REFERENCES "rpos_chat_messages" ("message_id") ON DELETE CASCADE,
    "person_id" INTEGER NOT NULL,
    "label" TEXT NOT NULL,
    PRIMARY KEY ("message_id", "person_id")
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_chat_people__person" ON "rpos_chat_people" ("person_id", "message_id");
