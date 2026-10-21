//! radiance-pos report engine: every report of OSPOS's Reports controller (RadOSPOS 3.5.1), computed from a shop's
//! SQLite file with OSPOS's exact figures. See reports/README.md for the contract.

pub mod collate;
mod collate_table;
pub mod db;
pub mod dec;
pub mod out;
pub mod php;
pub mod reports;
pub mod sales;

use serde_json::{Map, Value};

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

/// Runs one report on a shop's database: the JSON answer (without timing_ms)
pub fn run(report: &str, db_path: &str, params: Map<String, Value>) -> Result<Value, String> {
    if !REPORTS.contains(&report) {
        return Err(format!("unknown report: {}", report));
    }
    let conn = db::open(db_path)?;
    let p = db::Params { raw: params };
    let cfg = db::Config::load(&conn, p.raw.get("config").and_then(|v| v.as_object()))?;
    let labels = db::Labels::new(p.raw.get("labels").and_then(|v| v.as_object()));
    let exact = p.flag("exact");
    let ctx = reports::Ctx { conn: &conn, cfg, labels, p, exact };
    // one consistent snapshot of the file for the whole report (WAL: the cashier keeps writing meanwhile)
    conn.execute_batch("BEGIN").map_err(|e| e.to_string())?;
    let rep = reports::run(&ctx, report)?;
    conn.execute_batch("COMMIT").map_err(|e| e.to_string())?;

    let mut m = Map::new();
    m.insert("report".into(), Value::String(report.into()));
    let mut shown = ctx.p.raw.clone();
    shown.remove("labels");
    m.insert("params".into(), Value::Object(shown));
    m.insert("columns".into(), Value::Array(rep.columns.iter().map(|c| c.to_json()).collect()));
    m.insert("rows".into(), Value::Array(rep.rows));
    m.insert("summary_columns".into(), Value::Array(rep.summary_columns.iter().map(|c| c.to_json()).collect()));
    m.insert("summary".into(), rep.summary.unwrap_or(Value::Null));
    if let Some(d) = rep.details {
        m.insert("detail_columns".into(), Value::Array(rep.detail_columns.iter().map(|c| c.to_json()).collect()));
        m.insert("details".into(), Value::Object(d));
    }
    if let Some(r) = rep.rewards {
        m.insert("rewards".into(), Value::Object(r));
    }
    if let Some(c) = rep.chart {
        m.insert("chart".into(), c);
    }
    for (k, v) in rep.extra {
        m.insert(k, v);
    }
    Ok(Value::Object(m))
}
