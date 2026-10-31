//! radiance-pos #114: a report's figures per location, for the branches side by side (modules/reports/Report_branches.php).
//!
//! These reports have no figure per location of their own (Summary_taxes and Summary_sales_taxes read every location,
//! Summary_payments cannot run for one), so with `"by_location": true` (and every location) the answer also holds
//! `by_location`: `{"<location id>": {"rows": [...], "summary": {...}}}`, one for every location a line of the range's
//! sales is at, each worked out by the report's own code over that location's part of the sales:
//! - a line (its sale price, its cost, its taxes in sales_items_taxes) belongs to the location it was sold from
//!   (sales_items.item_location), as the line reports' location filter reads it;
//! - what is the sale's, not a line's (its payments, its change, its sales_taxes rows), goes to the locations of its
//!   lines: all of it to its one location, or, for a sale with lines at two or more, by each location's share of the
//!   sale (the size of its lines' sale prices), every part cut to the amount's own decimals and what is left of the
//!   amount to the location with the largest share (the lowest id on a tie), so the parts add up to the amount exactly.
//! The figures per location are read live (the roll-ups keep no tax or payment per location); the answer's own figures
//! are untouched.

use super::summary::{Base, Where};
use super::Ctx;
use crate::db::{location, Range};
use crate::dec::Dec;
use crate::facts::{Facts, Kinds};
use crate::out::Report;
use crate::sales::{self, Data, Loaded, PayRow, SalesTaxRow};
use crate::FxMap as HashMap;
use serde_json::{Map, Value};
use std::collections::BTreeMap;

/// The scale a line's share is measured at (a sale price has at most quantity 3 + price 2 decimals)
const SHARE_SCALE: u32 = 5;

/// Whether the report is asked per location too
pub fn wanted(ctx: &Ctx) -> Result<bool, String> {
    Ok(ctx.p.flag("by_location") && location(&ctx.p)?.is_none())
}

/// Each location's report, as `build` makes it from that location's part of the range's sales (`kinds` and `w` as the
/// report reads them)
pub fn per_location(ctx: &Ctx, kinds: Kinds, w: &Where, build: impl Fn(&Ctx, &Base) -> Result<Report, String>) -> Result<Value, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let extra = match w {
        Where::Common => sales::sale_type_sql(&ctx.sale_type()),
        Where::Completed => "s.sale_status = 0".to_string(),
    };
    let loaded = sales::load(&ctx.src(), &range, &extra, kinds.need())?;
    let shares = Shares::of(&loaded.data);
    let mut locations: Vec<i64> = loaded.data.lines.iter().map(|l| l.location).collect();
    locations.sort_unstable();
    locations.dedup();
    let mut out = Map::new();
    for loc in locations {
        let part = shares.part(&loaded, loc);
        let b = Base { facts: Facts::from_loaded(&part, ctx.cfg.currency_decimals, kinds), location: None, sale_type: ctx.sale_type() };
        let rep = build(ctx, &b)?;
        let mut rows = Vec::with_capacity(rep.rows.len());
        for r in &rep.rows {
            rows.push(serde_json::from_str::<Value>(r).map_err(|e| e.to_string())?);
        }
        let summary = match rep.summary.as_deref() {
            Some(s) => serde_json::from_str::<Value>(s).map_err(|e| e.to_string())?,
            None => Value::Null,
        };
        let mut o = Map::new();
        o.insert("rows".into(), Value::Array(rows));
        o.insert("summary".into(), summary);
        out.insert(loc.to_string(), Value::Object(o));
    }
    crate::prof("by location");
    Ok(Value::Object(out))
}

/// Each sale's share at each of its lines' locations: the size of their sale prices there
struct Shares {
    by_sale: HashMap<i64, BTreeMap<i64, i128>>,
}

impl Shares {
    fn of(data: &Data) -> Shares {
        let mut by_sale: HashMap<i64, BTreeMap<i64, i128>> = HashMap::default();
        for l in &data.lines {
            *by_sale.entry(l.sale_id).or_default().entry(l.location).or_insert(0) += l.sp.widen(SHARE_SCALE).v.abs();
        }
        Shares { by_sale }
    }

    /// A sale's amount at a location: None when the sale has no line there
    fn at(&self, sale: i64, loc: i64, amount: Dec) -> Option<Dec> {
        let w = self.by_sale.get(&sale)?;
        let mine = *w.get(&loc)?;
        if w.len() == 1 {
            return Some(amount);
        }
        let total: i128 = w.values().sum();
        let part = |x: i128| if total == 0 { 0 } else { amount.v * x / total };
        // the largest share (the first, the lowest id, on a tie) takes what the cut parts leave
        let mut largest = (i64::MAX, i128::MIN);
        for (&l, &x) in w {
            if x > largest.1 {
                largest = (l, x);
            }
        }
        let mut v = part(mine);
        if loc == largest.0 {
            v += amount.v - w.values().map(|&x| part(x)).sum::<i128>();
        }
        Some(Dec::new(v, amount.s))
    }

    /// The range's sales as seen from one location: its lines, the sales they belong to, their tax rows, and each such
    /// sale's payments and sales taxes at the location's share
    fn part(&self, l: &Loaded, loc: i64) -> Loaded {
        let lines: Vec<sales::Line> = l.data.lines.iter().filter(|x| x.location == loc).cloned().collect();
        let mut heads = HashMap::default();
        let mut tax_rows = HashMap::default();
        for x in &lines {
            if let Some(h) = l.data.heads.get(&x.sale_id) {
                heads.entry(x.sale_id).or_insert_with(|| h.clone());
            }
            if let Some(t) = l.tax_rows.get(&(x.sale_id, x.item_id, x.line)) {
                tax_rows.entry((x.sale_id, x.item_id, x.line)).or_insert_with(|| t.clone());
            }
        }
        let pay_rows = l
            .pay_rows
            .iter()
            .filter_map(|p| {
                Some(PayRow { amount: self.at(p.sale_id, loc, p.amount)?, refund: self.at(p.sale_id, loc, p.refund)?, ..p.clone() })
            })
            .collect();
        let sales_taxes =
            l.sales_taxes.iter().filter_map(|t| Some(SalesTaxRow { amount: self.at(t.sale_id, loc, t.amount)?, ..t.clone() })).collect();
        Loaded { data: Data { heads, lines, ids: l.data.ids }, tax_rows, pay_rows, pays: HashMap::default(), sales_taxes }
    }
}
