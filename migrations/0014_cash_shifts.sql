-- radiance-pos migration 0014: the cash count's shifts (owner, 2026-10-25: "gawing madali at straight forward ang pag
-- gamit ng cash count ... isang button para sa pag verify ng opening cash - shift 1 ... closing cash - shift 1. ganun
-- den para sa shift 2."; #110). Additive: one new table, IF NOT EXISTS; OSPOS never reads it, and cash_up keeps its own
-- columns (what the BIR X / Z readings read). One row per cash count opened as a shift (Cash count > "I-verify ang
-- opening cash", or the register's card); a cash count without a row is one from before (OSPOS's New Cashup), and
-- keeps OSPOS's arithmetic exactly. A shift's number is its place among the day's cash counts (the first opened is
-- Shift 1), so it is not stored. No foreign key: a cash count is never removed (deleting one only marks it deleted).
--   cashup_id  the cash count (cash_up.cashup_id)
--   opened_at  when its opening cash was verified ('Y-m-d H:i:s', the shop's time)
--   closed_at  when its closing cash was verified, '' while the shift is open (a drawer counted at 0.00 with no card,
--              due or check payments is closed too, which OSPOS's all-zero "open" rule could not tell)
--   closed_by  who verified the closing cash (0 while open)
-- A shift's drawer is worked out from its own opening to its own closing (the exact times), so Shift 2 never counts
-- Shift 1's sales; a cash count without a row keeps whole days unless the shop uses date and time (Settings).
CREATE TABLE IF NOT EXISTS "rpos_cash_shifts" (
    "cashup_id" INTEGER NOT NULL PRIMARY KEY,
    "opened_at" TEXT NOT NULL DEFAULT '',
    "closed_at" TEXT NOT NULL DEFAULT '',
    "closed_by" INTEGER NOT NULL DEFAULT 0
) STRICT;
