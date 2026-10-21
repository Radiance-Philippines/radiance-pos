//! Summary_sales / _categories / _customers / _suppliers / _items / _employees (models/reports/Summary_report.php and
//! its subclasses), and the summary row every Summary_report shares (getSummaryData).

use super::Ctx;
use crate::collate;
use crate::db::{location, Range};
use crate::dec::Dec;
use crate::out::{Col, RawVal, Report, Row};
use crate::sales::{self, Acc, Figures, LineTax, Pay, LINE_COLS, LINE_NCOLS};
use std::collections::HashMap;

/// Which sales a Summary_report reads (its `_where`)
pub enum Where {
    /// __common_where: date, location (of the line), sale type
    Common,
    /// Summary_taxes / Summary_sales_taxes: completed sales (any type) in the date range
    Completed,
}

pub struct Base {
    pub range: Range,
    pub taxes: HashMap<(i64, i64, i64), LineTax>,
    pub pays: HashMap<i64, Pay>,
}

/// The temporary tables of __common_select for the report's date range
pub fn base(ctx: &Ctx) -> Result<Base, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    let w = sales::range_where(&range);
    // Summary_report keeps only SUM(ROUND(item_tax_amount)) per line ("tax")
    let taxes = sales::line_taxes(ctx.conn, &w, ctx.cfg.currency_decimals)?;
    let pays = sales::payments(ctx.conn, &w)?;
    Ok(Base { range, taxes, pays })
}

/// The SQL condition on the lines for a `_where`
pub fn where_sql(ctx: &Ctx, b: &Base, w: &Where) -> Result<String, String> {
    let mut sql = sales::range_where(&b.range);
    match w {
        Where::Common => {
            if let Some(loc) = location(&ctx.p)? {
                sql.push_str(&format!(" AND si.item_location = {}", loc));
            }
            sql.push_str(&format!(" AND ({})", sales::sale_type_sql(&ctx.sale_type(), "s.sale_status", "s.sale_type")));
        }
        Where::Completed => sql.push_str(" AND s.sale_status = 0"),
    }
    Ok(sql)
}

/// The five summary figures as OSPOS's summary shows them (every one through to_currency)
pub fn summary_cols(ctx: &Ctx) -> Vec<Col> {
    let c = ctx.cols();
    vec![c.money("subtotal"), c.money("tax"), c.money("total"), c.money("cost"), c.money("profit")]
}

pub fn put_summary(ctx: &Ctx, rep: &mut Report, f: &Figures) {
    let d = ctx.cfg.currency_decimals;
    let mut row = Row::summary(ctx.exact);
    row.dec("subtotal", f.subtotal, d);
    row.dec("tax", Some(f.tax), d);
    row.dec("total", f.total, d);
    row.dec("cost", f.cost, d);
    row.dec("profit", f.profit, d);
    rep.summary = Some(row.to_json());
    rep.summary_columns = summary_cols(ctx);
    rep.raw_summary = raw_figures(f);
}

pub fn raw_figures(f: &Figures) -> HashMap<&'static str, RawVal> {
    let v = |d: Option<Dec>| d.map(RawVal::Dec).unwrap_or(RawVal::Null);
    let mut m = HashMap::new();
    m.insert("subtotal", v(f.subtotal));
    m.insert("tax", RawVal::Dec(f.tax));
    m.insert("total", v(f.total));
    m.insert("cost", v(f.cost));
    m.insert("profit", v(f.profit));
    m
}

/// Summary_report::getSummaryData: the common figures over every line the report's `_where` keeps (without the
/// report's own joins: a customers summary also counts sales without a customer)
pub fn common_summary(ctx: &Ctx, b: &Base, w: &Where) -> Result<Figures, String> {
    let cond = where_sql(ctx, b, w)?;
    let sql = format!(
        "SELECT {LINE_COLS} FROM sales_items si JOIN sales s ON s.sale_id = si.sale_id WHERE {cond}"
    );
    let mut acc = Acc::default();
    ctx.each(&sql, |r| {
        let l = sales::read_line(r)?;
        acc.add(&l, &ctx.cfg, b.taxes.get(&(l.sale_id, l.item_id, l.line)), b.pays.get(&l.sale_id));
        Ok(())
    })?;
    Ok(acc.figures(&ctx.cfg))
}

/// The figures of a row as the report's table shows them (tax through to_currency_tax)
fn put_figures(ctx: &Ctx, row: &mut Row, f: &Figures) {
    let d = ctx.cfg.currency_decimals;
    row.dec("subtotal", f.subtotal, d);
    row.dec("tax", Some(f.tax), ctx.cfg.tax_shown_decimals());
    row.dec("total", f.total, d);
    row.dec("cost", f.cost, d);
    row.dec("profit", f.profit, d);
}

fn figure_cols(ctx: &Ctx) -> Vec<Col> {
    let c = ctx.cols();
    vec![c.money("subtotal"), c.money_tax("tax"), c.money("total"), c.money("cost"), c.money("profit")]
}

struct Group {
    /// the sort key (collation weights, or a date)
    sort_text: Option<String>,
    sort_tie: i64,
    label: Option<String>,
    label2: Option<String>,
    price: Option<Dec>,
    acc: Acc,
}

pub fn run(ctx: &Ctx, report: &str) -> Result<Report, String> {
    let b = base(ctx)?;
    let cond = where_sql(ctx, &b, &Where::Common)?;
    let (select, join) = match report {
        "summary_sales" => ("", ""),
        "summary_categories" | "summary_items" => (", i.name, i.category, i.unit_price", " JOIN items i ON i.item_id = si.item_id"),
        "summary_customers" => (", p.first_name, p.last_name", " JOIN people p ON p.person_id = s.customer_id"),
        "summary_employees" => (", p.first_name, p.last_name", " JOIN people p ON p.person_id = s.employee_id"),
        "summary_suppliers" => (
            ", i.supplier_id, c.company_name, p.first_name, p.last_name",
            " JOIN items i ON i.item_id = si.item_id JOIN suppliers c ON c.person_id = i.supplier_id JOIN people p ON p.person_id = i.supplier_id",
        ),
        _ => return Err(format!("unknown summary report {}", report)),
    };
    // rows in the order MariaDB reads them (by sale line); the first row of a group gives its non-aggregated text
    let sql = format!(
        "SELECT {LINE_COLS}{select} FROM sales_items si JOIN sales s ON s.sale_id = si.sale_id{join} WHERE {cond}
         ORDER BY si.sale_id, si.item_id, si.line"
    );
    let mut groups: Vec<Group> = Vec::new();
    let mut index: HashMap<GroupKey, usize> = HashMap::new();
    let n = LINE_NCOLS;
    ctx.each(&sql, |r| {
        let l = sales::read_line(r)?;
        let (key, sort_text, sort_tie, label, label2, price): (GroupKey, Option<String>, i64, Option<String>, Option<String>, Option<Dec>) =
            match report {
                "summary_sales" => {
                    let day = l.sale_time.get(..10).unwrap_or(&l.sale_time).to_string();
                    (GroupKey::Text(day.clone()), Some(day.clone()), 0, Some(day), None, None)
                }
                "summary_categories" => {
                    let cat: String = r.get(n + 1)?;
                    (GroupKey::Weights(collate::key(&cat)), Some(cat.clone()), 0, Some(cat), None, None)
                }
                "summary_items" => {
                    let name: String = r.get(n)?;
                    let cat: String = r.get(n + 1)?;
                    let price: i64 = r.get(n + 2)?;
                    (GroupKey::Id(l.item_id), Some(name.clone()), l.item_id, Some(name), Some(cat), Some(sales::m2(price)))
                }
                "summary_customers" | "summary_employees" => {
                    let first: String = r.get(n)?;
                    let last: String = r.get(n + 1)?;
                    let id = if report == "summary_customers" { l.customer_id.unwrap_or(0) } else { l.employee_id };
                    (GroupKey::Id(id), Some(last.clone()), id, Some(format!("{} {}", first, last)), None, None)
                }
                _ => {
                    let sup: i64 = r.get(n)?;
                    let company: String = r.get(n + 1)?;
                    let first: String = r.get(n + 2)?;
                    let last: String = r.get(n + 3)?;
                    let label = format!("{} ({} {})", company, first, last);
                    (GroupKey::Id(sup), Some(label.clone()), sup, Some(label), None, None)
                }
            };
        let gi = match index.get(&key) {
            Some(&i) => i,
            None => {
                groups.push(Group { sort_text, sort_tie, label, label2, price, acc: Acc::default() });
                index.insert(key, groups.len() - 1);
                groups.len() - 1
            }
        };
        // MAX(name), MAX(CONCAT(...)): one item / person per group, so one value
        let g = &mut groups[gi];
        g.acc.add(&l, &ctx.cfg, b.taxes.get(&(l.sale_id, l.item_id, l.line)), b.pays.get(&l.sale_id));
        Ok(())
    })?;
    // ORDER BY: sale_date / category / name / last_name / supplier text (MariaDB's order for equal keys is its own)
    groups.sort_by(|a, b| {
        collate::cmp_opt(a.sort_text.as_deref(), b.sort_text.as_deref()).then(a.sort_tie.cmp(&b.sort_tie))
    });

    let c = ctx.cols();
    let qd = ctx.cfg.quantity_decimals;
    let mut rep = Report::default();
    rep.columns = match report {
        "summary_sales" => vec![c.date("sale_date"), c.count("sales"), c.quantity("quantity")],
        "summary_categories" => vec![c.text("category"), c.quantity("quantity")],
        "summary_customers" => vec![c.text("customer_name"), c.count("sales"), c.quantity("quantity")],
        "summary_suppliers" => vec![c.text("supplier_name"), c.quantity("quantity")],
        "summary_items" => vec![c.text("item_name"), c.text("category"), c.plain_money("unit_price", 2), c.quantity("quantity")],
        _ => vec![c.text("employee_name"), c.count("sales"), c.quantity("quantity")],
    };
    rep.columns.extend(figure_cols(ctx));
    for g in &groups {
        let f = g.acc.figures(&ctx.cfg);
        let mut row = Row::new(ctx.exact);
        if matches!(report, "summary_customers" | "summary_employees" | "summary_suppliers" | "summary_items") {
            row.order(collate::hex_key_opt(g.sort_text.as_deref()));
        }
        let mut raw: HashMap<&'static str, RawVal> = HashMap::new();
        let label_raw = g.label.clone().map(RawVal::Text).unwrap_or(RawVal::Null);
        match report {
            "summary_sales" => {
                row.text("sale_date", g.label.as_deref());
                raw.insert("sale_date", label_raw);
            }
            "summary_categories" => {
                row.text("category", g.label.as_deref());
                raw.insert("category", label_raw);
            }
            "summary_customers" => {
                row.text("customer_name", g.label.as_deref());
                raw.insert("customer", label_raw);
            }
            "summary_suppliers" => {
                row.text("supplier_name", g.label.as_deref());
                raw.insert("supplier", label_raw);
            }
            "summary_items" => {
                row.text("item_name", g.label.as_deref());
                row.text("category", g.label2.as_deref());
                row.plain("unit_price", g.price, 2);
                raw.insert("name", label_raw);
            }
            _ => {
                row.text("employee_name", g.label.as_deref());
                raw.insert("employee", label_raw);
            }
        }
        if matches!(report, "summary_sales" | "summary_customers" | "summary_employees") {
            row.dec("sales", Some(Dec::new(g.acc.sales.len() as i128, 0)), qd);
        }
        row.dec("quantity", g.acc.qty, qd);
        put_figures(ctx, &mut row, &f);
        let mut fr = raw_figures(&f);
        for (k, v) in raw.drain() {
            fr.insert(k, v);
        }
        rep.raw_rows.push(fr);
        rep.rows.push(row.to_json());
    }
    let f = common_summary(ctx, &b, &Where::Common)?;
    put_summary(ctx, &mut rep, &f);
    Ok(rep)
}

#[derive(Hash, PartialEq, Eq)]
enum GroupKey {
    Text(String),
    Weights(Vec<u16>),
    Id(i64),
}
