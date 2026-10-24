-- radiance-pos migration 0004: pictures, files and mentions in staff chat (owner, 2026-10-24: "allow images / files.
-- except zip. only known safe files for pos operations", "mention of items / sales /receivcing."; #49, #52). Additive:
-- two new tables, IF NOT EXISTS; OSPOS never reads them.
-- The files themselves are in the shop's chat_files folder (tenants/<shop>/chat_files, outside the website), served
-- only to the people of their conversation (modules/chat: chat/file/<id>). A message's files go with it (ON DELETE
-- CASCADE) when the retention removes it (tools/live-prune.php, #50).
CREATE TABLE IF NOT EXISTS "rpos_chat_files" (
    "file_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "message_id" INTEGER NOT NULL REFERENCES "rpos_chat_messages" ("message_id") ON DELETE CASCADE,
    "thread_id" INTEGER NOT NULL,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('image', 'document')),
    "name" TEXT NOT NULL,             -- the file's own name as sent (shown, and given back on download)
    "path" TEXT NOT NULL,             -- inside the shop's chat_files folder
    "thumb" TEXT,                     -- a picture's small copy
    "mime" TEXT NOT NULL,
    "size" INTEGER NOT NULL,          -- bytes, as kept
    "width" INTEGER,
    "height" INTEGER,
    "created_at" TEXT NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_chat_files__message" ON "rpos_chat_files" ("message_id");

-- an item, a sale or a receiving mentioned in a message (modules/chat/lib/Chat_mentions): its id, and its label as it
-- was when sent (the card under the message; the link opens the record for the people who may open it)
CREATE TABLE IF NOT EXISTS "rpos_chat_mentions" (
    "mention_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "message_id" INTEGER NOT NULL REFERENCES "rpos_chat_messages" ("message_id") ON DELETE CASCADE,
    "kind" TEXT NOT NULL CHECK ("kind" IN ('item', 'sale', 'receiving')),
    "ref_id" INTEGER NOT NULL,
    "label" TEXT NOT NULL,
    "sub" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_chat_mentions__message" ON "rpos_chat_mentions" ("message_id");
