//! Text order and equality as OSPOS's MySQL tables compare it: utf8mb3_general_ci (every OSPOS table).
//!
//! Each character weighs a 16-bit value (mostly the upper-case letter without its accent: a, A, á all weigh 0x41);
//! the table holds the 1,108 characters whose weight is not their own code point, read from MariaDB itself. The
//! collation is PAD SPACE: trailing spaces do not count ("abc" = "abc  "). GROUP BY, ORDER BY, MAX() and LIKE on
//! text in the reports follow this order.

use crate::collate_table::GENERAL_CI;
use std::cmp::Ordering;

#[inline]
pub fn weight(c: char) -> u32 {
    let cp = c as u32;
    if cp < 0x80 {
        // ASCII: only a-z weigh differently (as A-Z)
        return if (0x61..=0x7A).contains(&cp) { cp - 0x20 } else { cp };
    }
    if cp > 0xFFFF {
        return 0xFFFD; // utf8mb3 holds no character outside the BMP
    }
    match GENERAL_CI.binary_search_by_key(&(cp as u16), |&(k, _)| k) {
        Ok(i) => GENERAL_CI[i].1 as u32,
        Err(_) => cp,
    }
}

/// The weights of a text without its trailing spaces: equal keys = equal under the collation
pub fn key(s: &str) -> Vec<u16> {
    s.trim_end_matches(' ').chars().map(|c| weight(c) as u16).collect()
}

/// The collation key as hex (4 digits a character): sorts like the collation (apart from PAD SPACE between a text
/// and its own prefix followed by a control character)
pub fn hex_key(s: &str) -> String {
    key(s).iter().map(|w| format!("{:04X}", w)).collect()
}

/// A key for an optional text: NULL sorts first
pub fn hex_key_opt(s: Option<&str>) -> String {
    match s {
        None => String::new(),
        Some(t) => format!("~{}", hex_key(t)),
    }
}

/// A number as a text that sorts like the number (fixed width, negatives first)
pub fn num_key(v: i128) -> String {
    format!("{:040}", (v as i128).wrapping_add(i128::MAX / 2))
}

pub fn cmp(a: &str, b: &str) -> Ordering {
    if a == b {
        return Ordering::Equal;
    }
    let mut ia = a.trim_end_matches(' ').chars();
    let mut ib = b.trim_end_matches(' ').chars();
    loop {
        match (ia.next(), ib.next()) {
            (None, None) => return Ordering::Equal,
            // the shorter text is compared as if padded with spaces
            (None, Some(c)) => return 0x20.cmp(&weight(c)),
            (Some(c), None) => return weight(c).cmp(&0x20),
            (Some(x), Some(y)) => {
                let o = weight(x).cmp(&weight(y));
                if o != Ordering::Equal {
                    return o;
                }
            }
        }
    }
}

/// NULL sorts first (MySQL ascending order)
pub fn cmp_opt(a: Option<&str>, b: Option<&str>) -> Ordering {
    match (a, b) {
        (None, None) => Ordering::Equal,
        (None, Some(_)) => Ordering::Less,
        (Some(_), None) => Ordering::Greater,
        (Some(x), Some(y)) => cmp(x, y),
    }
}

/// MAX() over texts: the first of the largest ones in reading order
pub fn max_text(current: &mut Option<String>, candidate: Option<&str>) {
    if let Some(c) = candidate {
        match current {
            None => *current = Some(c.to_string()),
            Some(m) => {
                if c != m.as_str() && cmp(c, m) == Ordering::Greater {
                    *current = Some(c.to_string());
                }
            }
        }
    }
}

/// `haystack LIKE '%needle%'` under the collation (CodeIgniter's like() escapes %, _ and !, so needle is literal)
pub fn contains(haystack: &str, needle: &str) -> bool {
    let h: Vec<u32> = haystack.chars().map(weight).collect();
    let n: Vec<u32> = needle.chars().map(weight).collect();
    if n.is_empty() {
        return true;
    }
    h.windows(n.len()).any(|w| w == n.as_slice())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn general_ci_folds_case_and_accents() {
        assert_eq!(cmp("abc", "ABC"), Ordering::Equal);
        assert_eq!(cmp("Ñame", "name"), Ordering::Equal);
        assert_eq!(cmp("abc", "abc   "), Ordering::Equal);
        assert_eq!(cmp("-MED", "ANTACID"), Ordering::Less);
        assert_eq!(cmp("ab", "ab\t"), Ordering::Greater);
        assert_eq!(cmp("ab", "abc"), Ordering::Less);
        assert!(contains("Cash 100.00, GCash 5.00", "cash"));
        assert!(!contains("GCash 5.00", "debit card"));
    }
}
