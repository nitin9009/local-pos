//! The counter's log (ADR 0047 §4): one JSON object per line, in the data
//! folder of the Windows user (`logs\counter-YYYY-MM-DD.log`, UTC days),
//! redacted before anything is written.
//!
//! Redaction works two ways, because a log line must never carry a PIN, a
//! key, a token, a phone number or a customer's GSTIN (CLAUDE.md: never log
//! codes, nonces, signatures or tokens, nor a party's contact details):
//!
//! - by name: a field whose name says what it is (`pin`, `device_key`,
//!   `token`, `phone`, `gstin`…) is written as `[redacted]`, whatever it holds;
//! - by shape, in all other text (messages, field values, panic messages):
//!   GSTINs, runs of 10 or more digits (phone numbers, in any spacing), long
//!   key-like strings, and the value after a word such as "PIN" or "token".
//!
//! It errs towards redacting too much. Logs are for finding faults, not for
//! records: bills and audit entries are kept elsewhere.

use std::fs::{self, File, OpenOptions};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::{Mutex, OnceLock};
use std::time::{SystemTime, UNIX_EPOCH};

use serde_json::{Map, Value};

pub const REDACTED: &str = "[redacted]";

/// Daily files kept; older ones are deleted when a new day's file opens.
const KEEP_FILES: usize = 14;
/// A day's file stops growing here, after one line saying so.
const MAX_FILE_BYTES: u64 = 5 * 1024 * 1024;
/// Longest message or string value kept, in characters.
const MAX_TEXT: usize = 500;
/// Most fields kept from one line, and items from one list.
const MAX_FIELDS: usize = 20;
/// Deepest nesting kept in field values.
const MAX_DEPTH: usize = 4;

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Level {
    Error,
    Warn,
    Info,
}

impl Level {
    pub fn as_str(self) -> &'static str {
        match self {
            Level::Error => "error",
            Level::Warn => "warn",
            Level::Info => "info",
        }
    }

    /// The screens send a level as text; anything unknown is `info`.
    pub fn parse(text: &str) -> Level {
        match text {
            "error" => Level::Error,
            "warn" => Level::Warn,
            _ => Level::Info,
        }
    }
}

struct Sink {
    dir: PathBuf,
    day: String,
    file: Option<File>,
    size: u64,
    full: bool,
}

static SINK: OnceLock<Mutex<Sink>> = OnceLock::new();

/// Opens the log folder (created if missing) and deletes old days' files.
pub fn init(dir: &Path) -> std::io::Result<()> {
    fs::create_dir_all(dir)?;
    prune(dir, KEEP_FILES);
    let _ = SINK.set(Mutex::new(Sink {
        dir: dir.to_path_buf(),
        day: String::new(),
        file: None,
        size: 0,
        full: false,
    }));
    Ok(())
}

/// Writes one redacted line. Never fails the caller: a log that can't be
/// written is skipped, since there is nowhere else to report it.
pub fn write(level: Level, source: &str, message: &str, fields: &Map<String, Value>) {
    let Some(sink) = SINK.get() else {
        return;
    };
    let millis = SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|elapsed| elapsed.as_millis() as i64)
        .unwrap_or(0);
    let (day, stamp) = timestamp(millis);
    let text = line(&stamp, level, source, message, fields);
    let mut sink = match sink.lock() {
        Ok(sink) => sink,
        Err(poisoned) => poisoned.into_inner(),
    };
    sink.append(&day, &stamp, &text);
}

/// Panics are logged as the app stops, through the same redaction.
pub fn install_panic_hook() {
    let previous = std::panic::take_hook();
    std::panic::set_hook(Box::new(move |info| {
        write(
            Level::Error,
            "app",
            "The counter app stopped unexpectedly",
            &panic_fields(&info.to_string()),
        );
        previous(info);
    }));
}

fn panic_fields(detail: &str) -> Map<String, Value> {
    let mut fields = Map::new();
    fields.insert("detail".into(), Value::String(detail.to_string()));
    fields
}

impl Sink {
    fn append(&mut self, day: &str, stamp: &str, text: &str) {
        if self.day != day || self.file.is_none() {
            let path = self.dir.join(format!("counter-{day}.log"));
            self.file = OpenOptions::new()
                .create(true)
                .append(true)
                .open(&path)
                .ok();
            self.size = fs::metadata(&path).map(|meta| meta.len()).unwrap_or(0);
            self.day = day.to_string();
            self.full = false;
            prune(&self.dir, KEEP_FILES);
        }
        let Some(file) = self.file.as_mut() else {
            return;
        };
        let bytes = text.len() as u64 + 1;
        if self.size + bytes > MAX_FILE_BYTES {
            if !self.full {
                self.full = true;
                let note = line(
                    stamp,
                    Level::Warn,
                    "log",
                    "Today's log is full; nothing more is written until tomorrow",
                    &Map::new(),
                );
                let _ = writeln!(file, "{note}");
            }
            return;
        }
        if writeln!(file, "{text}").is_ok() {
            self.size += bytes;
        }
    }
}

/// Deletes all but the newest `keep` daily files (names sort by date).
fn prune(dir: &Path, keep: usize) {
    let Ok(entries) = fs::read_dir(dir) else {
        return;
    };
    let mut files: Vec<PathBuf> = entries
        .filter_map(Result::ok)
        .map(|entry| entry.path())
        .filter(|path| {
            path.file_name()
                .and_then(|name| name.to_str())
                .is_some_and(|name| name.starts_with("counter-") && name.ends_with(".log"))
        })
        .collect();
    files.sort();
    let excess = files.len().saturating_sub(keep);
    for path in files.into_iter().take(excess) {
        let _ = fs::remove_file(path);
    }
}

/// One log line: the time, level and source as given; the message and every
/// field redacted, clipped and limited in number.
pub fn line(
    stamp: &str,
    level: Level,
    source: &str,
    message: &str,
    fields: &Map<String, Value>,
) -> String {
    let mut out = Map::new();
    out.insert("ts".into(), Value::String(stamp.to_string()));
    out.insert("level".into(), Value::String(level.as_str().to_string()));
    out.insert("source".into(), Value::String(redact_text(&clip(source))));
    out.insert("message".into(), Value::String(redact_text(&clip(message))));
    let clean = redact_fields(fields, 0);
    if !clean.is_empty() {
        out.insert("fields".into(), Value::Object(clean));
    }
    Value::Object(out).to_string()
}

fn redact_fields(fields: &Map<String, Value>, depth: usize) -> Map<String, Value> {
    fields
        .iter()
        .take(MAX_FIELDS)
        .map(|(name, value)| (redact_text(&clip(name)), redact_value(name, value, depth)))
        .collect()
}

fn redact_value(name: &str, value: &Value, depth: usize) -> Value {
    if value.is_null() {
        return Value::Null;
    }
    if sensitive_name(name) {
        return Value::String(REDACTED.into());
    }
    match value {
        Value::String(text) => Value::String(redact_text(&clip(text))),
        // A phone number sent as a number: 10 or more digits.
        Value::Number(number) => {
            let digits = number
                .to_string()
                .chars()
                .filter(char::is_ascii_digit)
                .count();
            if digits >= 10 {
                Value::String(REDACTED.into())
            } else {
                value.clone()
            }
        }
        Value::Array(items) if depth < MAX_DEPTH => Value::Array(
            items
                .iter()
                .take(MAX_FIELDS)
                .map(|item| redact_value(name, item, depth + 1))
                .collect(),
        ),
        Value::Object(inner) if depth < MAX_DEPTH => Value::Object(redact_fields(inner, depth + 1)),
        Value::Array(_) | Value::Object(_) => Value::String(REDACTED.into()),
        Value::Bool(_) | Value::Null => value.clone(),
    }
}

/// Names that say a field holds a secret or a person's details.
pub fn sensitive_name(name: &str) -> bool {
    const PARTS: [&str; 16] = [
        "token",
        "secret",
        "password",
        "passwd",
        "passphrase",
        "passcode",
        "gstin",
        "phone",
        "mobile",
        "signature",
        "nonce",
        "cookie",
        "authorization",
        "apikey",
        "privatekey",
        "credential",
    ];
    const WORDS: [&str; 15] = [
        "pin", "pins", "key", "keys", "otp", "code", "codes", "email", "address", "pan", "aadhaar",
        "bearer", "auth", "salt", "pepper",
    ];
    let lower = name.to_ascii_lowercase();
    PARTS.iter().any(|part| lower.contains(part))
        || words(name)
            .iter()
            .any(|word| WORDS.contains(&word.as_str()))
}

/// "devicePin", "device_pin" and "device-pin" all give ["device", "pin"].
fn words(name: &str) -> Vec<String> {
    let mut words = Vec::new();
    let mut current = String::new();
    let mut previous_lower = false;
    for c in name.chars() {
        if !c.is_alphanumeric() {
            if !current.is_empty() {
                words.push(std::mem::take(&mut current));
            }
            previous_lower = false;
            continue;
        }
        if c.is_uppercase() && previous_lower && !current.is_empty() {
            words.push(std::mem::take(&mut current));
        }
        previous_lower = c.is_lowercase() || c.is_ascii_digit();
        current.extend(c.to_lowercase());
    }
    if !current.is_empty() {
        words.push(current);
    }
    words
}

fn clip(text: &str) -> String {
    match text.char_indices().nth(MAX_TEXT) {
        Some((end, _)) => format!("{}…", &text[..end]),
        None => text.to_string(),
    }
}

/// Redacts by shape: see the module's comment. Each run found is replaced by
/// one `[redacted]`.
pub fn redact_text(text: &str) -> String {
    let chars: Vec<char> = text.chars().collect();
    let mut hidden = vec![false; chars.len()];
    let kept = uuids(&chars);

    mark_key_like(&chars, &kept, &mut hidden);
    mark_gstins(&chars, &mut hidden);
    mark_long_numbers(&chars, &kept, &mut hidden);
    mark_after_keywords(&chars, &mut hidden);

    let mut out = String::with_capacity(text.len());
    let mut i = 0;
    while i < chars.len() {
        if hidden[i] {
            out.push_str(REDACTED);
            while i < chars.len() && hidden[i] {
                i += 1;
            }
        } else {
            out.push(chars[i]);
            i += 1;
        }
    }
    out
}

/// Maximal runs of chars matching `belongs`, as (start, end) indices.
fn runs(len: usize, belongs: impl Fn(usize) -> bool) -> Vec<(usize, usize)> {
    let mut found = Vec::new();
    let mut i = 0;
    while i < len {
        if belongs(i) {
            let start = i;
            while i < len && belongs(i) {
                i += 1;
            }
            found.push((start, i));
        } else {
            i += 1;
        }
    }
    found
}

/// UUIDs (bill and device IDs) are kept: support needs them, and they are
/// not secrets. Marked so the number and key rules leave them alone.
fn uuids(chars: &[char]) -> Vec<bool> {
    let mut kept = vec![false; chars.len()];
    for (start, end) in runs(chars.len(), |i| {
        chars[i].is_ascii_hexdigit() || chars[i] == '-'
    }) {
        let run: String = chars[start..end].iter().collect();
        let groups: Vec<usize> = run.split('-').map(str::len).collect();
        if groups == [8, 4, 4, 4, 12] {
            kept[start..end].fill(true);
        }
    }
    kept
}

/// Long strings of letters and digits, as keys, tokens and signatures are
/// written (hex, base64, base64url, a JWT's dotted parts).
fn mark_key_like(chars: &[char], kept: &[bool], hidden: &mut [bool]) {
    let key_char =
        |c: char| c.is_ascii_alphanumeric() || matches!(c, '+' | '/' | '=' | '_' | '-' | '.');
    for (start, end) in runs(chars.len(), |i| key_char(chars[i]) && !kept[i]) {
        let run = &chars[start..end];
        let letters = run.iter().any(char::is_ascii_alphabetic);
        let digits = run.iter().any(char::is_ascii_digit);
        if run.len() >= 20 && letters && digits {
            hidden[start..end].fill(true);
        }
    }
}

/// GSTINs, in either case: 2 digits, a PAN (5 letters, 4 digits, a letter),
/// the entity number, Z, and a check character.
fn mark_gstins(chars: &[char], hidden: &mut [bool]) {
    for (start, end) in runs(chars.len(), |i| chars[i].is_ascii_alphanumeric()) {
        let run: Vec<char> = chars[start..end]
            .iter()
            .map(char::to_ascii_uppercase)
            .collect();
        if run.len() < 15 {
            continue;
        }
        for offset in 0..=run.len() - 15 {
            if is_gstin(&run[offset..offset + 15]) {
                hidden[start + offset..start + offset + 15].fill(true);
            }
        }
    }
}

fn is_gstin(c: &[char]) -> bool {
    c[..2].iter().all(char::is_ascii_digit)
        && c[2..7].iter().all(char::is_ascii_uppercase)
        && c[7..11].iter().all(char::is_ascii_digit)
        && c[11].is_ascii_uppercase()
        && (c[12].is_ascii_uppercase() || ('1'..='9').contains(&c[12]))
        && c[13] == 'Z'
        && c[14].is_ascii_alphanumeric()
}

/// Ten or more digits, written together or in groups split by one space,
/// hyphen or dot (the same one throughout, so "2026-12-25 10:30" is a date
/// and a time), with an optional + in front: phone numbers in any form
/// ("98765 43210", "+91-98765-43210"), and long card or ID numbers.
fn mark_long_numbers(chars: &[char], kept: &[bool], hidden: &mut [bool]) {
    let mut i = 0;
    while i < chars.len() {
        if !chars[i].is_ascii_digit() || kept[i] {
            i += 1;
            continue;
        }
        let start = if i > 0 && chars[i - 1] == '+' {
            i - 1
        } else {
            i
        };
        let mut end = i;
        let mut digits = 0;
        let mut separator = None;
        let mut j = i;
        while j < chars.len() {
            if chars[j].is_ascii_digit() && !kept[j] {
                digits += 1;
                end = j + 1;
                j += 1;
            } else if matches!(chars[j], ' ' | '-' | '.')
                && separator.is_none_or(|s| s == chars[j])
                && j + 1 < chars.len()
                && chars[j + 1].is_ascii_digit()
                && chars[j - 1].is_ascii_digit()
            {
                separator = Some(chars[j]);
                j += 1;
            } else {
                break;
            }
        }
        if digits >= 10 {
            hidden[start..end].fill(true);
        }
        i = end.max(i + 1);
    }
}

/// The value after a word that names a secret: "PIN 4821", "token=…",
/// "Bearer …", "OTP: 123456". The value is hidden when a ':' or '=' leads to
/// it, or when it holds a digit or is long, so "PIN entered" stays readable.
fn mark_after_keywords(chars: &[char], hidden: &mut [bool]) {
    const KEYWORDS: [&str; 16] = [
        "pin",
        "otp",
        "token",
        "key",
        "secret",
        "password",
        "passcode",
        "bearer",
        "nonce",
        "signature",
        "code",
        "gstin",
        "phone",
        "mobile",
        "authorization",
        "cookie",
    ];
    let ends_value =
        |c: char| c.is_whitespace() || matches!(c, ',' | ';' | '&' | '"' | '\'' | ')' | ']' | '}');
    for (start, end) in runs(chars.len(), |i| chars[i].is_alphanumeric()) {
        let word: String = chars[start..end]
            .iter()
            .collect::<String>()
            .to_ascii_lowercase();
        if !KEYWORDS.contains(&word.as_str()) {
            continue;
        }
        // Skip separators and "is" / "was" / "of" to the value.
        let mut j = end;
        let mut assigned = false;
        loop {
            while j < chars.len() && matches!(chars[j], ' ' | ':' | '=' | '"' | '\'' | '#' | '\t') {
                assigned |= matches!(chars[j], ':' | '=');
                j += 1;
            }
            let rest: String = chars[j..chars.len().min(j + 4)]
                .iter()
                .collect::<String>()
                .to_ascii_lowercase();
            let filler = ["is ", "was ", "of "]
                .iter()
                .find(|f| rest.starts_with(**f));
            match filler {
                Some(f) => j += f.len(),
                None => break,
            }
        }
        let value_start = j;
        while j < chars.len() && !ends_value(chars[j]) {
            j += 1;
        }
        // A full stop or colon after the value ends the sentence, not the value.
        while j > value_start && matches!(chars[j - 1], '.' | ':' | '!' | '?') {
            j -= 1;
        }
        if value_start == j {
            continue;
        }
        let value = &chars[value_start..j];
        if assigned || value.iter().any(char::is_ascii_digit) || value.len() >= 16 {
            hidden[value_start..j].fill(true);
        }
    }
}

/// The day (for the file name) and an ISO 8601 UTC time, from Unix millis.
pub(crate) fn timestamp(millis: i64) -> (String, String) {
    let seconds = millis.div_euclid(1000);
    let (year, month, day) = civil(seconds.div_euclid(86_400));
    let of_day = seconds.rem_euclid(86_400);
    let date = format!("{year:04}-{month:02}-{day:02}");
    let stamp = format!(
        "{date}T{:02}:{:02}:{:02}.{:03}Z",
        of_day / 3600,
        of_day % 3600 / 60,
        of_day % 60,
        millis.rem_euclid(1000)
    );
    (date, stamp)
}

/// Days since 1970-01-01 to a calendar date (Howard Hinnant's algorithm).
fn civil(days: i64) -> (i64, u32, u32) {
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z.rem_euclid(146_097);
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let day = (doy - (153 * mp + 2) / 5 + 1) as u32;
    let month = (if mp < 10 { mp + 3 } else { mp - 9 }) as u32;
    let year = yoe + era * 400 + i64::from(month <= 2);
    (year, month, day)
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    const STAMP: &str = "2026-12-25T10:30:00.000Z";

    fn fields(value: Value) -> Map<String, Value> {
        match value {
            Value::Object(map) => map,
            _ => Map::new(),
        }
    }

    fn digits(text: &str) -> String {
        text.chars().filter(char::is_ascii_digit).collect()
    }

    /// A customer's details and the counter's secrets, as they might reach a
    /// log line: the secret, then text that must not appear in the line.
    fn secrets() -> Vec<(&'static str, &'static str, Vec<String>)> {
        vec![
            ("pin", "4821", vec!["4821".into()]),
            ("pin", "482193", vec!["482193".into()]),
            (
                "device_key",
                "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
                vec!["9f86d081884c7d659a2feaa0c55ad015".into()],
            ),
            (
                "db_key",
                "q3Zk8vL1pX0rT6yN2mB9cW4hJ7sD5fG1aE8uI3oP0lK=",
                vec!["q3Zk8vL1pX0rT6yN2mB9cW4h".into()],
            ),
            (
                "token",
                "dvt_7Hq2Lm9Xr4Tz8Kp1Wn6Ys3Bv5Cd0Fg",
                vec!["7Hq2Lm9Xr4Tz8Kp1Wn6Ys3Bv5Cd0Fg".into()],
            ),
            (
                "token",
                "eyJhbGciOiJFUzI1NiJ9.eyJzdWIiOiJkZXZpY2UifQ.MEUCIQDx3k9mQ2",
                vec![
                    "eyJhbGciOiJFUzI1NiJ9".into(),
                    "eyJzdWIiOiJkZXZpY2UifQ".into(),
                ],
            ),
            ("phone", "9876543210", vec!["9876543210".into()]),
            (
                "phone",
                "+91 98765 43210",
                vec!["98765 43210".into(), "98765".into()],
            ),
            (
                "phone",
                "+91-98765-43210",
                vec!["98765-43210".into(), "98765".into()],
            ),
            ("phone", "+919876543210", vec!["9876543210".into()]),
            ("phone", "098765.43210", vec!["98765.43210".into()]),
            (
                "gstin",
                "27AAPFU0939F1ZV",
                vec!["27AAPFU0939F1ZV".into(), "AAPFU0939F".into()],
            ),
            (
                "gstin",
                "29aabcu9603r1zm",
                vec!["29aabcu9603r1zm".into(), "aabcu9603r".into()],
            ),
        ]
    }

    #[test]
    fn no_pin_key_token_phone_or_gstin_reaches_a_log_line() {
        for (name, secret, forbidden) in secrets() {
            let word = name.split('_').next_back().unwrap_or(name).to_uppercase();
            let mut lines = vec![
                // A field named for what it holds.
                line(
                    STAMP,
                    Level::Info,
                    "test",
                    "Saved",
                    &fields(json!({ name: secret })),
                ),
                // The same field, nested and in a list.
                line(
                    STAMP,
                    Level::Info,
                    "test",
                    "Saved",
                    &fields(json!({ "customer": { name: [secret] } })),
                ),
                // Free text in a neutral field and in the message.
                line(
                    STAMP,
                    Level::Warn,
                    "test",
                    "Failed",
                    &fields(json!({ "detail": format!("{word} {secret} was refused") })),
                ),
                line(
                    STAMP,
                    Level::Error,
                    "test",
                    &format!("Request failed: {word}={secret}"),
                    &Map::new(),
                ),
            ];
            // With nothing to say what it is, only a value with a shape can be
            // found: a PIN is just a short number then, and stays in fields.
            if name != "pin" {
                lines.push(line(
                    STAMP,
                    Level::Error,
                    "test",
                    &format!("Customer {secret} not found"),
                    &Map::new(),
                ));
                lines.push(line(
                    STAMP,
                    Level::Error,
                    secret,
                    "Failed",
                    &fields(json!({ secret: true })),
                ));
            }
            for text in &lines {
                assert!(
                    !text.contains(secret),
                    "{name} {secret:?} reached the log: {text}"
                );
                for part in &forbidden {
                    assert!(
                        !text.contains(part.as_str()),
                        "part {part:?} of {name} reached the log: {text}"
                    );
                }
                if name == "phone" {
                    assert!(
                        !digits(text).contains("9876543210"),
                        "a phone number reached the log: {text}"
                    );
                }
            }
        }
    }

    #[test]
    fn a_phone_number_sent_as_a_number_is_redacted() {
        let text = line(
            STAMP,
            Level::Info,
            "test",
            "Saved",
            &fields(json!({ "customer": 9876543210_u64 })),
        );
        assert!(!digits(&text).contains("9876543210"), "{text}");
    }

    #[test]
    fn the_screens_path_and_panics_are_redacted_too() {
        // client_log and the panic hook both build their lines here.
        let panic = line(
            STAMP,
            Level::Error,
            "app",
            "The counter app stopped unexpectedly",
            &panic_fields("panicked at src/lib.rs:9:5: PIN 4821 for 9876543210 (27AAPFU0939F1ZV)"),
        );
        for secret in ["4821", "9876543210", "27AAPFU0939F1ZV"] {
            assert!(!panic.contains(secret), "{panic}");
        }
    }

    #[test]
    fn names_that_say_what_a_field_holds() {
        for name in [
            "pin",
            "PIN",
            "cashierPin",
            "new_pin",
            "device-key",
            "apiKey",
            "access_token",
            "refreshToken",
            "secret",
            "password",
            "phone",
            "customerPhone",
            "mobile_no",
            "gstin",
            "buyerGstin",
            "nonce",
            "signature",
            "otp",
            "sign_up_code",
            "email",
            "address",
            "Authorization",
        ] {
            assert!(sensitive_name(name), "{name} should be redacted");
        }
        for name in [
            "message", "bill_id", "screen", "pinned", "spinner", "keyboard", "monkey", "count",
            "line",
        ] {
            assert!(!sensitive_name(name), "{name} should be kept");
        }
    }

    #[test]
    fn keeps_what_finding_a_fault_needs() {
        let kept = [
            "Counter opened",
            "PIN entered wrongly 3 times",
            "Bill 0194c1f2-7a3b-7c4d-8e5f-0a1b2c3d4e5f saved",
            "Bill PUN1/26-27/000123 printed",
            "Total ₹1,234.50 on 2026-12-25 10:30",
            "Search took 12 ms for 3 results",
            "Printer \"TVS RP3160 GOLD\" not found",
        ];
        for text in kept {
            assert_eq!(redact_text(text), text);
        }
    }

    #[test]
    fn redacted_values_read_as_one_marker() {
        assert_eq!(redact_text("PIN: 4821."), format!("PIN: {REDACTED}."));
        assert_eq!(
            redact_text("call +91 98765 43210 now"),
            format!("call {REDACTED} now")
        );
        assert_eq!(
            redact_text("token=abc&x=1"),
            format!("token={REDACTED}&x=1")
        );
    }

    #[test]
    fn lines_are_json_with_clipped_text_and_limited_fields() {
        let many: Map<String, Value> = (0..30).map(|n| (format!("f{n}"), json!(n))).collect();
        let long = "a".repeat(600);
        let text = line(STAMP, Level::Warn, "screens", &long, &many);
        let parsed: Value = serde_json::from_str(&text).expect("one JSON object");

        assert_eq!(parsed["ts"], STAMP);
        assert_eq!(parsed["level"], "warn");
        assert_eq!(
            parsed["message"].as_str().map(|m| m.chars().count()),
            Some(501)
        );
        assert_eq!(parsed["fields"].as_object().map(Map::len), Some(20));
        assert_eq!(Level::parse("debug"), Level::Info);
    }

    #[test]
    fn timestamps_are_utc() {
        assert_eq!(
            timestamp(0),
            ("1970-01-01".into(), "1970-01-01T00:00:00.000Z".into())
        );
        assert_eq!(
            timestamp(1_767_225_600_000 + 86_399_999),
            ("2026-01-01".into(), "2026-01-01T23:59:59.999Z".into())
        );
        assert_eq!(civil(20_513), (2026, 3, 1));
        assert_eq!(civil(20_512), (2026, 2, 28));
    }

    #[test]
    fn writes_daily_files_keeps_fourteen_and_stops_at_the_cap() {
        let dir =
            std::env::temp_dir().join(format!("local-pos-counter-log-test-{}", std::process::id()));
        let _ = fs::remove_dir_all(&dir);
        fs::create_dir_all(&dir).expect("temp folder");
        for day in 1..=20 {
            fs::write(dir.join(format!("counter-2026-11-{day:02}.log")), "{}\n").expect("old file");
        }
        prune(&dir, KEEP_FILES);
        let mut left: Vec<String> = fs::read_dir(&dir)
            .expect("listing")
            .filter_map(Result::ok)
            .map(|e| e.file_name().to_string_lossy().into_owned())
            .collect();
        left.sort();
        assert_eq!(left.len(), 14);
        assert_eq!(
            left.first().map(String::as_str),
            Some("counter-2026-11-07.log")
        );

        let mut sink = Sink {
            dir: dir.clone(),
            day: String::new(),
            file: None,
            size: MAX_FILE_BYTES - 10,
            full: false,
        };
        sink.append("2026-12-25", STAMP, "{\"message\":\"first\"}");
        // A new day's file opens at its own size, then fills.
        sink.size = MAX_FILE_BYTES - 5;
        sink.append("2026-12-25", STAMP, "{\"message\":\"dropped\"}");
        sink.append("2026-12-25", STAMP, "{\"message\":\"dropped too\"}");
        let written = fs::read_to_string(dir.join("counter-2026-12-25.log")).expect("today's file");
        assert!(written.contains("first"));
        assert!(!written.contains("dropped"));
        assert_eq!(written.matches("Today's log is full").count(), 1);
        let _ = fs::remove_dir_all(&dir);
    }
}
