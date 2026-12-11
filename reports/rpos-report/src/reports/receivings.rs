//! Detailed_receivings (models/reports/Detailed_receivings.php over Receiving::create_temp_table), and the item
//! attributes the detailed reports append to their lines.

use super::Ctx;
use crate::collate;
use crate::db::{location, locations, Range};
use crate::dec::Dec;
use crate::out::{Report, Row};
use crate::sales::{m2, q3};
use serde_json::{Map, Value};
use crate::FxMap as HashMap;
use std::collections::HashSet;

/// One row of receivings_items_temp (one receiving line)
struct RecvRow {
    receiving_id: i64,
    item_id: i64,
    receiving_time: String,
    comment: Option<String>,
    location: i64,
    reference: Option<String>,
    payment_type: Option<String>,
    employee_id: i64,
    supplier_id: Option<i64>,
    q: Dec,
    receiving_quantity: Dec,
    discount: Dec,
    discount_type: i64,
    total: Dec,
    profit: Dec,
    name: Option<String>,
    item_number: Option<String>,
    category: Option<String>,
}

pub fn run(ctx: &Ctx) -> Result<Report, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let loc = location(&ctx.p)?;
    // the person's own locations, when they hold only some: their "All" is all of theirs
    let only = locations(&ctx.p)?;
    let rtype = ctx.p.str_or("receiving_type", "all");
    let hundred = Dec::new(100, 0);
    let sql = format!(
        "SELECT ri.receiving_id, ri.item_id, ri.line, r.receiving_time, r.comment, ri.item_location, r.reference, r.payment_type,
                r.employee_id, r.supplier_id, ri.quantity_purchased, ri.receiving_quantity, ri.item_cost_price,
                ri.item_unit_price, ri.discount, ri.discount_type, i.name, i.item_number, i.category
         FROM receivings_items ri JOIN receivings r ON r.receiving_id = ri.receiving_id JOIN items i ON i.item_id = ri.item_id
         WHERE {} AND r.receiving_id <= {} ORDER BY ri.receiving_id, ri.item_id, ri.line",
        range.sql("r.receiving_time"),
        ctx.fence.receiving
    );
    let mut temp: Vec<RecvRow> = Vec::new();
    ctx.each(&sql, |r| {
        let q = q3(r.get(10)?);
        let rq = q3(r.get(11)?);
        let cost_price = m2(r.get(12)?);
        let price = m2(r.get(13)?);
        let discount = m2(r.get(14)?);
        let discount_type: i64 = r.get(15)?;
        // the receiving's total uses the selling price (Radiance, golden master behaviour 30)
        let gross = price.mul(q).mul(rq);
        let total = if discount_type == 0 {
            gross.sub(gross.mul(discount).div(hundred, 4).unwrap())
        } else {
            gross.sub(discount)
        };
        let profit = total.sub(cost_price.mul(q));
        temp.push(RecvRow {
            receiving_id: r.get(0)?,
            item_id: r.get(1)?,
            receiving_time: r.get(3)?,
            comment: r.get(4)?,
            location: r.get(5)?,
            reference: r.get(6)?,
            payment_type: r.get(7)?,
            employee_id: r.get(8)?,
            supplier_id: r.get(9)?,
            q,
            receiving_quantity: rq,
            discount,
            discount_type,
            total,
            profit,
            name: r.get(16)?,
            item_number: r.get(17)?,
            category: r.get(18)?,
        });
        Ok(())
    })?;
    // the people and suppliers the summary joins (INNER JOIN people on the employee, LEFT JOIN suppliers)
    let mut people: HashMap<i64, String> = HashMap::default();
    ctx.each("SELECT person_id, first_name, last_name FROM people", |r| {
        let f: String = r.get(1)?;
        let l: String = r.get(2)?;
        people.insert(r.get(0)?, format!("{} {}", f, l));
        Ok(())
    })?;
    let mut suppliers: HashMap<i64, String> = HashMap::default();
    ctx.each("SELECT person_id, company_name FROM suppliers", |r| {
        suppliers.insert(r.get(0)?, r.get(1)?);
        Ok(())
    })?;

    struct Sum {
        id: i64,
        time: String,
        q: Dec,
        employee: Option<String>,
        supplier: Option<String>,
        total: Dec,
        profit: Dec,
        payment_type: Option<String>,
        comment: Option<String>,
        reference: Option<String>,
    }
    let mut sums: Vec<Sum> = Vec::new();
    let mut idx: HashMap<i64, usize> = HashMap::default();
    let mut grand: Option<Dec> = None;
    for r in &temp {
        let loc_ok = loc.map(|l| r.location == l).unwrap_or(true) && only.as_ref().map(|ids| ids.contains(&r.location)).unwrap_or(true);
        // getSummaryData: SUM(total) over the lines its filters keep (requisitions: quantity 0)
        let sum_ok = loc_ok
            && match rtype.as_str() {
                "receiving" => r.q.signum() > 0,
                "returns" => r.q.signum() < 0,
                "requisitions" => r.q.is_zero(),
                _ => true,
            };
        if sum_ok {
            grand = Some(grand.map(|g| g.add(r.total)).unwrap_or(r.total));
        }
        let row_ok = loc_ok
            && match rtype.as_str() {
                "receiving" => r.q.signum() > 0,
                "returns" => r.q.signum() < 0,
                _ => true,
            };
        let employee = match people.get(&r.employee_id) {
            Some(n) => n.clone(),
            None => continue, // INNER JOIN people
        };
        if !row_ok {
            continue;
        }
        let i = match idx.get(&r.receiving_id) {
            Some(&i) => i,
            None => {
                sums.push(Sum {
                    id: r.receiving_id,
                    time: r.receiving_time.clone(),
                    q: Dec::new(0, 3),
                    employee: None,
                    supplier: None,
                    total: Dec::new(0, 14),
                    profit: Dec::new(0, 14),
                    payment_type: None,
                    comment: None,
                    reference: None,
                });
                idx.insert(r.receiving_id, sums.len() - 1);
                sums.len() - 1
            }
        };
        let s = &mut sums[i];
        if r.receiving_time > s.time {
            s.time = r.receiving_time.clone();
        }
        s.q = s.q.add(r.q);
        collate::max_text(&mut s.employee, Some(&employee));
        let sup = r.supplier_id.and_then(|id| suppliers.get(&id)).map(|s| s.as_str());
        collate::max_text(&mut s.supplier, sup);
        s.total = s.total.add(r.total);
        s.profit = s.profit.add(r.profit);
        collate::max_text(&mut s.payment_type, r.payment_type.as_deref());
        collate::max_text(&mut s.comment, r.comment.as_deref());
        collate::max_text(&mut s.reference, r.reference.as_deref());
    }
    if rtype == "requisitions" {
        sums.retain(|s| s.q.is_zero()); // HAVING items_purchased = 0
    }
    sums.sort_by_key(|s| s.id);

    let c = ctx.cols();
    let d = ctx.cfg.currency_decimals;
    let qd = ctx.cfg.quantity_decimals;
    let mut rep = Report::default();
    rep.columns = vec![
        c.int("id"),
        c.datetime("receiving_time"),
        c.quantity("quantity"),
        c.text("employee_name"),
        c.text("supplier_name"),
        c.money("total"),
        c.money("profit"),
        c.text("payment_type"),
        c.text("reference"),
        c.text("comment"),
    ];
    for s in &sums {
        let mut row = Row::new(ctx.exact);
        row.int("id", s.id);
        row.text("receiving_time", Some(&s.time));
        row.dec("quantity", Some(s.q), qd);
        row.text("employee_name", s.employee.as_deref());
        row.text("supplier_name", s.supplier.as_deref());
        row.dec("total", Some(s.total), d);
        row.dec("profit", Some(s.profit), d);
        row.text("payment_type", s.payment_type.as_deref());
        row.text("reference", s.reference.as_deref());
        row.text("comment", s.comment.as_deref());
        rep.rows.push(row.to_json());
    }
    // the lines of each listed receiving: GROUP BY receiving_id, item_id (the largest value of each column)
    let listed: HashSet<i64> = sums.iter().map(|s| s.id).collect();
    let defs = attribute_definitions(ctx, 4)?;
    let attrs = if defs.is_empty() { HashMap::default() } else { attribute_values(ctx, &defs, "receiving_id", &listed)? };
    let (multi, names) = {
        let mut names: HashMap<i64, Option<String>> = HashMap::default();
        let mut active = 0;
        ctx.each("SELECT location_id, location_name, deleted FROM stock_locations", |r| {
            let deleted: i64 = r.get(2)?;
            if deleted == 0 {
                active += 1;
            }
            names.insert(r.get(0)?, r.get(1)?);
            Ok(())
        })?;
        (active > 1, names)
    };
    rep.detail_columns = vec![
        c.text("item_number"),
        c.text("name"),
        c.text("category"),
        c.quantity("quantity"),
        c.quantity("receiving_quantity"),
        c.text("location_name"),
        c.money("total"),
        c.discount("discount"),
        c.int("discount_type"),
    ];
    let mut details: Vec<(String, Vec<String>)> = Vec::new();
    let mut by: HashMap<i64, Vec<&RecvRow>> = HashMap::default();
    for r in &temp {
        if listed.contains(&r.receiving_id) {
            by.entry(r.receiving_id).or_default().push(r);
        }
    }
    for s in &sums {
        let lines = by.remove(&s.id).unwrap_or_default();
        let mut groups: Vec<(i64, Vec<&RecvRow>)> = Vec::new();
        for r in lines {
            match groups.iter_mut().find(|g| g.0 == r.item_id) {
                Some(g) => g.1.push(r),
                None => groups.push((r.item_id, vec![r])),
            }
        }
        groups.sort_by_key(|g| g.0);
        let mut out = Vec::new();
        for (item_id, rows) in groups {
            let mut name = None;
            let mut number = None;
            let mut category = None;
            let mut q = rows[0].q;
            let mut rq = rows[0].receiving_quantity;
            let mut total = rows[0].total;
            let mut disc = rows[0].discount;
            let mut dtype = rows[0].discount_type;
            let mut location = rows[0].location;
            for r in &rows {
                collate::max_text(&mut name, r.name.as_deref());
                collate::max_text(&mut number, r.item_number.as_deref());
                collate::max_text(&mut category, r.category.as_deref());
                let mx = |a: &mut Dec, b: Dec| {
                    if b.cmp_num(a) == std::cmp::Ordering::Greater {
                        *a = b;
                    }
                };
                mx(&mut q, r.q);
                mx(&mut rq, r.receiving_quantity);
                mx(&mut total, r.total);
                mx(&mut disc, r.discount);
                if r.discount_type > dtype {
                    dtype = r.discount_type;
                }
                if r.location > location {
                    location = r.location;
                }
            }
            let mut row = Row::new(ctx.exact);
            row.text("item_number", number.as_deref());
            row.text("name", name.as_deref());
            row.text("category", category.as_deref());
            row.dec("quantity", Some(q), qd);
            row.dec("receiving_quantity", Some(rq), qd);
            row.raw("item_location", Value::from(location));
            if multi {
                let n = names.get(&location).cloned().flatten();
                row.text("location_name", Some(n.as_deref().unwrap_or("")));
            }
            row.dec("total", Some(total), d);
            if dtype == 0 {
                row.plain("discount", Some(disc), 2);
            } else {
                row.dec("discount", Some(disc), d);
            }
            row.raw("discount_type", Value::from(dtype));
            if !defs.is_empty() {
                let a = attrs.get(&(s.id, item_id)).cloned().unwrap_or_default();
                row.raw("attributes", Value::Object(a));
            }
            out.push(row.to_json());
        }
        details.push((s.id.to_string(), out));
    }
    rep.details = Some(details);
    let mut srow = Row::summary(ctx.exact);
    srow.dec("total", grand, d);
    rep.summary = Some(srow.to_json());
    rep.summary_columns = vec![c.money("total")];
    Ok(rep)
}

/// Attribute::get_definitions_by_flags: the definitions shown in sales (flag 2) or receivings (4), not deleted, not
/// groups, by id
pub fn attribute_definitions(ctx: &Ctx, flag: i64) -> Result<Vec<(i64, String, String)>, String> {
    let mut defs = Vec::new();
    ctx.each(
        &format!(
            "SELECT definition_id, definition_name, definition_type FROM attribute_definitions
             WHERE (definition_flags & {flag}) <> 0 AND deleted = 0 AND definition_type <> 'GROUP' ORDER BY definition_id"
        ),
        |r| {
            defs.push((r.get(0)?, r.get(1)?, r.get(2)?));
            Ok(())
        },
    )?;
    Ok(defs)
}

/// The attribute values of the detail lines, keyed (sale or receiving, item): definition id -> value text, as
/// expand_attribute_values() reads the GROUP_CONCAT (only the text before a value's first '_' survives)
pub fn attribute_values(
    ctx: &Ctx,
    defs: &[(i64, String, String)],
    link_col: &str,
    ids: &HashSet<i64>,
) -> Result<HashMap<(i64, i64), Map<String, Value>>, String> {
    let def_ids: Vec<String> = defs.iter().map(|d| d.0.to_string()).collect();
    let fmt = date_format_mysql(ctx.cfg.get("dateformat").unwrap_or("m/d/Y"));
    let mut raw: HashMap<(i64, i64), Vec<(i64, Option<String>, Option<String>, Option<i64>)>> = HashMap::default();
    ctx.each(
        &format!(
            "SELECT l.{link_col}, l.item_id, l.definition_id, v.attribute_value, v.attribute_date, v.attribute_decimal
             FROM attribute_links l LEFT JOIN attribute_values v ON v.attribute_id = l.attribute_id
             WHERE l.{link_col} IS NOT NULL AND l.definition_id IN ({})",
            def_ids.join(",")
        ),
        |r| {
            let id: i64 = r.get(0)?;
            if ids.contains(&id) {
                let item: Option<i64> = r.get(1)?;
                if let Some(item) = item {
                    raw.entry((id, item)).or_default().push((r.get(2)?, r.get(3)?, r.get(4)?, r.get(5)?));
                }
            }
            Ok(())
        },
    )?;
    let mut out = HashMap::default();
    for (key, mut list) in raw {
        list.sort_by_key(|x| x.0);
        let mut indexed: HashMap<String, String> = HashMap::default();
        let mut put = |text: String| {
            let parts: Vec<&str> = text.split('_').collect();
            if parts.len() > 1 {
                indexed.insert(parts[0].to_string(), parts[1].to_string());
            }
        };
        for (def, text, _, _) in &list {
            if let Some(t) = text {
                put(format!("{}_{}", def, t));
            }
        }
        for (def, _, date, _) in &list {
            if let Some(dt) = date {
                put(format!("{}_{}", def, format_date(dt, &fmt)));
            }
        }
        for (def, _, _, dec) in &list {
            if let Some(v) = dec {
                put(format!("{}_{}", def, Dec::from_scaled(*v, 3).text()));
            }
        }
        let mut m = Map::new();
        for (id, _, _) in defs {
            if let Some(v) = indexed.get(&id.to_string()) {
                m.insert(id.to_string(), Value::String(v.clone()));
            }
        }
        out.insert(key, m);
    }
    Ok(out)
}

/// dateformat_mysql(): the shop's PHP date format as a MySQL DATE_FORMAT pattern (only the parts the report maps)
fn date_format_mysql(php: &str) -> Vec<char> {
    php.chars().collect()
}

fn format_date(date: &str, php: &[char]) -> String {
    let y = date.get(0..4).unwrap_or("0000");
    let m = date.get(5..7).unwrap_or("00");
    let d = date.get(8..10).unwrap_or("00");
    let mut s = String::new();
    for c in php {
        match c {
            'Y' => s.push_str(y),
            'y' => s.push_str(&y[2..]),
            'm' => s.push_str(m),
            'd' => s.push_str(d),
            'n' => s.push_str(m.trim_start_matches('0')),
            'j' => s.push_str(d.trim_start_matches('0')),
            other => s.push(*other),
        }
    }
    s
}
