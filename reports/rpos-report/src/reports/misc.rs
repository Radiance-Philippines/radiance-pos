//! Summary_discounts, Summary_expenses_categories and Radiance's Summary_dashboards ("My Dashboard").

use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::db::{add_days, Range};
use crate::dec::Dec;
use crate::out::{RawVal, Report, Row};
use crate::sales::{m2, q3};
use std::collections::{BTreeMap, HashMap};

/// Per discount value (lines with a discount above 0 of the chosen type): the count of lines and the total, which
/// is SUM(discount) for fixed discounts and SUM(unit price) x discount / 100 for percent discounts (OSPOS ignores
/// the quantity there).
pub fn summary_discounts(ctx: &Ctx) -> Result<Report, String> {
    let b = summary::base(ctx)?;
    let dt = ctx.p.str_or("discount_type", "0");
    let fixed = match dt.trim() {
        "1" => true,
        "0" => false,
        other => return Err(format!("discount_type must be 0 (percent) or 1 (fixed), not {}", other)),
    };
    let cond = summary::where_sql(ctx, &b, &Where::Common)?;
    let sql = format!(
        "SELECT si.discount, si.item_unit_price FROM sales_items si JOIN sales s ON s.sale_id = si.sale_id
         WHERE {cond} AND si.discount_type = {} AND si.discount > 0",
        if fixed { 1 } else { 0 }
    );
    let mut groups: BTreeMap<i64, (i64, Dec)> = BTreeMap::new();
    ctx.each(&sql, |r| {
        let disc: i64 = r.get(0)?;
        let price: i64 = r.get(1)?;
        let e = groups.entry(disc).or_insert((0, Dec::new(0, 2)));
        e.0 += 1;
        e.1 = e.1.add(if fixed { m2(disc) } else { m2(price) });
        Ok(())
    })?;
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
            sum.mul(m2(*disc)).div(Dec::new(1000, 1), 4).unwrap()
        };
        let text = if fixed {
            format!("{}{}", ctx.cfg.currency_symbol, m2(*disc).text())
        } else {
            format!("{}%", m2(*disc).text())
        };
        row.dec("total", Some(total), d);
        row.text("discount", Some(&text));
        row.int("count", *count);
        let mut raw = HashMap::new();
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
    let mut index: HashMap<Option<Vec<u16>>, usize> = HashMap::new();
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
        let mut raw = HashMap::new();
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
    let sql = format!(
        "SELECT si.item_location, l.location_name, si.quantity_purchased, si.item_unit_price, si.discount, si.item_cost_price
         FROM sales_items si JOIN sales s ON si.sale_id = s.sale_id JOIN stock_locations l ON si.item_location = l.location_id
         WHERE s.sale_status = 0 AND s.sale_time >= '{}' AND s.sale_time <= '{}'
         ORDER BY si.sale_id, si.item_id, si.line",
        lo.replace('\'', "''"),
        hi.replace('\'', "''")
    );
    struct G {
        name: Option<String>,
        base: Dec,
        sale: Dec,
    }
    let mut groups: BTreeMap<i64, G> = BTreeMap::new();
    let mut all_base: Option<Dec> = None;
    let mut all_sale: Option<Dec> = None;
    let hundred = Dec::new(100, 0);
    ctx.each(&sql, |r| {
        let loc: i64 = r.get(0)?;
        let name: Option<String> = r.get(1)?;
        let q = q3(r.get(2)?);
        let p = m2(r.get(3)?);
        let disc = m2(r.get(4)?);
        let cost = m2(r.get(5)?).mul(q);
        let qp = q.mul(p);
        let sale = qp.sub(qp.mul(disc.div(hundred, 4).unwrap()));
        let g = groups.entry(loc).or_insert(G { name, base: Dec::new(0, 5), sale: Dec::new(0, 11) });
        g.base = g.base.add(cost);
        g.sale = g.sale.add(sale);
        all_base = Some(all_base.map(|x| x.add(cost)).unwrap_or(cost));
        all_sale = Some(all_sale.map(|x| x.add(sale)).unwrap_or(sale));
        Ok(())
    })?;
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
        rep.raw_rows.push(HashMap::new());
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
