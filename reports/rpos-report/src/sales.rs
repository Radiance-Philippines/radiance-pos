//! The sale lines the sales reports read, and OSPOS's per-line figures (its temporary tables, rebuilt in memory).
//!
//! OSPOS (models/reports/Summary_report.php, models/Sale.php create_temp_table) first builds MEMORY temporary tables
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

use crate::db::{Config, Range};
use crate::dec::Dec;
use rusqlite::Connection;
use std::collections::HashMap;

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
        let off = qp.mul(discount).div(Dec::new(100, 0), 4).expect("division by 100").round(decimals);
        qp.sub(off)
    } else {
        q.mul(price.sub(discount))
    }
}

/// `sales.sale_status` / `sales.sale_type` filter of a report's sale type (Summary_report::__common_where)
pub fn sale_type_sql(sale_type: &str, status: &str, typ: &str) -> String {
    match sale_type {
        "complete" => format!("{status} = 0 AND ({typ} = 0 OR {typ} = 1 OR {typ} = 4)"),
        "sales" => format!("{status} = 0 AND ({typ} = 0 OR {typ} = 1)"),
        "quotes" => format!("{status} = 1 AND {typ} = 3"),
        "work_orders" => format!("{status} = 1 AND {typ} = 2"),
        "canceled" => format!("{status} = 2"),
        "returns" => format!("{status} = 0 AND {typ} = 4"),
        _ => "1".to_string(),
    }
}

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

/// One row of sales_items_taxes_temp
#[derive(Clone, Copy, Debug)]
pub struct LineTax {
    pub tax: Dec,
    pub internal: Dec,
    pub added: Dec,
}

/// sales_items_taxes_temp for the sales matching `sales_where` (a condition on `s`, the sales table)
pub fn line_taxes(conn: &Connection, sales_where: &str, decimals: u32) -> Result<HashMap<(i64, i64, i64), LineTax>, String> {
    let sql = format!(
        "SELECT t.sale_id, t.item_id, t.line, t.item_tax_amount, t.tax_type,
                (SELECT COUNT(*) FROM sales_items si WHERE si.sale_id = t.sale_id AND si.line = t.line)
         FROM sales_items_taxes t JOIN sales s ON s.sale_id = t.sale_id WHERE {}",
        sales_where
    );
    let mut st = conn.prepare(&sql).map_err(|e| e.to_string())?;
    let mut rows = st.query([]).map_err(|e| e.to_string())?;
    let mut map: HashMap<(i64, i64, i64), LineTax> = HashMap::new();
    while let Some(r) = rows.next().map_err(|e| e.to_string())? {
        let n: i64 = r.get(5).map_err(|e| e.to_string())?;
        if n == 0 {
            continue;
        }
        let key = (r.get(0).map_err(|e| e.to_string())?, r.get(1).map_err(|e| e.to_string())?, r.get(2).map_err(|e| e.to_string())?);
        let amount = p4(r.get(3).map_err(|e| e.to_string())?);
        let tax_type: i64 = r.get(4).map_err(|e| e.to_string())?;
        let times = Dec::new(n as i128, 0);
        let rounded = amount.round(decimals).mul(times);
        let zero = Dec::zero().round(decimals);
        let e = map.entry(key).or_insert(LineTax { tax: zero, internal: zero, added: zero });
        e.tax = e.tax.add(rounded);
        if tax_type == 0 {
            e.internal = e.internal.add(rounded);
        } else if tax_type == 1 {
            e.added = e.added.add(rounded);
        }
    }
    Ok(map)
}

/// One row of sales_payments_temp
#[derive(Clone, Debug)]
pub struct Pay {
    pub amount: Dec,
    pub adjustment: Dec,
    pub refund: Dec,
    pub types: String,
}

/// sales_payments_temp for the sales matching `sales_where`
pub fn payments(conn: &Connection, sales_where: &str) -> Result<HashMap<i64, Pay>, String> {
    let sql = format!(
        "SELECT p.sale_id, p.payment_type, p.payment_amount, p.cash_refund, p.cash_adjustment, p.payment_id
         FROM sales_payments p JOIN sales s ON s.sale_id = p.sale_id WHERE {}",
        sales_where
    );
    let mut st = conn.prepare(&sql).map_err(|e| e.to_string())?;
    let mut rows = st.query([]).map_err(|e| e.to_string())?;
    let mut by_sale: HashMap<i64, Vec<(String, i64, i64, i64, i64)>> = HashMap::new();
    while let Some(r) = rows.next().map_err(|e| e.to_string())? {
        let sale: i64 = r.get(0).map_err(|e| e.to_string())?;
        by_sale.entry(sale).or_default().push((
            r.get(1).map_err(|e| e.to_string())?,
            r.get(2).map_err(|e| e.to_string())?,
            r.get(3).map_err(|e| e.to_string())?,
            r.get(4).map_err(|e| e.to_string())?,
            r.get(5).map_err(|e| e.to_string())?,
        ));
    }
    let mut map = HashMap::with_capacity(by_sale.len());
    for (sale, mut list) in by_sale {
        // GROUP_CONCAT (GROUP BY payments.sale_id over the payments read in key order) keeps the payments in the
        // order they were taken (checked against MariaDB: "GCash 3.00, Cash 3.00" for payments 70 GCash, 71 Cash)
        list.sort_by_key(|a| a.4);
        let mut amount = Dec::new(0, 2);
        let mut adjustment = Dec::new(0, 2);
        let mut refund = Dec::new(0, 2);
        let mut types = String::new();
        for (i, (ptype, pamount, prefund, adj, _)) in list.iter().enumerate() {
            if *adj == 0 {
                amount = amount.add(m2(*pamount));
            }
            if *adj == 1 {
                adjustment = adjustment.add(m2(*pamount));
            }
            refund = refund.add(m2(*prefund));
            if i > 0 {
                types.push_str(", ");
            }
            types.push_str(ptype);
            types.push(' ');
            types.push_str(&m2(*pamount).sub(m2(*prefund)).text());
        }
        map.insert(sale, Pay { amount, adjustment, refund, types });
    }
    Ok(map)
}

/// A sale line with its sale, read for the sales reports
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
    pub sale_time: String,
    pub status: i64,
    pub sale_type: i64,
    pub customer_id: Option<i64>,
    pub employee_id: i64,
}

impl Line {
    pub fn sale_price(&self, decimals: u32) -> Dec {
        sale_price(self.q, self.price, self.discount, self.discount_type, decimals)
    }
    pub fn cost(&self) -> Dec {
        self.cost_price.mul(self.q)
    }
}

pub const LINE_COLS: &str = "si.sale_id, si.item_id, si.line, si.quantity_purchased, si.item_cost_price, si.item_unit_price,
    si.discount, si.discount_type, si.item_location, s.sale_time, s.sale_status, s.sale_type, s.customer_id, s.employee_id";
pub const LINE_NCOLS: usize = 14;

pub fn read_line(r: &rusqlite::Row) -> rusqlite::Result<Line> {
    Ok(Line {
        sale_id: r.get(0)?,
        item_id: r.get(1)?,
        line: r.get(2)?,
        q: q3(r.get(3)?),
        cost_price: m2(r.get(4)?),
        price: m2(r.get(5)?),
        discount: m2(r.get(6)?),
        discount_type: r.get(7)?,
        location: r.get(8)?,
        sale_time: r.get(9)?,
        status: r.get(10)?,
        sale_type: r.get(11)?,
        customer_id: r.get(12)?,
        employee_id: r.get(13)?,
    })
}

/// The report's sales condition on `s` for its date range
pub fn range_where(range: &Range) -> String {
    range.sql("s.sale_time")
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
    pub sales: std::collections::HashSet<i64>,
}

fn add_opt(a: &mut Option<Dec>, v: Dec) {
    *a = Some(match a.take() {
        None => v,
        Some(x) => x.add(v),
    });
}

/// The five figures of a summary row: subtotal, tax, total, cost, profit (NULL as OSPOS gives them)
pub struct Figures {
    pub subtotal: Option<Dec>,
    pub tax: Dec,
    pub total: Option<Dec>,
    pub cost: Option<Dec>,
    pub profit: Option<Dec>,
}

impl Acc {
    pub fn add(&mut self, l: &Line, cfg: &Config, tax: Option<&LineTax>, pay: Option<&Pay>) {
        self.n += 1;
        add_opt(&mut self.sp, l.sale_price(cfg.currency_decimals));
        if let Some(t) = tax {
            add_opt(&mut self.tax, t.tax);
        }
        if let Some(p) = pay {
            add_opt(&mut self.adjustment, p.adjustment);
        }
        add_opt(&mut self.cost, l.cost());
        add_opt(&mut self.qty, l.q);
        self.sales.insert(l.sale_id);
    }

    /// Summary_report::__common_select: with prices including tax the total is the sale price and the subtotal
    /// is the total less tax; otherwise (Radiance, C-042) the subtotal is the sale price and the total is the
    /// sale price LESS tax; both plus the cash adjustments (summed once per line).
    pub fn figures(&self, cfg: &Config) -> Figures {
        let d = cfg.currency_decimals;
        let tax = self.tax.unwrap_or(Dec::zero());
        let adj = self.adjustment.unwrap_or(Dec::zero());
        let rounded = self.sp.map(|s| s.round(d));
        let (subtotal, total) = match rounded {
            None => (None, None),
            Some(r) => {
                if cfg.tax_included {
                    let total = r.add(adj);
                    (Some(total.sub(tax)), Some(total))
                } else {
                    (Some(r.add(adj)), Some(r.sub(tax).add(adj)))
                }
            }
        };
        let profit = match (subtotal, self.cost) {
            (Some(s), Some(c)) => Some(s.sub(c)),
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
    pub sale_time: String,
    pub status: i64,
    pub sale_type: i64,
    pub comment: Option<String>,
    pub customer_id: Option<i64>,
    pub customer_name: Option<String>,
    pub employee_id: i64,
    pub employee_name: Option<String>,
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
    pub payment_type: Option<String>,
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

fn concat_name(first: Option<String>, last: Option<String>) -> Option<String> {
    match (first, last) {
        (Some(f), Some(l)) => Some(format!("{} {}", f, l)),
        _ => None,
    }
}

/// sales_items_temp for the sales matching `sales_where`, in the table's order (sale, item, line)
pub fn temp_rows(conn: &Connection, cfg: &Config, sales_where: &str) -> Result<Vec<TempRow>, String> {
    let taxes = line_taxes(conn, sales_where, cfg.currency_decimals)?;
    let pays = payments(conn, sales_where)?;
    let name_sql = if cfg.multi_pack { "i.name || ' | ' || i.pack_name" } else { "i.name" };
    let sql = format!(
        "SELECT {LINE_COLS}, s.comment, i.item_number, i.category, i.supplier_id, si.description, si.serialnumber,
                cp.first_name, cp.last_name, ep.first_name, ep.last_name, {name_sql}
         FROM sales_items si
         JOIN sales s ON s.sale_id = si.sale_id
         JOIN items i ON i.item_id = si.item_id
         LEFT JOIN people cp ON cp.person_id = s.customer_id
         LEFT JOIN people ep ON ep.person_id = s.employee_id
         WHERE {sales_where}
         ORDER BY si.sale_id, si.item_id, si.line"
    );
    let mut st = conn.prepare(&sql).map_err(|e| e.to_string())?;
    let mut rows = st.query([]).map_err(|e| e.to_string())?;
    let d = cfg.currency_decimals;
    let mut out = Vec::new();
    let n = LINE_NCOLS;
    while let Some(r) = rows.next().map_err(|e| e.to_string())? {
        let l = read_line(r).map_err(|e| e.to_string())?;
        let g = |i: usize| -> rusqlite::Result<Option<String>> { r.get(n + i) };
        let comment = g(0).map_err(|e| e.to_string())?;
        let item_number = g(1).map_err(|e| e.to_string())?;
        let category = g(2).map_err(|e| e.to_string())?;
        let supplier_id: Option<i64> = r.get(n + 3).map_err(|e| e.to_string())?;
        let description = g(4).map_err(|e| e.to_string())?;
        let serialnumber = g(5).map_err(|e| e.to_string())?;
        let customer_name = concat_name(g(6).map_err(|e| e.to_string())?, g(7).map_err(|e| e.to_string())?);
        let employee_name = concat_name(g(8).map_err(|e| e.to_string())?, g(9).map_err(|e| e.to_string())?);
        let name = g(10).map_err(|e| e.to_string())?;

        let t = taxes.get(&(l.sale_id, l.item_id, l.line));
        let p = pays.get(&l.sale_id);
        let zero = Dec::zero();
        let tax = t.map(|t| t.tax).unwrap_or(zero);
        let internal = t.map(|t| t.internal).unwrap_or(zero);
        let added = t.map(|t| t.added).unwrap_or(zero);
        let adj = p.map(|p| p.adjustment).unwrap_or(zero);
        let r_sp = l.sale_price(d).round(d);
        let (subtotal, total) = if cfg.tax_included {
            let total = r_sp.add(adj);
            (total.sub(internal), total)
        } else {
            (r_sp.sub(internal).add(adj), r_sp.add(added).add(adj))
        };
        let cost = l.cost();
        let profit = subtotal.sub(cost);
        out.push(TempRow {
            sale_id: l.sale_id,
            item_id: l.item_id,
            line: l.line,
            sale_time: l.sale_time.clone(),
            status: l.status,
            sale_type: l.sale_type,
            comment,
            customer_id: l.customer_id,
            customer_name,
            employee_id: l.employee_id,
            employee_name,
            name,
            item_number,
            category,
            supplier_id,
            q: l.q,
            discount: l.discount,
            discount_type: l.discount_type,
            location: l.location,
            description,
            serialnumber,
            payment_type: p.map(|p| p.types.clone()),
            subtotal,
            tax,
            total,
            cost,
            profit,
        });
    }
    Ok(out)
}
