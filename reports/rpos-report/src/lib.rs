//! radiance-pos report engine: every report of OSPOS's Reports controller (RadOSPOS 3.5.1), computed from a shop's
//! SQLite file with OSPOS's exact figures. See reports/README.md for the contract.

pub mod collate;
mod collate_table;
pub mod db;
pub mod dec;
pub mod facts;
pub mod out;
pub mod php;
pub mod reports;
pub mod rollup;
pub mod sales;

/// FxHash (rustc's hasher): the engine's maps are keyed by ids; SipHash's protection against crafted keys is not
/// needed for a shop's own ids and costs a third of a report's time
#[derive(Default, Clone, Copy)]
pub struct FxHasher {
    hash: u64,
}

impl std::hash::Hasher for FxHasher {
    #[inline]
    fn write(&mut self, bytes: &[u8]) {
        for chunk in bytes.chunks(8) {
            let mut b = [0u8; 8];
            b[..chunk.len()].copy_from_slice(chunk);
            self.write_u64(u64::from_le_bytes(b));
        }
    }
    #[inline]
    fn write_u64(&mut self, i: u64) {
        self.hash = (self.hash.rotate_left(5) ^ i).wrapping_mul(0x51_7c_c1_b7_27_22_0a_95);
    }
    #[inline]
    fn write_i64(&mut self, i: i64) {
        self.write_u64(i as u64);
    }
    #[inline]
    fn write_usize(&mut self, i: usize) {
        self.write_u64(i as u64);
    }
    #[inline]
    fn finish(&self) -> u64 {
        self.hash
    }
}

pub type FxBuild = std::hash::BuildHasherDefault<FxHasher>;
/// A HashMap with FxHash
pub type FxMap<K, V> = std::collections::HashMap<K, V, FxBuild>;

use serde_json::{Map, Value};

/// With RPOS_PROFILE=1 in the environment, prints the time since start of each step to stderr
pub fn prof(step: &str) {
    use std::sync::OnceLock;
    use std::time::Instant;
    static START: OnceLock<Option<Instant>> = OnceLock::new();
    let start = START.get_or_init(|| std::env::var_os("RPOS_PROFILE").map(|_| Instant::now()));
    if let Some(t) = start {
        eprintln!("rpos-report profile {:>9.1} ms  {}", t.elapsed().as_secs_f64() * 1000.0, step);
    }
}

/// Stops the run with a message (the CLI prints it as {"error": ...} on stderr, exit code 1)
pub fn fail(msg: &str) -> ! {
    panic!("rpos-report: {}", msg)
}

/// Every report name the engine answers (the Reports controller's methods)
pub const REPORTS: &[&str] = &[
    "summary_sales",
    "summary_categories",
    "summary_expenses_categories",
    "summary_customers",
    "summary_suppliers",
    "summary_items",
    "summary_employees",
    "summary_taxes",
    "summary_sales_taxes",
    "summary_discounts",
    "summary_payments",
    "summary_dashboards",
    "graphical_summary_sales",
    "graphical_summary_categories",
    "graphical_summary_expenses_categories",
    "graphical_summary_customers",
    "graphical_summary_suppliers",
    "graphical_summary_items",
    "graphical_summary_employees",
    "graphical_summary_taxes",
    "graphical_summary_sales_taxes",
    "graphical_summary_discounts",
    "graphical_summary_payments",
    "specific_customer",
    "specific_employee",
    "specific_discount",
    "specific_supplier",
    "detailed_sales",
    "detailed_receivings",
    "inventory_low",
    "inventory_summary",
    "inventory_rating",
];

/// The largest pool a report may use: never every core (the cashier and the web server share the machine)
pub fn max_threads() -> usize {
    let cores = std::thread::available_parallelism().map(|n| n.get()).unwrap_or(1);
    cores.saturating_sub(2).max(1)
}

/// How a report runs
#[derive(Clone, Copy, Debug)]
pub struct Options {
    /// the size of the pool the sales are read with (month shards; 1 = no sharding), capped at max_threads()
    pub threads: usize,
    /// read closed days / months from the roll-ups when they are built (false: everything live)
    pub rollup: bool,
}

impl Default for Options {
    fn default() -> Options {
        Options { threads: 2, rollup: true }
    }
}

/// Runs one report on a shop's database: the JSON answer as text (without timing_ms)
pub fn run(report: &str, db_path: &str, params: Map<String, Value>, opts: Options) -> Result<String, String> {
    if !REPORTS.contains(&report) {
        return Err(format!("unknown report: {}", report));
    }
    prof("start");
    let conn = db::open(db_path)?;
    let p = db::Params { raw: params };
    let cfg = db::Config::load(&conn, p.raw.get("config").and_then(|v| v.as_object()))?;
    let labels = db::Labels::new(p.raw.get("labels").and_then(|v| v.as_object()));
    let exact = p.flag("exact");
    // one snapshot of the file for the main connection (WAL: the cashier keeps writing meanwhile); the shards read
    // their own snapshots, fenced at the last sale / payment / receiving that existed when the report started
    conn.execute_batch("BEGIN").map_err(|e| e.to_string())?;
    let fence = sales::fence(&conn)?;
    let threads = opts.threads.clamp(1, max_threads());
    let ctx = reports::Ctx { conn: &conn, path: db_path, threads, fence, cfg, labels, p, exact, use_rollup: opts.rollup };
    let rep = reports::run(&ctx, report)?;
    prof("report computed");
    conn.execute_batch("COMMIT").map_err(|e| e.to_string())?;

    let mut shown = ctx.p.raw.clone();
    shown.remove("labels");
    let cols = |c: &[out::Col]| Value::Array(c.iter().map(|c| c.to_json()).collect()).to_string();
    let mut j = String::with_capacity(rep.rows.iter().map(|r| r.len() + 1).sum::<usize>() + 4096);
    j.push_str("{\"report\":");
    out::push_str_json(&mut j, report);
    j.push_str(",\"params\":");
    j.push_str(&Value::Object(shown).to_string());
    j.push_str(",\"columns\":");
    j.push_str(&cols(&rep.columns));
    j.push_str(",\"rows\":[");
    for (i, r) in rep.rows.iter().enumerate() {
        if i > 0 {
            j.push(',');
        }
        j.push_str(r);
    }
    j.push_str("],\"summary_columns\":");
    j.push_str(&cols(&rep.summary_columns));
    j.push_str(",\"summary\":");
    j.push_str(rep.summary.as_deref().unwrap_or("null"));
    if let Some(d) = &rep.details {
        j.push_str(",\"detail_columns\":");
        j.push_str(&cols(&rep.detail_columns));
        j.push_str(",\"details\":{");
        for (i, (id, lines)) in d.iter().enumerate() {
            if i > 0 {
                j.push(',');
            }
            out::push_str_json(&mut j, id);
            j.push_str(":[");
            for (k, l) in lines.iter().enumerate() {
                if k > 0 {
                    j.push(',');
                }
                j.push_str(l);
            }
            j.push(']');
        }
        j.push('}');
    }
    if let Some(r) = rep.rewards {
        j.push_str(",\"rewards\":");
        j.push_str(&Value::Object(r).to_string());
    }
    if let Some(c) = rep.chart {
        j.push_str(",\"chart\":");
        j.push_str(&c.to_string());
    }
    for (k, v) in rep.extra {
        j.push(',');
        out::push_str_json(&mut j, &k);
        j.push(':');
        j.push_str(&v.to_string());
    }
    j.push('}');
    prof("answer written");
    Ok(j)
}
