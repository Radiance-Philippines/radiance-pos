//! Inventory_low, Inventory_summary and Radiance's Inventory_rating ("Item ratings", C-040).

use super::Ctx;
use crate::collate;
use crate::db::{add_days, location, locations, locations_sql};
use crate::dec::Dec;
use crate::out::{Report, Row};
use crate::php;
use crate::sales::{m2, q3};
use serde_json::Value;
use crate::FxMap as HashMap;

fn name_sql(ctx: &Ctx) -> &'static str {
    if ctx.cfg.multi_pack {
        "i.name || ' | ' || i.pack_name"
    } else {
        "i.name"
    }
}

/// Items (stock items, not deleted) at or below their reorder level, per location that is not deleted (of the person's
/// `locations` when sent), by name
pub fn low(ctx: &Ctx) -> Result<Report, String> {
    let sql = format!(
        "SELECT {}, i.item_number, q.quantity, i.reorder_level, l.location_name, i.name, i.item_id, l.location_id
         FROM items i JOIN item_quantities q ON i.item_id = q.item_id JOIN stock_locations l ON q.location_id = l.location_id
         WHERE i.deleted = 0 AND i.stock_type = 0 AND q.quantity <= i.reorder_level AND l.deleted = 0{}",
        name_sql(ctx),
        locations_sql("l.location_id", &locations(&ctx.p)?)
    );
    struct R {
        name: Option<String>,
        number: Option<String>,
        q: Dec,
        reorder: Dec,
        location: Option<String>,
        sort: String,
        tie: (i64, i64),
    }
    let mut rows: Vec<R> = Vec::new();
    ctx.each(&sql, |r| {
        rows.push(R {
            name: r.get(0)?,
            number: r.get(1)?,
            q: q3(r.get(2)?),
            reorder: q3(r.get(3)?),
            location: r.get(4)?,
            sort: r.get(5)?,
            tie: (r.get(6)?, r.get(7)?),
        });
        Ok(())
    })?;
    rows.sort_by(|a, b| collate::cmp(&a.sort, &b.sort).then(a.tie.cmp(&b.tie)));
    let c = ctx.cols();
    let qd = ctx.cfg.quantity_decimals;
    let mut rep = Report::default();
    rep.columns = vec![c.text("item_name"), c.text("item_number"), c.quantity("quantity"), c.quantity("reorder_level"), c.text("location_name")];
    for r in &rows {
        let mut row = Row::new(ctx.exact);
        row.order(collate::hex_key(&r.sort));
        row.text("item_name", r.name.as_deref());
        row.text("item_number", r.number.as_deref());
        row.dec("quantity", Some(r.q), qd);
        row.dec("reorder_level", Some(r.reorder), qd);
        row.text("location_name", r.location.as_deref());
        rep.rows.push(row.to_json());
    }
    rep.summary = Some("{}".to_string());
    Ok(rep)
}

/// Stock items per location with cost x quantity; the totals are summed by PHP in floats (Inventory_summary::
/// getSummaryData) and shown after PHP turned them into text (14 digits)
pub fn summary(ctx: &Ctx) -> Result<Report, String> {
    let mut cond = String::from("i.deleted = 0 AND i.stock_type = 0 AND l.deleted = 0");
    match ctx.p.str_or("item_count", "all").as_str() {
        "zero_and_less" => cond.push_str(" AND q.quantity <= 0"),
        "more_than_zero" => cond.push_str(" AND q.quantity > 0"),
        _ => {}
    }
    if let Some(loc) = location(&ctx.p)? {
        cond.push_str(&format!(" AND l.location_id = {}", loc));
    }
    cond.push_str(&locations_sql("l.location_id", &locations(&ctx.p)?));
    let sql = format!(
        "SELECT {}, i.item_number, i.category, q.quantity, i.reorder_level, l.location_name, i.cost_price, i.unit_price,
                i.name, i.qty_per_pack, i.item_id, l.location_id
         FROM items i JOIN item_quantities q ON i.item_id = q.item_id JOIN stock_locations l ON q.location_id = l.location_id
         WHERE {cond}",
        name_sql(ctx)
    );
    struct R {
        name: Option<String>,
        number: Option<String>,
        category: Option<String>,
        q: Dec,
        reorder: Dec,
        location: Option<String>,
        cost: Dec,
        price: Dec,
        sort: String,
        pack: i64,
        tie: (i64, i64),
    }
    let mut rows: Vec<R> = Vec::new();
    ctx.each(&sql, |r| {
        rows.push(R {
            name: r.get(0)?,
            number: r.get(1)?,
            category: r.get(2)?,
            q: q3(r.get(3)?),
            reorder: q3(r.get(4)?),
            location: r.get(5)?,
            cost: m2(r.get(6)?),
            price: m2(r.get(7)?),
            sort: r.get(8)?,
            pack: r.get(9)?,
            tie: (r.get(10)?, r.get(11)?),
        });
        Ok(())
    })?;
    // ORDER BY items.name, items.qty_per_pack
    rows.sort_by(|a, b| collate::cmp(&a.sort, &b.sort).then(a.pack.cmp(&b.pack)).then(a.tie.cmp(&b.tie)));
    let c = ctx.cols();
    let d = ctx.cfg.currency_decimals;
    let qd = ctx.cfg.quantity_decimals;
    let mut rep = Report::default();
    rep.columns = vec![
        c.text("item_name"),
        c.text("item_number"),
        c.text("category"),
        c.quantity("quantity"),
        c.quantity("reorder_level"),
        c.text("location_name"),
        c.money("cost_price"),
        c.money("unit_price"),
        c.money("subtotal"),
    ];
    // PHP: $return['total_quantity'] += $input['quantity'] ... starting from int 0
    let mut tq = php::Num::Int(0);
    let mut tv = php::Num::Int(0);
    let mut tr = php::Num::Int(0);
    let add = |a: php::Num, b: f64| php::Num::Float(a.as_f64() + b);
    for r in &rows {
        let value = r.cost.mul(r.q);
        let mut row = Row::new(ctx.exact);
        row.order(format!("{}\u{1}{}", collate::hex_key(&r.sort), collate::num_key(r.pack as i128)));
        row.text("item_name", r.name.as_deref());
        row.text("item_number", r.number.as_deref());
        row.text("category", r.category.as_deref());
        row.dec("quantity", Some(r.q), qd);
        row.dec("reorder_level", Some(r.reorder), qd);
        row.text("location_name", r.location.as_deref());
        row.dec("cost_price", Some(r.cost), d);
        row.dec("unit_price", Some(r.price), d);
        row.dec("subtotal", Some(value), d);
        rep.rows.push(row.to_json());
        tq = add(tq, r.q.to_f64());
        tv = add(tv, value.to_f64());
        tr = add(tr, r.price.to_f64() * r.q.to_f64());
    }
    let forecast = php::Num::Float(tr.as_f64() - tv.as_f64());
    let forecast = if rows.is_empty() { php::Num::Int(0) } else { forecast };
    // xss_clean turns each total into PHP's text of it (14 digits); the page echoes total_quantity as that text
    let via_text = |n: php::Num| -> php::Num {
        match n {
            php::Num::Int(i) => php::Num::Int(i),
            php::Num::Float(f) => {
                let t = php::float_text(f);
                if t.contains(['.', 'E', 'N', 'I']) {
                    php::Num::Float(t.parse::<f64>().unwrap_or(f))
                } else {
                    t.parse::<i64>().map(php::Num::Int).unwrap_or(php::Num::Float(f))
                }
            }
        }
    };
    let mut s = Row::summary(ctx.exact);
    let tq_text = match tq {
        php::Num::Int(i) => i.to_string(),
        php::Num::Float(f) => php::float_text(f),
    };
    // total_quantity is echoed as text: the value at scale 3 of that text
    let tq_val = parse_plain(&tq_text, 3);
    match tq_val {
        Some(v) => s.raw("total_quantity", Value::from(v)),
        None => s.raw("total_quantity", Value::Null),
    }
    if ctx.exact {
        s.raw("_total_quantity_text", Value::String(tq_text.clone()));
    }
    s.num_as("total_inventory_value", via_text(tv), tv, d);
    s.num_as("total_retail", via_text(tr), tr, d);
    s.num_as("total_forecast", via_text(forecast), forecast, d);
    rep.summary = Some(s.to_json());
    rep.summary_columns = vec![
        c.plain_quantity("total_quantity", 3),
        c.money("total_inventory_value"),
        c.money("total_retail"),
        c.money("total_forecast"),
    ];
    Ok(rep)
}

/// "15513" / "1234.5" at a scale (None when it has more decimals or is not a plain number)
fn parse_plain(t: &str, scale: u32) -> Option<i64> {
    let (neg, body) = match t.strip_prefix('-') {
        Some(b) => (true, b),
        None => (false, t),
    };
    let (ip, fp) = body.split_once('.').unwrap_or((body, ""));
    if fp.len() as u32 > scale || !ip.chars().all(|c| c.is_ascii_digit()) || !fp.chars().all(|c| c.is_ascii_digit()) {
        return None;
    }
    let s = format!("{}{}{}", ip, fp, "0".repeat(scale as usize - fp.len()));
    let v: i64 = s.parse().ok()?;
    Some(if neg { -v } else { v })
}

/// Item ratings: units sold per location and in the 7 days before today (completed sales), units sold in the 30
/// days before today (any sale), rating = 7-day / 30-day x 100. "Today" is the "now" parameter's date; a window
/// is [day 00:00:00, today 00:00:00]. An item with sales but none in the 7 days is not listed at all; an item
/// never sold is listed with zeros (a RIGHT JOIN). Location and item count inputs are ignored; the person's
/// `locations`, when sent, keep the columns and the units to the sale lines of those locations.
pub fn rating(ctx: &Ctx) -> Result<Report, String> {
    let now = ctx.p.req("now")?;
    if !(crate::db::valid_datetime_text(&now) || crate::db::valid_date_text(&now)) {
        return Err(format!("now must be YYYY-MM-DD HH:MM:SS: {}", now));
    }
    let today = &now[..10];
    let today0 = format!("{} 00:00:00", today);
    let week0 = format!("{} 00:00:00", add_days(today, -7));
    let month0 = format!("{} 00:00:00", add_days(today, -30));
    let only = locations(&ctx.p)?;
    let held = |loc: Option<i64>| only.as_ref().map(|ids| loc.is_some_and(|l| ids.contains(&l))).unwrap_or(true);
    let mut locations: Vec<(i64, Option<String>)> = Vec::new();
    ctx.each(&format!("SELECT location_id, location_name FROM stock_locations WHERE deleted = 0{} ORDER BY location_id", locations_sql("location_id", &only)), |r| {
        locations.push((r.get(0)?, r.get(1)?));
        Ok(())
    })?;
    // every item, and whether it has any sale line at all
    struct It {
        id: i64,
        name: Option<String>,
        has_lines: bool,
        listed: bool,
        week: Option<Dec>,
        per_loc: HashMap<i64, Dec>,
        month: Option<Dec>,
    }
    let mut items: Vec<It> = Vec::new();
    let mut idx: HashMap<i64, usize> = HashMap::default();
    ctx.each("SELECT item_id, name FROM items ORDER BY item_id", |r| {
        let id: i64 = r.get(0)?;
        idx.insert(id, items.len());
        items.push(It { id, name: r.get(1)?, has_lines: false, listed: false, week: None, per_loc: HashMap::default(), month: None });
        Ok(())
    })?;
    // the 7-day lines: sales_items LEFT JOIN sales, WHERE (status 0 or no sale) AND (in the window or no sale)
    ctx.each(
        "SELECT si.item_id, si.quantity_purchased, si.item_location, s.sale_status, s.sale_time
         FROM sales_items si LEFT JOIN sales s ON s.sale_id = si.sale_id",
        |r| {
            let item: i64 = r.get(0)?;
            let Some(&i) = idx.get(&item) else { return Ok(()) };
            if !held(r.get(2)?) {
                return Ok(());
            }
            let it = &mut items[i];
            it.has_lines = true;
            let status: Option<i64> = r.get(3)?;
            let time: Option<String> = r.get(4)?;
            let status_ok = status.map(|s| s == 0).unwrap_or(true);
            let time_ok = time.as_deref().map(|t| t >= week0.as_str() && t <= today0.as_str()).unwrap_or(true);
            if status_ok && time_ok {
                let q = q3(r.get(1)?);
                let loc: i64 = r.get(2)?;
                it.listed = true;
                it.week = Some(it.week.map(|w| w.add(q)).unwrap_or(q));
                let e = it.per_loc.entry(loc).or_insert(Dec::new(0, 3));
                *e = e.add(q);
            }
            Ok(())
        },
    )?;
    // the 30-day units (any sale status)
    ctx.each(
        &format!(
            "SELECT si.item_id, si.quantity_purchased FROM sales_items si JOIN sales s ON s.sale_id = si.sale_id
             WHERE s.sale_time >= '{month0}' AND s.sale_time <= '{today0}'{}",
            locations_sql("si.item_location", &only)
        ),
        |r| {
            let item: i64 = r.get(0)?;
            if let Some(&i) = idx.get(&item) {
                let q = q3(r.get(1)?);
                let it = &mut items[i];
                it.month = Some(it.month.map(|m| m.add(q)).unwrap_or(q));
            }
            Ok(())
        },
    )?;
    let zero3 = Dec::new(0, 3);
    let mut listed: Vec<&It> = items.iter().filter(|it| !it.has_lines || it.listed).collect();
    // ORDER BY last_week_purchased DESC (equal values: MariaDB's own order; here by item id)
    listed.sort_by(|a, b| {
        let wa = a.week.unwrap_or(zero3);
        let wb = b.week.unwrap_or(zero3);
        wb.cmp_num(&wa).then(a.id.cmp(&b.id))
    });
    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![c.text("item_name")];
    for (id, _) in &locations {
        rep.columns.push(c.plain_quantity(&id.to_string(), 3));
    }
    rep.columns.push(c.plain_quantity("last_week_purchased", 3));
    rep.columns.push(c.plain_quantity("last_month_purchased", 3));
    rep.columns.push(c.percent("item_rating_percentage", 2, "percent"));
    let hundred = Dec::new(100, 0);
    let mut loc_names = serde_json::Map::new();
    for (id, name) in &locations {
        loc_names.insert(id.to_string(), name.clone().map(Value::String).unwrap_or(Value::Null));
    }
    rep.extra.insert("locations".into(), Value::Object(loc_names));
    for it in listed {
        let mut row = Row::new(ctx.exact);
        // last_week_purchased DESC
        row.order(collate::num_key(-(it.week.unwrap_or(zero3).scaled(3))));
        row.text("item_name", it.name.as_deref());
        for (id, _) in &locations {
            row.plain(&id.to_string(), Some(*it.per_loc.get(id).unwrap_or(&zero3)), 3);
        }
        let week = it.week.unwrap_or(zero3);
        let month = it.month.unwrap_or(zero3);
        row.plain("last_week_purchased", Some(week), 3);
        row.plain("last_month_purchased", Some(month), 3);
        let rating = if month.signum() > 0 {
            match it.week {
                Some(w) => w.div(month, 4).map(|q| q.mul(hundred).round(2)),
                None => None,
            }
        } else {
            Some(Dec::new(0, 2))
        };
        row.plain("item_rating_percentage", rating, 2);
        rep.rows.push(row.to_json());
    }
    rep.summary = None;
    Ok(rep)
}
