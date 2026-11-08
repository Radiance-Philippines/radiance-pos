//! Summary_taxes and Summary_sales_taxes (models/reports/Summary_taxes.php, Summary_sales_taxes.php).

use super::branches;
use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::dec::Dec;
use crate::facts::Kinds;
use crate::out::{RawVal, Report, Row};
use crate::FxMap as HashMap;

struct TaxGroup {
    percent: String,
    name: Option<String>,
    first: (i64, i64, i64),
    sales: i64,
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
/// line without tax is in "0.00%"; a line with two taxes counts in both. Per row the report works out
///   subtotal = b x (100 / (100 + percent)) (the quotient cut after MariaDB's 9 digits; a without a tax row),
///   total = a: the tax inside the price whatever tax_included says (owner, 2026-11-08, Q15 / C-042; before, with
///   tax_included 0, subtotal = a and total = b x (1 + percent / 100), the tax added on top);
/// with a = q x p - ROUND(q x p x d / 100) for a percent discount, else q x (p - d), and b = the same for a percent
/// discount, else q x p - d (the report's own CASEs differ there). Both are linear in the row, so the sums per exact
/// percent (the facts) give the same figures.
pub fn summary_taxes(ctx: &Ctx) -> Result<Report, String> {
    let kinds = Kinds { lines: true, taxes: true, coarse: true, ..Kinds::default() };
    let b = summary::base_kinds(ctx, kinds, false, &Where::Completed)?;
    let mut rep = taxes_of(ctx, &b)?;
    // radiance-pos #114: the same per location of the lines (reports/branches.rs)
    if branches::wanted(ctx)? {
        rep.extra.insert("by_location".into(), branches::per_location(ctx, kinds, &Where::Completed, taxes_of)?);
    }
    Ok(rep)
}

/// Summary_taxes from the facts of its sales
fn taxes_of(ctx: &Ctx, b: &summary::Base) -> Result<Report, String> {
    let d = ctx.cfg.currency_decimals;
    let hundred = Dec::new(100, 0);
    let mut groups: Vec<TaxGroup> = Vec::new();
    let mut index: HashMap<Vec<u16>, usize> = HashMap::default();
    let mut gfacts: Vec<&crate::facts::TaxGroupFact> = b.facts.tax_groups.iter().collect();
    gfacts.sort_by_key(|g| g.first);
    for g in gfacts {
        let key = collate::key(&g.ptext);
        let gi = match index.get(&key) {
            Some(&i) => i,
            None => {
                groups.push(TaxGroup {
                    percent: g.ptext.clone(),
                    name: g.name.clone(),
                    first: g.first,
                    sales: 0,
                    subtotal: None,
                    tax: None,
                    total: None,
                });
                index.insert(key, groups.len() - 1);
                groups.len() - 1
            }
        };
        groups[gi].sales += g.n_sales;
        if g.first < groups[gi].first {
            groups[gi].first = g.first;
            groups[gi].name = g.name.clone();
        }
    }
    for r in &b.facts.tax_rates {
        let Some(&gi) = index.get(&collate::key(&r.ptext)) else { continue };
        // the tax inside the price, whatever tax_included says (owner, 2026-11-08, Q15 / C-042: "Total = what was
        // paid"; every shop's VAT is inside its prices, see sales::Acc::figures): until then, with tax_included at 0
        // a ₱112.00 sale at 12% showed Subtotal ₱112.00 and Total ₱125.44
        // (a line without a tax row: its subtotal is its total, no tax inside)
        let subtotal = r.percent.map(|p| r.b.mul(hundred.div(hundred.add(p), 4).unwrap())).or(Some(r.a));
        let total = Some(r.a);
        let g = &mut groups[gi];
        add(&mut g.subtotal, subtotal);
        add(&mut g.tax, Some(r.tax));
        add(&mut g.total, total);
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
        row.int("report_count", g.sales);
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
    let f = summary::common_summary(ctx, b, &Where::Completed)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}

struct SalesTaxGroup {
    authority: Option<String>,
    jurisdiction: Option<String>,
    category: Option<String>,
    first_id: i64,
    rate: Dec,
    tax: Dec,
}

/// Per reporting authority, jurisdiction and tax category: the sum of the sales' tax amounts (sales_taxes)
pub fn summary_sales_taxes(ctx: &Ctx) -> Result<Report, String> {
    let kinds = Kinds { lines: true, sales_taxes: true, coarse: true, ..Kinds::default() };
    let b = summary::base_kinds(ctx, kinds, false, &Where::Completed)?;
    let mut rep = sales_taxes_of(ctx, &b)?;
    // radiance-pos #114: the same per location, a sale's taxes at its lines' locations (reports/branches.rs)
    if branches::wanted(ctx)? {
        rep.extra.insert("by_location".into(), branches::per_location(ctx, kinds, &Where::Completed, sales_taxes_of)?);
    }
    Ok(rep)
}

/// Summary_sales_taxes from the facts of its sales
fn sales_taxes_of(ctx: &Ctx, b: &summary::Base) -> Result<Report, String> {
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
    let mut rows: Vec<&crate::facts::SalesTaxFact> = b.facts.sales_taxes.iter().collect();
    rows.sort_by_key(|t| t.first_id);
    for row in rows {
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
                    first_id: row.first_id,
                    rate: row.first_rate,
                    tax: Dec::new(0, 4),
                });
                index.insert(key, groups.len() - 1);
                groups.len() - 1
            }
        };
        let g = &mut groups[gi];
        g.tax = g.tax.add(row.amount);
        if row.first_id < g.first_id {
            g.first_id = row.first_id;
            g.rate = row.first_rate;
        }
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
    let f = summary::common_summary(ctx, b, &Where::Completed)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}
