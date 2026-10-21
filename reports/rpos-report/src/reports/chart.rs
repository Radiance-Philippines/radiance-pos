//! The graphical_* versions: the same model data, plus the chart series the Reports controller builds from it
//! (labels, and per point a value and a "meta" caption with PHP 7.4's round(value / total * 100, 2) . '%').

use super::Ctx;
use crate::out::{RawVal, Report};
use crate::php;
use serde_json::{Map, Value};

fn pct(value: &RawVal, total: &RawVal) -> String {
    // round($row['x'] / $summary['y'] * 100, 2) in PHP 7.4 floats; a zero total divides to INF/NAN with a warning
    let v = value.as_f64();
    let t = total.as_f64();
    let q = v / t * 100.0;
    php::float_text(php::round74(q, 2))
}

fn text(v: Option<&RawVal>) -> Value {
    match v.and_then(|v| v.text()) {
        Some(t) => Value::String(t),
        None => Value::Null,
    }
}

fn point(meta: String, value: Option<&RawVal>) -> Value {
    let mut m = Map::new();
    m.insert("meta".into(), Value::String(meta));
    m.insert("value".into(), text(value));
    Value::Object(m)
}

/// PHP date() of a Y-m-d date with the shop's date format (to_date)
pub fn php_date(ymd: &str, format: &str) -> String {
    let y = ymd.get(0..4).unwrap_or("0000");
    let m = ymd.get(5..7).unwrap_or("00");
    let d = ymd.get(8..10).unwrap_or("00");
    let mut s = String::new();
    for c in format.chars() {
        match c {
            'Y' => s.push_str(y),
            'y' => s.push_str(&y[2..]),
            'm' => s.push_str(m),
            'd' => s.push_str(d),
            'n' => s.push_str(m.trim_start_matches('0')),
            'j' => s.push_str(d.trim_start_matches('0')),
            other => s.push(other),
        }
    }
    s
}

pub fn build(ctx: &Ctx, base: &str, rep: &Report) -> Result<Value, String> {
    let mut labels: Vec<Value> = Vec::new();
    let mut series: Vec<Value> = Vec::new();
    let null = RawVal::Null;
    let summary = |k: &str| rep.raw_summary.get(k).unwrap_or(&null);
    let (chart_type, keys): (&str, (&str, &str)) = match base {
        "summary_expenses_categories" => ("pie", ("category_name", "total_amount")),
        "summary_sales" => ("line", ("sale_date", "total")),
        "summary_items" => ("hbar", ("name", "total")),
        "summary_categories" => ("pie", ("category", "total")),
        "summary_suppliers" => ("pie", ("supplier", "total")),
        "summary_employees" => ("pie", ("employee", "total")),
        "summary_taxes" => ("pie", ("percent", "total")),
        "summary_sales_taxes" => ("pie", ("jurisdiction_name", "tax")),
        "summary_customers" => ("hbar", ("customer", "total")),
        "summary_discounts" => ("bar", ("discount", "count")),
        "summary_payments" => ("pie", ("trans_type", "trans_amount")),
        _ => return Err(format!("no graphical version of {}", base)),
    };
    let payments_label = ctx.labels.get("reports_trans_payments").to_string();
    for raw in &rep.raw_rows {
        let label = raw.get(keys.0);
        let value = raw.get(keys.1);
        match base {
            "summary_sales" => {
                let date = label.and_then(|l| l.text()).unwrap_or_default();
                let shown = php_date(&date, ctx.cfg.get("dateformat").unwrap_or("m/d/Y"));
                labels.push(Value::String(shown.clone()));
                series.push(point(shown, value));
            }
            "summary_items" | "summary_customers" | "summary_discounts" => {
                labels.push(text(label));
                series.push(text(value));
            }
            "summary_sales_taxes" => {
                labels.push(text(label));
                let rate = raw.get("tax_rate").and_then(|r| r.text()).unwrap_or_default();
                series.push(point(format!("{}%", rate), value));
            }
            "summary_payments" => {
                let group = raw.get("trans_group").and_then(|g| g.text());
                let v = value.unwrap_or(&null);
                if group.as_deref() == Some(payments_label.as_str()) && !v.is_empty_php() {
                    let t = label.and_then(|l| l.text()).unwrap_or_default();
                    labels.push(Value::String(t.clone()));
                    series.push(point(format!("{} {}%", t, pct(v, summary("total"))), value));
                }
            }
            _ => {
                let t = label.and_then(|l| l.text()).unwrap_or_default();
                let total_key = if base == "summary_expenses_categories" { "expenses_total_amount" } else { "total" };
                labels.push(Value::String(t.clone()));
                series.push(point(format!("{} {}%", t, pct(value.unwrap_or(&null), summary(total_key))), value));
            }
        }
    }
    let mut m = Map::new();
    m.insert("type".into(), Value::String(chart_type.into()));
    m.insert("labels".into(), Value::Array(labels));
    m.insert("series".into(), Value::Array(series));
    Ok(Value::Object(m))
}
