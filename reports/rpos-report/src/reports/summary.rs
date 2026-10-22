//! Summary_sales / _categories / _customers / _suppliers / _items / _employees (models/reports/Summary_report.php and
//! its subclasses), and the summary row every Summary_report shares (getSummaryData).

use super::Ctx;
use crate::collate;
use crate::db::{location, Range};
use crate::dec::Dec;
use crate::facts::{Facts, Kinds, LineFact, SaleFact};
use crate::out::{Col, RawVal, Report, Row};
use crate::sales::{self, Acc, Figures};
use crate::FxMap as HashMap;

/// Which sales a Summary_report reads (its `_where`)
pub enum Where {
    /// __common_where: date, location (of the line), sale type
    Common,
    /// Summary_taxes / Summary_sales_taxes: completed sales (any type) in the date range
    Completed,
}

/// The report's facts (live and roll-up) and its filters
pub struct Base {
    pub facts: Facts,
    pub location: Option<i64>,
    pub sale_type: String,
}

/// The facts of the report's date range (`by_day`: the report groups by day, so no month roll-up). Only the sales
/// the report's `_where` can keep are read live (the status / type filter; the location is a line's, kept in the
/// facts).
pub fn base_kinds(ctx: &Ctx, kinds: Kinds, by_day: bool, w: &Where) -> Result<Base, String> {
    let range = Range::from_params(&ctx.p, &ctx.cfg)?;
    // (the payments report's common summary keeps every status its sale type keeps; its payment facts are of
    // completed sales only)
    let extra = match w {
        Where::Common => sales::sale_type_sql(&ctx.sale_type()),
        Where::Completed => "s.sale_status = 0".to_string(),
    };
    let facts = crate::rollup::facts_for(&ctx.src(), &ctx.cfg, &range, &extra, kinds, by_day, ctx.use_rollup)?;
    Ok(Base { facts, location: location(&ctx.p)?, sale_type: ctx.sale_type() })
}

impl Base {
    /// Does a line pass the report's `_where`?
    pub fn keeps(&self, l: &LineFact, w: &Where) -> bool {
        match w {
            Where::Common => {
                self.location.map(|loc| l.location == loc).unwrap_or(true) && sales::sale_type_ok(&self.sale_type, l.status, l.sale_type)
            }
            Where::Completed => l.status == 0,
        }
    }

    /// Does a sale count (COUNT(DISTINCT sale_id) over the lines the `_where` keeps)?
    pub fn keeps_sale(&self, s: &SaleFact) -> bool {
        s.location == self.location && sales::sale_type_ok(&self.sale_type, s.status, s.sale_type)
    }

    /// The kept line facts in OSPOS's reading order (by their first line)
    pub fn lines(&self, w: &Where) -> Vec<&LineFact> {
        let mut v: Vec<&LineFact> = self.facts.lines.iter().filter(|l| self.keeps(l, w)).collect();
        v.sort_by_key(|l| l.first);
        v
    }
}

/// The five summary figures as OSPOS's summary shows them (every one through to_currency), and the smaller "After
/// tax" figure RadOSPOS 17ace1a shows under the profit
pub fn summary_cols(ctx: &Ctx) -> Vec<Col> {
    let c = ctx.cols();
    vec![c.money("subtotal"), c.money("tax"), c.money("total"), c.money("cost"), c.money("profit"), c.money("profit_after_tax")]
}

/// RadOSPOS 17ace1a (helpers/report_helper.php report_profit_after_tax_html): the summary's profit less its tax,
/// as `to_currency(bcsub(profit, tax, 4))` (bcmath cuts after 4 decimals, then ICU rounds half even); null where
/// the page shows nothing (the profit or the tax is NULL: a report without rows)
pub fn put_after_tax(row: &mut Row, profit: Option<Dec>, tax: Option<Dec>, d: u32) {
    match (profit, tax) {
        (Some(p), Some(t)) => row.dec("profit_after_tax", Some(p.sub(t).trunc(4)), d),
        _ => row.null("profit_after_tax"),
    }
}

pub fn put_summary(ctx: &Ctx, rep: &mut Report, f: &Figures) {
    let d = ctx.cfg.currency_decimals;
    let mut row = Row::summary(ctx.exact);
    row.dec("subtotal", f.subtotal, d);
    row.dec("tax", Some(f.tax), d);
    row.dec("total", f.total, d);
    row.dec("cost", f.cost, d);
    row.dec("profit", f.profit, d);
    put_after_tax(&mut row, f.profit, Some(f.tax), d);
    rep.summary = Some(row.to_json());
    rep.summary_columns = summary_cols(ctx);
    rep.raw_summary = raw_figures(f);
}

pub fn raw_figures(f: &Figures) -> HashMap<&'static str, RawVal> {
    let v = |d: Option<Dec>| d.map(RawVal::Dec).unwrap_or(RawVal::Null);
    let mut m = HashMap::default();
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
    let mut acc = Acc::default();
    for l in b.facts.lines.iter().filter(|l| b.keeps(l, w)) {
        acc.add_fact(l);
    }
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
    // sales by day add only per day, location, status and type
    let kinds = Kinds { lines: true, sales: true, coarse: report == "summary_sales", ..Kinds::default() };
    let b = base_kinds(ctx, kinds, report == "summary_sales", &Where::Common)?;
    let items = sales::items(ctx.conn)?;
    let people = sales::people(ctx.conn)?;
    let suppliers = if report == "summary_suppliers" { sales::suppliers(ctx.conn)? } else { HashMap::default() };
    // lines in the order MariaDB reads them (by sale line); the first line of a group gives its non-aggregated text
    let mut groups: Vec<Group> = Vec::new();
    let mut index: HashMap<GroupKey, usize> = HashMap::default();
    for l in b.lines(&Where::Common) {
        // the report's own INNER JOINs: a line without its item / person / supplier is left out
        let (key, sort_text, sort_tie, label, label2, price): (GroupKey, Option<String>, i64, Option<String>, Option<String>, Option<Dec>) =
            match report {
                "summary_sales" => {
                    let day = l.day.to_string();
                    (GroupKey::Text(day.clone()), Some(day.clone()), 0, Some(day), None, None)
                }
                "summary_categories" => {
                    let Some(item) = items.get(&l.item_id) else { continue };
                    let cat = item.category.clone();
                    (GroupKey::Weights(collate::key(&cat)), Some(cat.clone()), 0, Some(cat), None, None)
                }
                "summary_items" => {
                    let Some(item) = items.get(&l.item_id) else { continue };
                    (GroupKey::Id(l.item_id), Some(item.name.clone()), l.item_id, Some(item.name.clone()), Some(item.category.clone()), Some(item.unit_price))
                }
                "summary_customers" | "summary_employees" => {
                    let id = if report == "summary_customers" { l.customer_id } else { Some(l.employee_id) };
                    let Some((first, last)) = id.and_then(|i| people.get(&i)) else { continue };
                    let id = id.unwrap_or(0);
                    (GroupKey::Id(id), Some(last.clone()), id, Some(format!("{} {}", first, last)), None, None)
                }
                _ => {
                    let Some(item) = items.get(&l.item_id) else { continue };
                    let Some(sup) = item.supplier_id else { continue };
                    let Some(company) = suppliers.get(&sup) else { continue };
                    let Some((first, last)) = people.get(&sup) else { continue };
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
        groups[gi].acc.add_fact(l);
    }
    // COUNT(DISTINCT sale_id) of the day / customer / employee groups
    if matches!(report, "summary_sales" | "summary_customers" | "summary_employees") {
        for s in b.facts.sales.iter().filter(|s| b.keeps_sale(s)) {
            let key = match report {
                "summary_sales" => GroupKey::Text(s.day.to_string()),
                "summary_customers" => GroupKey::Id(s.customer_id.unwrap_or(i64::MIN)),
                _ => GroupKey::Id(s.employee_id),
            };
            if let Some(&gi) = index.get(&key) {
                groups[gi].acc.sales += s.n as usize;
            }
        }
    }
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
        let mut raw: HashMap<&'static str, RawVal> = HashMap::default();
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
            row.dec("sales", Some(Dec::new(g.acc.sales as i128, 0)), qd);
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
