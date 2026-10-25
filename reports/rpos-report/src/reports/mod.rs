//! One module per family of OSPOS report models (application/models/reports/*.php).

mod branches;
mod chart;
mod detail;
mod inventory;
mod misc;
mod payments;
mod receivings;
mod summary;
mod taxes;

use crate::db::{Config, Labels, Params};
use crate::out::{Cols, Report};
use rusqlite::Connection;

pub struct Ctx<'a> {
    pub conn: &'a Connection,
    pub path: &'a str,
    pub threads: usize,
    pub fence: crate::sales::Fence,
    pub cfg: Config,
    pub labels: Labels,
    pub p: Params,
    pub exact: bool,
    /// read built roll-ups (false: --no-rollup)
    pub use_rollup: bool,
}

impl<'a> Ctx<'a> {
    /// Where the sales loaders read from (main connection, the file for the shards, the pool, the fence)
    pub fn src(&self) -> crate::sales::Source<'_> {
        crate::sales::Source {
            conn: self.conn,
            path: self.path,
            threads: self.threads,
            fence: self.fence,
            decimals: self.cfg.currency_decimals,
        }
    }

    pub fn cols(&self) -> Cols<'_> {
        Cols { cfg: &self.cfg }
    }

    /// Runs a query and hands every row to `f`
    pub fn each<F>(&self, sql: &str, mut f: F) -> Result<(), String>
    where
        F: FnMut(&rusqlite::Row) -> rusqlite::Result<()>,
    {
        let mut st = self.conn.prepare(sql).map_err(|e| format!("{} in: {}", e, sql))?;
        let mut rows = st.query([]).map_err(|e| e.to_string())?;
        while let Some(r) = rows.next().map_err(|e| e.to_string())? {
            f(r).map_err(|e| e.to_string())?;
        }
        Ok(())
    }

    pub fn sale_type(&self) -> String {
        self.p.str_or("sale_type", "complete")
    }
}

pub fn run(ctx: &Ctx, report: &str) -> Result<Report, String> {
    let base = report.strip_prefix("graphical_").unwrap_or(report);
    let mut rep = match base {
        "summary_sales" | "summary_categories" | "summary_customers" | "summary_suppliers" | "summary_items"
        | "summary_employees" => summary::run(ctx, base)?,
        "summary_taxes" => taxes::summary_taxes(ctx)?,
        "summary_sales_taxes" => taxes::summary_sales_taxes(ctx)?,
        "summary_discounts" => misc::summary_discounts(ctx)?,
        "summary_expenses_categories" => misc::summary_expenses_categories(ctx)?,
        "summary_payments" => payments::run(ctx, report == "summary_payments")?,
        "summary_dashboards" => misc::summary_dashboards(ctx)?,
        "specific_customer" | "specific_employee" | "specific_discount" | "detailed_sales" => detail::run(ctx, base)?,
        "specific_supplier" => detail::specific_supplier(ctx)?,
        "detailed_receivings" => receivings::run(ctx)?,
        "inventory_low" => inventory::low(ctx)?,
        "inventory_summary" => inventory::summary(ctx)?,
        "inventory_rating" => inventory::rating(ctx)?,
        _ => return Err(format!("unknown report: {}", report)),
    };
    if report.starts_with("graphical_") {
        rep.chart = Some(chart::build(ctx, base, &rep)?);
    }
    Ok(rep)
}
