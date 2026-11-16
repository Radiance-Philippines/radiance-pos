-- radiance-pos migration 0071: the shop's list of banned people, IAM Ban (radiance-pos #368; radianceph docs/IAM.md §API (Ban) 7;
-- radianceph PR #150; owner, 2026-11-16: "Bagong Ban, permanente", "Isang account lang", "Ipakita sa Employees"). Additive and EMPTY
-- until Radiance ID names a banned person (a changes answer's `banned` list, a signed `banned` check answer, or a cache entry).
-- Never synced to devices (core/Sync/Tables SKIP and COPY_EMPTY): the devices learn only through sync/pull's `banned` list.
--   rpos_iam_banned          person ids ONLY: never a name, an email or a reason. `since` is when this shop learned of it, `how` from where:
--                            the changes answer's list, a signed check answer, or the cache.
--   rpos_iam_cache.banned    the cache row's ban, bound in the box from version 2 on (`c2.`, core/RadianceIdCache); a version-1 row
--                            (`c1.`) opens only while this is 0.
CREATE TABLE IF NOT EXISTS "rpos_iam_banned" (
    "person_id" INTEGER PRIMARY KEY,
    "since" INTEGER NOT NULL,
    "how" TEXT NOT NULL CHECK ("how" IN ('list', 'check', 'cache'))
) STRICT;
ALTER TABLE "rpos_iam_cache" ADD COLUMN "banned" INTEGER NOT NULL DEFAULT 0 CHECK ("banned" IN (0, 1));
