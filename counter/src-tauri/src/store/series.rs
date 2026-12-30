//! Where the counter's own numbering stands on the server (A5-0; ADR 0038
//! amendment of 28 Dec 2026): the pull's `series`, sent in full on every
//! pull's first page. For each document type the device numbers, in this
//! financial year and the next, the prefix and running-number width the
//! counter's format gives now, and the last number the server has in that
//! series, a handover's cutoff included (ADR 0037 §5).
//!
//! Kept whole in `meta` and replaced by each first page; a first page
//! without it forgets it, and so does a wipe. A5-1 numbers a bill from the
//! higher of this and the counter's own last number, never lower, and
//! doesn't bill a document type and year that has no entry. A malformed
//! one refuses the page, naming the field, never a value.

use rusqlite::{params, Connection, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::Value;

/// Where it is kept in `meta`.
pub const SERIES: &str = "sync.series";

/// The document types a device numbers (`DocumentNumbering::TYPES`).
pub const DOC_TYPES: [&str; 3] = ["sales_invoice", "bill_of_supply", "credit_note"];

/// Rule 46: a document number is at most 16 characters.
pub const MAX_LENGTH: usize = 16;

/// One series: 2026 is the financial year 2026-27.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Series {
    pub doc_type: String,
    pub financial_year: i32,
    pub prefix: String,
    pub width: u32,
    pub last_number: u64,
}

impl Series {
    /// The highest running number the width holds: 99999 for 5.
    pub fn highest(&self) -> u64 {
        10u64.pow(self.width) - 1
    }
}

/// The page's `series`, checked: the field that's wrong if it isn't.
pub fn parse(value: &Value) -> Result<Vec<Series>, &'static str> {
    let entries = value.as_array().ok_or("series")?;
    let mut all: Vec<Series> = Vec::with_capacity(entries.len());
    for entry in entries {
        let series: Series = serde_json::from_value(entry.clone()).map_err(|_| "series")?;
        if !DOC_TYPES.contains(&series.doc_type.as_str()) {
            return Err("series.doc_type");
        }
        if !(2017..=2100).contains(&series.financial_year) {
            return Err("series.financial_year");
        }
        if !(1..=10).contains(&series.width) {
            return Err("series.width");
        }
        if series.prefix.is_empty()
            || series.prefix.len() + series.width as usize > MAX_LENGTH
            || !series
                .prefix
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || b == b'/' || b == b'-')
        {
            return Err("series.prefix");
        }
        if series.last_number > series.highest() {
            return Err("series.last_number");
        }
        if all.iter().any(|kept| {
            kept.doc_type == series.doc_type && kept.financial_year == series.financial_year
        }) {
            return Err("series");
        }
        all.push(series);
    }
    Ok(all)
}

/// The series kept; none if no first page brought them, or kept in an
/// older form.
pub fn load(conn: &Connection) -> rusqlite::Result<Vec<Series>> {
    Ok(super::pull::meta(conn, SERIES)?
        .and_then(|text| serde_json::from_str(&text).ok())
        .unwrap_or_default())
}

/// The series for a document type in a financial year, if the server sent
/// one the device may number.
pub fn find<'a>(all: &'a [Series], doc_type: &str, financial_year: i32) -> Option<&'a Series> {
    all.iter()
        .find(|series| series.doc_type == doc_type && series.financial_year == financial_year)
}

/// A document's number, taken from its series: one above the higher of
/// the PC's last number (the `series` table) and the server's, never lower.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Numbered {
    pub doc_type: &'static str,
    pub financial_year: i32,
    pub prefix: String,
    pub width: u32,
    pub running_number: i64,
    pub number: String,
}

/// Why a document can't be numbered.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NotNumbered {
    /// No series from the pull for its type and year.
    NoSeries,
    /// Its series has no number left at its width.
    Full,
}

/// The next number for `doc_type` in `financial_year`, or why there is
/// none. Nothing is taken until [`take`].
pub fn next(
    conn: &Connection,
    doc_type: &'static str,
    financial_year: i32,
) -> rusqlite::Result<Result<Numbered, NotNumbered>> {
    let pulled = load(conn)?;
    let Some(from_server) = find(&pulled, doc_type, financial_year) else {
        return Ok(Err(NotNumbered::NoSeries));
    };
    let ours: Option<i64> = conn
        .query_row(
            "SELECT last_number FROM series WHERE doc_type = ?1 AND financial_year = ?2 AND prefix = ?3",
            params![doc_type, financial_year, from_server.prefix],
            |row| row.get(0),
        )
        .optional()?;
    let server_last = i64::try_from(from_server.last_number).unwrap_or(i64::MAX);
    let next = ours.unwrap_or(0).max(server_last) + 1;
    if next > i64::try_from(from_server.highest()).unwrap_or(i64::MAX) {
        return Ok(Err(NotNumbered::Full));
    }
    let width = from_server.width as usize;
    Ok(Ok(Numbered {
        doc_type,
        financial_year,
        prefix: from_server.prefix.clone(),
        width: from_server.width,
        running_number: next,
        number: format!("{}{next:0width$}", from_server.prefix),
    }))
}

/// Records `numbered` as its series' last number on the PC, in the
/// transaction that saves its document.
pub fn take(conn: &Connection, numbered: &Numbered) -> rusqlite::Result<()> {
    conn.execute(
        "INSERT INTO series (doc_type, financial_year, prefix, width, last_number)
         VALUES (?1, ?2, ?3, ?4, ?5)
         ON CONFLICT (doc_type, financial_year, prefix) DO UPDATE SET last_number = excluded.last_number",
        params![
            numbered.doc_type,
            numbered.financial_year,
            numbered.prefix,
            numbered.width,
            numbered.running_number
        ],
    )?;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    fn page_series() -> Value {
        json!([
            {"doc_type": "sales_invoice", "financial_year": 2026, "prefix": "P1/2627/", "width": 5, "last_number": 41},
            {"doc_type": "sales_invoice", "financial_year": 2027, "prefix": "P1/2728/", "width": 5, "last_number": 0},
            {"doc_type": "credit_note", "financial_year": 2026, "prefix": "P1/R2627/", "width": 4, "last_number": 3}
        ])
    }

    #[test]
    fn series_from_the_pull_are_read_with_each_field() {
        let all = parse(&page_series()).unwrap();
        let invoices = find(&all, "sales_invoice", 2026).unwrap();
        assert_eq!(
            (
                invoices.prefix.as_str(),
                invoices.width,
                invoices.last_number
            ),
            ("P1/2627/", 5, 41)
        );
        assert_eq!(invoices.highest(), 99_999);
        assert_eq!(find(&all, "sales_invoice", 2027).unwrap().last_number, 0);
        assert!(
            find(&all, "bill_of_supply", 2026).is_none(),
            "a type the server left out isn't billed"
        );
        assert_eq!(parse(&json!([])).unwrap(), vec![]);
    }

    #[test]
    fn malformed_series_name_the_field_never_a_value() {
        let with = |field: &str, value: Value| {
            let mut all = page_series();
            all[0][field] = value;
            all
        };
        let cases: Vec<(&str, Value, &str)> = vec![
            ("not a list", json!({"doc_type": "sales_invoice"}), "series"),
            (
                "a missing field",
                json!([{"doc_type": "sales_invoice"}]),
                "series",
            ),
            (
                "an unknown type",
                with("doc_type", json!("receipt")),
                "series.doc_type",
            ),
            (
                "a year out of range",
                with("financial_year", json!(1999)),
                "series.financial_year",
            ),
            ("no width", with("width", json!(0)), "series.width"),
            (
                "an empty prefix",
                with("prefix", json!("")),
                "series.prefix",
            ),
            (
                "a prefix with a space",
                with("prefix", json!("P1 2627/")),
                "series.prefix",
            ),
            (
                "longer than 16 in all",
                with("prefix", json!("ABCDEFGHIJKL/")),
                "series.prefix",
            ),
            (
                "past the highest",
                with("last_number", json!(100_000)),
                "series.last_number",
            ),
            (
                "a negative number",
                with("last_number", json!(-1)),
                "series",
            ),
            (
                "a type and year twice",
                {
                    let mut all = page_series();
                    all[1]["financial_year"] = json!(2026);
                    all
                },
                "series",
            ),
        ];
        for (about, value, field) in cases {
            assert_eq!(parse(&value).unwrap_err(), field, "{about}");
        }
    }
}
