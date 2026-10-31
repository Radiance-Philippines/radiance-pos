//! Exact decimals, computed the way MariaDB computes the reports' DECIMAL expressions, on integers.
//!
//! A shop's SQLite file holds every DECIMAL(p,s) column as an INTEGER of value x 10^s (core/schema_map.php). `Dec`
//! is such a value with its scale: v / 10^s, exact. The operations follow MariaDB's decimal arithmetic
//! (strings/decimal.c):
//! - `+`, `-`: exact, the result keeps the larger scale;
//! - `*`: exact, the scales add up;
//! - `/` ([`Dec::div`]): the quotient is cut (not rounded) after a number of fraction digits that MariaDB derives
//!   from the operands' scales in 9-digit words plus `div_precision_increment` (4): 1/7 = 0.142857142,
//!   100/112.0000 = 0.892857142, 5.000/3.000 = 1.666666666666666666 (checked against MariaDB 11.4: `1/3*3` = 1.0000);
//! - `ROUND(x, d)` ([`Dec::round`]): half away from zero.
//! A value MariaDB sends back is rounded half up to the expression's own scale ([`Dec::at_scale`]).

use std::cmp::Ordering;
use std::fmt;

#[derive(Clone, Copy, Debug)]
pub struct Dec {
    pub v: i128,
    pub s: u32,
}

pub fn p10(n: u32) -> i128 {
    10i128.checked_pow(n).unwrap_or_else(|| crate::fail(&format!("decimal scale too large: {}", n)))
}

fn ovf() -> ! {
    crate::fail("decimal overflow")
}

impl Dec {
    pub const fn new(v: i128, s: u32) -> Dec {
        Dec { v, s }
    }

    pub const fn zero() -> Dec {
        Dec { v: 0, s: 0 }
    }

    pub fn from_scaled(v: i64, s: u32) -> Dec {
        Dec { v: v as i128, s }
    }

    pub fn is_zero(&self) -> bool {
        self.v == 0
    }

    /// The same value at a larger scale (exact)
    pub fn widen(self, s: u32) -> Dec {
        if s <= self.s {
            return self;
        }
        Dec { v: self.v.checked_mul(p10(s - self.s)).unwrap_or_else(|| ovf()), s }
    }

    pub fn add(self, o: Dec) -> Dec {
        let s = self.s.max(o.s);
        let a = self.widen(s);
        let b = o.widen(s);
        Dec { v: a.v.checked_add(b.v).unwrap_or_else(|| ovf()), s }
    }

    pub fn sub(self, o: Dec) -> Dec {
        self.add(o.neg())
    }

    pub fn neg(self) -> Dec {
        Dec { v: -self.v, s: self.s }
    }

    pub fn mul(self, o: Dec) -> Dec {
        Dec { v: self.v.checked_mul(o.v).unwrap_or_else(|| ovf()), s: self.s + o.s }
    }

    /// MariaDB's decimal division (do_div_mod): None when dividing by zero (SQL NULL)
    pub fn div(self, o: Dec, incr: u32) -> Option<Dec> {
        if o.v == 0 {
            return None;
        }
        let words = |digits: u32| (digits + 8) / 9 * 9;
        let f1 = words(self.s);
        let f2 = words(o.s);
        let incr2 = (incr as i64 - (f1 - self.s) as i64 - (f2 - o.s) as i64).max(0) as u32;
        let frac = words(f1 + f2 + incr2);
        let e = frac + o.s - self.s;
        let num = self.v.checked_mul(p10(e)).unwrap_or_else(|| ovf());
        Some(Dec { v: num / o.v, s: frac })
    }

    /// ROUND(x, d): half away from zero; a value with fewer decimals keeps its value at scale d
    pub fn round(self, d: u32) -> Dec {
        if d >= self.s {
            return self.widen(d);
        }
        let f = p10(self.s - d);
        let q = self.v / f;
        let r = (self.v % f).abs();
        let q = if r * 2 >= f { q + self.v.signum() } else { q };
        Dec { v: q, s: d }
    }

    /// The value as MariaDB sends it for an expression of scale `s` (rounded half up when it has more digits)
    pub fn at_scale(self, s: u32) -> Dec {
        if s >= self.s {
            self.widen(s)
        } else {
            self.round(s)
        }
    }

    /// PHP bcmath's result at scale `s`: the digits after it cut off (toward zero), as bcsub(a, b, s) gives it
    pub fn trunc(self, s: u32) -> Dec {
        if s >= self.s {
            self.widen(s)
        } else {
            Dec { v: self.v / p10(self.s - s), s }
        }
    }

    /// The integer at scale `s` (exact when s >= self.s, else half up)
    pub fn scaled(self, s: u32) -> i128 {
        self.at_scale(s).v
    }

    pub fn signum(&self) -> i32 {
        self.v.signum() as i32
    }

    pub fn cmp_num(&self, o: &Dec) -> Ordering {
        let s = self.s.max(o.s);
        self.widen(s).v.cmp(&o.widen(s).v)
    }

    /// MySQL's text of a DECIMAL value: every digit of the scale ("12.3450000", "-0.50", "7")
    pub fn text(&self) -> String {
        let neg = self.v < 0;
        let digits = self.v.unsigned_abs().to_string();
        let s = self.s as usize;
        let body = if s == 0 {
            digits
        } else if digits.len() > s {
            format!("{}.{}", &digits[..digits.len() - s], &digits[digits.len() - s..])
        } else {
            format!("0.{}{}", "0".repeat(s - digits.len()), digits)
        };
        if neg {
            format!("-{}", body)
        } else {
            body
        }
    }

    /// The value as a PHP float (what PHP makes of MySQL's text: a correctly rounded double)
    pub fn to_f64(&self) -> f64 {
        self.text().parse::<f64>().unwrap_or(0.0)
    }
}

impl PartialEq for Dec {
    fn eq(&self, o: &Dec) -> bool {
        self.cmp_num(o) == Ordering::Equal
    }
}

impl fmt::Display for Dec {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.text())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn division_cuts_after_mariadb_words() {
        // checked against MariaDB 11.4.13
        let one = Dec::new(1, 0);
        let seven = Dec::new(7, 0);
        assert_eq!(one.div(seven, 4).unwrap().text(), "0.142857142");
        let q = Dec::new(100, 0).div(Dec::new(1120000, 4), 4).unwrap();
        assert_eq!(q.text(), "0.892857142");
        let q = Dec::new(5000, 3).div(Dec::new(3000, 3), 4).unwrap();
        assert_eq!(q.text(), "1.666666666666666666");
        // 1/3*3 shows 1.0000: the quotient keeps 9 digits, the product is rounded to scale 4 only when sent
        let third = one.div(Dec::new(3, 0), 4).unwrap();
        assert_eq!(third.mul(Dec::new(3, 0)).at_scale(4).text(), "1.0000");
        assert!(one.div(Dec::zero(), 4).is_none());
    }

    #[test]
    fn round_half_away_from_zero() {
        assert_eq!(Dec::new(12345, 3).round(2).text(), "12.35");
        assert_eq!(Dec::new(-12345, 3).round(2).text(), "-12.35");
        assert_eq!(Dec::new(12344, 3).round(2).text(), "12.34");
        assert_eq!(Dec::new(5, 0).round(2).text(), "5.00");
        assert_eq!(Dec::new(-4, 3).round(2).text(), "0.00");
    }

    #[test]
    fn trunc_cuts_toward_zero_as_bcmath() {
        assert_eq!(Dec::new(1234567, 5).trunc(4).text(), "12.3456");
        assert_eq!(Dec::new(-1234567, 5).trunc(4).text(), "-12.3456");
        assert_eq!(Dec::new(5, 2).trunc(4).text(), "0.0500");
    }

    #[test]
    fn text_keeps_the_scale() {
        assert_eq!(Dec::new(-50, 2).text(), "-0.50");
        assert_eq!(Dec::new(7, 0).text(), "7");
        assert_eq!(Dec::new(123450000, 7).text(), "12.3450000");
    }
}
