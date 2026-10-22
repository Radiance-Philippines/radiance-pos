//! Daily and monthly roll-ups (migrations/0002_report_rollups.sql; owner, 2026-10-22: "daily + monthly roll up").
//!
//! A summary report over a long range reads closed months and closed days from the roll-up tables and only the rest
//! (today, a day changed since it was built, a day not built yet) live. Roll-up rows hold the same facts the live
//! report adds up (src/facts.rs), so the answer is the same byte for byte; `--no-rollup` reads everything live.
//!
//! The builder (`rpos-report rollup --db <file>`) builds every closed day that is dirty or not built yet, then every
//! closed month whose days are all built and clean, from those days. It reads a day, then writes it in transactions
//! of at most 200 rows (BEGIN IMMEDIATE) with a 20 ms pause after each (DECISIONS.md: bulk writes never hold a
//! cashier); a period counts as built only in its last transaction.

use crate::db::{add_days, Config, Range};
use crate::dec::Dec;
use crate::facts::{
    DashFact, DiscountFact, Facts, Kinds, LineFact, PaySaleFact, PaymentFact, SaleFact, SalesTaxFact, TaxGroupFact,
    TaxRateFact,
};
use crate::sales;
use crate::FxMap as HashMap;
use rusqlite::types::Value;
use rusqlite::{params, Connection, OpenFlags};
use std::collections::BTreeSet;
use std::sync::Arc;
use std::time::Duration;

/// The layout of the roll-up rows this engine writes and reads
pub const LAYOUT: &str = "2";

/// Rows per write transaction (DECISIONS.md: bulk writes commit about 200 rows, then pause about 20 ms)
const BATCH: usize = 200;

fn e(err: rusqlite::Error) -> String {
    err.to_string()
}

/// Does the file have this engine's roll-up tables (migrations/0002, rollup_totals included)?
fn has_tables(conn: &Connection) -> Result<bool, String> {
    let n: i64 = conn
        .query_row(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('rollup_meta', 'rollup_totals')",
            [],
            |r| r.get(0),
        )
        .map_err(e)?;
    Ok(n == 2)
}

/// Are the roll-ups there and built the way this report would add (same layout, same currency decimals)?
pub fn usable(conn: &Connection, cfg: &Config) -> Result<bool, String> {
    if !has_tables(conn)? {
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
    if kinds.lines && kinds.coarse {
        each(
            &format!(
                "SELECT period, location, status, sale_type, n, sp, tax, tax_n, adj, adj_n, cost, qty, first_sale
                 FROM rollup_totals WHERE period IN ({inlist})"
            ),
            &mut |r| {
                f.lines.push(LineFact {
                    day: day(r.get(0)?),
                    location: r.get(1)?,
                    status: r.get(2)?,
                    sale_type: r.get(3)?,
                    item_id: 0,
                    customer_id: None,
                    employee_id: 0,
                    n: r.get(4)?,
                    sp: d(r.get(5)?, 5),
                    tax: if r.get::<_, i64>(7)? > 0 { Some(d(r.get(6)?, decimals)) } else { None },
                    adj: if r.get::<_, i64>(9)? > 0 { Some(d(r.get(8)?, 2)) } else { None },
                    cost: d(r.get(10)?, 5),
                    qty: d(r.get(11)?, 3),
                    first: (r.get(12)?, 0, 0),
                });
                Ok(())
            },
        )?;
    } else if kinds.lines {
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
        // coarse: the counts added up over customers and employees (a sale has one of each, so the sum is exact)
        let sql = if kinds.coarse {
            format!(
                "SELECT period, location, status, sale_type, NULL, 0, SUM(n_sales) FROM rollup_sales WHERE period IN ({inlist})
                 GROUP BY period, location, status, sale_type"
            )
        } else {
            format!(
                "SELECT period, location, status, sale_type, customer_id, employee_id, n_sales FROM rollup_sales WHERE period IN ({inlist})"
            )
        };
        each(
            &sql,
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

/// One statement of a roll-up write
type Op = (&'static str, Vec<Value>);

fn v<T: Into<Value>>(x: T) -> Value {
    x.into()
}

/// The statements that replace a period's roll-up rows: the deletes, then one insert per fact
fn fact_ops(period: &str, f: &Facts, decimals: u32) -> Result<Vec<Op>, String> {
    let mut ops: Vec<Op> = Vec::new();
    for t in [
        "DELETE FROM rollup_lines WHERE period = ?1",
        "DELETE FROM rollup_totals WHERE period = ?1",
        "DELETE FROM rollup_sales WHERE period = ?1",
        "DELETE FROM rollup_discounts WHERE period = ?1",
        "DELETE FROM rollup_tax_groups WHERE period = ?1",
        "DELETE FROM rollup_tax_rates WHERE period = ?1",
        "DELETE FROM rollup_sales_taxes WHERE period = ?1",
        "DELETE FROM rollup_pay_sales WHERE period = ?1",
        "DELETE FROM rollup_payments WHERE period = ?1",
        "DELETE FROM rollup_dashboard WHERE period = ?1",
    ] {
        ops.push((t, vec![v(period.to_string())]));
    }
    let p = || v(period.to_string());
    for l in &f.lines {
        ops.push((
            "INSERT INTO rollup_lines (period, location, status, sale_type, item_id, customer_id, employee_id, n, sp, tax, tax_n,
             adj, adj_n, cost, qty, first_sale, first_item, first_line) VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9,?10,?11,?12,?13,?14,?15,?16,?17,?18)",
            vec![
                p(),
                v(l.location),
                v(l.status),
                v(l.sale_type),
                v(l.item_id),
                v(l.customer_id),
                v(l.employee_id),
                v(l.n),
                v(int(l.sp, 5)?),
                v(int(l.tax.unwrap_or(Dec::zero()), decimals)?),
                v(l.tax.is_some() as i64),
                v(int(l.adj.unwrap_or(Dec::zero()), 2)?),
                v(l.adj.is_some() as i64),
                v(int(l.cost, 5)?),
                v(int(l.qty, 3)?),
                v(l.first.0),
                v(l.first.1),
                v(l.first.2),
            ],
        ));
    }
    for l in f.totals() {
        ops.push((
            "INSERT INTO rollup_totals (period, location, status, sale_type, n, sp, tax, tax_n, adj, adj_n, cost, qty, first_sale)
             VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9,?10,?11,?12,?13)",
            vec![
                p(),
                v(l.location),
                v(l.status),
                v(l.sale_type),
                v(l.n),
                v(int(l.sp, 5)?),
                v(int(l.tax.unwrap_or(Dec::zero()), decimals)?),
                v(l.tax.is_some() as i64),
                v(int(l.adj.unwrap_or(Dec::zero()), 2)?),
                v(l.adj.is_some() as i64),
                v(int(l.cost, 5)?),
                v(int(l.qty, 3)?),
                v(l.first.0),
            ],
        ));
    }
    for s in &f.sales {
        ops.push((
            "INSERT INTO rollup_sales (period, location, status, sale_type, customer_id, employee_id, n_sales) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            vec![p(), v(s.location), v(s.status), v(s.sale_type), v(s.customer_id), v(s.employee_id), v(s.n)],
        ));
    }
    for x in &f.discounts {
        ops.push((
            "INSERT INTO rollup_discounts (period, location, status, sale_type, discount_type, discount, n, sum_discount, sum_price)
             VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            vec![
                p(),
                v(x.location),
                v(x.status),
                v(x.sale_type),
                v(x.discount_type),
                v(int(x.discount, 2)?),
                v(x.n),
                v(int(x.sum_discount, 2)?),
                v(int(x.sum_price, 2)?),
            ],
        ));
    }
    for g in &f.tax_groups {
        ops.push((
            "INSERT INTO rollup_tax_groups (period, ptext, n_sales, first_sale, first_item, first_line, first_name) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            vec![p(), v(g.ptext.clone()), v(g.n_sales), v(g.first.0), v(g.first.1), v(g.first.2), v(g.name.clone())],
        ));
    }
    for r in &f.tax_rates {
        let pct = match r.percent {
            Some(x) => Some(int(x, 4)?),
            None => None,
        };
        ops.push((
            "INSERT INTO rollup_tax_rates (period, ptext, percent, n, sum_a, sum_b, sum_tax) VALUES (?1,?2,?3,?4,?5,?6,?7)",
            vec![p(), v(r.ptext.clone()), v(pct), v(r.n), v(int(r.a, 5)?), v(int(r.b, 5)?), v(int(r.tax, 4)?)],
        ));
    }
    for t in &f.sales_taxes {
        ops.push((
            "INSERT INTO rollup_sales_taxes (period, jurisdiction_id, category_id, sum_amount, first_id, first_rate) VALUES (?1,?2,?3,?4,?5,?6)",
            vec![p(), v(t.jurisdiction_id), v(t.category_id), v(int(t.amount, 4)?), v(t.first_id), v(int(t.first_rate, 4)?)],
        ));
    }
    for x in &f.pay_sales {
        ops.push((
            "INSERT INTO rollup_pay_sales (period, sale_type, n_sales, sum_amount, n_amount, sum_paid, sum_refund, n_refund, sum_due)
             VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            vec![
                p(),
                v(x.sale_type),
                v(x.n_sales),
                v(int(x.amount, 5)?),
                v(x.n_amount),
                v(int(x.paid, 2)?),
                v(int(x.refund, 2)?),
                v(x.n_refund),
                v(int(x.due, 5)?),
            ],
        ));
    }
    for x in &f.payments {
        ops.push((
            "INSERT INTO rollup_payments (period, sale_type, payment_type, n, sum_net, sum_amount, sum_refund, first_sale, first_payment)
             VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9)",
            vec![
                p(),
                v(x.sale_type),
                v(x.payment_type.clone()),
                v(x.n),
                v(int(x.net, 2)?),
                v(int(x.amount, 2)?),
                v(int(x.refund, 2)?),
                v(x.first.0),
                v(x.first.1),
            ],
        ));
    }
    for x in &f.dashboard {
        ops.push((
            "INSERT INTO rollup_dashboard (period, location, n, sum_base, sum_sale) VALUES (?1,?2,?3,?4,?5)",
            vec![p(), v(x.location), v(x.n), v(int(x.base, 5)?), v(int(x.sale, 9)?)],
        ));
    }
    Ok(ops)
}

/// Writes a period's roll-up rows in small transactions (BEGIN IMMEDIATE, at most `batch` statements, then the
/// pause), so a cashier waits at most one short commit. Until the last one the period does not count as built: a
/// period being rebuilt is dirty (read live), a new one is not built yet. `finish` runs in the last transaction.
fn write_batched(
    rw: &Connection,
    ops: &[Op],
    batch: usize,
    pause: Duration,
    finish: &mut dyn FnMut(&Connection) -> Result<(), String>,
) -> Result<(), String> {
    let chunks: Vec<&[Op]> = if ops.is_empty() { vec![&[]] } else { ops.chunks(batch.max(1)).collect() };
    let last = chunks.len() - 1;
    for (i, chunk) in chunks.iter().enumerate() {
        rw.execute_batch("BEGIN IMMEDIATE").map_err(e)?;
        let r = (|| -> Result<(), String> {
            for (sql, vals) in chunk.iter() {
                let mut st = rw.prepare_cached(sql).map_err(e)?;
                st.execute(rusqlite::params_from_iter(vals.iter())).map_err(e)?;
            }
            if i == last {
                finish(rw)?;
            }
            Ok(())
        })();
        match r {
            Ok(()) => rw.execute_batch("COMMIT").map_err(e)?,
            Err(err) => {
                let _ = rw.execute_batch("ROLLBACK");
                return Err(err);
            }
        }
        if i < last {
            std::thread::sleep(pause);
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
    if !has_tables(&rw)? {
        return Err("no roll-up tables in this file (or not all): apply migrations/0002_report_rollups.sql first".into());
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
        let ops = fact_ops(&day, &facts, decimals)?;
        let mut kept = false;
        write_batched(&rw, &ops, BATCH, opts.pause, &mut |rw| {
            let seq = next_seq(rw)?;
            let at = now_utc(rw)?;
            rw.execute(
                "INSERT INTO rollup_days (day, seq, built_at) VALUES (?1, ?2, ?3) ON CONFLICT(day) DO UPDATE SET seq = excluded.seq, built_at = excluded.built_at",
                params![day, seq, at],
            )
            .map_err(e)?;
            // clean only if nobody changed the day since it was read
            let n_now: Option<i64> = rw.query_row("SELECT n FROM rollup_dirty WHERE day = ?1", [&day], |r| r.get(0)).ok();
            if n_now.is_some() && n_now == n_seen {
                rw.execute("DELETE FROM rollup_dirty WHERE day = ?1", [&day]).map_err(e)?;
            }
            kept = n_now.is_some() && n_now != n_seen;
            Ok(())
        })?;
        if kept {
            stats.kept_dirty += 1;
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
        let ops = fact_ops(&m, &facts, decimals)?;
        write_batched(&rw, &ops, BATCH, opts.pause, &mut |rw| {
            let seq = next_seq(rw)?;
            let at = now_utc(rw)?;
            rw.execute(
                "INSERT INTO rollup_months (month, seq, built_at) VALUES (?1, ?2, ?3) ON CONFLICT(month) DO UPDATE SET seq = excluded.seq, built_at = excluded.built_at",
                params![m, seq, at],
            )
            .map_err(e)?;
            Ok(())
        })?;
        stats.months += 1;
        std::thread::sleep(opts.pause);
    }
    let _ = touched_months;
    Ok(stats)
}
