//! rpos-report <report> --db <pos.sqlite> --params '<json>'
//!
//! Prints the report as JSON on stdout (see reports/README.md). On any failure: {"error": "..."} on stderr and
//! exit code 1 (2 for a wrong command line). The database is opened read-only; nothing is written anywhere.

use serde_json::{Map, Value};
use std::io::Write;
use std::time::Instant;

fn usage() -> String {
    format!(
        "usage: rpos-report <report> --db <pos.sqlite> [--params '<json>' | --params-file <file>] [--timeout <seconds>]\n       [--threads N (default 2, at most cores - 2)] [--no-rollup]\n       rpos-report rollup --db <pos.sqlite> [--today YYYY-MM-DD] [--pause-ms 20] [--rebuild]\n       rpos-report --list | --version\nreports: {}",
        rpos_report::REPORTS.join(", ")
    )
}

fn error_json(msg: &str) -> String {
    let mut m = Map::new();
    m.insert("error".into(), Value::String(msg.to_string()));
    Value::Object(m).to_string()
}

fn die(code: i32, msg: &str) -> ! {
    let _ = writeln!(std::io::stderr(), "{}", error_json(msg));
    std::process::exit(code);
}

fn main() {
    // a decimal overflow or another impossible state stops the report with a clean JSON error, never a half answer
    std::panic::set_hook(Box::new(|info| {
        let msg = if let Some(s) = info.payload().downcast_ref::<String>() {
            s.clone()
        } else if let Some(s) = info.payload().downcast_ref::<&str>() {
            s.to_string()
        } else {
            "internal error".to_string()
        };
        let _ = writeln!(std::io::stderr(), "{}", error_json(&msg));
        std::process::exit(1);
    }));

    let args: Vec<String> = std::env::args().skip(1).collect();
    if args.iter().any(|a| a == "--version") {
        println!("rpos-report {} (SQLite {})", env!("CARGO_PKG_VERSION"), rusqlite::version());
        return;
    }
    if args.iter().any(|a| a == "--list") {
        println!("{}", Value::from(rpos_report::REPORTS.to_vec()));
        return;
    }
    let mut report: Option<String> = None;
    let mut db: Option<String> = None;
    let mut params: Option<String> = None;
    let mut timeout: Option<f64> = None;
    let mut threads: usize = 2;
    let mut rollup = true;
    let mut today: Option<String> = None;
    let mut pause_ms: u64 = 20;
    let mut rebuild = false;
    let mut i = 0;
    while i < args.len() {
        match args[i].as_str() {
            "--db" => {
                i += 1;
                db = args.get(i).cloned();
            }
            "--params" => {
                i += 1;
                params = args.get(i).cloned();
            }
            "--no-rollup" => rollup = false,
            "--rebuild" => rebuild = true,
            "--today" => {
                i += 1;
                today = args.get(i).cloned();
            }
            "--pause-ms" => {
                i += 1;
                let t = args.get(i).cloned().unwrap_or_default();
                pause_ms = t.parse::<u64>().unwrap_or_else(|_| die(2, &format!("--pause-ms must be a number, not {}", t)));
            }
            "--threads" => {
                i += 1;
                let t = args.get(i).cloned().unwrap_or_default();
                threads = t.parse::<usize>().ok().filter(|v| *v >= 1).unwrap_or_else(|| die(2, &format!("--threads must be 1 or more, not {}", t)));
            }
            "--timeout" => {
                i += 1;
                let t = args.get(i).cloned().unwrap_or_default();
                timeout = Some(t.parse::<f64>().ok().filter(|v| *v > 0.0).unwrap_or_else(|| die(2, &format!("--timeout must be a number of seconds, not {}", t))));
            }
            "--params-file" => {
                i += 1;
                let f = args.get(i).cloned().unwrap_or_default();
                params = Some(std::fs::read_to_string(&f).unwrap_or_else(|e| die(2, &format!("cannot read {}: {}", f, e))));
            }
            "-h" | "--help" => {
                println!("{}", usage());
                return;
            }
            a if a.starts_with("--") => die(2, &format!("unknown option {}\n{}", a, usage())),
            a => {
                if report.is_some() {
                    die(2, &format!("one report at a time ({})\n{}", a, usage()));
                }
                report = Some(a.to_string());
            }
        }
        i += 1;
    }
    let report = report.unwrap_or_else(|| die(2, &usage()));
    let db = db.unwrap_or_else(|| die(2, &format!("--db is required\n{}", usage())));
    if report == "rollup" {
        // the roll-up builder (the shop's nightly job): closed days, then closed months
        let today = today.unwrap_or_else(|| shop_today(&db));
        if !rpos_report::db::valid_date_text(&today) {
            die(2, &format!("--today must be YYYY-MM-DD, not {}", today));
        }
        let started = Instant::now();
        let opts = rpos_report::rollup::BuildOptions {
            today: today.clone(),
            pause: std::time::Duration::from_millis(pause_ms),
            rebuild,
            threads: threads.clamp(1, rpos_report::max_threads()),
        };
        match rpos_report::rollup::build(&db, &opts) {
            Ok(st) => {
                println!(
                    "{{\"rollup\":\"done\",\"today\":\"{}\",\"days_built\":{},\"months_built\":{},\"days_left_dirty\":{},\"timing_ms\":{:.1}}}",
                    today,
                    st.days,
                    st.months,
                    st.kept_dirty,
                    started.elapsed().as_secs_f64() * 1000.0
                );
                return;
            }
            Err(e) => die(1, &e),
        }
    }
    let params: Map<String, Value> = match params {
        None => Map::new(),
        Some(text) => match serde_json::from_str::<Value>(&text) {
            Ok(Value::Object(m)) => m,
            Ok(_) => die(2, "--params must be a JSON object"),
            Err(e) => die(2, &format!("--params is not JSON: {}", e)),
        },
    };
    let started = Instant::now();
    if let Some(secs) = timeout {
        // a report that runs too long stops with exit code 124 (as timeout(1)), never leaving the caller waiting
        std::thread::spawn(move || {
            std::thread::sleep(std::time::Duration::from_secs_f64(secs));
            let _ = writeln!(std::io::stderr(), "{}", error_json(&format!("report stopped after {} s (--timeout)", secs)));
            std::process::exit(124);
        });
    }
    match rpos_report::run(&report, &db, params, rpos_report::Options { threads, rollup }) {
        Ok(mut out) => {
            let ms = started.elapsed().as_secs_f64() * 1000.0;
            // the answer ends with '}': timing_ms is its last field
            out.pop();
            out.push_str(&format!(",\"timing_ms\":{}}}\n", (ms * 1000.0).round() / 1000.0));
            let stdout = std::io::stdout();
            let mut lock = stdout.lock();
            if lock.write_all(out.as_bytes()).is_err() {
                std::process::exit(1);
            }
        }
        Err(e) => die(1, &e),
    }
}

/// Today in the shop's time zone (app_config timezone, as radiance-pos sets PHP's zone), from the host's zoneinfo
fn shop_today(db: &str) -> String {
    let tz = rpos_report::db::open(db)
        .ok()
        .and_then(|c| c.query_row("SELECT value FROM app_config WHERE key = 'timezone'", [], |r| r.get::<_, String>(0)).ok())
        .filter(|t| !t.is_empty() && t.chars().all(|c| c.is_ascii_alphanumeric() || "/_+-".contains(c)));
    let mut cmd = std::process::Command::new("date");
    cmd.arg("+%Y-%m-%d");
    if let Some(tz) = tz {
        cmd.env("TZ", tz);
    }
    match cmd.output() {
        Ok(o) if o.status.success() => String::from_utf8_lossy(&o.stdout).trim().to_string(),
        _ => die(2, "--today is required (no date command)"),
    }
}
