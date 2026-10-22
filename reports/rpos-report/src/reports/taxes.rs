//! Summary_taxes and Summary_sales_taxes (models/reports/Summary_taxes.php, Summary_sales_taxes.php).

use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::dec::Dec;
use crate::out::{RawVal, Report, Row};
use crate::sales;
use crate::FxMap as HashMap;
use std::collections::HashSet;

struct TaxGroup {
    percent: String,
    name: Option<String>,
    sales: HashSet<i64>,
    subtotal: Option<Dec>,
    tax: Option<Dec>,
    total: Option<Dec>,
}

fn add(a: &mut Option<Dec>, v: Option<Dec>) {
    if let Some(v) = v {
        *a = Some(match a.take() {
            None => v,
            Some(x) => x.add(v),
        });
    }
}

/// Per tax percent: the sales, and ROUND(SUM()) of the lines' subtotal, tax and total, over completed sales. A
/// line without tax is in "0.00%"; a line with two taxes counts in both.
pub fn summary_taxes(ctx: &Ctx) -> Result<Report, String> {
    let b = summary::base_need(
        ctx,
        sales::Need { taxes: true, tax_names: true, pays: sales::Pays::Adjustments, ..sales::Need::default() },
    )?;
    let d = ctx.cfg.currency_decimals;
    let hundred = Dec::new(100, 0);
    let mut groups: Vec<TaxGroup> = Vec::new();
    let mut index: HashMap<Vec<u16>, usize> = HashMap::default();
    let none: Vec<sales::TaxRow> = Vec::new();
    for l in &b.data.lines {
        if !b.keeps(l, &Where::Completed) {
            continue;
        }
        // LEFT JOIN sales_items_taxes on (sale, item, line): one row per tax of the line, or one without tax
        let taxes = b.tax_rows.get(&(l.sale_id, l.item_id, l.line)).unwrap_or(&none);
        let rows: Vec<Option<&sales::TaxRow>> = if taxes.is_empty() { vec![None] } else { taxes.iter().map(Some).collect() };
        for t in rows {
            let name = t.map(|t| t.name.clone());
            let percent = t.map(|t| t.percent);
            // CONCAT(IFNULL(ROUND(percent, decimals), 0), '%'): the IFNULL keeps the decimals ("0.00%")
            let ptext = format!("{}%", percent.map(|p| p.round(d)).unwrap_or(Dec::zero().round(d)).text());
            let qp = l.q.mul(l.price);
            // the CASE of the subtotal / total: the fixed-discount branch differs between them (OSPOS's own code)
            let price_pct = qp.sub(qp.mul(l.discount).div(hundred, 4).unwrap().round(d));
            let per_unit = l.q.mul(l.price.sub(l.discount)); // q x (price - discount)
            let per_line = qp.sub(l.discount); // q x price - discount
            let (subtotal, total) = if ctx.cfg.tax_included {
                let base = if l.discount_type == 0 { price_pct } else { per_line };
                // x (100 / (100 + percent)): the quotient keeps MariaDB's 9 digits
                let sub = percent.map(|p| base.mul(hundred.div(hundred.add(p), 4).unwrap()));
                let tot_case = if l.discount_type == 0 { price_pct } else { per_unit };
                (sub, Some(tot_case))
            } else {
                let sub = if l.discount_type == 0 { price_pct } else { per_unit };
                let base = if l.discount_type == 0 { price_pct } else { per_line };
                let tot = percent.map(|p| base.mul(Dec::new(1, 0).add(p.div(hundred, 4).unwrap())));
                (Some(sub), tot.or(Some(sub)))
            };
            let tax = Some(t.map(|t| t.amount).unwrap_or(Dec::zero()));
            let key = collate::key(&ptext);
            let gi = match index.get(&key) {
                Some(&i) => i,
                None => {
                    groups.push(TaxGroup { percent: ptext.clone(), name, sales: HashSet::new(), subtotal: None, tax: None, total: None });
                    index.insert(key, groups.len() - 1);
                    groups.len() - 1
                }
            };
            let g = &mut groups[gi];
            g.sales.insert(l.sale_id);
            add(&mut g.subtotal, subtotal);
            add(&mut g.tax, tax);
            add(&mut g.total, total);
        }
    }
    // GROUP BY percent: MariaDB returns the groups in the order of the percent text
    groups.sort_by(|a, b| collate::cmp(&a.percent, &b.percent));

    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![
        c.text("tax_name"),
        c.text("tax_percent"),
        c.count("report_count").clone(),
        c.money("subtotal"),
        c.money_tax("tax"),
        c.money("total"),
    ];
    rep.columns[2].format = "plain";
    rep.columns[2].scale = None;
    for g in &groups {
        let mut row = Row::new(ctx.exact);
        row.text("tax_name", g.name.as_deref());
        row.text("tax_percent", Some(&g.percent));
        row.int("report_count", g.sales.len() as i64);
        let subtotal = g.subtotal.map(|v| v.round(d));
        let tax = g.tax.map(|v| v.round(d));
        let total = g.total.map(|v| v.round(d));
        row.dec("subtotal", subtotal, d);
        row.dec("tax", tax, ctx.cfg.tax_shown_decimals());
        row.dec("total", total, d);
        let mut raw = HashMap::default();
        raw.insert("percent", RawVal::Text(g.percent.clone()));
        raw.insert("total", total.map(RawVal::Dec).unwrap_or(RawVal::Null));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let f = summary::common_summary(ctx, &b, &Where::Completed)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}

struct SalesTaxGroup {
    authority: Option<String>,
    jurisdiction: Option<String>,
    category: Option<String>,
    rate: Dec,
    tax: Dec,
}

/// Per reporting authority, jurisdiction and tax category: the sum of the sales' tax amounts (sales_taxes)
pub fn summary_sales_taxes(ctx: &Ctx) -> Result<Report, String> {
    let b = summary::base_need(
        ctx,
        sales::Need { taxes: true, pays: sales::Pays::Adjustments, sales_taxes: true, ..sales::Need::default() },
    )?;
    // the tax categories and jurisdictions the sales taxes join to (INNER JOINs)
    let mut categories: HashMap<i64, Option<String>> = HashMap::default();
    ctx.each("SELECT tax_category_id, tax_category FROM tax_categories", |r| {
        categories.insert(r.get(0)?, r.get(1)?);
        Ok(())
    })?;
    let mut jurisdictions: HashMap<i64, (Option<String>, Option<String>)> = HashMap::default();
    ctx.each("SELECT jurisdiction_id, reporting_authority, jurisdiction_name FROM tax_jurisdictions", |r| {
        jurisdictions.insert(r.get(0)?, (r.get(1)?, r.get(2)?));
        Ok(())
    })?;
    let mut groups: Vec<SalesTaxGroup> = Vec::new();
    let mut index: HashMap<(Option<Vec<u16>>, Option<Vec<u16>>, Option<Vec<u16>>), usize> = HashMap::default();
    for row in &b.sales_taxes {
        match b.data.heads.get(&row.sale_id) {
            Some(h) if h.status == 0 => {}
            _ => continue,
        }
        let (Some(category), Some((authority, jurisdiction))) =
            (row.category_id.and_then(|c| categories.get(&c)), row.jurisdiction_id.and_then(|j| jurisdictions.get(&j)))
        else {
            continue;
        };
        let key = (
            authority.as_deref().map(collate::key),
            jurisdiction.as_deref().map(collate::key),
            category.as_deref().map(collate::key),
        );
        let gi = match index.get(&key) {
            Some(&i) => i,
            None => {
                groups.push(SalesTaxGroup {
                    authority: authority.clone(),
                    jurisdiction: jurisdiction.clone(),
                    category: category.clone(),
                    rate: row.rate,
                    tax: Dec::new(0, 4),
                });
                index.insert(key, groups.len() - 1);
                groups.len() - 1
            }
        };
        groups[gi].tax = groups[gi].tax.add(row.amount);
    }
    groups.sort_by(|a, b| {
        collate::cmp_opt(a.authority.as_deref(), b.authority.as_deref())
            .then(collate::cmp_opt(a.jurisdiction.as_deref(), b.jurisdiction.as_deref()))
            .then(collate::cmp_opt(a.category.as_deref(), b.category.as_deref()))
    });
    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![
        c.text("reporting_authority"),
        c.text("jurisdiction_name"),
        c.text("tax_category"),
        c.percent("tax_rate", 4, "plain"),
        c.money_tax("tax"),
    ];
    for g in &groups {
        let mut row = Row::new(ctx.exact);
        row.text("reporting_authority", g.authority.as_deref());
        row.text("jurisdiction_name", g.jurisdiction.as_deref());
        row.text("tax_category", g.category.as_deref());
        row.plain("tax_rate", Some(g.rate), 4);
        row.dec("tax", Some(g.tax), ctx.cfg.tax_shown_decimals());
        let mut raw = HashMap::default();
        raw.insert("jurisdiction_name", g.jurisdiction.clone().map(RawVal::Text).unwrap_or(RawVal::Null));
        raw.insert("tax_rate", RawVal::Dec(g.rate));
        raw.insert("tax", RawVal::Dec(g.tax));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let f = summary::common_summary(ctx, &b, &Where::Completed)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}
