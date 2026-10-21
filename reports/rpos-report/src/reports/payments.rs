//! Summary_payments (models/reports/Summary_payments.php): completed sales per type, then the payments per payment
//! type (gift cards merged into one row), with the common summary.

use super::summary::{self, Where};
use super::Ctx;
use crate::collate;
use crate::db::location;
use crate::dec::Dec;
use crate::out::{RawVal, Report, Row};
use crate::php::Num;
use crate::sales::{self, m2, p4, q3};
use std::collections::HashMap;

struct ItemsTemp {
    trans_amount: Option<Dec>,
}

struct PayTemp {
    total_payments: Dec,
    total_refund: Option<Dec>,
}

/// summary_payments forces the sale type "complete" and every location; the graphical version passes its inputs
pub fn run(ctx: &Ctx, forced: bool) -> Result<Report, String> {
    let mut p = ctx.p.clone();
    if forced {
        p.raw.insert("sale_type".into(), "complete".into());
        p.raw.insert("location_id".into(), "all".into());
    }
    let sub = Ctx { conn: ctx.conn, cfg: ctx.cfg.clone(), labels: ctx.labels.clone(), p, exact: ctx.exact };
    let ctx = &sub;
    if location(&ctx.p)?.is_some() {
        // OSPOS's query filters on sales_items.item_location without joining sales_items: MySQL refuses it and the
        // page fails (graphical payments report with a location)
        return Err("OSPOS cannot run the payments report for one location: its query names sales_items.item_location without joining sales_items (Unknown column)".into());
    }
    let b = summary::base(ctx)?;
    let d = ctx.cfg.currency_decimals;
    let range_w = sales::range_where(&b.range);

    // sumpay_taxes_temp: added taxes per sale (any status) in the date range
    let mut taxes: HashMap<i64, Dec> = HashMap::new();
    ctx.each(
        &format!("SELECT st.sale_id, st.sale_tax_amount FROM sales_taxes st JOIN sales s ON s.sale_id = st.sale_id WHERE {range_w} AND st.tax_type = 1"),
        |r| {
            let id: i64 = r.get(0)?;
            let a = p4(r.get(1)?);
            let e = taxes.entry(id).or_insert(Dec::new(0, 4));
            *e = e.add(a);
            Ok(())
        },
    )?;
    // sumpay_items_temp: the sale price of every sale in the range (LEFT JOIN: a sale without lines is NULL),
    // then its added taxes on top (the UPDATE)
    let mut items: HashMap<i64, ItemsTemp> = HashMap::new();
    ctx.each(
        &format!(
            "SELECT s.sale_id, si.quantity_purchased, si.item_unit_price, si.discount, si.discount_type
             FROM sales s LEFT JOIN sales_items si ON si.sale_id = s.sale_id WHERE {range_w}"
        ),
        |r| {
            let id: i64 = r.get(0)?;
            let q: Option<i64> = r.get(1)?;
            let e = items.entry(id).or_insert(ItemsTemp { trans_amount: None });
            if let Some(q) = q {
                let sp = sales::sale_price(q3(q), m2(r.get(2)?), m2(r.get(3)?), r.get(4)?, d);
                e.trans_amount = Some(match e.trans_amount {
                    None => sp,
                    Some(x) => x.add(sp),
                });
            }
            Ok(())
        },
    )?;
    for (id, t) in items.iter_mut() {
        if let Some(a) = t.trans_amount {
            t.trans_amount = Some(a.add(taxes.get(id).copied().unwrap_or(Dec::zero())));
        }
    }
    // sumpay_payments_temp: per sale (LEFT JOIN: a sale without payments has 0 payments and NULL refunds)
    let mut pays: HashMap<i64, PayTemp> = HashMap::new();
    ctx.each(
        &format!(
            "SELECT s.sale_id, p.payment_amount, p.cash_refund, p.cash_adjustment
             FROM sales s LEFT JOIN sales_payments p ON p.sale_id = s.sale_id WHERE {range_w}"
        ),
        |r| {
            let id: i64 = r.get(0)?;
            let amount: Option<i64> = r.get(1)?;
            let refund: Option<i64> = r.get(2)?;
            let adj: Option<i64> = r.get(3)?;
            let e = pays.entry(id).or_insert(PayTemp { total_payments: Dec::new(0, 2), total_refund: None });
            if adj == Some(0) {
                e.total_payments = e.total_payments.add(m2(amount.unwrap_or(0)));
            }
            if let Some(rf) = refund {
                e.total_refund = Some(match e.total_refund {
                    None => m2(rf),
                    Some(x) => x.add(m2(rf)),
                });
            }
            Ok(())
        },
    )?;

    // the completed sales of the report (its _where), grouped by sale type
    let mut cond = format!("{} AND s.sale_status = 0", sales::range_where(&b.range));
    cond.push_str(&format!(" AND ({})", sales::sale_type_sql(&ctx.sale_type(), "s.sale_status", "s.sale_type")));
    struct TypeGroup {
        label: Option<String>,
        count: i64,
        amount: Option<Dec>,
        payments: Option<Dec>,
        refunded: Option<Dec>,
        due: Dec,
    }
    let mut tgroups: Vec<TypeGroup> = Vec::new();
    let mut tindex: HashMap<Option<Vec<u16>>, usize> = HashMap::new();
    let lab = |t: i64| -> Option<String> {
        match t {
            0 => Some(ctx.labels.get("reports_code_pos").to_string()),
            1 => Some(ctx.labels.get("sales_invoice").to_string()),
            4 => Some(ctx.labels.get("sales_return").to_string()),
            _ => None,
        }
    };
    ctx.each(&format!("SELECT s.sale_id, s.sale_type FROM sales s WHERE {cond} ORDER BY s.sale_id"), |r| {
        let id: i64 = r.get(0)?;
        let label = lab(r.get(1)?);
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
        g.count += 1;
        let ta = items.get(&id).and_then(|t| t.trans_amount);
        let pt = pays.get(&id);
        if let Some(a) = ta {
            g.amount = Some(match g.amount {
                None => a,
                Some(x) => x.add(a),
            });
        }
        if let Some(p) = pt {
            g.payments = Some(match g.payments {
                None => p.total_payments,
                Some(x) => x.add(p.total_payments),
            });
            if let Some(rf) = p.total_refund {
                g.refunded = Some(match g.refunded {
                    None => rf,
                    Some(x) => x.add(rf),
                });
            }
        }
        if let Some(a) = ta {
            let paid = pt.map(|p| p.total_payments).unwrap_or(Dec::zero());
            let due = a.sub(paid);
            if due.signum() > 0 {
                g.due = g.due.add(due);
            }
        }
        Ok(())
    })?;
    tgroups.sort_by(|a, b| collate::cmp_opt(a.label.as_deref(), b.label.as_deref()));

    // the payments of those sales, by payment type (LEFT JOIN: sales without a payment are the NULL type)
    struct PayGroup {
        label: Option<String>,
        count: i64,
        amount: Option<Dec>,
        payments: Option<Dec>,
        refunded: Option<Dec>,
    }
    let mut pgroups: Vec<PayGroup> = Vec::new();
    let mut pindex: HashMap<Option<Vec<u16>>, usize> = HashMap::new();
    ctx.each(
        &format!(
            "SELECT p.payment_type, p.payment_amount, p.cash_refund FROM sales s LEFT JOIN sales_payments p ON p.sale_id = s.sale_id
             WHERE {cond} ORDER BY s.sale_id, p.payment_id"
        ),
        |r| {
            let ptype: Option<String> = r.get(0)?;
            let amount: Option<i64> = r.get(1)?;
            let refund: Option<i64> = r.get(2)?;
            let key = ptype.as_deref().map(collate::key);
            let gi = match pindex.get(&key) {
                Some(&i) => i,
                None => {
                    pgroups.push(PayGroup { label: ptype, count: 0, amount: None, payments: None, refunded: None });
                    pindex.insert(key, pgroups.len() - 1);
                    pgroups.len() - 1
                }
            };
            let g = &mut pgroups[gi];
            g.count += 1;
            if let (Some(a), Some(rf)) = (amount, refund) {
                let net = m2(a).sub(m2(rf));
                g.amount = Some(g.amount.map(|x| x.add(net)).unwrap_or(net));
                g.payments = Some(g.payments.map(|x| x.add(m2(a))).unwrap_or(m2(a)));
                g.refunded = Some(g.refunded.map(|x| x.add(m2(rf))).unwrap_or(m2(rf)));
            }
            Ok(())
        },
    )?;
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
        rep.raw_rows.push(HashMap::new());
        rep.rows.push(row.to_json());
    }
    // the separator row ('<HR>' in the model, '--' in every cell on the page)
    let mut sep = Row::new(false);
    sep.raw("_separator", true.into());
    for k in ["trans_group", "trans_type", "trans_sales", "trans_amount", "trans_payments", "trans_refunded", "trans_due"] {
        sep.raw(k, serde_json::Value::Null);
    }
    rep.raw_rows.push(HashMap::new());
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
        let mut raw = HashMap::new();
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
        let mut raw = HashMap::new();
        raw.insert("trans_group", RawVal::Text(payments_label.clone()));
        raw.insert("trans_type", RawVal::Text(giftcard.clone()));
        raw.insert("trans_amount", RawVal::Num(gift_amount));
        rep.raw_rows.push(raw);
        rep.rows.push(row.to_json());
    }
    let f = summary::common_summary(ctx, &b, &Where::Common)?;
    summary::put_summary(ctx, &mut rep, &f);
    Ok(rep)
}
