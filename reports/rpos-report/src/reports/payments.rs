//! Summary_payments (models/reports/Summary_payments.php): completed sales per type, then the payments per payment
//! type (gift cards merged into one row), with the common summary.

use super::branches;
use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::db::location;
use crate::dec::Dec;
use crate::out::{RawVal, Report, Row};
use crate::php::Num;
use crate::facts::Kinds;
use crate::sales;
use crate::FxMap as HashMap;

/// summary_payments forces the sale type "complete" and every location; the graphical version passes its inputs
pub fn run(ctx: &Ctx, forced: bool) -> Result<Report, String> {
    let mut p = ctx.p.clone();
    if forced {
        p.raw.insert("sale_type".into(), "complete".into());
        p.raw.insert("location_id".into(), "all".into());
    }
    let sub = Ctx {
        conn: ctx.conn,
        path: ctx.path,
        threads: ctx.threads,
        fence: ctx.fence,
        cfg: ctx.cfg.clone(),
        labels: ctx.labels.clone(),
        p,
        exact: ctx.exact,
        use_rollup: ctx.use_rollup,
    };
    let ctx = &sub;
    if location(&ctx.p)?.is_some() {
        // OSPOS's query filters on sales_items.item_location without joining sales_items: MySQL refuses it and the
        // page fails (graphical payments report with a location)
        return Err("OSPOS cannot run the payments report for one location: its query names sales_items.item_location without joining sales_items (Unknown column)".into());
    }
    let kinds = Kinds { lines: true, payments: true, coarse: true, ..Kinds::default() };
    let b = summary::base_kinds(ctx, kinds, false, &Where::Common)?;
    let mut rep = payments_of(ctx, &b)?;
    // radiance-pos #114: the same per location, a sale's payments at its lines' locations (reports/branches.rs)
    if !forced && branches::wanted(ctx)? {
        rep.extra.insert("by_location".into(), branches::per_location(ctx, kinds, &Where::Common, payments_of)?);
    }
    Ok(rep)
}

/// Summary_payments from the facts of its sales
fn payments_of(ctx: &Ctx, b: &summary::Base) -> Result<Report, String> {
    let d = ctx.cfg.currency_decimals;
    let sale_type = ctx.sale_type();

    // the completed sales of the report (its _where), grouped by sale type (sumpay_items_temp / sumpay_payments_temp)
    struct TypeGroup {
        label: Option<String>,
        count: i64,
        amount: Option<Dec>,
        payments: Option<Dec>,
        refunded: Option<Dec>,
        due: Dec,
    }
    let mut tgroups: Vec<TypeGroup> = Vec::new();
    let mut tindex: HashMap<Option<Vec<u16>>, usize> = HashMap::default();
    let lab = |t: i64| -> Option<String> {
        match t {
            0 => Some(ctx.labels.get("reports_code_pos").to_string()),
            1 => Some(ctx.labels.get("sales_invoice").to_string()),
            4 => Some(ctx.labels.get("sales_return").to_string()),
            _ => None,
        }
    };
    let addo = |a: &mut Option<Dec>, v: Dec| *a = Some(a.map(|x| x.add(v)).unwrap_or(v));
    let mut ps: Vec<&crate::facts::PaySaleFact> =
        b.facts.pay_sales.iter().filter(|p| sales::sale_type_ok(&sale_type, 0, p.sale_type)).collect();
    ps.sort_by_key(|p| p.sale_type);
    for p in ps {
        let label = lab(p.sale_type);
        let key = label.as_deref().map(collate::key);
        let gi = match tindex.get(&key) {
            Some(&i) => i,
            None => {
                tgroups.push(TypeGroup { label, count: 0, amount: None, payments: None, refunded: None, due: Dec::new(0, 5) });
                tindex.insert(key, tgroups.len() - 1);
                tgroups.len() - 1
            }
        };
        let g = &mut tgroups[gi];
        g.count += p.n_sales;
        if p.n_amount > 0 {
            addo(&mut g.amount, p.amount);
        }
        addo(&mut g.payments, p.paid);
        if p.n_refund > 0 {
            addo(&mut g.refunded, p.refund);
        }
        g.due = g.due.add(p.due);
    }
    tgroups.sort_by(|a, b| collate::cmp_opt(a.label.as_deref(), b.label.as_deref()));

    // the payments of those sales, by payment type (LEFT JOIN: sales without a payment are the NULL type); a group's
    // text is its first payment's (by sale, then payment)
    struct PayGroup {
        label: Option<String>,
        first: (i64, i64),
        count: i64,
        amount: Option<Dec>,
        payments: Option<Dec>,
        refunded: Option<Dec>,
    }
    let mut pgroups: Vec<PayGroup> = Vec::new();
    let mut pindex: HashMap<Option<Vec<u16>>, usize> = HashMap::default();
    let mut pf: Vec<&crate::facts::PaymentFact> =
        b.facts.payments.iter().filter(|p| sales::sale_type_ok(&sale_type, 0, p.sale_type)).collect();
    pf.sort_by_key(|p| p.first);
    for p in pf {
        let key = p.payment_type.as_deref().map(collate::key);
        let gi = match pindex.get(&key) {
            Some(&i) => i,
            None => {
                pgroups.push(PayGroup { label: p.payment_type.clone(), first: p.first, count: 0, amount: None, payments: None, refunded: None });
                pindex.insert(key, pgroups.len() - 1);
                pgroups.len() - 1
            }
        };
        let g = &mut pgroups[gi];
        g.count += p.n;
        if p.payment_type.is_some() {
            addo(&mut g.amount, p.net);
            addo(&mut g.payments, p.amount);
            addo(&mut g.refunded, p.refund);
        }
        if p.first < g.first {
            g.first = p.first;
            g.label = p.payment_type.clone();
        }
    }
    pgroups.sort_by(|a, b| collate::cmp_opt(a.label.as_deref(), b.label.as_deref()));

    let c = ctx.cols();
    let mut rep = Report::default();
    rep.columns = vec![
        c.text("trans_group"),
        c.text("trans_type"),
        c.int("trans_sales"),
        c.money("trans_amount"),
        c.money("trans_payments"),
        c.money("trans_refunded"),
        c.money("trans_due"),
    ];
    let nopay = ctx.labels.get("reports_trans_nopay_sales").to_string();
    let shown_type = |t: &Option<String>| -> String {
        match t {
            Some(s) if !(s.is_empty() || s == "0") => s.clone(),
            _ => nopay.clone(),
        }
    };
    for g in &tgroups {
        let mut row = Row::new(ctx.exact);
        row.text("trans_group", Some(ctx.labels.get("reports_trans_sales")));
        row.text("trans_type", Some(&shown_type(&g.label)));
        row.int("trans_sales", g.count);
        row.dec("trans_amount", g.amount, d);
        row.dec("trans_payments", Some(g.payments.unwrap_or(Dec::zero())), d);
        row.dec("trans_refunded", Some(g.refunded.unwrap_or(Dec::zero())), d);
        row.dec("trans_due", Some(g.due), d);
        rep.raw_rows.push(HashMap::default());
        rep.rows.push(row.to_json());
    }
    // the separator row ('<HR>' in the model, '--' in every cell on the page)
    let mut sep = Row::new(false);
    sep.raw("_separator", true.into());
    for k in ["trans_group", "trans_type", "trans_sales", "trans_amount", "trans_payments", "trans_refunded", "trans_due"] {
        sep.raw(k, serde_json::Value::Null);
    }
    rep.raw_rows.push(HashMap::default());
    rep.rows.push(sep.to_json());

    let giftcard = ctx.labels.get("sales_giftcard").to_string();
    let payments_label = ctx.labels.get("reports_trans_payments").to_string();
    let mut gift_count: i64 = 0;
    let mut gift_amount = Num::Int(0);
    let mut kept: Vec<&PayGroup> = Vec::new();
    for g in &pgroups {
        if !giftcard.is_empty() && g.label.as_deref().map(|l| l.contains(&giftcard)).unwrap_or(false) {
            gift_count += g.count;
            // PHP: $gift_card_amount += "123.45" (int 0 + string = float)
            let a = g.amount.map(|a| Num::of_dec(&a)).unwrap_or(Num::Int(0));
            gift_amount = match (gift_amount, a) {
                (Num::Int(x), Num::Int(y)) => Num::Int(x + y),
                (x, y) => Num::Float(x.as_f64() + y.as_f64()),
            };
        } else {
            kept.push(g);
        }
    }
    for g in kept {
        let mut row = Row::new(ctx.exact);
        row.text("trans_group", Some(&payments_label));
        row.text("trans_type", Some(&shown_type(&g.label)));
        row.int("trans_sales", g.count);
        row.dec("trans_amount", g.amount, d);
        row.dec("trans_payments", g.payments, d);
        row.dec("trans_refunded", g.refunded, d);
        row.dec("trans_due", Some(Dec::zero()), d);
        let mut raw = HashMap::default();
        raw.insert("trans_group", RawVal::Text(payments_label.clone()));
        raw.insert("trans_type", g.label.clone().map(RawVal::Text).unwrap_or(RawVal::Null));
        raw.insert("trans_amount", g.amount.map(RawVal::Dec).unwrap_or(RawVal::Null));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    if gift_count > 0 {
        let mut row = Row::new(ctx.exact);
        row.text("trans_group", Some(&payments_label));
        row.text("trans_type", Some(&giftcard));
        row.int("trans_sales", gift_count);
        row.num("trans_amount", gift_amount, d);
        row.num("trans_payments", gift_amount, d);
        row.num("trans_refunded", Num::Int(0), d);
        row.num("trans_due", Num::Int(0), d);
        let mut raw = HashMap::default();
        raw.insert("trans_group", RawVal::Text(payments_label.clone()));
        raw.insert("trans_type", RawVal::Text(giftcard.clone()));
        raw.insert("trans_amount", RawVal::Num(gift_amount));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let f = summary::common_summary(ctx, b, &Where::Common)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}
