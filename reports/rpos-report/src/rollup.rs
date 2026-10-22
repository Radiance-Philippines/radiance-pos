//! Daily and monthly roll-ups (migrations/0002_report_rollups.sql; owner, 2026-10-22: "daily + monthly roll up").
//!
//! A summary report over a long range reads closed months and closed days from the roll-up tables and only the rest
//! (today, a day changed since it was built, a day not built yet) live. Roll-up rows hold the same facts the live
//! report adds up (src/facts.rs), so the answer is the same byte for byte; `--no-rollup` reads everything live.
//!
//! The builder (`rpos-report rollup --db <file>`) builds every closed day that is dirty or not built yet, one day
//! per write transaction (BEGIN IMMEDIATE) with a short pause between days (DECISIONS.md: bulk writes never hold a
//! cashier), then every closed month whose days are all built and clean, from those days.

use crate::db::{add_days, Config, Range};
use crate::dec::Dec;
use crate::facts::{
    DashFact, DiscountFact, Facts, Kinds, LineFact, PaySaleFact, PaymentFact, SaleFact, SalesTaxFact, TaxGroupFact,
    TaxRateFact,
};
use crate::sales;
use crate::FxMap as HashMap;
use rusqlite::{params, Connection, OpenFlags};
use std::collections::BTreeSet;
use std::sync::Arc;
use std::time::Duration;

/// The layout of the roll-up rows this engine writes and reads
pub const LAYOUT: &str = "1";

fn e(err: rusqlite::Error) -> String {
    err.to_string()
}

/// Are the roll-ups there and built the way this report would add (same layout, same currency decimals)?
pub fn usable(conn: &Connection, cfg: &Config) -> Result<bool, String> {
    let has: i64 = conn
        .query_row("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rollup_meta'", [], |r| r.get(0))
        .map_err(e)?;
    if has == 0 {
        return Ok(false);
    }
    let meta = read_meta(conn)?;
    Ok(meta.get("layout").map(|v| v == LAYOUT).unwrap_or(false)
        && meta.get("currency_decimals").map(|v| *v == cfg.currency_decimals.to_string()).unwrap_or(false))
}

fn read_meta(conn: &Connection) -> Result<HashMap<String, String>, String> {
    let mut m = HashMap::default();
    let mut st = conn.prepare("SELECT key, value FROM rollup_meta").map_err(e)?;
    let mut rows = st.query([]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        m.insert(r.get(0).map_err(e)?, r.get(1).map_err(e)?);
    }
    Ok(m)
}

/// Which parts of a date range come from roll-ups and which are read live
#[derive(Debug, Default)]
pub struct Plan {
    /// roll-up periods: whole closed months ('YYYY-MM') and days ('YYYY-MM-DD')
    pub periods: Vec<String>,
    /// day ranges read live: [lo, hi) as YYYY-MM-DD
    pub live: Vec<(String, String)>,
}

/// The plan for the days start..=end (YYYY-MM-DD): a month when every day of it is in the range, built after its
/// days, and none of its days is dirty; else each built, clean day; everything else live. `months` false: days
/// only (a report that groups by day).
pub fn plan(conn: &Connection, start: &str, end: &str, months: bool) -> Result<Plan, String> {
    let mut built: HashMap<String, i64> = HashMap::default();
    {
        let mut st = conn.prepare("SELECT day, seq FROM rollup_days WHERE day >= ?1 AND day <= ?2").map_err(e)?;
        let mut rows = st.query([start, end]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            built.insert(r.get(0).map_err(e)?, r.get(1).map_err(e)?);
        }
    }
    let mut dirty: BTreeSet<String> = BTreeSet::new();
    {
        let mut st = conn.prepare("SELECT day FROM rollup_dirty WHERE day >= ?1 AND day <= ?2").map_err(e)?;
        let mut rows = st.query([start, end]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            dirty.insert(r.get(0).map_err(e)?);
        }
    }
    let mut month_seq: HashMap<String, i64> = HashMap::default();
    if months {
        let mut st = conn.prepare("SELECT month, seq FROM rollup_months WHERE month >= ?1 AND month <= ?2").map_err(e)?;
        let mut rows = st.query([&start[..7], &end[..7]]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            month_seq.insert(r.get(0).map_err(e)?, r.get(1).map_err(e)?);
        }
    }
    let mut plan = Plan::default();
    let mut live_start: Option<String> = None;
    let mut d = start.to_string();
    while d.as_str() <= end {
        let month = &d[..7];
        // a whole month in the range, built after each of its days, none dirty
        if months && d.ends_with("-01") {
            if let Some(&mseq) = month_seq.get(month) {
                let last = month_last_day(&d);
                if last.as_str() <= end {
                    let mut ok = true;
                    let mut x = d.clone();
                    while x <= last {
                        match built.get(&x) {
                            Some(&s) if s <= mseq && !dirty.contains(&x) => {}
                            _ => {
                                ok = false;
                                break;
                            }
                        }
                        x = add_days(&x, 1);
                    }
                    if ok {
                        if let Some(ls) = live_start.take() {
                            plan.live.push((ls, d.clone()));
                        }
                        plan.periods.push(month.to_string());
                        d = add_days(&last, 1);
                        continue;
                    }
                }
            }
        }
        if built.contains_key(&d) && !dirty.contains(&d) {
            if let Some(ls) = live_start.take() {
                plan.live.push((ls, d.clone()));
            }
            plan.periods.push(d.clone());
        } else if live_start.is_none() {
            live_start = Some(d.clone());
        }
        d = add_days(&d, 1);
    }
    if let Some(ls) = live_start {
        plan.live.push((ls, add_days(end, 1)));
    }
    Ok(plan)
}

fn month_last_day(first: &str) -> String {
    let y: i64 = first[0..4].parse().unwrap_or(0);
    let m: i64 = first[5..7].parse().unwrap_or(1);
    let (ny, nm) = if m == 12 { (y + 1, 1) } else { (y, m + 1) };
    add_days(&format!("{:04}-{:02}-01", ny, nm), -1)
}

fn d(v: i64, s: u32) -> Dec {
    Dec::from_scaled(v, s)
}

/// An exact decimal as a scaled integer for a roll-up column (refuses to round: the sums must stay exact)
fn int(v: Dec, s: u32) -> Result<i64, String> {
    let w = v.at_scale(s);
    if w.cmp_num(&v) != std::cmp::Ordering::Equal {
        return Err(format!("roll-up: {} does not fit scale {}", v.text(), s));
    }
    i64::try_from(w.v).map_err(|_| format!("roll-up: {} does not fit 64 bits", v.text()))
}

/// The roll-up facts of some periods (only the kinds asked for)
pub fn read(conn: &Connection, periods: &[String], kinds: Kinds, decimals: u32) -> Result<Facts, String> {
    let mut f = Facts::default();
    if periods.is_empty() {
        return Ok(f);
    }
    // the periods as a temporary list in the query (a few hundred at most)
    let list: Vec<String> = periods.iter().map(|p| format!("'{}'", p.replace('\'', ""))).collect();
    let inlist = list.join(",");
    let mut day_cache: HashMap<String, Arc<str>> = HashMap::default();
    let mut day = |p: String| -> Arc<str> { day_cache.entry(p.clone()).or_insert_with(|| Arc::from(p.as_str())).clone() };
    let each = |sql: &str, f: &mut dyn FnMut(&rusqlite::Row) -> rusqlite::Result<()>| -> Result<(), String> {
        let mut st = conn.prepare(sql).map_err(e)?;
        let mut rows = st.query([]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            f(r).map_err(e)?;
        }
        Ok(())
    };
    if kinds.lines {
        each(
            &format!(
                "SELECT period, location, status, sale_type, item_id, customer_id, employee_id, n, sp, tax, tax_n, adj, adj_n,
                        cost, qty, first_sale, first_item, first_line FROM rollup_lines WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.lines.push(LineFact {
                    day: day(r.get(0)?),
                    location: r.get(1)?,
                    status: r.get(2)?,
                    sale_type: r.get(3)?,
                    item_id: r.get(4)?,
                    customer_id: r.get(5)?,
                    employee_id: r.get(6)?,
                    n: r.get(7)?,
                    sp: d(r.get(8)?, 5),
                    tax: if r.get::<_, i64>(10)? > 0 { Some(d(r.get(9)?, decimals)) } else { None },
                    adj: if r.get::<_, i64>(12)? > 0 { Some(d(r.get(11)?, 2)) } else { None },
                    cost: d(r.get(13)?, 5),
                    qty: d(r.get(14)?, 3),
                    first: (r.get(15)?, r.get(16)?, r.get(17)?),
                });
                Ok(())
            },
        )?;
    }
    if kinds.sales {
        each(
            &format!(
                "SELECT period, location, status, sale_type, customer_id, employee_id, n_sales FROM rollup_sales WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.sales.push(SaleFact {
                    day: day(r.get(0)?),
                    location: r.get(1)?,
                    status: r.get(2)?,
                    sale_type: r.get(3)?,
                    customer_id: r.get(4)?,
                    employee_id: r.get(5)?,
                    n: r.get(6)?,
                });
                Ok(())
            },
        )?;
    }
    if kinds.discounts {
        each(
            &format!(
                "SELECT location, status, sale_type, discount_type, discount, n, sum_discount, sum_price FROM rollup_discounts
                 WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.discounts.push(DiscountFact {
                    location: r.get(0)?,
                    status: r.get(1)?,
                    sale_type: r.get(2)?,
                    discount_type: r.get(3)?,
                    discount: d(r.get(4)?, 2),
                    n: r.get(5)?,
                    sum_discount: d(r.get(6)?, 2),
                    sum_price: d(r.get(7)?, 2),
                });
                Ok(())
            },
        )?;
    }
    if kinds.taxes {
        each(
            &format!(
                "SELECT ptext, n_sales, first_sale, first_item, first_line, first_name FROM rollup_tax_groups WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.tax_groups.push(TaxGroupFact {
                    ptext: r.get(0)?,
                    n_sales: r.get(1)?,
                    first: (r.get(2)?, r.get(3)?, r.get(4)?),
                    name: r.get(5)?,
                });
                Ok(())
            },
        )?;
        each(
            &format!("SELECT ptext, percent, n, sum_a, sum_b, sum_tax FROM rollup_tax_rates WHERE period IN ({inlist})"),
            &mut |r| {
                let p: Option<i64> = r.get(1)?;
                f.tax_rates.push(TaxRateFact {
                    ptext: r.get(0)?,
                    percent: p.map(|p| d(p, 4)),
                    n: r.get(2)?,
                    a: d(r.get(3)?, 5),
                    b: d(r.get(4)?, 5),
                    tax: d(r.get(5)?, 4),
                });
                Ok(())
            },
        )?;
    }
    if kinds.sales_taxes {
        each(
            &format!(
                "SELECT jurisdiction_id, category_id, sum_amount, first_id, first_rate FROM rollup_sales_taxes WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.sales_taxes.push(SalesTaxFact {
                    jurisdiction_id: r.get(0)?,
                    category_id: r.get(1)?,
                    amount: d(r.get(2)?, 4),
                    first_id: r.get(3)?,
                    first_rate: d(r.get(4)?, 4),
                });
                Ok(())
            },
        )?;
    }
    if kinds.payments {
        each(
            &format!(
                "SELECT sale_type, n_sales, sum_amount, n_amount, sum_paid, sum_refund, n_refund, sum_due FROM rollup_pay_sales
                 WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.pay_sales.push(PaySaleFact {
                    sale_type: r.get(0)?,
                    n_sales: r.get(1)?,
                    amount: d(r.get(2)?, 5),
                    n_amount: r.get(3)?,
                    paid: d(r.get(4)?, 2),
                    refund: d(r.get(5)?, 2),
                    n_refund: r.get(6)?,
                    due: d(r.get(7)?, 5),
                });
                Ok(())
            },
        )?;
        each(
            &format!(
                "SELECT sale_type, payment_type, n, sum_net, sum_amount, sum_refund, first_sale, first_payment FROM rollup_payments
                 WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.payments.push(PaymentFact {
                    sale_type: r.get(0)?,
                    payment_type: r.get(1)?,
                    n: r.get(2)?,
                    net: d(r.get(3)?, 2),
                    amount: d(r.get(4)?, 2),
                    refund: d(r.get(5)?, 2),
                    first: (r.get(6)?, r.get(7)?),
                });
                Ok(())
            },
        )?;
    }
    if kinds.dashboard {
        each(
            &format!("SELECT location, n, sum_base, sum_sale FROM rollup_dashboard WHERE period IN ({inlist})"),
            &mut |r| {
                f.dashboard.push(DashFact { location: r.get(0)?, n: r.get(1)?, base: d(r.get(2)?, 5), sale: d(r.get(3)?, 9) });
                Ok(())
            },
        )?;
    }
    Ok(f)
}

/// The facts of a report's date range: closed months / days from the roll-ups, the rest live (all live when the
/// roll-ups are off or unusable). `extra`: a further condition on the live sales (`s`).
pub fn facts_for(
    src: &sales::Source,
    cfg: &Config,
    range: &Range,
    extra: &str,
    kinds: Kinds,
    by_day: bool,
    use_rollup: bool,
) -> Result<Facts, String> {
    let d = cfg.currency_decimals;
    if !use_rollup || cfg.date_and_time || !usable(src.conn, cfg)? {
        let loaded = sales::load(src, range, extra, kinds.need())?;
        crate::prof("live read");
        return Ok(Facts::from_loaded(&loaded, d, kinds));
    }
    let plan = plan(src.conn, &range.start, &range.end, !by_day)?;
    let mut facts = Facts::default();
    for (lo, hi) in &plan.live {
        let r = Range { lo: lo.clone(), hi: hi.clone(), hi_exclusive: true, start: lo.clone(), end: add_days(hi, -1) };
        let loaded = sales::load(src, &r, extra, kinds.need())?;
        facts.extend(Facts::from_loaded(&loaded, d, kinds));
    }
    crate::prof("live part read");
    facts.extend(read(src.conn, &plan.periods, kinds, d)?);
    crate::prof("roll-ups read");
    Ok(facts)
}

/// Options of the builder
pub struct BuildOptions {
    /// the shop's today (YYYY-MM-DD): days before it are closed
    pub today: String,
    /// pause between two days' transactions
    pub pause: Duration,
    /// rebuild every day (else: dirty days and days never built)
    pub rebuild: bool,
    pub threads: usize,
}

#[derive(Debug, Default)]
pub struct BuildStats {
    pub days: usize,
    pub months: usize,
    pub kept_dirty: usize,
}

/// Opens the shop's file for writing with the owner's settings (DECISIONS.md: SQLite)
pub fn open_rw(path: &str) -> Result<Connection, String> {
    let conn = Connection::open_with_flags(path, OpenFlags::SQLITE_OPEN_READ_WRITE | OpenFlags::SQLITE_OPEN_NO_MUTEX)
        .map_err(|err| format!("cannot open {} for writing: {}", path, err))?;
    conn.busy_timeout(Duration::from_millis(5000)).map_err(e)?;
    conn.execute_batch(
        "PRAGMA journal_mode = WAL; PRAGMA synchronous = FULL; PRAGMA foreign_keys = ON; PRAGMA wal_autocheckpoint = 1000;",
    )
    .map_err(e)?;
    Ok(conn)
}

fn write_facts(tx: &Connection, period: &str, f: &Facts, decimals: u32) -> Result<(), String> {
    for t in [
        "rollup_lines",
        "rollup_sales",
        "rollup_discounts",
        "rollup_tax_groups",
        "rollup_tax_rates",
        "rollup_sales_taxes",
        "rollup_pay_sales",
        "rollup_payments",
        "rollup_dashboard",
    ] {
        tx.execute(&format!("DELETE FROM {t} WHERE period = ?1"), [period]).map_err(e)?;
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_lines (period, location, status, sale_type, item_id, customer_id, employee_id, n, sp, tax, tax_n,
                 adj, adj_n, cost, qty, first_sale, first_item, first_line) VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9,?10,?11,?12,?13,?14,?15,?16,?17,?18)",
            )
            .map_err(e)?;
        for l in &f.lines {
            st.execute(params![
                period,
                l.location,
                l.status,
                l.sale_type,
                l.item_id,
                l.customer_id,
                l.employee_id,
                l.n,
                int(l.sp, 5)?,
                int(l.tax.unwrap_or(Dec::zero()), decimals)?,
                l.tax.is_some() as i64,
                int(l.adj.unwrap_or(Dec::zero()), 2)?,
                l.adj.is_some() as i64,
                int(l.cost, 5)?,
                int(l.qty, 3)?,
                l.first.0,
                l.first.1,
                l.first.2
            ])
            .map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_sales (period, location, status, sale_type, customer_id, employee_id, n_sales) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            )
            .map_err(e)?;
        for s in &f.sales {
            st.execute(params![period, s.location, s.status, s.sale_type, s.customer_id, s.employee_id, s.n]).map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_discounts (period, location, status, sale_type, discount_type, discount, n, sum_discount, sum_price)
                 VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            )
            .map_err(e)?;
        for x in &f.discounts {
            st.execute(params![
                period,
                x.location,
                x.status,
                x.sale_type,
                x.discount_type,
                int(x.discount, 2)?,
                x.n,
                int(x.sum_discount, 2)?,
                int(x.sum_price, 2)?
            ])
            .map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_tax_groups (period, ptext, n_sales, first_sale, first_item, first_line, first_name) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            )
            .map_err(e)?;
        for g in &f.tax_groups {
            st.execute(params![period, g.ptext, g.n_sales, g.first.0, g.first.1, g.first.2, g.name]).map_err(e)?;
        }
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_tax_rates (period, ptext, percent, n, sum_a, sum_b, sum_tax) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            )
            .map_err(e)?;
        for r in &f.tax_rates {
            let p = match r.percent {
                Some(p) => Some(int(p, 4)?),
                None => None,
            };
            st.execute(params![period, r.ptext, p, r.n, int(r.a, 5)?, int(r.b, 5)?, int(r.tax, 4)?]).map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_sales_taxes (period, jurisdiction_id, category_id, sum_amount, first_id, first_rate) VALUES (?1,?2,?3,?4,?5,?6)",
            )
            .map_err(e)?;
        for t in &f.sales_taxes {
            st.execute(params![period, t.jurisdiction_id, t.category_id, int(t.amount, 4)?, t.first_id, int(t.first_rate, 4)?])
                .map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_pay_sales (period, sale_type, n_sales, sum_amount, n_amount, sum_paid, sum_refund, n_refund, sum_due)
                 VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            )
            .map_err(e)?;
        for p in &f.pay_sales {
            st.execute(params![
                period,
                p.sale_type,
                p.n_sales,
                int(p.amount, 5)?,
                p.n_amount,
                int(p.paid, 2)?,
                int(p.refund, 2)?,
                p.n_refund,
                int(p.due, 5)?
            ])
            .map_err(e)?;
        }
        let mut st = tx
            .prepare_cached(
                "INSERT INTO rollup_payments (period, sale_type, payment_type, n, sum_net, sum_amount, sum_refund, first_sale, first_payment)
                 VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            )
            .map_err(e)?;
        for p in &f.payments {
            st.execute(params![
                period,
                p.sale_type,
                p.payment_type,
                p.n,
                int(p.net, 2)?,
                int(p.amount, 2)?,
                int(p.refund, 2)?,
                p.first.0,
                p.first.1
            ])
            .map_err(e)?;
        }
    }
    {
        let mut st = tx
            .prepare_cached("INSERT INTO rollup_dashboard (period, location, n, sum_base, sum_sale) VALUES (?1,?2,?3,?4,?5)")
            .map_err(e)?;
        for x in &f.dashboard {
            st.execute(params![period, x.location, x.n, int(x.base, 5)?, int(x.sale, 9)?]).map_err(e)?;
        }
    }
    Ok(())
}

fn now_utc(conn: &Connection) -> Result<String, String> {
    conn.query_row("SELECT strftime('%Y-%m-%d %H:%M:%S', 'now')", [], |r| r.get(0)).map_err(e)
}

fn next_seq(tx: &Connection) -> Result<i64, String> {
    let cur: Option<String> =
        tx.query_row("SELECT value FROM rollup_meta WHERE key = 'seq'", [], |r| r.get(0)).ok();
    let next = cur.and_then(|v| v.parse::<i64>().ok()).unwrap_or(0) + 1;
    tx.execute("INSERT INTO rollup_meta (key, value) VALUES ('seq', ?1) ON CONFLICT(key) DO UPDATE SET value = excluded.value", [next.to_string()])
        .map_err(e)?;
    Ok(next)
}

/// Builds the roll-ups of a shop's file (see the module comment)
pub fn build(path: &str, opts: &BuildOptions) -> Result<BuildStats, String> {
    let rw = open_rw(path)?;
    let has: i64 = rw
        .query_row("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'rollup_meta'", [], |r| r.get(0))
        .map_err(e)?;
    if has == 0 {
        return Err("no roll-up tables in this file: apply migrations/0002_report_rollups.sql first".into());
    }
    let ro = crate::db::open(path)?;
    let cfg = Config::load(&ro, None)?;
    let decimals = cfg.currency_decimals;
    let meta = read_meta(&rw)?;
    let fresh = opts.rebuild
        || meta.get("layout").map(|v| v != LAYOUT).unwrap_or(true)
        || meta.get("currency_decimals").map(|v| *v != decimals.to_string()).unwrap_or(true);
    if fresh {
        // a different layout or currency decimals: every day is built again (reports read live meanwhile)
        rw.execute_batch("BEGIN IMMEDIATE").map_err(e)?;
        for t in ["rollup_days", "rollup_months"] {
            rw.execute(&format!("DELETE FROM {t}"), []).map_err(e)?;
        }
        rw.execute(
            "INSERT INTO rollup_meta (key, value) VALUES ('layout', ?1) ON CONFLICT(key) DO UPDATE SET value = excluded.value",
            [LAYOUT],
        )
        .map_err(e)?;
        rw.execute(
            "INSERT INTO rollup_meta (key, value) VALUES ('currency_decimals', ?1) ON CONFLICT(key) DO UPDATE SET value = excluded.value",
            [decimals.to_string()],
        )
        .map_err(e)?;
        rw.execute_batch("COMMIT").map_err(e)?;
    }
    // the closed days to build: from the first sale's month to yesterday, dirty or never built
    let first: Option<String> = ro.query_row("SELECT MIN(sale_time) FROM sales", [], |r| r.get(0)).map_err(e)?;
    let mut stats = BuildStats::default();
    let Some(first) = first else { return Ok(stats) };
    let start = format!("{}-01", &first[..7]);
    let yesterday = add_days(&opts.today, -1);
    let mut built: BTreeSet<String> = BTreeSet::new();
    {
        let mut st = ro.prepare("SELECT day FROM rollup_days").map_err(e)?;
        let mut rows = st.query([]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            built.insert(r.get(0).map_err(e)?);
        }
    }
    let mut dirty: HashMap<String, i64> = HashMap::default();
    {
        let mut st = ro.prepare("SELECT day, n FROM rollup_dirty").map_err(e)?;
        let mut rows = st.query([]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            dirty.insert(r.get(0).map_err(e)?, r.get(1).map_err(e)?);
        }
    }
    drop(ro);
    let kinds = Kinds::all();
    let fence_conn = crate::db::open(path)?;
    let mut day = start.clone();
    let mut touched_months: BTreeSet<String> = BTreeSet::new();
    while day <= yesterday {
        let is_dirty = dirty.get(&day).copied();
        if built.contains(&day) && is_dirty.is_none() {
            day = add_days(&day, 1);
            continue;
        }
        // read the day live (its own read snapshot), then write it in one short transaction
        let ro = crate::db::open(path)?;
        ro.execute_batch("BEGIN").map_err(e)?;
        let n_seen: Option<i64> =
            ro.query_row("SELECT n FROM rollup_dirty WHERE day = ?1", [&day], |r| r.get(0)).ok();
        let fence = sales::fence(&ro)?;
        let src = sales::Source { conn: &ro, path, threads: 1, fence, decimals };
        let next = add_days(&day, 1);
        let range = Range { lo: day.clone(), hi: next.clone(), hi_exclusive: true, start: day.clone(), end: day.clone() };
        let loaded = sales::load(&src, &range, "", kinds.need())?;
        let period: Arc<str> = Arc::from(day.as_str());
        let facts = Facts::from_loaded(&loaded, decimals, kinds).compact(&period);
        ro.execute_batch("COMMIT").map_err(e)?;
        drop(ro);
        rw.execute_batch("BEGIN IMMEDIATE").map_err(e)?;
        let r = (|| -> Result<bool, String> {
            write_facts(&rw, &day, &facts, decimals)?;
            let seq = next_seq(&rw)?;
            let at = now_utc(&rw)?;
            rw.execute(
                "INSERT INTO rollup_days (day, seq, built_at) VALUES (?1, ?2, ?3) ON CONFLICT(day) DO UPDATE SET seq = excluded.seq, built_at = excluded.built_at",
                params![day, seq, at],
            )
            .map_err(e)?;
            // clean only if nobody changed the day since it was read
            let n_now: Option<i64> =
                rw.query_row("SELECT n FROM rollup_dirty WHERE day = ?1", [&day], |r| r.get(0)).ok();
            if n_now.is_some() && n_now == n_seen {
                rw.execute("DELETE FROM rollup_dirty WHERE day = ?1", [&day]).map_err(e)?;
            }
            Ok(n_now.is_some() && n_now != n_seen)
        })();
        match r {
            Ok(kept) => {
                rw.execute_batch("COMMIT").map_err(e)?;
                if kept {
                    stats.kept_dirty += 1;
                }
            }
            Err(err) => {
                let _ = rw.execute_batch("ROLLBACK");
                return Err(err);
            }
        }
        stats.days += 1;
        touched_months.insert(day[..7].to_string());
        std::thread::sleep(opts.pause);
        day = next;
    }
    drop(fence_conn);
    // the closed months: every month before today's month whose days are all built after the month and clean
    let this_month = &opts.today[..7];
    let ro = crate::db::open(path)?;
    let mut months: Vec<String> = Vec::new();
    {
        let mut st = ro
            .prepare(
                "SELECT substr(d.day, 1, 7) AS m, MAX(d.seq), COUNT(*), (SELECT seq FROM rollup_months WHERE month = substr(d.day, 1, 7))
                 FROM rollup_days d GROUP BY m ORDER BY m",
            )
            .map_err(e)?;
        let mut rows = st.query([]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            let m: String = r.get(0).map_err(e)?;
            let max_seq: i64 = r.get(1).map_err(e)?;
            let n: i64 = r.get(2).map_err(e)?;
            let mseq: Option<i64> = r.get(3).map_err(e)?;
            if m.as_str() >= this_month {
                continue;
            }
            let first_day = format!("{}-01", m);
            let last_day = month_last_day(&first_day);
            let days_in = {
                let mut k = 0;
                let mut x = first_day.clone();
                while x <= last_day {
                    k += 1;
                    x = add_days(&x, 1);
                }
                k
            };
            if n == days_in && mseq.map(|s| s < max_seq).unwrap_or(true) {
                months.push(m);
            }
        }
    }
    for m in months {
        let dirty_in: i64 = ro
            .query_row("SELECT COUNT(*) FROM rollup_dirty WHERE day LIKE ?1", [format!("{}-%", m)], |r| r.get(0))
            .map_err(e)?;
        if dirty_in > 0 {
            continue;
        }
        let first_day = format!("{}-01", m);
        let last_day = month_last_day(&first_day);
        let mut days = Vec::new();
        let mut x = first_day.clone();
        while x <= last_day {
            days.push(x.clone());
            x = add_days(&x, 1);
        }
        ro.execute_batch("BEGIN").map_err(e)?;
        let facts = read(&ro, &days, kinds, decimals)?;
        ro.execute_batch("COMMIT").map_err(e)?;
        let period: Arc<str> = Arc::from(m.as_str());
        let facts = facts.compact(&period);
        rw.execute_batch("BEGIN IMMEDIATE").map_err(e)?;
        let r = (|| -> Result<(), String> {
            write_facts(&rw, &m, &facts, decimals)?;
            let seq = next_seq(&rw)?;
            let at = now_utc(&rw)?;
            rw.execute(
                "INSERT INTO rollup_months (month, seq, built_at) VALUES (?1, ?2, ?3) ON CONFLICT(month) DO UPDATE SET seq = excluded.seq, built_at = excluded.built_at",
                params![m, seq, at],
            )
            .map_err(e)?;
            Ok(())
        })();
        match r {
            Ok(()) => rw.execute_batch("COMMIT").map_err(e)?,
            Err(err) => {
                let _ = rw.execute_batch("ROLLBACK");
                return Err(err);
            }
        }
        stats.months += 1;
        std::thread::sleep(opts.pause);
    }
    let _ = touched_months;
    Ok(stats)
}
