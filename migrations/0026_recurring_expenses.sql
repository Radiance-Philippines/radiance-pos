-- radiance-pos migration 0026: recurring expenses as due reminders (#167; owner, 2026-10-29: "can we add recurring
-- expenses???"; dialog: "Due reminders to confirm (Recommended)"). Additive: two new tables, IF NOT EXISTS; OSPOS never
-- reads them. An expense the shop pays again and again (rent, salaries, bills) is set up once; on each of its days it
-- shows as due on the Expenses page (and Home); someone confirms the real amount and only then is it an expense (an
-- ordinary row of expenses), or skips it.
--   rpos_expense_schedules
--     expense_category_id  the category of the expenses it makes
--     description          what it is ("Rent, Lacson branch"); the period is added to each expense's description
--     amount               the amount to suggest, in centavos; 0: typed each time (a bill that changes)
--     payment_type         the payment to suggest (the expense form's options)
--     days                 the days of the month it is due, comma separated: 1..31 and "last" ("15,last"); a day the
--                          month does not have is its last day
--     starts               the first day it can be due (Y-m-d)
--     active               1 while it reminds; 0 once stopped (kept: the expenses it made point to it)
--     created_by, created_at
--   rpos_expense_schedule_done: one row per due day dealt with
--     schedule_id, due_date (Y-m-d), expense_id (the expense made; NULL when skipped), done_by, done_at
CREATE TABLE IF NOT EXISTS "rpos_expense_schedules" (
    "schedule_id" INTEGER PRIMARY KEY AUTOINCREMENT,
    "expense_category_id" INTEGER NOT NULL,
    "description" TEXT NOT NULL DEFAULT '',
    "amount" INTEGER NOT NULL DEFAULT 0,
    "payment_type" TEXT NOT NULL DEFAULT 'Cash',
    "days" TEXT NOT NULL DEFAULT '1',
    "starts" TEXT NOT NULL DEFAULT '',
    "active" INTEGER NOT NULL DEFAULT 1,
    "created_by" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL DEFAULT ''
) STRICT;
CREATE TABLE IF NOT EXISTS "rpos_expense_schedule_done" (
    "schedule_id" INTEGER NOT NULL,
    "due_date" TEXT NOT NULL,
    "expense_id" INTEGER DEFAULT NULL,
    "done_by" INTEGER NOT NULL DEFAULT 0,
    "done_at" TEXT NOT NULL DEFAULT '',
    PRIMARY KEY ("schedule_id", "due_date")
) STRICT;
