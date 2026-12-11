//! The shop's file, opened read-only, and the settings and inputs a report runs with.

use rusqlite::{Connection, OpenFlags};
use serde_json::{Map, Value};
use std::collections::HashMap;
use std::time::Duration;

/// Opens a shop's pos.sqlite for reading only: SQLITE_OPEN_READ_ONLY, PRAGMA query_only, busy_timeout 5000. In WAL
/// mode a reader never blocks the cashier's writes (nor waits for them).
pub fn open(path: &str) -> Result<Connection, String> {
    if !std::path::Path::new(path).is_file() {
        return Err(format!("no database file: {}", path));
    }
    let flags = OpenFlags::SQLITE_OPEN_READ_ONLY | OpenFlags::SQLITE_OPEN_NO_MUTEX;
    let conn = Connection::open_with_flags(path, flags).map_err(|e| format!("cannot open {}: {}", path, e))?;
    conn.busy_timeout(Duration::from_millis(5000)).map_err(|e| e.to_string())?;
    conn.execute_batch("PRAGMA query_only = ON; PRAGMA temp_store = MEMORY; PRAGMA cache_size = -65536;")
        .map_err(|e| e.to_string())?;
    // a file that is not a shop's database fails here, before any report runs
    conn.query_row("SELECT COUNT(*) FROM app_config", [], |r| r.get::<_, i64>(0))
        .map_err(|e| format!("not a radiance-pos shop database ({}): {}", path, e))?;
    Ok(conn)
}

/// The shop settings the report code reads (app_config)
#[derive(Clone, Debug)]
pub struct Config {
    raw: HashMap<String, String>,
    /// totals_decimals(): currency_decimals, 0 when empty
    pub currency_decimals: u32,
    pub tax_decimals: u32,
    pub quantity_decimals: u32,
    /// `if ($this->config->item('tax_included'))`
    pub tax_included: bool,
    /// `empty($this->config->item('date_or_time_format'))` is false: the inputs are date AND time
    pub date_and_time: bool,
    pub multi_pack: bool,
    pub currency_symbol: String,
}

/// PHP's truthiness of a config text ("" and "0" are false)
fn truthy(v: Option<&String>) -> bool {
    match v {
        None => false,
        Some(s) => !(s.is_empty() || s == "0"),
    }
}

fn decimals(v: Option<&String>) -> u32 {
    // `$config->item('x') ? $config->item('x') : 0`, then used as a number
    match v {
        Some(s) if truthy(Some(s)) => s.trim().parse::<i64>().unwrap_or(0).clamp(0, 9) as u32,
        _ => 0,
    }
}

impl Config {
    pub fn load(conn: &Connection, overrides: Option<&Map<String, Value>>) -> Result<Config, String> {
        let mut raw = HashMap::new();
        let mut st = conn.prepare("SELECT key, value FROM app_config").map_err(|e| e.to_string())?;
        let rows = st
            .query_map([], |r| Ok((r.get::<_, String>(0)?, r.get::<_, String>(1)?)))
            .map_err(|e| e.to_string())?;
        for row in rows {
            let (k, v) = row.map_err(|e| e.to_string())?;
            raw.insert(k, v);
        }
        if let Some(o) = overrides {
            for (k, v) in o {
                let text = match v {
                    Value::String(s) => s.clone(),
                    Value::Null => String::new(),
                    Value::Bool(b) => if *b { "1".into() } else { String::new() },
                    other => other.to_string(),
                };
                raw.insert(k.clone(), text);
            }
        }
        Ok(Config {
            currency_decimals: decimals(raw.get("currency_decimals")),
            tax_decimals: decimals(raw.get("tax_decimals")),
            quantity_decimals: decimals(raw.get("quantity_decimals")),
            tax_included: truthy(raw.get("tax_included")),
            date_and_time: truthy(raw.get("date_or_time_format")),
            multi_pack: raw.get("multi_pack_enabled").map(|s| s == "1").unwrap_or(false),
            currency_symbol: raw.get("currency_symbol").cloned().unwrap_or_default(),
            raw,
        })
    }

    pub fn get(&self, key: &str) -> Option<&str> {
        self.raw.get(key).map(|s| s.as_str())
    }

    /// to_currency_tax(): tax decimals when prices include tax, else currency decimals
    pub fn tax_shown_decimals(&self) -> u32 {
        if self.get("tax_included") == Some("1") {
            self.tax_decimals
        } else {
            self.currency_decimals
        }
    }
}

/// The wording that ends up inside report figures (type codes, payment groups, payment names). en-US by default;
/// the caller passes the shop's language as "labels" (radiance-pos's language files).
#[derive(Clone, Debug)]
pub struct Labels {
    map: HashMap<String, String>,
}

const LABELS_EN: &[(&str, &str)] = &[
    ("reports_code_pos", "POS"),
    ("reports_code_invoice", "INV"),
    ("reports_code_work_order", "W/O"),
    ("reports_code_quote", "Q"),
    ("reports_code_return", "RET"),
    ("reports_code_canceled", "CNL"),
    ("reports_trans_sales", "Sales"),
    ("reports_trans_payments", "Payments"),
    ("reports_trans_nopay_sales", "Sales with no payment"),
    ("sales_invoice", "Invoice"),
    ("sales_return", "Return"),
    ("sales_giftcard", "Gift Card"),
    ("sales_cash", "Cash"),
    ("sales_due", "Due"),
    ("sales_check", "Check"),
    ("sales_credit", "Credit Card"),
    ("sales_debit", "Debit Card"),
];

impl Labels {
    pub fn new(overrides: Option<&Map<String, Value>>) -> Labels {
        let mut map: HashMap<String, String> = LABELS_EN.iter().map(|(k, v)| (k.to_string(), v.to_string())).collect();
        if let Some(o) = overrides {
            for (k, v) in o {
                if let Value::String(s) = v {
                    map.insert(k.clone(), s.clone());
                }
            }
        }
        Labels { map }
    }

    /// $this->lang->line(key): FALSE (here None) for a key the language files do not have
    pub fn line(&self, key: &str) -> Option<&str> {
        self.map.get(key).map(|s| s.as_str())
    }

    pub fn get(&self, key: &str) -> &str {
        self.line(key).unwrap_or("")
    }
}

/// A report's inputs (the JSON --params), read the way the report's URL segments are read
#[derive(Clone, Debug)]
pub struct Params {
    pub raw: Map<String, Value>,
}

impl Params {
    pub fn str(&self, key: &str) -> Option<String> {
        match self.raw.get(key) {
            None | Some(Value::Null) => None,
            Some(Value::String(s)) => Some(s.clone()),
            Some(Value::Bool(b)) => Some(if *b { "1".into() } else { String::new() }),
            Some(other) => Some(other.to_string()),
        }
    }

    pub fn str_or(&self, key: &str, default: &str) -> String {
        self.str(key).unwrap_or_else(|| default.to_string())
    }

    pub fn req(&self, key: &str) -> Result<String, String> {
        self.str(key).ok_or_else(|| format!("missing parameter: {}", key))
    }

    pub fn int(&self, key: &str) -> Result<i64, String> {
        let s = self.req(key)?;
        s.trim().parse::<i64>().map_err(|_| format!("parameter {} is not a whole number: {}", key, s))
    }

    pub fn flag(&self, key: &str) -> bool {
        matches!(self.raw.get(key), Some(Value::Bool(true))) || self.str(key).map(|s| s == "1" || s == "true").unwrap_or(false)
    }
}

/// `location_id`: 'all' or a location id
pub fn location(p: &Params) -> Result<Option<i64>, String> {
    let s = p.str_or("location_id", "all");
    if s == "all" {
        return Ok(None);
    }
    s.trim().parse::<i64>().map(Some).map_err(|_| format!("location_id must be 'all' or a location id, not {}", s))
}

/// `locations`: the locations the person may read, ids separated by commas, sent for someone who holds only some of
/// the shop's locations of the report's module (their "All" is all of theirs); absent: every location; empty: none
pub fn locations(p: &Params) -> Result<Option<Vec<i64>>, String> {
    let Some(s) = p.str("locations") else {
        return Ok(None);
    };
    if s.trim().is_empty() {
        return Ok(Some(Vec::new()));
    }
    s.split(',')
        .map(|id| id.trim().parse::<i64>().map_err(|_| format!("locations must be location ids separated by commas, not {}", s)))
        .collect::<Result<Vec<i64>, String>>()
        .map(Some)
}

/// `locations` as SQL: " AND <column> IN (..)", " AND 0" for none, "" for every location
pub fn locations_sql(column: &str, ids: &Option<Vec<i64>>) -> String {
    match ids {
        None => String::new(),
        Some(ids) if ids.is_empty() => " AND 0".to_string(),
        Some(ids) => format!(" AND {} IN ({})", column, ids.iter().map(i64::to_string).collect::<Vec<_>>().join(",")),
    }
}

fn valid_date(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 10
        && b[4] == b'-'
        && b[7] == b'-'
        && b.iter().enumerate().all(|(i, c)| i == 4 || i == 7 || c.is_ascii_digit())
}

fn valid_datetime(s: &str) -> bool {
    let b = s.as_bytes();
    b.len() == 19
        && valid_date(&s[..10])
        && b[10] == b' '
        && b[13] == b':'
        && b[16] == b':'
        && b[11..].iter().enumerate().all(|(i, c)| i == 2 || i == 5 || c.is_ascii_digit())
}

/// The day after a YYYY-MM-DD date (proleptic Gregorian, as MySQL)
pub fn next_day(d: &str) -> String {
    add_days(d, 1)
}

fn days_in_month(y: i64, m: i64) -> i64 {
    match m {
        1 | 3 | 5 | 7 | 8 | 10 | 12 => 31,
        4 | 6 | 9 | 11 => 30,
        _ => {
            if (y % 4 == 0 && y % 100 != 0) || y % 400 == 0 {
                29
            } else {
                28
            }
        }
    }
}

fn to_days(y: i64, m: i64, d: i64) -> i64 {
    // days since 0000-03-01 style civil algorithm (Howard Hinnant)
    let y = if m <= 2 { y - 1 } else { y };
    let era = if y >= 0 { y } else { y - 399 } / 400;
    let yoe = y - era * 400;
    let mp = (m + 9) % 12;
    let doy = (153 * mp + 2) / 5 + d - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    era * 146097 + doe
}

fn from_days(z: i64) -> (i64, i64, i64) {
    let era = if z >= 0 { z } else { z - 146096 } / 146097;
    let doe = z - era * 146097;
    let yoe = (doe - doe / 1460 + doe / 36524 - doe / 146096) / 365;
    let y = yoe + era * 400;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    (if m <= 2 { y + 1 } else { y }, m, d)
}

/// DATE_ADD / DATE_SUB on a YYYY-MM-DD date
pub fn add_days(d: &str, n: i64) -> String {
    let y: i64 = d[0..4].parse().unwrap_or(0);
    let m: i64 = d[5..7].parse().unwrap_or(1);
    let day: i64 = d[8..10].parse().unwrap_or(1);
    let day = day.min(days_in_month(y, m.clamp(1, 12)));
    let (y2, m2, d2) = from_days(to_days(y, m, day) + n);
    format!("{:04}-{:02}-{:02}", y2, m2, d2)
}

/// The date range of a report, as the reports filter it: `DATE(sale_time) BETWEEN start AND end` (a shop reporting by
/// date), or `sale_time BETWEEN start AND end` (a shop reporting by date and time). Stored times are the shop's
/// local text 'YYYY-MM-DD HH:MM:SS', so both are text comparisons that use the time index.
#[derive(Clone, Debug)]
pub struct Range {
    /// lower bound, inclusive
    pub lo: String,
    /// upper bound
    pub hi: String,
    /// hi is exclusive (the day after the end date) rather than inclusive
    pub hi_exclusive: bool,
    pub start: String,
    pub end: String,
}

impl Range {
    pub fn from_params(p: &Params, cfg: &Config) -> Result<Range, String> {
        let start = p.req("start_date")?;
        let end = p.req("end_date")?;
        if cfg.date_and_time {
            let norm = |s: &str| -> Result<String, String> {
                if valid_datetime(s) {
                    Ok(s.to_string())
                } else if valid_date(s) {
                    Ok(format!("{} 00:00:00", s))
                } else {
                    Err(format!("not a date and time (YYYY-MM-DD HH:MM:SS): {}", s))
                }
            };
            Ok(Range { lo: norm(&start)?, hi: norm(&end)?, hi_exclusive: false, start, end })
        } else {
            if !valid_date(&start) || !valid_date(&end) {
                return Err(format!("dates must be YYYY-MM-DD: {} / {}", start, end));
            }
            Ok(Range { lo: start.clone(), hi: next_day(&end), hi_exclusive: true, start, end })
        }
    }

    /// `col >= ? AND col < ?` (or `<=`), for a text time column
    pub fn sql(&self, col: &str) -> String {
        format!(
            "{col} >= '{}' AND {col} {} '{}'",
            self.lo.replace('\'', "''"),
            if self.hi_exclusive { "<" } else { "<=" },
            self.hi.replace('\'', "''"),
            col = col
        )
    }
}

pub fn valid_date_text(s: &str) -> bool {
    valid_date(s)
}

pub fn valid_datetime_text(s: &str) -> bool {
    valid_datetime(s)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn dates_roll_over() {
        assert_eq!(next_day("2024-02-28"), "2024-02-29");
        assert_eq!(next_day("2023-02-28"), "2023-03-01");
        assert_eq!(next_day("2025-12-31"), "2026-01-01");
        assert_eq!(add_days("2026-10-21", -30), "2026-09-21");
        assert_eq!(add_days("2026-03-05", -7), "2026-02-26");
    }
}
