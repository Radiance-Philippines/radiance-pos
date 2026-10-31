//! Summary_discounts, Summary_expenses_categories and Radiance's Summary_dashboards ("My Dashboard").

use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::db::{add_days, Range};
use crate::dec::Dec;
use crate::out::{RawVal, Report, Row};
use crate::facts::{Facts, Kinds};
use crate::sales::{self, m2};
use crate::FxMap as HashMap;
use std::collections::BTreeMap;

/// Per discount value (lines with a discount above 0 of the chosen type): the count of lines and the total, which
/// is SUM(discount) for fixed discounts and SUM(unit price) x discount / 100 for percent discounts (the report ignores
/// the quantity there).
pub fn summary_discounts(ctx: &Ctx) -> Result<Report, String> {
    let b = summary::base_kinds(ctx, Kinds { lines: true, discounts: true, coarse: true, ..Kinds::default() }, false, &Where::Common)?;
    let dt = ctx.p.str_or("discount_type", "0");
    let fixed = match dt.trim() {
        "1" => true,
        "0" => false,
        other => return Err(format!("discount_type must be 0 (percent) or 1 (fixed), not {}", other)),
    };
    let want_type = if fixed { 1 } else { 0 };
    // GROUP BY / ORDER BY sales_items.discount (the value in centavos)
    let mut groups: BTreeMap<i128, (i64, Dec)> = BTreeMap::new();
    for f in &b.facts.discounts {
        let kept = b.location.map(|loc| f.location == loc).unwrap_or(true) && sales::sale_type_ok(&b.sale_type, f.status, f.sale_type);
        if !kept || f.discount_type != want_type || f.discount.signum() <= 0 {
            continue;
        }
        let e = groups.entry(f.discount.widen(2).v).or_insert((0, Dec::new(0, 2)));
        e.0 += f.n;
        e.1 = e.1.add(if fixed { f.sum_discount } else { f.sum_price });
    }
    let c = ctx.cols();
    let d = ctx.cfg.currency_decimals;
    let mut rep = Report::default();
    rep.columns = vec![c.money("total"), c.text("discount"), c.int("count")];
    for (disc, (count, sum)) in &groups {
        let mut row = Row::new(ctx.exact);
        let total = if fixed {
            sum.clone()
        } else {
            // SUM(item_unit_price) * discount / 100.0
            sum.mul(Dec::new(*disc, 2)).div(Dec::new(1000, 1), 4).unwrap()
        };
        let text = if fixed {
            format!("{}{}", ctx.cfg.currency_symbol, Dec::new(*disc, 2).text())
        } else {
            format!("{}%", Dec::new(*disc, 2).text())
        };
        row.dec("total", Some(total), d);
        row.text("discount", Some(&text));
        row.int("count", *count);
        let mut raw = HashMap::default();
        raw.insert("discount", RawVal::Text(text));
        raw.insert("count", RawVal::Dec(Dec::new(*count as i128, 0)));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let f = summary::common_summary(ctx, &b, &Where::Common)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}

/// Per expense category (by name): the number of expenses and the sums of amount and tax, deleted expenses left out
pub fn summary_expenses_categories(ctx: &Ctx) -> Result<Report, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let cond = format!("{} AND e.deleted = 0", range.sql("e.date"));
    struct G {
        name: Option<String>,
        count: i64,
        amount: Option<Dec>,
        tax: Option<Dec>,
    }
    let mut groups: Vec<G> = Vec::new();
    let mut index: HashMap<Option<Vec<u16>>, usize> = HashMap::default();
    let mut total_amount: Option<Dec> = None;
    let mut total_tax: Option<Dec> = None;
    let addo = |a: &mut Option<Dec>, v: Option<Dec>| {
        if let Some(v) = v {
            *a = Some(a.map(|x| x.add(v)).unwrap_or(v));
        }
    };
    ctx.each(
        &format!(
            "SELECT c.category_name, e.amount, e.tax_amount FROM expenses e
             LEFT JOIN expense_categories c ON c.expense_category_id = e.expense_category_id
             WHERE {cond} ORDER BY e.expense_id"
        ),
        |r| {
            let name: Option<String> = r.get(0)?;
            let amount = Some(m2(r.get(1)?));
            let tax: Option<i64> = r.get(2)?;
            let tax = tax.map(m2);
            let key = name.as_deref().map(collate::key);
            let gi = match index.get(&key) {
                Some(&i) => i,
                None => {
                    groups.push(G { name, count: 0, amount: None, tax: None });
                    index.insert(key, groups.len() - 1);
                    groups.len() - 1
                }
            };
            let g = &mut groups[gi];
            g.count += 1;
            addo(&mut g.amount, amount);
            addo(&mut g.tax, tax);
            addo(&mut total_amount, amount);
            addo(&mut total_tax, tax);
            Ok(())
        },
    )?;
    groups.sort_by(|a, b| collate::cmp_opt(a.name.as_deref(), b.name.as_deref()));
    let c = ctx.cols();
    let d = ctx.cfg.currency_decimals;
    let mut rep = Report::default();
    rep.columns = vec![c.text("category_name"), c.int("count"), c.money("total_amount"), c.money("total_tax_amount")];
    for g in &groups {
        let mut row = Row::new(ctx.exact);
        row.text("category_name", g.name.as_deref());
        row.int("count", g.count);
        row.dec("total_amount", g.amount, d);
        row.dec("total_tax_amount", g.tax, d);
        let mut raw = HashMap::default();
        raw.insert("category_name", g.name.clone().map(RawVal::Text).unwrap_or(RawVal::Null));
        raw.insert("total_amount", g.amount.map(RawVal::Dec).unwrap_or(RawVal::Null));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let mut s = Row::summary(ctx.exact);
    s.dec("expenses_total_amount", total_amount, d);
    s.dec("expenses_total_tax_amount", total_tax, d);
    rep.summary = Some(s.to_json());
    rep.summary_columns = vec![c.money("expenses_total_amount"), c.money("expenses_total_tax_amount")];
    rep.raw_summary.insert("expenses_total_amount", total_amount.map(RawVal::Dec).unwrap_or(RawVal::Null));
    Ok(rep)
}

/// "My Dashboard" (Radiance, C-038): per branch, completed sales from the start date 00:00 up to and including
/// midnight after the end date (BETWEEN start AND DATE_ADD(end, 1 DAY)): base price = SUM(cost x qty), sale price =
/// SUM(qty x price - qty x price x discount / 100) (every discount taken as a percent, no tax), profit
pub fn summary_dashboards(ctx: &Ctx) -> Result<Report, String> {
    let start = ctx.p.req("start_date")?;
    let end = ctx.p.req("end_date")?;
    let (lo, hi) = if crate::db::valid_date_text(&start) && crate::db::valid_date_text(&end) {
        (start.clone(), format!("{} 00:00:00", add_days(&end, 1)))
    } else if crate::db::valid_datetime_text(&start) && crate::db::valid_datetime_text(&end) {
        (start.clone(), format!("{}{}", add_days(&end[..10], 1), &end[10..]))
    } else {
        return Err(format!("dates must be YYYY-MM-DD (or YYYY-MM-DD HH:MM:SS): {} / {}", start, end));
    };
    let kinds = Kinds { dashboard: true, ..Kinds::default() };
    let facts = if crate::db::valid_date_text(&start) && crate::db::valid_date_text(&end) && ctx.use_rollup {
        // whole days start..end from the roll-ups (or live), and the sales at exactly midnight after the end, live
        let days = Range { lo: start.clone(), hi: add_days(&end, 1), hi_exclusive: true, start: start.clone(), end: end.clone() };
        let mut f = crate::rollup::facts_for(&ctx.src(), &ctx.cfg, &days, "s.sale_status = 0", kinds, false, true)?;
        let edge = Range { lo: hi.clone(), hi: hi.clone(), hi_exclusive: false, start: hi.clone(), end: hi.clone() };
        let loaded = crate::sales::load(&ctx.src(), &edge, "s.sale_status = 0", kinds.need())?;
        f.extend(Facts::from_loaded(&loaded, ctx.cfg.currency_decimals, kinds));
        f
    } else {
        let range = Range { lo: lo.clone(), hi: hi.clone(), hi_exclusive: false, start: start.clone(), end: end.clone() };
        let loaded = crate::sales::load(&ctx.src(), &range, "s.sale_status = 0", kinds.need())?;
        Facts::from_loaded(&loaded, ctx.cfg.currency_decimals, kinds)
    };
    let mut locations: HashMap<i64, Option<String>> = HashMap::default();
    ctx.each("SELECT location_id, location_name FROM stock_locations", |r| {
        locations.insert(r.get(0)?, r.get(1)?);
        Ok(())
    })?;
    struct G {
        name: Option<String>,
        base: Dec,
        sale: Dec,
    }
    let mut groups: BTreeMap<i64, G> = BTreeMap::new();
    let mut all_base: Option<Dec> = None;
    let mut all_sale: Option<Dec> = None;
    for f in &facts.dashboard {
        // INNER JOIN stock_locations ON item_location
        let Some(name) = locations.get(&f.location) else { continue };
        let (cost, sale) = (f.base, f.sale);
        let g = groups.entry(f.location).or_insert(G { name: name.clone(), base: Dec::new(0, 5), sale: Dec::new(0, 11) });
        g.base = g.base.add(cost);
        g.sale = g.sale.add(sale);
        all_base = Some(all_base.map(|x| x.add(cost)).unwrap_or(cost));
        all_sale = Some(all_sale.map(|x| x.add(sale)).unwrap_or(sale));
    }
    let c = ctx.cols();
    let d = ctx.cfg.currency_decimals;
    let mut rep = Report::default();
    rep.columns = vec![c.text("stock_location"), c.money("base_price"), c.money("sale_price"), c.money("profit")];
    for g in groups.values() {
        let mut row = Row::new(ctx.exact);
        row.text("stock_location", g.name.as_deref());
        row.dec("base_price", Some(g.base), d);
        row.dec("sale_price", Some(g.sale.at_scale(11)), d);
        row.dec("profit", Some(g.sale.sub(g.base).at_scale(11)), d);
        rep.raw_rows.push(HashMap::default());
        rep.rows.push(row.to_json());
    }
    let mut s = Row::summary(ctx.exact);
    s.dec("base_price", all_base, d);
    s.dec("sale_price", all_sale.map(|v| v.at_scale(11)), d);
    s.dec("profit", match (all_sale, all_base) {
        (Some(a), Some(b)) => Some(a.sub(b).at_scale(11)),
        _ => None,
    }, d);
    rep.summary = Some(s.to_json());
    rep.summary_columns = vec![c.money("base_price"), c.money("sale_price"), c.money("profit")];
    Ok(rep)
}
