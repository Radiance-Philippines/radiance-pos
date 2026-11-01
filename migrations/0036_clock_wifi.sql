-- radiance-pos migration 0036: the shop's Wi-Fi as a time in's proof when the phone's location is off (#203; owner,
-- 2026-11-01: "may fallback kaya na pag walang location service ... if same network acceptable sya???"; dialog:
-- "Location O shop Wi-Fi"). Additive: a column with a default, one new table; every punch before this reads 'location'.
--   rpos_punches.proof: how a punch was proven: 'location' (the phone's GPS at the branch's spot) or 'wifi' (the phone
--     on the same network as the branch's time-clock PC); a Wi-Fi punch holds 0 for lat, lng and accuracy, -1 for
--     distance (no location was used)
--   rpos_clock_seen: the networks each branch's time-clock PC asked for its QR from, and when (unix time): an IPv4
--     address as it is, an IPv6 one as its /64 ("2405:8d40:4c81:d5cd::/64"), one row each; a phone on one of them
--     within 5 minutes is on the PC's network
ALTER TABLE "rpos_punches" ADD COLUMN "proof" TEXT NOT NULL DEFAULT 'location' CHECK ("proof" IN ('location', 'wifi'));
CREATE TABLE IF NOT EXISTS "rpos_clock_seen" (
    "location_id" INTEGER NOT NULL,
    "address" TEXT NOT NULL,
    "seen_at" INTEGER NOT NULL,
    PRIMARY KEY ("location_id", "address")
) STRICT;
