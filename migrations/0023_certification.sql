-- radiance-pos migration 0023: Certified Radiance Cashier / Inventory / Manager (owner, 2026-10-29: "mas ok per user sa
-- profile meron be a certified radiance cashier / inventory / manager", "para makuha yung badge kelangan matapos nila
-- yung tutorial / training vids. na curated per role", "then may exam"; dialog: watched to the end, 10 questions pass 8,
-- retake after an hour; #162). Additive: three new tables, IF NOT EXISTS; OSPOS never reads them. Nobody needs a badge
-- to work: it only says what a person has learned.
--   rpos_tutorial_watched   a tutorial a person watched to its end (core/Tutorials, the player), once, when first
--   rpos_cert_attempts      an exam: the role, the questions as drawn (JSON: each question's id and its choices'
--                           order), when it started and ended, the score out of the number asked, passed 1 / 0
--   rpos_certificates       a role a person is certified for, when, by which attempt
CREATE TABLE IF NOT EXISTS "rpos_tutorial_watched" (
    "person_id" INTEGER NOT NULL,
    "tutorial" TEXT NOT NULL,
    "watched_at" TEXT NOT NULL,
    PRIMARY KEY ("person_id", "tutorial")
) STRICT;

CREATE TABLE IF NOT EXISTS "rpos_cert_attempts" (
    "attempt_id" INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
    "person_id" INTEGER NOT NULL,
    "role" TEXT NOT NULL,
    "questions" TEXT NOT NULL,
    "started_at" TEXT NOT NULL,
    "finished_at" TEXT,
    "score" INTEGER,
    "passed" INTEGER
) STRICT;
CREATE INDEX IF NOT EXISTS "rpos_cert_attempts__person" ON "rpos_cert_attempts" ("person_id", "role", "started_at");

CREATE TABLE IF NOT EXISTS "rpos_certificates" (
    "person_id" INTEGER NOT NULL,
    "role" TEXT NOT NULL,
    "earned_at" TEXT NOT NULL,
    "attempt_id" INTEGER NOT NULL,
    PRIMARY KEY ("person_id", "role")
) STRICT;
