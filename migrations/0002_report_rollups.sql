-- radiance-pos migration 0002: report roll-ups for rpos-report (owner, 2026-10-22: "daily + monthly roll up", #18).
-- Additive and safe on a shop file that already has data: new tables and triggers only, every statement
-- IF NOT EXISTS, nothing in 0001's tables changes. The roll-ups start empty; `rpos-report rollup --db <file>`
-- builds them (closed days, then their months). A report uses a roll-up only where it is built and clean, and reads
-- everything else live, so applying this migration never changes a figure.
--
-- What is stored: the SAME per-line values the live report adds up, as scaled integers (money x 10^scale; the
-- scale of each column is in its comment), so every sum stays exact; rounding, averages and percentages happen
-- only after the adding, at report time. Labels (names, categories) are looked up live; rows are keyed by ids.
-- period: 'YYYY-MM-DD' (a day) or 'YYYY-MM' (a month, the sum of its days).

-- built with: engine version, currency decimals (sale prices and tax roundings depend on them)
CREATE TABLE IF NOT EXISTS "rollup_meta" (
    "key" TEXT NOT NULL PRIMARY KEY,
    "value" TEXT NOT NULL
) STRICT;

-- days changed since their roll-up was built (the triggers below); n counts the changes, so a build that read a day
-- while a sale was being saved keeps the mark
CREATE TABLE IF NOT EXISTS "rollup_dirty" (
    "day" TEXT NOT NULL PRIMARY KEY,
    "n" INTEGER NOT NULL DEFAULT 1
) STRICT, WITHOUT ROWID;

-- the days and months built (a day without sales is built too); seq orders the builds (a month is current when it
-- was built after every one of its days)
CREATE TABLE IF NOT EXISTS "rollup_days" (
    "day" TEXT NOT NULL PRIMARY KEY,
    "seq" INTEGER NOT NULL,
    "built_at" TEXT NOT NULL
) STRICT, WITHOUT ROWID;
CREATE TABLE IF NOT EXISTS "rollup_months" (
    "month" TEXT NOT NULL PRIMARY KEY,
    "seq" INTEGER NOT NULL,
    "built_at" TEXT NOT NULL
) STRICT, WITHOUT ROWID;

-- sale lines, by location, sale status and type, item, customer and employee (Summary_report's figures)
CREATE TABLE IF NOT EXISTS "rollup_lines" (
    "period" TEXT NOT NULL,
    "location" INTEGER NOT NULL,
    "status" INTEGER NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "item_id" INTEGER NOT NULL,
    "customer_id" INTEGER,
    "employee_id" INTEGER NOT NULL,
    "n" INTEGER NOT NULL,              -- lines
    "sp" INTEGER NOT NULL,             -- sale price, scale 5
    "tax" INTEGER NOT NULL,            -- SUM(ROUND(item_tax_amount)), scale = currency decimals
    "tax_n" INTEGER NOT NULL,          -- 1 if a line has a tax row (else the SUM is NULL)
    "adj" INTEGER NOT NULL,            -- the sale's cash adjustment, once per line, scale 2
    "adj_n" INTEGER NOT NULL,          -- 1 if a line's sale has a payment row (else NULL)
    "cost" INTEGER NOT NULL,           -- cost x quantity, scale 5
    "qty" INTEGER NOT NULL,            -- scale 3
    "first_sale" INTEGER NOT NULL,     -- the first line in the reports' reading order (sale, item, line)
    "first_item" INTEGER NOT NULL,
    "first_line" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_lines__period" ON "rollup_lines" ("period");

-- the same lines added up per location, sale status and type only (a few rows a day): what sales by day and the
-- summary row of the discounts, taxes and payments reports add
CREATE TABLE IF NOT EXISTS "rollup_totals" (
    "period" TEXT NOT NULL,
    "location" INTEGER NOT NULL,
    "status" INTEGER NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "n" INTEGER NOT NULL,              -- lines
    "sp" INTEGER NOT NULL,             -- scale 5
    "tax" INTEGER NOT NULL,            -- scale = currency decimals
    "tax_n" INTEGER NOT NULL,          -- 1 if a line has a tax row (else the SUM is NULL)
    "adj" INTEGER NOT NULL,            -- scale 2
    "adj_n" INTEGER NOT NULL,          -- 1 if a line's sale has a payment row (else NULL)
    "cost" INTEGER NOT NULL,           -- scale 5
    "qty" INTEGER NOT NULL,            -- scale 3
    "first_sale" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_totals__period" ON "rollup_totals" ("period");

-- sales counted once (COUNT(DISTINCT sale_id)): per location of their lines, and once more with location NULL
CREATE TABLE IF NOT EXISTS "rollup_sales" (
    "period" TEXT NOT NULL,
    "location" INTEGER,
    "status" INTEGER NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "customer_id" INTEGER,
    "employee_id" INTEGER NOT NULL,
    "n_sales" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_sales__period" ON "rollup_sales" ("period");

-- discounted lines (Summary_discounts)
CREATE TABLE IF NOT EXISTS "rollup_discounts" (
    "period" TEXT NOT NULL,
    "location" INTEGER NOT NULL,
    "status" INTEGER NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "discount_type" INTEGER NOT NULL,
    "discount" INTEGER NOT NULL,       -- scale 2
    "n" INTEGER NOT NULL,
    "sum_discount" INTEGER NOT NULL,   -- scale 2
    "sum_price" INTEGER NOT NULL       -- unit prices, scale 2
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_discounts__period" ON "rollup_discounts" ("period");

-- Summary_taxes (completed sales): per percent text, the sales and the first line's tax name ...
CREATE TABLE IF NOT EXISTS "rollup_tax_groups" (
    "period" TEXT NOT NULL,
    "ptext" TEXT NOT NULL,             -- "12.00%" (ROUND(percent, currency decimals))
    "n_sales" INTEGER NOT NULL,
    "first_sale" INTEGER NOT NULL,
    "first_item" INTEGER NOT NULL,
    "first_line" INTEGER NOT NULL,
    "first_name" TEXT
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_tax_groups__period" ON "rollup_tax_groups" ("period");
-- ... and per exact percent the two line bases its subtotal and total multiply (a: the CASE of the price without
-- tax, b: the CASE the tax factor applies to), scale 5, and the line taxes, scale 4
CREATE TABLE IF NOT EXISTS "rollup_tax_rates" (
    "period" TEXT NOT NULL,
    "ptext" TEXT NOT NULL,
    "percent" INTEGER,                 -- scale 4; NULL: lines without a tax row
    "n" INTEGER NOT NULL,
    "sum_a" INTEGER NOT NULL,
    "sum_b" INTEGER NOT NULL,
    "sum_tax" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_tax_rates__period" ON "rollup_tax_rates" ("period");

-- Summary_sales_taxes (completed sales): per jurisdiction and tax category, scale 4; the first row's rate
CREATE TABLE IF NOT EXISTS "rollup_sales_taxes" (
    "period" TEXT NOT NULL,
    "jurisdiction_id" INTEGER,
    "category_id" INTEGER,
    "sum_amount" INTEGER NOT NULL,
    "first_id" INTEGER NOT NULL,
    "first_rate" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_sales_taxes__period" ON "rollup_sales_taxes" ("period");

-- Summary_payments (completed sales): per sale type ...
CREATE TABLE IF NOT EXISTS "rollup_pay_sales" (
    "period" TEXT NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "n_sales" INTEGER NOT NULL,
    "sum_amount" INTEGER NOT NULL,     -- trans_amount (sale prices + added taxes), scale 5
    "n_amount" INTEGER NOT NULL,       -- sales with lines
    "sum_paid" INTEGER NOT NULL,       -- payments without cash adjustments, scale 2
    "sum_refund" INTEGER NOT NULL,     -- scale 2
    "n_refund" INTEGER NOT NULL,       -- sales with a payment row
    "sum_due" INTEGER NOT NULL         -- scale 5
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_pay_sales__period" ON "rollup_pay_sales" ("period");
-- ... and per sale type and payment type (NULL: sales without a payment)
CREATE TABLE IF NOT EXISTS "rollup_payments" (
    "period" TEXT NOT NULL,
    "sale_type" INTEGER NOT NULL,
    "payment_type" TEXT,
    "n" INTEGER NOT NULL,
    "sum_net" INTEGER NOT NULL,        -- payment - change, scale 2
    "sum_amount" INTEGER NOT NULL,
    "sum_refund" INTEGER NOT NULL,
    "first_sale" INTEGER NOT NULL,
    "first_payment" INTEGER NOT NULL
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_payments__period" ON "rollup_payments" ("period");

-- My Dashboard (completed sales, any type): per location
CREATE TABLE IF NOT EXISTS "rollup_dashboard" (
    "period" TEXT NOT NULL,
    "location" INTEGER NOT NULL,
    "n" INTEGER NOT NULL,
    "sum_base" INTEGER NOT NULL,       -- cost x quantity, scale 5
    "sum_sale" INTEGER NOT NULL        -- quantity x price less discount %, scale 9
) STRICT;
CREATE INDEX IF NOT EXISTS "rollup_dashboard__period" ON "rollup_dashboard" ("period");

-- Dirty days: every write to a sale, its lines, taxes or payments marks the sale's day (the old and the new day when
-- a sale moves). A cashier's sale pays one small INSERT; the roll-up of that day is rebuilt by the next build.
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_insert" AFTER INSERT ON "sales" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") VALUES (substr(NEW."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_update" AFTER UPDATE ON "sales" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") VALUES (substr(OLD."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rollup_dirty" ("day", "n") VALUES (substr(NEW."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_delete" AFTER DELETE ON "sales" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") VALUES (substr(OLD."sale_time", 1, 10), 1) ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_insert" AFTER INSERT ON "sales_items" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_update" AFTER UPDATE ON "sales_items" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_delete" AFTER DELETE ON "sales_items" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_taxes_insert" AFTER INSERT ON "sales_items_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_taxes_update" AFTER UPDATE ON "sales_items_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_items_taxes_delete" AFTER DELETE ON "sales_items_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_payments_insert" AFTER INSERT ON "sales_payments" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_payments_update" AFTER UPDATE ON "sales_payments" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_payments_delete" AFTER DELETE ON "sales_payments" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
-- sales_taxes feed Summary_sales_taxes and the added taxes of Summary_payments
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_taxes_insert" AFTER INSERT ON "sales_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_taxes_update" AFTER UPDATE ON "sales_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = NEW."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;
CREATE TRIGGER IF NOT EXISTS "rollup_dirty__sales_taxes_delete" AFTER DELETE ON "sales_taxes" BEGIN
    INSERT INTO "rollup_dirty" ("day", "n") SELECT substr("sale_time", 1, 10), 1 FROM "sales" WHERE "sale_id" = OLD."sale_id" ON CONFLICT ("day") DO UPDATE SET "n" = "n" + 1;
END;

INSERT OR IGNORE INTO "rpos_migrations" ("version", "name", "applied_at") VALUES (2, '0002_report_rollups', strftime('%Y-%m-%d %H:%M:%S', 'now'));
