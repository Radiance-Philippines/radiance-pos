//! What OSPOS's PHP 7.4 does to a figure before the page shows it, on integers where it can.
//!
//! - `to_currency()` / `to_quantity_decimals()` (helpers/locale_helper.php) hand the value to ICU's NumberFormatter.
//!   A MySQL text such as "18.525" becomes a PHP float first (an integer text such as "12" stays an integer); ICU
//!   rounds the float's shortest decimal form HALF EVEN to the shop's decimals: 18.525 shows as 18.52 although
//!   MariaDB's own ROUND gives 18.53. [`shown`] returns that figure as an integer at the shown scale.
//! - A PHP float turned into text (xss_clean on a summary, string concatenation) keeps 14 significant digits
//!   (php.ini precision = 14): [`float_text`].
//! - PHP 7.4's round() pre-rounds to 15 significant digits before rounding: [`round74`].

use crate::dec::{p10, Dec};

/// A number as PHP holds it after converting MySQL's text
#[derive(Clone, Copy, Debug)]
pub enum Num {
    Int(i64),
    Float(f64),
}

impl Num {
    /// PHP's numeric-string conversion of MySQL's text: digits only -> int, anything else -> float
    pub fn of_dec(d: &Dec) -> Num {
        if d.s == 0 {
            if let Ok(i) = i64::try_from(d.v) {
                return Num::Int(i);
            }
        }
        Num::Float(d.to_f64())
    }

    pub fn as_f64(&self) -> f64 {
        match *self {
            Num::Int(i) => i as f64,
            Num::Float(f) => f,
        }
    }
}

/// The shortest decimal digits that give back the same double: (negative, digits, exponent of the first digit)
fn shortest(f: f64) -> (bool, Vec<u8>, i32) {
    let text = format!("{:e}", f); // Rust prints the shortest round-trip form, as ICU's double-conversion does
    let (mant, exp) = text.split_once('e').unwrap_or((&text, "0"));
    let neg = mant.starts_with('-');
    let digits: Vec<u8> = mant.bytes().filter(|b| b.is_ascii_digit()).map(|b| b - b'0').collect();
    (neg, digits, exp.parse::<i32>().unwrap_or(0))
}

/// Digits d0.d1d2... x 10^exp rounded HALF EVEN to `decimals` fraction digits, as an integer at that scale
fn round_half_even(neg: bool, digits: &[u8], exp: i32, decimals: u32) -> i128 {
    // the number is 0.d0d1d2... x 10^(exp+1); keep the digits down to 10^-decimals
    let keep = exp + 1 + decimals as i32; // how many leading digits are kept
    let mut v: i128 = 0;
    if keep <= 0 {
        // everything is below the last kept place: round 0.000ddd
        let half_or_more = keep == 0 && !digits.is_empty() && digits[0] >= 5;
        let above_half = keep == 0 && half_or_more && (digits[0] > 5 || digits[1..].iter().any(|&d| d != 0));
        // exactly half rounds to even (0)
        if above_half {
            v = 1;
        }
        return if neg { -v } else { v };
    }
    for i in 0..keep as usize {
        let d = if i < digits.len() { digits[i] } else { 0 };
        v = v * 10 + d as i128;
    }
    let k = keep as usize;
    if k < digits.len() {
        let first = digits[k];
        let rest_nonzero = digits[k + 1..].iter().any(|&d| d != 0);
        let up = first > 5 || (first == 5 && (rest_nonzero || v % 2 == 1));
        if up {
            v += 1;
        }
    }
    if neg {
        -v
    } else {
        v
    }
}

/// The figure ICU shows for a PHP number at `decimals` fraction digits (HALF EVEN), as an integer at that scale
pub fn shown(n: Num, decimals: u32) -> i128 {
    match n {
        Num::Int(i) => (i as i128).checked_mul(p10(decimals)).unwrap_or_else(|| crate::fail("figure too large")),
        Num::Float(f) => {
            if f == 0.0 || !f.is_finite() {
                return 0;
            }
            let (neg, digits, exp) = shortest(f);
            round_half_even(neg, &digits, exp, decimals)
        }
    }
}

/// The figure shown for MySQL's text of a DECIMAL value
pub fn shown_dec(d: &Dec, decimals: u32) -> i128 {
    // A decimal of at most 15 significant digits comes back from a double unchanged (shortest form = its own
    // digits), so ICU's HALF EVEN applies to the exact value: no text, no float
    let mut v = d.v;
    let mut s = d.s;
    while s > 0 && v % 10 == 0 {
        v /= 10;
        s -= 1;
    }
    if v.unsigned_abs() < 1_000_000_000_000_000 {
        if s <= decimals {
            return v * p10(decimals - s);
        }
        let f = p10(s - decimals);
        let q = v / f;
        let r = (v % f).abs() * 2;
        let up = r > f || (r == f && q % 2 != 0);
        return if up { q + v.signum() } else { q };
    }
    shown(Num::of_dec(d), decimals)
}

/// PHP 7.4's (string) of a float, precision 14 (zend_gcvt): "15513", "0.1", "1.0E+25", "-0"
pub fn float_text(f: f64) -> String {
    if f.is_nan() {
        return "NAN".into();
    }
    if f.is_infinite() {
        return if f > 0.0 { "INF".into() } else { "-INF".into() };
    }
    if f == 0.0 {
        return if f.is_sign_negative() { "-0".into() } else { "0".into() };
    }
    let text = format!("{:.13e}", f); // 14 significant digits, correctly rounded
    let (mant, exp) = text.split_once('e').unwrap();
    let exp: i32 = exp.parse().unwrap();
    let neg = mant.starts_with('-');
    let mut digits: Vec<u8> = mant.bytes().filter(|b| b.is_ascii_digit()).collect();
    while digits.len() > 1 && *digits.last().unwrap() == b'0' {
        digits.pop();
    }
    let ds = String::from_utf8(digits).unwrap();
    let mut out = String::new();
    if neg {
        out.push('-');
    }
    if exp < -4 || exp >= 14 {
        // 1.0E+25 / 1.5E-5: the mantissa always has a fraction digit
        out.push_str(&ds[..1]);
        out.push('.');
        out.push_str(if ds.len() > 1 { &ds[1..] } else { "0" });
        out.push('E');
        out.push(if exp < 0 { '-' } else { '+' });
        out.push_str(&exp.abs().to_string());
    } else if exp < 0 {
        out.push_str("0.");
        out.push_str(&"0".repeat((-exp - 1) as usize));
        out.push_str(&ds);
    } else {
        let int_len = exp as usize + 1;
        if ds.len() <= int_len {
            out.push_str(&ds);
            out.push_str(&"0".repeat(int_len - ds.len()));
        } else {
            out.push_str(&ds[..int_len]);
            out.push('.');
            out.push_str(&ds[int_len..]);
        }
    }
    out
}

/// What PHP makes of a float's text again (xss_clean turns a summary float into text; to_currency reads it back)
pub fn float_via_text(f: f64) -> f64 {
    float_text(f).parse::<f64>().unwrap_or(f)
}

fn intpow10(power: i32) -> f64 {
    if !(0..=22).contains(&power) {
        return 10f64.powi(power);
    }
    const P: [f64; 23] = [
        1e0, 1e1, 1e2, 1e3, 1e4, 1e5, 1e6, 1e7, 1e8, 1e9, 1e10, 1e11, 1e12, 1e13, 1e14, 1e15, 1e16, 1e17, 1e18,
        1e19, 1e20, 1e21, 1e22,
    ];
    P[power as usize]
}

fn round_helper(value: f64) -> f64 {
    if value >= 0.0 {
        (value + 0.5).floor()
    } else {
        (value - 0.5).ceil()
    }
}

/// PHP 7.4's round($value, $places) (ext/standard/math.c _php_math_round, PHP_ROUND_HALF_UP)
pub fn round74(value: f64, places: i32) -> f64 {
    if !value.is_finite() || value == 0.0 {
        return value;
    }
    let precision_places = 14 - value.abs().log10().floor() as i32;
    let f1 = intpow10(places.abs());
    let mut tmp;
    if precision_places > places && precision_places - 15 < places {
        let use_precision = precision_places;
        let f = intpow10(use_precision.abs());
        let basic = if use_precision >= 0 { value * f } else { value / f };
        tmp = round_helper(basic);
        let shift = (places - use_precision).abs();
        tmp /= intpow10(shift);
    } else {
        tmp = if places >= 0 { value * f1 } else { value / f1 };
        if tmp.abs() >= 1e15 {
            return value;
        }
    }
    tmp = round_helper(tmp);
    if places.abs() < 23 {
        if places > 0 {
            tmp /= f1;
        } else {
            tmp *= f1;
        }
    }
    tmp
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn icu_rounds_the_shortest_form_half_even() {
        assert_eq!(shown_dec(&Dec::new(18525, 3), 2), 1852);
        assert_eq!(shown_dec(&Dec::new(18535, 3), 2), 1854);
        assert_eq!(shown_dec(&Dec::new(15425, 3), 2), 1542);
        assert_eq!(shown_dec(&Dec::new(-15425, 3), 2), -1542);
        assert_eq!(shown_dec(&Dec::new(1234565, 4), 2), 12346);
        assert_eq!(shown_dec(&Dec::new(12, 0), 2), 1200);
        assert_eq!(shown_dec(&Dec::new(4, 3), 2), 0);
        assert_eq!(shown_dec(&Dec::new(6, 3), 2), 1);
        assert_eq!(shown_dec(&Dec::new(5, 3), 2), 0);
        assert_eq!(shown_dec(&Dec::new(15, 3), 2), 2);
        assert_eq!(shown(Num::Float(10.0 - 1.505), 2), 850);
    }

    #[test]
    fn php_float_text_has_14_digits() {
        assert_eq!(float_text(15513.0), "15513");
        assert_eq!(float_text(0.1 + 0.2), "0.3");
        assert_eq!(float_text(104650.03000000001), "104650.03");
        assert_eq!(float_text(1e25), "1.0E+25");
        assert_eq!(float_text(0.00001), "1.0E-5");
        assert_eq!(float_text(-2.5), "-2.5");
        assert_eq!(float_text(123456789012345.0), "1.2345678901234E+14");
    }
}
