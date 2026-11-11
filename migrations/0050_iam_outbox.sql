-- radiance-pos migration 0050: Radiance ID's outbox, phase 1, Shadow (radiance-pos #321; radianceph docs/IAM.md §4.5
-- and §API 5; owner, IAM dialogs 2026-11-10: "yung radiance id na nga yung papalit sa local account nila eh", "same
-- username and pass pa rin sila"). Radiance ID keeps a copy of the shop's people and the shop still decides every
-- sign-in. Additive: one new table, empty until the shop's switch is on (its .env RADIANCE_ID=shadow, a host setting
-- after the owner's dialog); nobody's sign-in changes. Never synced to devices (core/Sync/Tables SKIP) and emptied in a
-- device's copy (COPY_EMPTY): it stays on the shop's server.
--   rpos_iam_outbox  one account change of the shop's people, written in the same transaction as the change
--                    (core/RadianceIdOutbox): its number (seq: AUTOINCREMENT, so never given twice, even after the
--                    sent rows are deleted), when (Unix seconds), its type (made, renamed, password_set, updated,
--                    deleted), whose (employees.person_id), and what it carries besides those (JSON; a password hash
--                    only sealed to Radiance ID's intake key, never in clear). tools/iam-send.php sends them oldest
--                    first and deletes what Radiance ID acknowledged; tools/iam-export.php's copy carries the last seq
CREATE TABLE IF NOT EXISTS "rpos_iam_outbox" (
    "seq" INTEGER PRIMARY KEY AUTOINCREMENT,
    "at" INTEGER NOT NULL,
    "type" TEXT NOT NULL CHECK ("type" IN ('made', 'renamed', 'password_set', 'updated', 'deleted')),
    "person_id" INTEGER NOT NULL CHECK ("person_id" >= 1),
    "change_json" TEXT NOT NULL CHECK (json_valid("change_json"))
) STRICT;
