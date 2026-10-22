//! The PHP 7.4 / ICU emulation (src/php.rs) against the real PHP 7.4 that runs OSPOS: to_currency's HALF EVEN on
//! the shortest form of a float, PHP's 14-digit float text and PHP 7.4's round(). Runs only when RPOS_PHP74 names
//! a PHP 7.4 binary with intl (e.g. RPOS_PHP74=~/.local/share/ospos-dev/php74.sh cargo test); skipped otherwise.

use rpos_report::dec::Dec;
use rpos_report::php::{float_text, round74, shown, shown_dec, Num};
use std::process::Command;

/// A small deterministic generator (no dependency)
struct Lcg(u64);
impl Lcg {
    fn next(&mut self) -> u64 {
        self.0 = self.0.wrapping_mul(6364136223846793005).wrapping_add(1442695040888963407);
        self.0 >> 11
    }
}

fn php(script: &str, input: &str) -> Option<String> {
    let bin = std::env::var("RPOS_PHP74").ok()?;
    let dir = std::env::temp_dir().join(format!("rpos-php74-{}", std::process::id()));
    std::fs::create_dir_all(&dir).ok()?;
    let sp = dir.join("t.php");
    let ip = dir.join("in.txt");
    std::fs::write(&sp, script).ok()?;
    std::fs::write(&ip, input).ok()?;
    let out = Command::new(bin).arg(&sp).arg(&ip).output().ok()?;
    let _ = std::fs::remove_dir_all(&dir);
    Some(String::from_utf8_lossy(&out.stdout).into_owned())
}

#[test]
fn icu_half_even_float_text_and_round_match_php74() {
    let mut g = Lcg(20261022);
    let mut decs: Vec<(i128, u32)> = Vec::new();
    for i in 0..4000u64 {
        let s = (g.next() % 9) as u32; // scales 0..8 like MySQL's texts
        let mag = 10i128.pow((g.next() % 13) as u32);
        let mut v = (g.next() as i128) % (mag.max(1) * 1000);
        if i % 3 == 0 {
            // land on a half at the 3rd decimal (the case HALF EVEN and half up disagree on)
            v = v / 10 * 10 + 5;
        }
        if g.next() % 4 == 0 {
            v = -v;
        }
        decs.push((v, s.max(3)));
    }
    let mut floats: Vec<f64> = Vec::new();
    for _ in 0..3000 {
        let a = (g.next() % 100_000_000) as f64 / 100.0;
        let b = (g.next() % 10_000_000) as f64 / 1000.0;
        floats.push(a - b);
        floats.push(a / (b + 1.0) * 100.0);
    }
    let mut input = String::new();
    for (v, s) in &decs {
        input.push_str(&format!("D {}\n", Dec::new(*v, *s).text()));
    }
    for f in &floats {
        input.push_str(&format!("F {:?}\n", f));
    }
    let script = r#"<?php
$fmt = new NumberFormatter('en_PH', NumberFormatter::DECIMAL);
$fmt->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 2);
$fmt->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);
$fmt->setAttribute(NumberFormatter::GROUPING_USED, 0);
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
    list($kind, $text) = explode(' ', $line, 2);
    if ($kind === 'D') {
        echo $fmt->format($text), "\n";            // to_currency of MySQL's text
    } else {
        $f = (float) $text;
        echo $fmt->format($f), ' ', (string) $f, ' ', (string) round($f, 2), "\n";
    }
}
"#;
    let Some(out) = php(script, &input) else {
        eprintln!("RPOS_PHP74 not set: skipped");
        return;
    };
    let lines: Vec<&str> = out.lines().collect();
    assert_eq!(lines.len(), decs.len() + floats.len(), "php output: {}", &out[..out.len().min(500)]);
    let as_int = |t: &str| -> i128 {
        let neg = t.starts_with('-');
        let digits: String = t.chars().filter(|c| c.is_ascii_digit()).collect();
        let v: i128 = digits.parse().unwrap();
        if neg { -v } else { v }
    };
    let mut bad = 0;
    for (i, (v, s)) in decs.iter().enumerate() {
        let want = as_int(lines[i]);
        let got = shown_dec(&Dec::new(*v, *s), 2);
        if want != got {
            bad += 1;
            eprintln!("to_currency({}) php {} rust {}", Dec::new(*v, *s).text(), lines[i], got);
        }
    }
    for (k, f) in floats.iter().enumerate() {
        let parts: Vec<&str> = lines[decs.len() + k].split(' ').collect();
        let want = as_int(parts[0]);
        let got = shown(Num::Float(*f), 2);
        if want != got {
            bad += 1;
            eprintln!("to_currency({:?}) php {} rust {}", f, parts[0], got);
        }
        if parts[1] != float_text(*f) {
            bad += 1;
            eprintln!("(string){:?} php {} rust {}", f, parts[1], float_text(*f));
        }
        if parts[2] != float_text(round74(*f, 2)) {
            bad += 1;
            eprintln!("round({:?}, 2) php {} rust {}", f, parts[2], float_text(round74(*f, 2)));
        }
    }
    assert_eq!(bad, 0, "{} differences with PHP 7.4", bad);
}
