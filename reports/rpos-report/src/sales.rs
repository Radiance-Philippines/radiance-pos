//! The sale lines the sales reports read, and their per-line figures (the temporary tables, rebuilt in memory).
//!
//! The report queries first build MEMORY temporary tables
//! for the report's date range:
//! - `sales_items_taxes_temp`: per (sale, item, line) the sum of ROUND(item_tax_amount, currency decimals), split
//!   into included (tax_type 0) and added (tax_type 1) taxes. Its rows come from sales_items_taxes joined to
//!   sales_items on (sale, line) only, so a tax row counts once per line of the sale with that line number;
//! - `sales_payments_temp`: per sale the payments (cash adjustments apart), the cash adjustments, the change, and
//!   the payment list "Cash 100.00, GCash 5.00" (GROUP_CONCAT, in the order the payments were taken);
//! - `sales_items_temp` (detailed and specific reports): one row per sale line with subtotal, tax, total, cost and
//!   profit, every one carrying the sale's whole cash adjustment.
//! A line's sale price is `quantity x price - ROUND(quantity x price x discount / 100, currency decimals)` for a
//! percent discount (discount_type 0), else `quantity x (price - discount)`.
//!
//! Reading: the sales of the range come from the sale_time index; their lines, taxes and payments are then read by
//! sale id range (sale ids grow with time, so these are sequential scans of the tables' keys) and kept for the
//! sales of the range only. Every join the queries make (items, people, suppliers) is a lookup in memory.

use crate::db::Config;
use crate::dec::Dec;
use rusqlite::Connection;
use crate::FxMap as HashMap;
use std::sync::Arc;
use crate::db::Range;

pub fn q3(v: i64) -> Dec {
    Dec::from_scaled(v, 3)
}
pub fn m2(v: i64) -> Dec {
    Dec::from_scaled(v, 2)
}
pub fn p4(v: i64) -> Dec {
    Dec::from_scaled(v, 4)
}

/// The sale price of a line (the CASE in every sales report)
pub fn sale_price(q: Dec, price: Dec, discount: Dec, discount_type: i64, decimals: u32) -> Dec {
    if discount_type == 0 {
        let qp = q.mul(price);
        let off = if discount.v == 0 {
            Dec::new(0, decimals)
        } else {
            // q x p x d / 100 is exact at two more digits; ROUND it half up to the currency decimals
            let x = qp.mul(discount);
            Dec::new(x.v, x.s + 2).round(decimals)
        };
        qp.sub(off)
    } else {
        q.mul(price.sub(discount))
    }
}

/// A report's sale type filter (Summary_report::__common_where and its copies in the other models)
pub fn sale_type_sql(sale_type: &str) -> String {
    match sale_type {
        "complete" => "s.sale_status = 0 AND s.sale_type IN (0, 1, 4)".into(),
        "sales" => "s.sale_status = 0 AND s.sale_type IN (0, 1)".into(),
        "quotes" => "s.sale_status = 1 AND s.sale_type = 3".into(),
        "work_orders" => "s.sale_status = 1 AND s.sale_type = 2".into(),
        "canceled" => "s.sale_status = 2".into(),
        "returns" => "s.sale_status = 0 AND s.sale_type = 4".into(),
        _ => String::new(),
    }
}

/// The sale type filter as SQL on `s` (the same test as sale_type_ok; '' = every sale)
pub fn sale_type_ok(sale_type: &str, status: i64, typ: i64) -> bool {
    match sale_type {
        "complete" => status == 0 && (typ == 0 || typ == 1 || typ == 4),
        "sales" => status == 0 && (typ == 0 || typ == 1),
        "quotes" => status == 1 && typ == 3,
        "work_orders" => status == 1 && typ == 2,
        "canceled" => status == 2,
        "returns" => status == 0 && typ == 4,
        _ => true,
    }
}

/// A sale of the range
#[derive(Clone, Debug)]
pub struct Head {
    pub sale_time: Arc<str>,
    pub status: i64,
    pub sale_type: i64,
    pub customer_id: Option<i64>,
    pub employee_id: i64,
    pub comment: Option<Arc<str>>,
}

/// A sale line with its sale
#[derive(Clone, Debug)]
pub struct Line {
    pub sale_id: i64,
    pub item_id: i64,
    pub line: i64,
    pub q: Dec,
    pub cost_price: Dec,
    pub price: Dec,
    pub discount: Dec,
    pub discount_type: i64,
    pub location: i64,
    pub sale_time: Arc<str>,
    pub status: i64,
    pub sale_type: i64,
    pub customer_id: Option<i64>,
    pub employee_id: i64,
    pub description: Option<String>,
    pub serialnumber: Option<String>,
    /// the line's sale price (currency decimals), its row of sales_items_taxes_temp and its sale's cash adjustment,
    /// worked out in the shard that read the line
    pub sp: Dec,
    pub tax: Option<LineTax>,
    pub adj: Option<Dec>,
}

impl Line {
    pub fn sale_price(&self, decimals: u32) -> Dec {
        sale_price(self.q, self.price, self.discount, self.discount_type, decimals)
    }
    pub fn cost(&self) -> Dec {
        self.cost_price.mul(self.q)
    }
}

/// The sales of a range and all their lines, sorted by (sale, item, line) as MariaDB reads them
pub struct Data {
    pub heads: HashMap<i64, Head>,
    pub lines: Vec<Line>,
    /// the sale id range the sales span (None: no sale)
    pub ids: Option<(i64, i64)>,
}

fn e(err: rusqlite::Error) -> String {
    err.to_string()
}

/// The sales matching `sales_where` (a condition on `s`, the sales table) and their lines, on one connection;
/// `texts` also reads each line's description and serial number
pub fn load_on(conn: &Connection, sales_where: &str, texts: bool, decimals: u32) -> Result<Data, String> {
    let mut heads: HashMap<i64, Head> = HashMap::default();
    let (mut lo, mut hi) = (i64::MAX, i64::MIN);
    {
        let mut st = conn
            .prepare(&format!(
                "SELECT s.sale_id, s.sale_time, s.sale_status, s.sale_type, s.customer_id, s.employee_id, s.comment
                 FROM sales s WHERE {sales_where}"
            ))
            .map_err(e)?;
        let mut rows = st.query([]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            let id: i64 = r.get(0).map_err(e)?;
            let time: String = r.get(1).map_err(e)?;
            let comment: Option<String> = r.get(6).map_err(e)?;
            lo = lo.min(id);
            hi = hi.max(id);
            heads.insert(
                id,
                Head {
                    sale_time: Arc::from(time.as_str()),
                    status: r.get(2).map_err(e)?,
                    sale_type: r.get(3).map_err(e)?,
                    customer_id: r.get(4).map_err(e)?,
                    employee_id: r.get(5).map_err(e)?,
                    comment: comment.map(|c| Arc::from(c.as_str())),
                },
            );
        }
    }
    crate::prof("sales read");
    let ids = if heads.is_empty() { None } else { Some((lo, hi)) };
    let mut lines = Vec::new();
    if let Some((lo, hi)) = ids {
        let cols = if texts { ", description, serialnumber" } else { "" };
        let mut st = conn
            .prepare(&format!(
                "SELECT sale_id, item_id, line, quantity_purchased, item_cost_price, item_unit_price, discount, discount_type,
                        item_location{cols}
                 FROM sales_items WHERE sale_id BETWEEN ?1 AND ?2"
            ))
            .map_err(e)?;
        let mut rows = st.query([lo, hi]).map_err(e)?;
        while let Some(r) = rows.next().map_err(e)? {
            let sale_id: i64 = r.get(0).map_err(e)?;
            let Some(h) = heads.get(&sale_id) else { continue };
            let q = q3(r.get(3).map_err(e)?);
            let price = m2(r.get(5).map_err(e)?);
            let discount = m2(r.get(6).map_err(e)?);
            let discount_type: i64 = r.get(7).map_err(e)?;
            lines.push(Line {
                sp: sale_price(q, price, discount, discount_type, decimals),
                tax: None,
                adj: None,
                sale_id,
                item_id: r.get(1).map_err(e)?,
                line: r.get(2).map_err(e)?,
                q,
                cost_price: m2(r.get(4).map_err(e)?),
                price,
                discount,
                discount_type,
                location: r.get(8).map_err(e)?,
                sale_time: h.sale_time.clone(),
                status: h.status,
                sale_type: h.sale_type,
                customer_id: h.customer_id,
                employee_id: h.employee_id,
                description: if texts { r.get(9).map_err(e)? } else { None },
                serialnumber: if texts { r.get(10).map_err(e)? } else { None },
            });
        }
        crate::prof("lines read");
        lines.sort_by(|a, b| (a.sale_id, a.item_id, a.line).cmp(&(b.sale_id, b.item_id, b.line)));
        crate::prof("lines sorted");
    }
    Ok(Data { heads, lines, ids })
}

/// One row of sales_items_taxes_temp
#[derive(Clone, Copy, Debug)]
pub struct LineTax {
    pub tax: Dec,
    pub internal: Dec,
    pub added: Dec,
}

/// A row of sales_items_taxes
#[derive(Clone, Debug)]
pub struct TaxRow {
    pub name: String,
    pub percent: Dec,
    pub amount: Dec,
    pub tax_type: i64,
}

/// The sales_items_taxes rows of the range's sales, by line, in key order (name, percent); without `names` the
/// name is left empty (the reports that only add amounts)
pub fn tax_rows(conn: &Connection, data: &Data, names: bool) -> Result<HashMap<(i64, i64, i64), Vec<TaxRow>>, String> {
    let mut map: HashMap<(i64, i64, i64), Vec<TaxRow>> = HashMap::default();
    let Some((lo, hi)) = data.ids else { return Ok(map) };
    let mut st = conn
        .prepare(if names {
            "SELECT sale_id, item_id, line, name, percent, item_tax_amount, tax_type FROM sales_items_taxes
             WHERE sale_id BETWEEN ?1 AND ?2"
        } else {
            "SELECT sale_id, item_id, line, '', percent, item_tax_amount, tax_type FROM sales_items_taxes
             WHERE sale_id BETWEEN ?1 AND ?2"
        })
        .map_err(e)?;
    let mut rows = st.query([lo, hi]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        let sale: i64 = r.get(0).map_err(e)?;
        if !data.heads.contains_key(&sale) {
            continue;
        }
        let key = (sale, r.get(1).map_err(e)?, r.get(2).map_err(e)?);
        map.entry(key).or_default().push(TaxRow {
            name: r.get(3).map_err(e)?,
            percent: p4(r.get(4).map_err(e)?),
            amount: p4(r.get(5).map_err(e)?),
            tax_type: r.get(6).map_err(e)?,
        });
    }
    if names {
        for v in map.values_mut() {
            if v.len() > 1 {
                v.sort_by(|a, b| crate::collate::cmp(&a.name, &b.name).then(a.percent.cmp_num(&b.percent)));
            }
        }
    }
    crate::prof("taxes read");
    Ok(map)
}

/// sales_items_taxes_temp: per (sale, item, line) of the tax rows, ROUND(amount) summed once per sale line with the
/// same (sale, line) (the join leaves out the item)
pub fn line_taxes(rows: &HashMap<(i64, i64, i64), Vec<TaxRow>>, data: &Data, decimals: u32) -> HashMap<(i64, i64, i64), LineTax> {
    let mut per_line: HashMap<(i64, i64), i64> = HashMap::default();
    for l in &data.lines {
        *per_line.entry((l.sale_id, l.line)).or_insert(0) += 1;
    }
    let zero = Dec::zero().round(decimals);
    let mut map = HashMap::with_capacity_and_hasher(rows.len(), Default::default());
    for (key, list) in rows {
        let n = per_line.get(&(key.0, key.2)).copied().unwrap_or(0);
        if n == 0 {
            continue;
        }
        let times = Dec::new(n as i128, 0);
        let mut t = LineTax { tax: zero, internal: zero, added: zero };
        for row in list {
            let rounded = row.amount.round(decimals).mul(times);
            t.tax = t.tax.add(rounded);
            if row.tax_type == 0 {
                t.internal = t.internal.add(rounded);
            } else if row.tax_type == 1 {
                t.added = t.added.add(rounded);
            }
        }
        map.insert(*key, t);
    }
    map
}

/// One row of sales_payments_temp
#[derive(Clone, Debug)]
pub struct Pay {
    pub amount: Dec,
    pub adjustment: Dec,
    pub refund: Dec,
    pub types: String,
}

/// A row of sales_payments
#[derive(Clone, Debug)]
pub struct PayRow {
    pub sale_id: i64,
    pub payment_id: i64,
    pub payment_type: String,
    pub amount: Dec,
    pub refund: Dec,
    pub adjustment: i64,
}

/// The payments of the range's sales, in payment order
pub fn pay_rows(conn: &Connection, data: &Data, fence: i64) -> Result<Vec<PayRow>, String> {
    let mut out = Vec::new();
    let Some((lo, hi)) = data.ids else { return Ok(out) };
    let mut st = conn
        .prepare(
            "SELECT sale_id, payment_id, payment_type, payment_amount, cash_refund, cash_adjustment FROM sales_payments
             WHERE sale_id BETWEEN ?1 AND ?2 AND payment_id <= ?3",
        )
        .map_err(e)?;
    let mut rows = st.query([lo, hi, fence]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        let sale: i64 = r.get(0).map_err(e)?;
        if !data.heads.contains_key(&sale) {
            continue;
        }
        out.push(PayRow {
            sale_id: sale,
            payment_id: r.get(1).map_err(e)?,
            payment_type: r.get(2).map_err(e)?,
            amount: m2(r.get(3).map_err(e)?),
            refund: m2(r.get(4).map_err(e)?),
            adjustment: r.get(5).map_err(e)?,
        });
    }
    out.sort_by_key(|p| p.payment_id);
    crate::prof("payments read");
    Ok(out)
}

/// The cash adjustments per sale (all the summary reports read of sales_payments_temp)
pub fn adjustments(conn: &Connection, data: &Data, fence: i64) -> Result<HashMap<i64, Pay>, String> {
    let mut map: HashMap<i64, Pay> = HashMap::default();
    let Some((lo, hi)) = data.ids else { return Ok(map) };
    let mut st = conn
        .prepare(
            "SELECT sale_id, payment_amount FROM sales_payments WHERE sale_id BETWEEN ?1 AND ?2 AND cash_adjustment = 1
             AND payment_id <= ?3",
        )
        .map_err(e)?;
    let mut rows = st.query([lo, hi, fence]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        let sale: i64 = r.get(0).map_err(e)?;
        if !data.heads.contains_key(&sale) {
            continue;
        }
        let a = m2(r.get(1).map_err(e)?);
        let p = map.entry(sale).or_insert_with(|| Pay {
            amount: Dec::new(0, 2),
            adjustment: Dec::new(0, 2),
            refund: Dec::new(0, 2),
            types: String::new(),
        });
        p.adjustment = p.adjustment.add(a);
    }
    crate::prof("adjustments read");
    Ok(map)
}

/// sales_payments_temp. GROUP_CONCAT (GROUP BY payments.sale_id over the payments read in key order) keeps the
/// payments in the order they were taken (checked against MariaDB: "GCash 3.00, Cash 3.00" for payments 70 GCash,
/// 71 Cash)
pub fn payments(rows: &[PayRow]) -> HashMap<i64, Pay> {
    let mut map: HashMap<i64, Pay> = HashMap::default();
    for p in rows {
        let e = map.entry(p.sale_id).or_insert_with(|| Pay {
            amount: Dec::new(0, 2),
            adjustment: Dec::new(0, 2),
            refund: Dec::new(0, 2),
            types: String::new(),
        });
        if p.adjustment == 0 {
            e.amount = e.amount.add(p.amount);
        }
        if p.adjustment == 1 {
            e.adjustment = e.adjustment.add(p.amount);
        }
        e.refund = e.refund.add(p.refund);
        if !e.types.is_empty() {
            e.types.push_str(", ");
        }
        e.types.push_str(&p.payment_type);
        e.types.push(' ');
        e.types.push_str(&p.amount.sub(p.refund).text());
    }
    map
}

/// The items the reports join to (items.*), by id
#[derive(Clone, Debug)]
pub struct Item {
    pub name: String,
    pub category: String,
    pub item_number: Option<String>,
    pub supplier_id: Option<i64>,
    pub unit_price: Dec,
    pub pack_name: Option<String>,
}

impl Item {
    /// Item::get_item_name(): "name | pack" when multi-pack is on (NULL when the pack name is NULL)
    pub fn shown_name(&self, cfg: &Config) -> Option<String> {
        if cfg.multi_pack {
            self.pack_name.as_ref().map(|p| format!("{} | {}", self.name, p))
        } else {
            Some(self.name.clone())
        }
    }
}

pub fn items(conn: &Connection) -> Result<HashMap<i64, Item>, String> {
    let mut map = HashMap::default();
    let mut st = conn
        .prepare("SELECT item_id, name, category, item_number, supplier_id, unit_price, pack_name FROM items")
        .map_err(e)?;
    let mut rows = st.query([]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        map.insert(
            r.get::<_, i64>(0).map_err(e)?,
            Item {
                name: r.get(1).map_err(e)?,
                category: r.get(2).map_err(e)?,
                item_number: r.get(3).map_err(e)?,
                supplier_id: r.get(4).map_err(e)?,
                unit_price: m2(r.get(5).map_err(e)?),
                pack_name: r.get(6).map_err(e)?,
            },
        );
    }
    Ok(map)
}

/// people: id -> (first name, last name)
pub fn people(conn: &Connection) -> Result<HashMap<i64, (String, String)>, String> {
    let mut map = HashMap::default();
    let mut st = conn.prepare("SELECT person_id, first_name, last_name FROM people").map_err(e)?;
    let mut rows = st.query([]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        map.insert(r.get::<_, i64>(0).map_err(e)?, (r.get(1).map_err(e)?, r.get(2).map_err(e)?));
    }
    Ok(map)
}

/// suppliers: id -> company name
pub fn suppliers(conn: &Connection) -> Result<HashMap<i64, String>, String> {
    let mut map = HashMap::default();
    let mut st = conn.prepare("SELECT person_id, company_name FROM suppliers").map_err(e)?;
    let mut rows = st.query([]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        map.insert(r.get::<_, i64>(0).map_err(e)?, r.get(1).map_err(e)?);
    }
    Ok(map)
}

/// CONCAT(first_name, " ", last_name) of a person (NULL when there is no such person)
pub fn full_name(people: &HashMap<i64, (String, String)>, id: Option<i64>) -> Option<String> {
    id.and_then(|i| people.get(&i)).map(|(f, l)| format!("{} {}", f, l))
}

/// Running totals of Summary_report's common figures over a group of lines
#[derive(Clone, Debug, Default)]
pub struct Acc {
    pub n: usize,
    pub sp: Option<Dec>,
    pub tax: Option<Dec>,
    pub adjustment: Option<Dec>,
    pub cost: Option<Dec>,
    pub qty: Option<Dec>,
    /// COUNT(DISTINCT sale_id): the lines of a group come in sale id order, so a new id is a new sale
    pub sales: usize,
    pub last_sale: Option<i64>,
}

fn add_opt(a: &mut Option<Dec>, v: Dec) {
    *a = Some(match a.take() {
        None => v,
        Some(x) => x.add(v),
    });
}

/// The five figures of a summary row: subtotal, tax, total, cost, profit (NULL as the queries give them)
pub struct Figures {
    pub subtotal: Option<Dec>,
    pub tax: Dec,
    pub total: Option<Dec>,
    pub cost: Option<Dec>,
    pub profit: Option<Dec>,
}

impl Acc {
    /// Adds a fact (a live line, or a roll-up row of lines); the distinct sales are counted from the sale facts
    pub fn add_fact(&mut self, f: &crate::facts::LineFact) {
        self.n += f.n as usize;
        add_opt(&mut self.sp, f.sp);
        if let Some(t) = f.tax {
            add_opt(&mut self.tax, t);
        }
        if let Some(a) = f.adj {
            add_opt(&mut self.adjustment, a);
        }
        add_opt(&mut self.cost, f.cost);
        add_opt(&mut self.qty, f.qty);
    }

    pub fn add(&mut self, l: &Line) {
        self.n += 1;
        add_opt(&mut self.sp, l.sp);
        if let Some(t) = &l.tax {
            add_opt(&mut self.tax, t.tax);
        }
        if let Some(a) = l.adj {
            add_opt(&mut self.adjustment, a);
        }
        add_opt(&mut self.cost, l.cost());
        add_opt(&mut self.qty, l.q);
        if self.last_sale != Some(l.sale_id) {
            self.sales += 1;
            self.last_sale = Some(l.sale_id);
        }
    }

    /// Summary_report::__common_select: the total is what the sale prices came to plus the cash adjustments (summed
    /// once per line), i.e. what the customers paid, and the subtotal is the total less tax (net of VAT), whatever
    /// tax_included says (owner, 2026-11-08, Q15 / C-042: "Total = what was paid"; until then, with tax_included at 0
    /// the subtotal was the sale price and the total the sale price LESS tax, so a ₱112.00 sale showed Total ₱100.00).
    /// Every shop's tax is inside its prices (VAT, tax_type 0; the new-shop seed has no other). A tax added on top
    /// (tax_type 1) would need the roll-ups to keep it apart (rollup_lines has one tax column), see #261.
    /// The profit is what the items sold for less cost, never less tax (owner 2026-10-22: "TAX IS JUST SUGGESTIVE"):
    /// ROUND(SUM(sale price)) + cash adjustments - cost.
    pub fn figures(&self, cfg: &Config) -> Figures {
        let d = cfg.currency_decimals;
        let tax = self.tax.unwrap_or(Dec::zero());
        let adj = self.adjustment.unwrap_or(Dec::zero());
        let rounded = self.sp.map(|s| s.round(d));
        let (subtotal, total) = match rounded {
            None => (None, None),
            Some(r) => {
                let total = r.add(adj);
                (Some(total.sub(tax)), Some(total))
            }
        };
        let profit = match (rounded, self.cost) {
            (Some(r), Some(c)) => Some(r.add(adj).sub(c)),
            _ => None,
        };
        Figures { subtotal, tax, total, cost: self.cost, profit }
    }
}

/// One row of sales_items_temp (Sale::create_temp_table)
#[derive(Clone, Debug)]
pub struct TempRow {
    pub sale_id: i64,
    pub item_id: i64,
    pub line: i64,
    pub sale_time: Arc<str>,
    pub status: i64,
    pub sale_type: i64,
    pub comment: Option<Arc<str>>,
    pub customer_id: Option<i64>,
    pub customer_name: Option<Arc<str>>,
    pub employee_id: i64,
    pub employee_name: Option<Arc<str>>,
    pub name: Option<String>,
    pub item_number: Option<String>,
    pub category: Option<String>,
    pub supplier_id: Option<i64>,
    pub q: Dec,
    pub discount: Dec,
    pub discount_type: i64,
    pub location: i64,
    pub description: Option<String>,
    pub serialnumber: Option<String>,
    pub payment_type: Option<Arc<str>>,
    pub subtotal: Dec,
    pub tax: Dec,
    pub total: Dec,
    pub cost: Dec,
    pub profit: Dec,
}

impl TempRow {
    pub fn type_code(&self, labels: &crate::db::Labels) -> String {
        let (t, s) = (self.sale_type, self.status);
        let key = if t == 0 && s == 0 {
            "reports_code_pos"
        } else if t == 1 && s == 0 {
            "reports_code_invoice"
        } else if t == 2 && s == 1 {
            "reports_code_work_order"
        } else if t == 3 && s == 1 {
            "reports_code_quote"
        } else if t == 4 && s == 0 {
            "reports_code_return"
        } else if s == 2 {
            "reports_code_canceled"
        } else {
            return String::new();
        };
        labels.get(key).to_string()
    }
}

/// sales_items_temp for the sales matching `sales_where`, in the table's order (sale, item, line); a line whose
/// item is gone is left out (INNER JOIN items)
/// (`extra`: a condition on the sale, `s`, that the report's filters imply; its sales keep every line)
pub fn temp_rows(src: &Source, cfg: &Config, range: &Range, extra: &str) -> Result<Vec<TempRow>, String> {
    let conn = src.conn;
    let need = Need { texts: true, taxes: true, tax_names: false, pays: Pays::All, sales_taxes: false };
    let loaded = load(src, range, extra, need)?;
    let data = loaded.data;
    let pays = loaded.pays;
    let items = items(conn)?;
    let people = people(conn)?;
    let d = cfg.currency_decimals;
    let mut names: HashMap<Option<i64>, Option<Arc<str>>> = HashMap::default();
    let mut name_of = |id: Option<i64>| -> Option<Arc<str>> {
        names.entry(id).or_insert_with(|| full_name(&people, id).map(|n| Arc::from(n.as_str()))).clone()
    };
    let pay_types: HashMap<i64, Arc<str>> = pays.iter().map(|(k, p)| (*k, Arc::from(p.types.as_str()))).collect();
    crate::prof("temp inputs read");
    let mut out = Vec::with_capacity(data.lines.len());
    for l in data.lines {
        let Some(item) = items.get(&l.item_id) else { continue };
        let t = l.tax.as_ref();
        let zero = Dec::zero();
        let tax = t.map(|t| t.tax).unwrap_or(zero);
        let internal = t.map(|t| t.internal).unwrap_or(zero);
        let added = t.map(|t| t.added).unwrap_or(zero);
        let adj = l.adj.unwrap_or(zero);
        let r_sp = l.sp.round(d);
        let (subtotal, total) = if cfg.tax_included {
            let total = r_sp.add(adj);
            (total.sub(internal), total)
        } else {
            (r_sp.sub(internal).add(adj), r_sp.add(added).add(adj))
        };
        let cost = l.cost();
        // owner, 2026-10-22: the tax is never deducted from the profit: total - cost
        let profit = total.sub(cost);
        let head = data.heads.get(&l.sale_id);
        out.push(TempRow {
            sale_id: l.sale_id,
            item_id: l.item_id,
            line: l.line,
            sale_time: l.sale_time.clone(),
            status: l.status,
            sale_type: l.sale_type,
            comment: head.and_then(|h| h.comment.clone()),
            customer_id: l.customer_id,
            customer_name: name_of(l.customer_id),
            employee_id: l.employee_id,
            employee_name: name_of(Some(l.employee_id)),
            name: item.shown_name(cfg),
            item_number: item.item_number.clone(),
            category: Some(item.category.clone()),
            supplier_id: item.supplier_id,
            q: l.q,
            discount: l.discount,
            discount_type: l.discount_type,
            location: l.location,
            description: l.description,
            serialnumber: l.serialnumber,
            payment_type: pay_types.get(&l.sale_id).cloned(),
            subtotal,
            tax,
            total,
            cost,
            profit,
        });
    }
    Ok(out)
}

/// Which parts of the sales a report reads
#[derive(Clone, Copy, Default, PartialEq, Eq, Debug)]
pub enum Pays {
    #[default]
    No,
    /// only the cash adjustments (the summary reports)
    Adjustments,
    /// every payment row and sales_payments_temp
    All,
}

#[derive(Clone, Copy, Default, Debug)]
pub struct Need {
    pub texts: bool,
    pub taxes: bool,
    pub tax_names: bool,
    pub pays: Pays,
    pub sales_taxes: bool,
}

/// A row of sales_taxes (a sale's tax by jurisdiction and category)
#[derive(Clone, Debug)]
pub struct SalesTaxRow {
    pub id: i64,
    pub sale_id: i64,
    pub category_id: Option<i64>,
    pub jurisdiction_id: Option<i64>,
    pub tax_type: i64,
    pub rate: Dec,
    pub amount: Dec,
}

fn sales_tax_rows(conn: &Connection, data: &Data) -> Result<Vec<SalesTaxRow>, String> {
    let mut out = Vec::new();
    let Some((lo, hi)) = data.ids else { return Ok(out) };
    let mut st = conn
        .prepare(
            "SELECT sales_taxes_id, sale_id, tax_category_id, jurisdiction_id, tax_type, tax_rate, sale_tax_amount
             FROM sales_taxes WHERE sale_id BETWEEN ?1 AND ?2",
        )
        .map_err(e)?;
    let mut rows = st.query([lo, hi]).map_err(e)?;
    while let Some(r) = rows.next().map_err(e)? {
        let sale: i64 = r.get(1).map_err(e)?;
        if !data.heads.contains_key(&sale) {
            continue;
        }
        out.push(SalesTaxRow {
            id: r.get(0).map_err(e)?,
            sale_id: sale,
            category_id: r.get(2).map_err(e)?,
            jurisdiction_id: r.get(3).map_err(e)?,
            tax_type: r.get(4).map_err(e)?,
            rate: p4(r.get(5).map_err(e)?),
            amount: p4(r.get(6).map_err(e)?),
        });
    }
    Ok(out)
}

/// Everything a report read of its sales
pub struct Loaded {
    pub data: Data,
    pub tax_rows: HashMap<(i64, i64, i64), Vec<TaxRow>>,
    pub pay_rows: Vec<PayRow>,
    /// sales_payments_temp (Pays::All) or the cash adjustments only (Pays::Adjustments)
    pub pays: HashMap<i64, Pay>,
    pub sales_taxes: Vec<SalesTaxRow>,
}

/// The snapshot fence: the last sale and payment when the report started. Every shard reads its own snapshot of the
/// file (WAL), so a sale saved while the report runs is kept out of all of them alike.
#[derive(Clone, Copy, Debug)]
pub struct Fence {
    pub sale: i64,
    pub payment: i64,
    pub receiving: i64,
}

pub fn fence(conn: &Connection) -> Result<Fence, String> {
    let one = |sql: &str| -> Result<i64, String> { conn.query_row(sql, [], |r| r.get::<_, i64>(0)).map_err(e) };
    Ok(Fence {
        sale: one("SELECT IFNULL(MAX(sale_id), 0) FROM sales")?,
        payment: one("SELECT IFNULL(MAX(payment_id), 0) FROM sales_payments")?,
        receiving: one("SELECT IFNULL(MAX(receiving_id), 0) FROM receivings")?,
    })
}

/// Where a report reads from: the main connection, the file (for the shards' own connections), the pool size
pub struct Source<'a> {
    pub conn: &'a Connection,
    pub path: &'a str,
    pub threads: usize,
    pub fence: Fence,
    /// totals_decimals(): the sale price of each line is worked out in its shard
    pub decimals: u32,
}

fn load_one(conn: &Connection, sales_where: &str, need: Need, fence: Fence, decimals: u32) -> Result<Loaded, String> {
    let mut data = load_on(conn, &format!("{} AND s.sale_id <= {}", sales_where, fence.sale), need.texts, decimals)?;
    let tax_rows = if need.taxes { tax_rows(conn, &data, need.tax_names)? } else { HashMap::default() };
    let (pay_rows, pays) = match need.pays {
        Pays::No => (Vec::new(), HashMap::default()),
        Pays::Adjustments => (Vec::new(), adjustments(conn, &data, fence.payment)?),
        Pays::All => {
            let rows = pay_rows(conn, &data, fence.payment)?;
            let pays = payments(&rows);
            (rows, pays)
        }
    };
    let sales_taxes = if need.sales_taxes { sales_tax_rows(conn, &data)? } else { Vec::new() };
    if need.taxes {
        let lt = line_taxes(&tax_rows, &data, decimals);
        for l in data.lines.iter_mut() {
            l.tax = lt.get(&(l.sale_id, l.item_id, l.line)).copied();
        }
    }
    if need.pays != Pays::No {
        for l in data.lines.iter_mut() {
            l.adj = pays.get(&l.sale_id).map(|p| p.adjustment);
        }
    }
    Ok(Loaded { data, tax_rows, pay_rows, pays, sales_taxes })
}

/// The month boundaries a range is sharded on: the first day of every month after the range's first sale's month,
/// up to its last sale (an all-time range does not make empty shards for the years before the shop opened)
fn month_shards(conn: &Connection, range: &Range) -> Result<Vec<(String, String, bool)>, String> {
    // two queries: SQLite answers a lone MIN() or MAX() from the sale_time index, but MIN() and MAX() together scan it
    let first: Option<String> = conn.query_row("SELECT MIN(sale_time) FROM sales", [], |r| r.get(0)).map_err(e)?;
    let last: Option<String> = conn.query_row("SELECT MAX(sale_time) FROM sales", [], |r| r.get(0)).map_err(e)?;
    let (Some(first), Some(last)) = (first, last) else { return Ok(vec![]) };
    let start = if range.lo.as_str() > first.as_str() { range.lo.clone() } else { first };
    let stop = if range.hi.as_str() < last.as_str() { range.hi.clone() } else { last };
    let mut bounds: Vec<String> = Vec::new();
    if start.len() >= 7 && stop.len() >= 7 {
        let mut y: i64 = start[0..4].parse().unwrap_or(0);
        let mut m: i64 = start[5..7].parse().unwrap_or(1);
        loop {
            m += 1;
            if m > 12 {
                m = 1;
                y += 1;
            }
            let b = format!("{:04}-{:02}-01", y, m);
            if b.as_str() > stop.as_str() || b.as_str() >= range.hi.as_str() {
                break;
            }
            bounds.push(b);
        }
    }
    // [lo, b1), [b1, b2), ... [bk, hi] (hi as the range has it)
    let mut shards = Vec::new();
    let mut lo = range.lo.clone();
    for b in bounds {
        shards.push((lo, b.clone(), true));
        lo = b;
    }
    shards.push((lo, range.hi.clone(), range.hi_exclusive));
    Ok(shards)
}

fn shard_where(lo: &str, hi: &str, hi_exclusive: bool, extra: &str) -> String {
    format!(
        "s.sale_time >= '{}' AND s.sale_time {} '{}'{}",
        lo.replace('\'', "''"),
        if hi_exclusive { "<" } else { "<=" },
        hi.replace('\'', "''"),
        if extra.is_empty() { String::new() } else { format!(" AND {}", extra) }
    )
}

/// The sales of a range (and `extra`, a condition on `s`), read in month shards on a small pool of threads, each
/// with its own read-only connection, then merged in month order: the same rows as one read, so every figure is
/// the same (the shards only read; all arithmetic happens on the merged rows)
pub fn load(src: &Source, range: &Range, extra: &str, need: Need) -> Result<Loaded, String> {
    let shards = if src.threads > 1 { month_shards(src.conn, range)? } else { vec![] };
    if shards.len() <= 1 {
        let w = shard_where(&range.lo, &range.hi, range.hi_exclusive, extra);
        return load_one(src.conn, &w, need, src.fence, src.decimals);
    }
    let workers = src.threads.min(shards.len());
    let next = std::sync::atomic::AtomicUsize::new(0);
    let results: std::sync::Mutex<Vec<Option<Result<Loaded, String>>>> =
        std::sync::Mutex::new((0..shards.len()).map(|_| None).collect());
    let fence = src.fence;
    let decimals = src.decimals;
    std::thread::scope(|scope| {
        for _ in 0..workers {
            scope.spawn(|| {
                let conn = match crate::db::open(src.path) {
                    Ok(c) => c,
                    Err(err) => {
                        results.lock().unwrap()[0] = Some(Err(err));
                        return;
                    }
                };
                loop {
                    let i = next.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
                    if i >= shards.len() {
                        break;
                    }
                    let (lo, hi, excl) = &shards[i];
                    let r = load_one(&conn, &shard_where(lo, hi, *excl, extra), need, fence, decimals);
                    results.lock().unwrap()[i] = Some(r);
                }
            });
        }
    });
    crate::prof("shards read");
    let mut merged = Loaded {
        data: Data { heads: HashMap::default(), lines: Vec::new(), ids: None },
        tax_rows: HashMap::default(),
        pay_rows: Vec::new(),
        pays: HashMap::default(),
        sales_taxes: Vec::new(),
    };
    for r in results.into_inner().unwrap() {
        let part = r.unwrap_or_else(|| Err("a shard did not run".into()))?;
        merged.data.ids = match (merged.data.ids, part.data.ids) {
            (None, x) => x,
            (x, None) => x,
            (Some((a, b)), Some((c, d))) => Some((a.min(c), b.max(d))),
        };
        merged.data.heads.extend(part.data.heads);
        merged.data.lines.extend(part.data.lines);
        merged.tax_rows.extend(part.tax_rows);
        merged.pay_rows.extend(part.pay_rows);
        merged.pays.extend(part.pays);
        merged.sales_taxes.extend(part.sales_taxes);
    }
    merged.data.lines.sort_by(|a, b| (a.sale_id, a.item_id, a.line).cmp(&(b.sale_id, b.item_id, b.line)));
    merged.pay_rows.sort_by_key(|p| p.payment_id);
    merged.sales_taxes.sort_by_key(|t| t.id);
    crate::prof("shards merged");
    Ok(merged)
}
