//! Detailed_sales and the Specific_* reports: every one reads sales_items_temp (Sale::create_temp_table), lists the
//! sales (with each sale's lines and reward points) and sums them.

use super::Ctx;
use crate::collate;
use crate::db::{location, Range};
use crate::dec::Dec;
use crate::out::{Report, Row};
use crate::php::Num;
use crate::sales::{self, TempRow};
use serde_json::{Map, Value};
use crate::FxMap as HashMap;

/// Which temp rows a report keeps
fn keep(ctx: &Ctx, report: &str, r: &TempRow, filter: &Filter) -> bool {
    if !sales::sale_type_ok(&filter.sale_type, r.status, r.sale_type) {
        return false;
    }
    match report {
        "detailed_sales" => filter.location.map(|l| r.location == l).unwrap_or(true),
        "specific_customer" => {
            if r.customer_id != Some(filter.entity) {
                return false;
            }
            match filter.payment_type.as_str() {
                "all" => true,
                "invoices" => r.sale_type == 1,
                other => {
                    // like('payment_type', lang('sales_' . type)): a type OSPOS has no label for matches '%%'
                    let needle = ctx.labels.line(&format!("sales_{}", other)).unwrap_or("");
                    r.payment_type.as_deref().map(|p| collate::contains(p, needle)).unwrap_or(false)
                }
            }
        }
        "specific_employee" => r.employee_id == filter.entity,
        "specific_discount" => {
            r.discount.cmp_num(&filter.discount) != std::cmp::Ordering::Less && r.discount_type == filter.discount_type
        }
        "specific_supplier" => r.supplier_id == Some(filter.entity),
        _ => true,
    }
}

struct Filter {
    sale_type: String,
    location: Option<i64>,
    entity: i64,
    payment_type: String,
    discount: Dec,
    discount_type: i64,
}

fn filter(ctx: &Ctx, report: &str) -> Result<Filter, String> {
    let mut f = Filter {
        sale_type: ctx.sale_type(),
        location: None,
        entity: 0,
        payment_type: "all".into(),
        discount: Dec::zero(),
        discount_type: 0,
    };
    match report {
        "detailed_sales" => f.location = location(&ctx.p)?,
        "specific_customer" => {
            f.entity = ctx.p.int("customer_id")?;
            f.payment_type = ctx.p.str_or("payment_type", "all");
        }
        "specific_employee" => f.entity = ctx.p.int("employee_id")?,
        "specific_supplier" => f.entity = ctx.p.int("supplier_id")?,
        "specific_discount" => {
            let t = ctx.p.req("discount")?;
            f.discount = parse_dec(&t).ok_or_else(|| format!("discount is not a number: {}", t))?;
            f.discount_type = ctx.p.int("discount_type")?;
        }
        _ => {}
    }
    Ok(f)
}

fn parse_dec(t: &str) -> Option<Dec> {
    let t = t.trim();
    let (neg, body) = match t.strip_prefix('-') {
        Some(b) => (true, b),
        None => (false, t),
    };
    let (ip, fp) = body.split_once('.').unwrap_or((body, ""));
    if ip.is_empty() && fp.is_empty() || !ip.chars().all(|c| c.is_ascii_digit()) || !fp.chars().all(|c| c.is_ascii_digit()) {
        return None;
    }
    let v: i128 = format!("{}{}", if ip.is_empty() { "0" } else { ip }, fp).parse().ok()?;
    Some(Dec::new(if neg { -v } else { v }, fp.len() as u32))
}

/// A sale of the list: the sums of its kept lines
struct SaleSum {
    sale_id: i64,
    type_code: Option<String>,
    status: i64,
    sale_time: String,
    q: Dec,
    employee_name: Option<String>,
    customer_name: Option<String>,
    subtotal: Dec,
    tax: Dec,
    total: Dec,
    cost: Dec,
    profit: Dec,
    payment_type: Option<String>,
    comment: Option<String>,
}

fn max_i(a: &mut i64, b: i64) {
    if b > *a {
        *a = b;
    }
}

fn reward_rows(ctx: &Ctx, ids: &[i64]) -> Result<HashMap<i64, Vec<(f64, f64)>>, String> {
    let mut out: HashMap<i64, Vec<(f64, f64)>> = HashMap::default();
    if ids.is_empty() {
        return Ok(out);
    }
    let wanted: std::collections::HashSet<i64> = ids.iter().copied().collect();
    ctx.each("SELECT sale_id, used, earned FROM sales_reward_points ORDER BY sale_id, id", |r| {
        let id: i64 = r.get(0)?;
        if wanted.contains(&id) {
            out.entry(id).or_default().push((r.get(1)?, r.get(2)?));
        }
        Ok(())
    })?;
    Ok(out)
}

/// The multiple_locations() test and the location names (for "3 [Main]" in a detail line)
fn locations(ctx: &Ctx) -> Result<(bool, HashMap<i64, Option<String>>), String> {
    let mut names = HashMap::default();
    let mut active = 0;
    ctx.each("SELECT location_id, location_name, deleted FROM stock_locations", |r| {
        let id: i64 = r.get(0)?;
        let deleted: i64 = r.get(2)?;
        if deleted == 0 {
            active += 1;
        }
        names.insert(id, r.get(1)?);
        Ok(())
    })?;
    Ok((active > 1, names))
}

pub fn run(ctx: &Ctx, report: &str) -> Result<Report, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let f = filter(ctx, report)?;
    // the sale-level filters read only the sales they keep (a kept sale keeps every line: its details show them all)
    let mut conds: Vec<String> = Vec::new();
    let st = sales::sale_type_sql(&f.sale_type);
    if !st.is_empty() {
        conds.push(st);
    }
    match report {
        "specific_customer" => conds.push(format!("s.customer_id = {}", f.entity)),
        "specific_employee" => conds.push(format!("s.employee_id = {}", f.entity)),
        _ => {}
    }
    let temp = sales::temp_rows(&ctx.src(), &ctx.cfg, &range, &conds.join(" AND "))?;
    crate::prof("temp rows built");
    let d = ctx.cfg.currency_decimals;
    let td = ctx.cfg.tax_shown_decimals();
    let qd = ctx.cfg.quantity_decimals;

    // GROUP BY sale_id over the kept rows; the summary sums the same rows
    let mut sums: Vec<SaleSum> = Vec::new();
    let mut idx: HashMap<i64, usize> = HashMap::default();
    let z2 = Dec::new(0, 2);
    let z5 = Dec::new(0, 5);
    let mut total = (None::<Dec>, None::<Dec>, None::<Dec>, None::<Dec>, None::<Dec>);
    let addo = |a: &mut Option<Dec>, v: Dec| *a = Some(a.map(|x| x.add(v)).unwrap_or(v));
    for r in &temp {
        if !keep(ctx, report, r, &f) {
            continue;
        }
        let i = match idx.get(&r.sale_id) {
            Some(&i) => i,
            None => {
                sums.push(SaleSum {
                    sale_id: r.sale_id,
                    type_code: None,
                    status: r.status,
                    sale_time: r.sale_time.to_string(),
                    q: Dec::new(0, 3),
                    employee_name: None,
                    customer_name: None,
                    subtotal: z2,
                    tax: z2,
                    total: z2,
                    cost: z5,
                    profit: z5,
                    payment_type: None,
                    comment: None,
                });
                idx.insert(r.sale_id, sums.len() - 1);
                sums.len() - 1
            }
        };
        let s = &mut sums[i];
        collate::max_text(&mut s.type_code, Some(&r.type_code(&ctx.labels)));
        max_i(&mut s.status, r.status);
        if *r.sale_time > *s.sale_time {
            s.sale_time = r.sale_time.to_string();
        }
        s.q = s.q.add(r.q);
        collate::max_text(&mut s.employee_name, r.employee_name.as_deref());
        collate::max_text(&mut s.customer_name, r.customer_name.as_deref());
        s.subtotal = s.subtotal.add(r.subtotal);
        s.tax = s.tax.add(r.tax);
        s.total = s.total.add(r.total);
        s.cost = s.cost.add(r.cost);
        s.profit = s.profit.add(r.profit);
        collate::max_text(&mut s.payment_type, r.payment_type.as_deref());
        collate::max_text(&mut s.comment, r.comment.as_deref());
        addo(&mut total.0, r.subtotal);
        addo(&mut total.1, r.tax);
        addo(&mut total.2, r.total);
        addo(&mut total.3, r.cost);
        addo(&mut total.4, r.profit);
    }
    // ORDER BY MAX(sale_time) (equal times: MariaDB's own order; here by sale id)
    sums.sort_by(|a, b| a.sale_time.cmp(&b.sale_time).then(a.sale_id.cmp(&b.sale_id)));
    crate::prof("sales summed");

    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![c.int("id"), c.text("type_code"), c.datetime("sale_time"), c.quantity("quantity")];
    match report {
        "specific_customer" => rep.columns.push(c.text("employee_name")),
        "specific_employee" => rep.columns.push(c.text("customer_name")),
        _ => {
            rep.columns.push(c.text("employee_name"));
            rep.columns.push(c.text("customer_name"));
        }
    }
    rep.columns.extend(vec![
        c.money("subtotal"),
        c.money_tax("tax"),
        c.money("total"),
        c.money("cost"),
        c.money("profit"),
        c.text("payment_type"),
        c.text("comment"),
        c.int("sale_status"),
    ]);
    for s in &sums {
        let mut row = Row::new(ctx.exact);
        row.order(s.sale_time.clone());
        row.int("id", s.sale_id);
        row.text("type_code", s.type_code.as_deref());
        row.text("sale_time", Some(&s.sale_time));
        row.dec("quantity", Some(s.q), qd);
        if report != "specific_employee" {
            row.text("employee_name", s.employee_name.as_deref());
        }
        if report != "specific_customer" {
            row.text("customer_name", s.customer_name.as_deref());
        }
        row.dec("subtotal", Some(s.subtotal), d);
        row.dec("tax", Some(s.tax), td);
        row.dec("total", Some(s.total), d);
        row.dec("cost", Some(s.cost), d);
        if report == "detailed_sales" {
            // Reports::detailed_sales shows to_currency($row['total'] - $row['cost']): PHP floats (C-043)
            row.float("profit", s.total.to_f64() - s.cost.to_f64(), d);
        } else {
            row.dec("profit", Some(s.profit), d);
        }
        row.text("payment_type", s.payment_type.as_deref());
        row.text("comment", s.comment.as_deref());
        row.raw("sale_status", Value::from(s.status));
        rep.rows.push(row.to_json());
    }

    // each listed sale's lines: every line of the sale, whatever the filter
    crate::prof("rows made");
    let listed: std::collections::HashSet<i64> = sums.iter().map(|s| s.sale_id).collect();
    let (multi, loc_names) = locations(ctx)?;
    let defs = super::receivings::attribute_definitions(ctx, 2)?;
    let mut details: Vec<(String, Vec<String>)> = Vec::with_capacity(sums.len());
    rep.detail_columns = vec![
        c.text("name"),
        c.text("category"),
        c.text("item_number"),
        c.text("description"),
        c.quantity("quantity"),
        c.text("location_name"),
        c.money("subtotal"),
        c.money_tax("tax"),
        c.money("total"),
        c.money("cost"),
        c.money("profit"),
        c.discount("discount"),
        c.int("discount_type"),
    ];
    let mut by_sale: HashMap<i64, Vec<&TempRow>> = HashMap::default();
    for r in &temp {
        if listed.contains(&r.sale_id) {
            by_sale.entry(r.sale_id).or_default().push(r);
        }
    }
    let attrs = if report == "detailed_sales" && !defs.is_empty() {
        super::receivings::attribute_values(ctx, &defs, "sale_id", &listed)?
    } else {
        HashMap::default()
    };
    for s in &sums {
        let lines = by_sale.remove(&s.sale_id).unwrap_or_default();
        let mut out = Vec::new();
        if report == "detailed_sales" {
            // GROUP BY sale_id, item_id: the largest value of each column over the item's lines, by item
            let mut groups: Vec<(i64, Vec<&TempRow>)> = Vec::new();
            for r in lines {
                match groups.iter_mut().find(|g| g.0 == r.item_id) {
                    Some(g) => g.1.push(r),
                    None => groups.push((r.item_id, vec![r])),
                }
            }
            groups.sort_by_key(|g| g.0);
            for (item_id, rows) in groups {
                let mut name = None;
                let mut category = None;
                let mut item_number = None;
                let mut description = None;
                let mut q = rows[0].q;
                let mut location = rows[0].location;
                let (mut sub, mut tax, mut tot, mut cost, mut disc) =
                    (rows[0].subtotal, rows[0].tax, rows[0].total, rows[0].cost, rows[0].discount);
                let mut dtype = rows[0].discount_type;
                for r in &rows {
                    collate::max_text(&mut name, r.name.as_deref());
                    collate::max_text(&mut category, r.category.as_deref());
                    collate::max_text(&mut item_number, r.item_number.as_deref());
                    collate::max_text(&mut description, r.description.as_deref());
                    let mx = |a: &mut Dec, b: Dec| {
                        if b.cmp_num(a) == std::cmp::Ordering::Greater {
                            *a = b;
                        }
                    };
                    mx(&mut q, r.q);
                    mx(&mut sub, r.subtotal);
                    mx(&mut tax, r.tax);
                    mx(&mut tot, r.total);
                    mx(&mut cost, r.cost);
                    mx(&mut disc, r.discount);
                    max_i(&mut dtype, r.discount_type);
                    max_i(&mut location, r.location);
                }
                let mut row = Row::new(ctx.exact);
                row.text("name", name.as_deref());
                row.text("category", category.as_deref());
                row.text("item_number", item_number.as_deref());
                row.text("description", description.as_deref());
                row.dec("quantity", Some(q), qd);
                row.raw("item_location", Value::from(location));
                if multi {
                    let n = loc_names.get(&location).cloned().flatten();
                    row.text("location_name", Some(n.as_deref().unwrap_or("")));
                }
                row.dec("subtotal", Some(sub), d);
                row.dec("tax", Some(tax), td);
                row.dec("total", Some(tot), d);
                row.dec("cost", Some(cost), d);
                row.float("profit", tot.to_f64() - cost.to_f64(), d);
                put_discount(&mut row, disc, dtype, d);
                if !defs.is_empty() {
                    let a = attrs.get(&(s.sale_id, item_id)).cloned().unwrap_or_default();
                    row.raw("attributes", Value::Object(a));
                }
                out.push(row.to_json());
            }
        } else {
            for r in lines {
                let mut row = Row::new(ctx.exact);
                row.text("name", r.name.as_deref());
                row.text("category", r.category.as_deref());
                row.text("item_number", r.item_number.as_deref());
                row.text("description", r.description.as_deref());
                row.dec("quantity", Some(r.q), qd);
                row.dec("subtotal", Some(r.subtotal), d);
                row.dec("tax", Some(r.tax), td);
                row.dec("total", Some(r.total), d);
                row.dec("cost", Some(r.cost), d);
                row.dec("profit", Some(r.profit), d);
                put_discount(&mut row, r.discount, r.discount_type, d);
                out.push(row.to_json());
            }
        }
        details.push((s.sale_id.to_string(), out));
    }
    rep.details = Some(details);
    crate::prof("details made");
    let ids: Vec<i64> = sums.iter().map(|s| s.sale_id).collect();
    let rewards = reward_rows(ctx, &ids)?;
    if !rewards.is_empty() {
        let mut m = Map::new();
        for (id, list) in rewards {
            let rows: Vec<Value> = list
                .iter()
                .map(|(used, earned)| {
                    let mut r = Map::new();
                    r.insert("used".into(), Value::String(crate::php::float_text(*used)));
                    r.insert("earned".into(), Value::String(crate::php::float_text(*earned)));
                    Value::Object(r)
                })
                .collect();
            m.insert(id.to_string(), Value::Array(rows));
        }
        rep.rewards = Some(m);
    }
    let mut srow = Row::summary(ctx.exact);
    srow.dec("subtotal", total.0, d);
    srow.dec("tax", total.1, d);
    srow.dec("total", total.2, d);
    srow.dec("cost", total.3, d);
    srow.dec("profit", total.4, d);
    super::summary::put_after_tax(&mut srow, total.4, total.1, d);
    rep.summary = Some(srow.to_json());
    rep.summary_columns = super::summary::summary_cols(ctx);
    Ok(rep)
}

/// A line discount as OSPOS shows it: "10.00%" (the stored value) for a percent, to_currency for a fixed amount
fn put_discount(row: &mut Row, disc: Dec, dtype: i64, d: u32) {
    if dtype == 0 {
        row.plain("discount", Some(disc), 2);
    } else {
        row.dec("discount", Some(disc), d);
    }
    row.raw("discount_type", Value::from(dtype));
}

/// Specific_supplier: the supplier's items sold in the range, one row per item (GROUP BY item_id), in the order
/// of the item's first sale (ORDER BY sale_id, the first row of the group)
pub fn specific_supplier(ctx: &Ctx) -> Result<Report, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let f = filter(ctx, "specific_supplier")?;
    let temp = sales::temp_rows(&ctx.src(), &ctx.cfg, &range, &sales::sale_type_sql(&f.sale_type))?;
    let d = ctx.cfg.currency_decimals;
    let td = ctx.cfg.tax_shown_decimals();
    let qd = ctx.cfg.quantity_decimals;
    struct ItemSum {
        first_sale: i64,
        item_id: i64,
        type_code: Option<String>,
        status: i64,
        sale_time: String,
        name: Option<String>,
        category: Option<String>,
        item_number: Option<String>,
        q: Dec,
        subtotal: Dec,
        tax: Dec,
        total: Dec,
        cost: Dec,
        profit: Dec,
        dtype: i64,
        disc: Dec,
    }
    let mut items: Vec<ItemSum> = Vec::new();
    let mut idx: HashMap<i64, usize> = HashMap::default();
    let mut total = (None::<Dec>, None::<Dec>, None::<Dec>, None::<Dec>, None::<Dec>);
    let addo = |a: &mut Option<Dec>, v: Dec| *a = Some(a.map(|x| x.add(v)).unwrap_or(v));
    for r in &temp {
        if !keep(ctx, "specific_supplier", r, &f) {
            continue;
        }
        let i = match idx.get(&r.item_id) {
            Some(&i) => i,
            None => {
                items.push(ItemSum {
                    first_sale: r.sale_id,
                    item_id: r.item_id,
                    type_code: None,
                    status: r.status,
                    sale_time: r.sale_time.to_string(),
                    name: None,
                    category: None,
                    item_number: None,
                    q: Dec::new(0, 3),
                    subtotal: Dec::new(0, 2),
                    tax: Dec::new(0, 2),
                    total: Dec::new(0, 2),
                    cost: Dec::new(0, 5),
                    profit: Dec::new(0, 5),
                    dtype: r.discount_type,
                    disc: r.discount,
                });
                idx.insert(r.item_id, items.len() - 1);
                items.len() - 1
            }
        };
        let s = &mut items[i];
        collate::max_text(&mut s.type_code, Some(&r.type_code(&ctx.labels)));
        max_i(&mut s.status, r.status);
        if *r.sale_time > *s.sale_time {
            s.sale_time = r.sale_time.to_string();
        }
        collate::max_text(&mut s.name, r.name.as_deref());
        collate::max_text(&mut s.category, r.category.as_deref());
        collate::max_text(&mut s.item_number, r.item_number.as_deref());
        s.q = s.q.add(r.q);
        s.subtotal = s.subtotal.add(r.subtotal);
        s.tax = s.tax.add(r.tax);
        s.total = s.total.add(r.total);
        s.cost = s.cost.add(r.cost);
        s.profit = s.profit.add(r.profit);
        max_i(&mut s.dtype, r.discount_type);
        if r.discount.cmp_num(&s.disc) == std::cmp::Ordering::Greater {
            s.disc = r.discount;
        }
        addo(&mut total.0, r.subtotal);
        addo(&mut total.1, r.tax);
        addo(&mut total.2, r.total);
        addo(&mut total.3, r.cost);
        addo(&mut total.4, r.profit);
    }
    items.sort_by(|a, b| a.first_sale.cmp(&b.first_sale).then(a.item_id.cmp(&b.item_id)));
    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![
        c.int("id"),
        c.text("type_code"),
        c.datetime("sale_time"),
        c.text("name"),
        c.text("category"),
        c.text("item_number"),
        c.quantity("quantity"),
        c.money("subtotal"),
        c.money_tax("tax"),
        c.money("total"),
        c.money("cost"),
        c.money("profit"),
        c.discount("discount"),
        c.int("discount_type"),
    ];
    for s in &items {
        let mut row = Row::new(ctx.exact);
        row.order(collate::num_key(s.first_sale as i128));
        row.int("id", s.first_sale);
        row.text("type_code", s.type_code.as_deref());
        row.text("sale_time", Some(&s.sale_time));
        row.text("name", s.name.as_deref());
        row.text("category", s.category.as_deref());
        row.text("item_number", s.item_number.as_deref());
        row.dec("quantity", Some(s.q), qd);
        row.dec("subtotal", Some(s.subtotal), d);
        row.dec("tax", Some(s.tax), td);
        row.dec("total", Some(s.total), d);
        row.dec("cost", Some(s.cost), d);
        row.dec("profit", Some(s.profit), d);
        put_discount(&mut row, s.disc, s.dtype, d);
        rep.rows.push(row.to_json());
    }
    let mut srow = Row::summary(ctx.exact);
    srow.dec("subtotal", total.0, d);
    srow.dec("tax", total.1, d);
    srow.dec("total", total.2, d);
    srow.dec("cost", total.3, d);
    srow.dec("profit", total.4, d);
    super::summary::put_after_tax(&mut srow, total.4, total.1, d);
    rep.summary = Some(srow.to_json());
    rep.summary_columns = super::summary::summary_cols(ctx);
    let _ = Num::Int(0);
    Ok(rep)
}
