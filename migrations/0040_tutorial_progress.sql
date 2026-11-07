-- radiance-pos migration 0040: where a person stopped in a tutorial (#224; owner, 2026-11-07: "yung tutorial walang
-- indication kung watched na. or san sya huling natapos", "walang next?"; dialog: kept per person, since a shop's PC is
-- shared). Additive: one new table, IF NOT EXISTS. The player saves the second it reached while it plays, on a pause
-- and when it is closed; the end clears it (the watched mark is rpos_tutorial_watched, migration 0023).
--   rpos_tutorial_progress   person, tutorial, the second reached, when
CREATE TABLE IF NOT EXISTS "rpos_tutorial_progress" (
    "person_id" INTEGER NOT NULL,
    "tutorial" TEXT NOT NULL,
    "seconds" REAL NOT NULL,
    "updated_at" TEXT NOT NULL,
    PRIMARY KEY ("person_id", "tutorial")
) STRICT;
