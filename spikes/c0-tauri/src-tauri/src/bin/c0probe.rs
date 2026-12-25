//! Headless measurements for C0 (throwaway). Writes JSON into results/.
//!
//!   c0probe escpos            receipt bytes for 58 and 80 mm, printed RAW
//!   c0probe db [items]        SQLCipher build, FTS5 timings (dev PC)
//!   c0probe keys [--no-tpm]   TPM (Platform Crypto Provider), then DPAPI
//!   c0probe cleanup           deletes the app's TPM key and database

use std::fs;
use std::time::Instant;

use c0_spike::{escpos, keys, plain, printer, results_dir, spooled_matches, store, TEST_PRINTER};
use serde_json::{json, Value};

fn save(name: &str, value: &Value) {
    let path = results_dir().join(name);
    fs::write(&path, serde_json::to_string_pretty(value).unwrap()).unwrap();
    println!("{}", serde_json::to_string_pretty(value).unwrap());
    eprintln!("written: {}", plain(&path));
}

fn hexdump(bytes: &[u8]) -> String {
    bytes
        .chunks(16)
        .enumerate()
        .map(|(i, chunk)| {
            let hex: Vec<String> = chunk.iter().map(|b| format!("{b:02X}")).collect();
            let text: String = chunk.iter().map(|b| if (0x20..0x7F).contains(b) { *b as char } else { '.' }).collect();
            format!("{:06X}  {:<48}  {}", i * 16, hex.join(" "), text)
        })
        .collect::<Vec<_>>()
        .join("\n")
}

fn escpos_probe() -> Value {
    let receipt: escpos::Receipt = serde_json::from_str(include_str!("../../../fixtures/receipt.json")).unwrap();
    let dir = results_dir();
    let mut papers = Vec::new();
    for paper in [escpos::MM58, escpos::MM80] {
        let bytes = escpos::receipt(&receipt, paper, true);
        let bin = dir.join(format!("receipt-{}.bin", paper.name));
        fs::write(&bin, &bytes).unwrap();
        fs::write(dir.join(format!("receipt-{}.hex.txt", paper.name)), hexdump(&bytes)).unwrap();
        let prn = dir.join(format!("spooled-{}.prn", paper.name));
        let _ = fs::remove_file(&prn);
        let printed = printer::print_raw(TEST_PRINTER, &format!("C0 probe {}", paper.name), Some(&plain(&prn)), &bytes);
        let spooled = if printed.is_ok() { spooled_matches(&prn, &bytes) } else { Value::Null };
        papers.push(json!({
            "paper": paper.name,
            "columns": paper.columns,
            "dots": paper.dots,
            "bytes": bytes.len(),
            "file": plain(&bin),
            "printed": printed.map_or_else(|e| json!({ "error": e }), |p| json!(p)),
            "spooled": spooled,
        }));
    }
    json!({ "printer": TEST_PRINTER, "papers": papers })
}

fn db_probe(items: u64) -> Value {
    let dir = results_dir();
    let path = dir.join("probe.db");
    for suffix in ["", "-wal", "-shm"] {
        let _ = fs::remove_file(format!("{}{suffix}", path.display()));
    }
    let key = keys::random_key();

    let started = Instant::now();
    let mut conn = store::open(&path, &key).unwrap();
    let create_ms = started.elapsed().as_secs_f64() * 1000.0;
    let info = store::cipher_info(&conn).unwrap();
    let seed_ms = store::seed(&mut conn, items).unwrap();
    conn.execute_batch("PRAGMA wal_checkpoint(TRUNCATE);").unwrap();
    drop(conn);

    let size = fs::metadata(&path).map(|m| m.len()).unwrap_or(0);
    let header = fs::read(&path).map(|b| b[..16].to_vec()).unwrap_or_default();
    let plain_header = header.starts_with(b"SQLite format 3");

    // A wrong key must fail on open.
    let wrong = store::open(&path, &keys::random_key()).err().map(|e| e.to_string());

    // Reopen with the raw key, as the app does at start.
    let started = Instant::now();
    let conn = store::open(&path, &key).unwrap();
    let reopen_ms = started.elapsed().as_secs_f64() * 1000.0;
    let started = Instant::now();
    let first = store::lookup(&conn, &store::barcode_for(4_242)).unwrap();
    let first_lookup_ms = started.elapsed().as_secs_f64() * 1000.0;

    let runs = 300;
    let queries: Vec<(String, &str)> = vec![
        (store::barcode_for(1), "barcode ="),
        (store::barcode_for(items - 1), "barcode ="),
        ("SKU-012345".into(), "sku ="),
        ("sh".into(), "fts prefix, 2 letters"),
        ("sham".into(), "fts prefix"),
        ("herbal shampoo".into(), "fts two words"),
        ("asha basmati 5 kg".into(), "fts four words"),
        ("tulsi ghee jar".into(), "fts three words"),
        ("zzqx".into(), "fts, nothing found"),
        ("चावल".into(), "fts Devanagari"),
        ("बासमती चा".into(), "fts Devanagari prefix"),
    ];
    let timings: Vec<store::Timing> =
        queries.iter().map(|(q, kind)| store::time_lookup(&conn, q, kind, runs).unwrap()).collect();
    drop(conn);

    // For comparison: a passphrase key, which runs SQLCipher's PBKDF2.
    let pass_path = dir.join("probe-passphrase.db");
    let _ = fs::remove_file(&pass_path);
    let passphrase_open_ms = {
        let c = rusqlite::Connection::open(&pass_path).unwrap();
        c.execute_batch("PRAGMA key = 'not-a-real-secret'; CREATE TABLE t (x);").unwrap();
        drop(c);
        let started = Instant::now();
        let c = rusqlite::Connection::open(&pass_path).unwrap();
        c.execute_batch("PRAGMA key = 'not-a-real-secret';").unwrap();
        c.query_row("SELECT count(*) FROM sqlite_master", [], |r| r.get::<_, i64>(0)).unwrap();
        started.elapsed().as_secs_f64() * 1000.0
    };
    let _ = fs::remove_file(&pass_path);

    json!({
        "label": "dev PC, not the reference PC",
        "pc": {
            "processor": std::env::var("PROCESSOR_IDENTIFIER").unwrap_or_default(),
            "logical_processors": std::env::var("NUMBER_OF_PROCESSORS").unwrap_or_default(),
            "build": if cfg!(debug_assertions) { "debug" } else { "release" },
        },
        "cipher": info,
        "items": items,
        "create_ms": create_ms,
        "seed_and_fts_rebuild_ms": seed_ms,
        "file_bytes": size,
        "header_is_plain_sqlite": plain_header,
        "wrong_key": wrong,
        "reopen_raw_key_ms": reopen_ms,
        "first_lookup_after_open_ms": first_lookup_ms,
        "first_lookup_found": first.matches.len(),
        "passphrase_open_ms": passphrase_open_ms,
        "timings": timings,
    })
}

fn keys_probe(no_tpm: bool) -> Value {
    let (tpm, dpapi) = keys::probe(no_tpm);
    let tpm_ok = !tpm.is_empty() && tpm.iter().all(|s| s.ok);
    json!({
        "elevated": false,
        "simulated_no_tpm": no_tpm,
        "tpm_platform_crypto_provider": tpm,
        "dpapi": dpapi,
        "would_use": if tpm_ok { "tpm-pcp" } else { "dpapi" },
    })
}

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();
    match args.first().map(String::as_str) {
        Some("escpos") => {
            let before = printer::default_printer();
            let mut value = escpos_probe();
            value["default_printer_before"] = json!(before);
            value["default_printer_after"] = json!(printer::default_printer());
            save("escpos.json", &value);
        }
        Some("db") => {
            let items = args.get(1).and_then(|n| n.parse().ok()).unwrap_or(50_000);
            save("db.json", &db_probe(items));
        }
        Some("keys") => {
            let no_tpm = args.iter().any(|a| a == "--no-tpm");
            save(if no_tpm { "keys-no-tpm.json" } else { "keys.json" }, &keys_probe(no_tpm));
        }
        Some("cleanup") => {
            println!("app TPM key: {:?}", keys::delete_app_key());
            println!("probe TPM key: {:?}", keys::delete_named(&format!("{}-probe", keys::KEY_NAME)));
            let dir = results_dir();
            for name in ["app.db", "app.db-wal", "app.db-shm", "app.key.json", "probe.db", "probe.db-wal", "probe.db-shm"] {
                let _ = fs::remove_file(dir.join(name));
            }
        }
        _ => eprintln!("usage: c0probe escpos | db [items] | keys [--no-tpm] | cleanup"),
    }
}
