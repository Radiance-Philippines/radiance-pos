//! The report as JSON: typed columns, rows of scaled integers, the exact values behind them on request.
//!
//! Every money / quantity / percent cell is the figure OSPOS shows, as an integer at the column's scale (the shop's
//! currency, tax or quantity decimals): ₱1,234.56 is 123456 at scale 2. PHP formats it (core/Money.php); no float
//! ever leaves the engine. With "exact": true each row also carries "_exact": the value OSPOS's page received before
//! formatting (MySQL's DECIMAL text, or PHP's float), for the golden-master comparison.

use crate::dec::Dec;
use crate::php::{self, Num};
use serde_json::{Map, Value};

#[derive(Clone, Debug)]
pub struct Col {
    pub key: String,
    pub kind: &'static str,
    pub scale: Option<u32>,
    /// how OSPOS prints it: currency, currency_tax, quantity, plain, percent, date, datetime, text, discount, count
    pub format: &'static str,
}

impl Col {
    pub fn to_json(&self) -> Value {
        let mut m = Map::new();
        m.insert("key".into(), Value::String(self.key.clone()));
        m.insert("kind".into(), Value::String(self.kind.into()));
        if let Some(s) = self.scale {
            m.insert("scale".into(), Value::from(s));
        }
        m.insert("format".into(), Value::String(self.format.into()));
        Value::Object(m)
    }
}

/// Column builders, with the shop's decimals
pub struct Cols<'a> {
    pub cfg: &'a crate::db::Config,
}

impl<'a> Cols<'a> {
    pub fn text(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "text", scale: None, format: "text" }
    }
    pub fn int(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "int", scale: None, format: "plain" }
    }
    /// a count shown through to_quantity_decimals()
    pub fn count(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "int", scale: Some(self.cfg.quantity_decimals), format: "quantity" }
    }
    pub fn money(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "money", scale: Some(self.cfg.currency_decimals), format: "currency" }
    }
    pub fn money_tax(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "money", scale: Some(self.cfg.tax_shown_decimals()), format: "currency_tax" }
    }
    pub fn quantity(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "quantity", scale: Some(self.cfg.quantity_decimals), format: "quantity" }
    }
    /// a value OSPOS prints as MySQL's text (no symbol, no grouping): money at `scale`
    pub fn plain_money(&self, key: &str, scale: u32) -> Col {
        Col { key: key.into(), kind: "money", scale: Some(scale), format: "plain" }
    }
    pub fn plain_quantity(&self, key: &str, scale: u32) -> Col {
        Col { key: key.into(), kind: "quantity", scale: Some(scale), format: "plain" }
    }
    pub fn percent(&self, key: &str, scale: u32, format: &'static str) -> Col {
        Col { key: key.into(), kind: "percent", scale: Some(scale), format }
    }
    pub fn date(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "date", scale: None, format: "date" }
    }
    pub fn datetime(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "date", scale: None, format: "datetime" }
    }
    /// a line discount: percent (discount_type 0, printed "10.00%") or a fixed amount (to_currency)
    pub fn discount(&self, key: &str) -> Col {
        Col { key: key.into(), kind: "money", scale: Some(self.cfg.currency_decimals), format: "discount" }
    }
}

fn big(v: i128) -> i64 {
    match i64::try_from(v) {
        Ok(i) => i,
        Err(_) => crate::fail("figure does not fit 64 bits"),
    }
}

/// Appends a JSON string literal (the escapes serde_json writes)
pub fn push_str_json(buf: &mut String, s: &str) {
    buf.push('"');
    for c in s.chars() {
        match c {
            '"' => buf.push_str("\\\""),
            '\\' => buf.push_str("\\\\"),
            '\n' => buf.push_str("\\n"),
            '\r' => buf.push_str("\\r"),
            '\t' => buf.push_str("\\t"),
            '\u{8}' => buf.push_str("\\b"),
            '\u{c}' => buf.push_str("\\f"),
            c if (c as u32) < 0x20 => buf.push_str(&format!("\\u{:04x}", c as u32)),
            c => buf.push(c),
        }
    }
    buf.push('"');
}

/// One output row, written as JSON text as it is built (a year of detailed sales is 200k rows), plus the exact
/// values on request
pub struct Row {
    m: String,
    exact: Option<String>,
    /// a summary: OSPOS passes it through xss_clean before to_currency, so a NULL figure shows as 0.00
    pub null_is_zero: bool,
}

impl Row {
    pub fn new(exact: bool) -> Row {
        Row { m: String::with_capacity(256), exact: if exact { Some(String::new()) } else { None }, null_is_zero: false }
    }

    /// The summary under a report: a NULL figure (no rows) shows as 0.00 ("" through to_currency)
    pub fn summary(exact: bool) -> Row {
        let mut r = Row::new(exact);
        r.null_is_zero = true;
        r
    }

    fn key(buf: &mut String, key: &str) {
        buf.push(if buf.is_empty() { '{' } else { ',' });
        push_str_json(buf, key);
        buf.push(':');
    }

    fn put(&mut self, key: &str, json: &str) {
        Row::key(&mut self.m, key);
        self.m.push_str(json);
    }

    fn put_i64(&mut self, key: &str, v: i64) {
        Row::key(&mut self.m, key);
        self.m.push_str(itoa(v).as_str());
    }

    fn ex(&mut self, key: &str, v: Option<&str>) {
        if let Some(e) = self.exact.as_mut() {
            Row::key(e, key);
            match v {
                None => e.push_str("null"),
                Some(t) => push_str_json(e, t),
            }
        }
    }

    pub fn null(&mut self, key: &str) {
        self.put(key, "null");
        self.ex(key, None);
    }

    pub fn text(&mut self, key: &str, v: Option<&str>) {
        Row::key(&mut self.m, key);
        match v {
            None => self.m.push_str("null"),
            Some(t) => push_str_json(&mut self.m, t),
        }
    }

    pub fn int(&mut self, key: &str, v: i64) {
        self.put_i64(key, v);
        if self.exact.is_some() {
            self.ex(key, Some(&v.to_string()));
        }
    }

    /// A MySQL DECIMAL value as OSPOS shows it (ICU, HALF EVEN) at `scale`
    pub fn dec(&mut self, key: &str, v: Option<Dec>, scale: u32) {
        match v {
            None if self.null_is_zero => {
                self.put(key, "0");
                self.ex(key, None);
            }
            None => self.null(key),
            Some(d) => {
                self.put_i64(key, big(php::shown_dec(&d, scale)));
                if self.exact.is_some() {
                    self.ex(key, Some(&d.text()));
                }
            }
        }
    }

    /// A value OSPOS prints as MySQL's text: the exact value at `scale` (no rounding happens)
    pub fn plain(&mut self, key: &str, v: Option<Dec>, scale: u32) {
        match v {
            None => self.null(key),
            Some(d) => {
                self.put_i64(key, big(d.scaled(scale)));
                if self.exact.is_some() {
                    self.ex(key, Some(&d.text()));
                }
            }
        }
    }

    /// A PHP float as OSPOS shows it (to_currency of the float)
    pub fn float(&mut self, key: &str, f: f64, scale: u32) {
        self.put_i64(key, big(php::shown(Num::Float(f), scale)));
        if self.exact.is_some() {
            self.ex(key, Some(&format!("{:?}", f)));
        }
    }

    /// A PHP number (int or float) as to_currency shows it
    pub fn num(&mut self, key: &str, n: Num, scale: u32) {
        self.num_as(key, n, n, scale)
    }

    /// A PHP number shown as `shown` (e.g. after PHP turned it into text and back), recorded as `n`
    pub fn num_as(&mut self, key: &str, shown: Num, n: Num, scale: u32) {
        self.put_i64(key, big(php::shown(shown, scale)));
        let t = match n {
            Num::Int(i) => i.to_string(),
            Num::Float(f) => format!("{:?}", f),
        };
        self.ex(key, Some(&t));
    }

    pub fn raw(&mut self, key: &str, v: Value) {
        let t = v.to_string();
        self.put(key, &t);
    }

    /// The row's sort key as it was sorted (exact mode only): a text that sorts in the report's order, without the
    /// engine's own tie-break, so a comparison can accept MariaDB's order among equal keys
    pub fn order(&mut self, key: String) {
        if self.exact.is_some() {
            Row::key(&mut self.m, "_order");
            push_str_json(&mut self.m, &key);
        }
    }

    /// The row as JSON text
    pub fn to_json(self) -> String {
        let mut m = self.m;
        if let Some(mut e) = self.exact {
            if !e.is_empty() {
                e.push('}');
                Row::key(&mut m, "_exact");
                m.push_str(&e);
            }
        }
        if m.is_empty() {
            m.push('{');
        }
        m.push('}');
        m
    }
}

fn itoa(v: i64) -> String {
    v.to_string()
}

/// A raw value OSPOS's graphical controller reads from a model row (after xss_clean: MySQL's text or PHP's number)
#[derive(Clone, Debug)]
pub enum RawVal {
    Null,
    Dec(Dec),
    Num(Num),
    Text(String),
}

impl RawVal {
    /// PHP's numeric value of it (null and non-numeric text are 0)
    pub fn as_f64(&self) -> f64 {
        match self {
            RawVal::Null => 0.0,
            RawVal::Dec(d) => d.to_f64(),
            RawVal::Num(n) => n.as_f64(),
            RawVal::Text(t) => t.trim().parse::<f64>().unwrap_or(0.0),
        }
    }

    /// The text OSPOS's page receives for it (json_encode of the string)
    pub fn text(&self) -> Option<String> {
        match self {
            RawVal::Null => None,
            RawVal::Dec(d) => Some(d.text()),
            RawVal::Num(Num::Int(i)) => Some(i.to_string()),
            RawVal::Num(Num::Float(f)) => Some(php::float_text(*f)),
            RawVal::Text(t) => Some(t.clone()),
        }
    }

    pub fn is_empty_php(&self) -> bool {
        match self {
            RawVal::Null => true,
            RawVal::Dec(d) => d.is_zero() && d.s == 0,
            RawVal::Num(Num::Int(i)) => *i == 0,
            RawVal::Num(Num::Float(f)) => *f == 0.0,
            RawVal::Text(t) => t.is_empty() || t == "0",
        }
    }
}

/// The whole answer (rows, summary and details already written as JSON text)
#[derive(Default)]
pub struct Report {
    pub columns: Vec<Col>,
    pub rows: Vec<String>,
    pub summary_columns: Vec<Col>,
    pub summary: Option<String>,
    pub detail_columns: Vec<Col>,
    /// per listed sale / receiving (in the list's order): its lines
    pub details: Option<Vec<(String, Vec<String>)>>,
    pub rewards: Option<Map<String, Value>>,
    pub chart: Option<Value>,
    pub extra: Map<String, Value>,
    /// the model rows' raw values the graphical controller reads, by key
    pub raw_rows: Vec<crate::FxMap<&'static str, RawVal>>,
    /// the model summary's raw values
    pub raw_summary: crate::FxMap<&'static str, RawVal>,
}
