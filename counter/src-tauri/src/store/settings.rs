//! The counter's settings, read by type (A3-2, ADR 0025).
//!
//! Every pull's first page brings the settings marked for counters, in
//! full, as they apply at this counter (`SyncPull::settingsFor`); the
//! applier keeps them as JSON in `settings`. These accessors read them,
//! falling back to the catalogue's default for a value that is missing
//! (no pull yet) or not of its type, so a bad value can't stop billing.
//!
//! The defaults and options are the server's (`config/settings.php`):
//! `server/tests/Fixtures/counter-settings.json` holds them, the server's
//! `CounterSettingsFixtureTest` keeps it equal to the catalogue, and the
//! tests here keep these accessors equal to it.

use std::collections::BTreeMap;

use rusqlite::Connection;
use serde::Serialize;
use serde_json::Value;

/// `billing.rounding`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub enum Rounding {
    #[serde(rename = "none")]
    None,
    #[serde(rename = "0.50")]
    FiftyPaise,
    #[serde(rename = "1.00")]
    Rupee,
}

/// `billing.payment_modes`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum PaymentMode {
    Cash,
    Upi,
    Card,
    Credit,
}

/// `printing.paper`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub enum Paper {
    #[serde(rename = "58mm")]
    Thermal58,
    #[serde(rename = "80mm")]
    Thermal80,
    #[serde(rename = "a4")]
    A4,
    #[serde(rename = "a5")]
    A5,
}

/// The scan gap's bounds (ADR 0047 §9, `SCAN_GAP_MS` in packages/ui).
pub const SCAN_GAP_MS: (u32, u32) = (20, 80);

/// The unpushed warning's bounds, in hours (`sync.unpushed_warning_hours`).
pub const UNPUSHED_WARNING_HOURS: (u32, u32) = (2, 72);

/// The settings as stored after the last pull.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct CounterSettings {
    values: BTreeMap<String, Value>,
}

impl CounterSettings {
    pub fn load(conn: &Connection) -> rusqlite::Result<Self> {
        let mut statement = conn.prepare_cached("SELECT key, value FROM settings")?;
        let rows = statement.query_map([], |row| {
            Ok((row.get::<_, String>(0)?, row.get::<_, String>(1)?))
        })?;
        let mut values = BTreeMap::new();
        for row in rows {
            let (key, text) = row?;
            if let Ok(value) = serde_json::from_str(&text) {
                values.insert(key, value);
            }
        }
        Ok(Self { values })
    }

    fn text(&self, key: &str, default: &str) -> String {
        self.values
            .get(key)
            .and_then(Value::as_str)
            .unwrap_or(default)
            .to_string()
    }

    fn flag(&self, key: &str, default: bool) -> bool {
        self.values
            .get(key)
            .and_then(Value::as_bool)
            .unwrap_or(default)
    }

    pub fn series_format(&self) -> String {
        self.text("billing.series_format", "{CTR}/{FY}/{SEQ:5}")
    }

    pub fn credit_note_series_format(&self) -> String {
        self.text("billing.credit_note_series_format", "{CTR}/R{FY}/{SEQ:4}")
    }

    pub fn bill_of_supply_series_format(&self) -> String {
        self.text(
            "billing.bill_of_supply_series_format",
            "{CTR}/B{FY}/{SEQ:4}",
        )
    }

    pub fn rounding(&self) -> Rounding {
        match self.values.get("billing.rounding").and_then(Value::as_str) {
            Some("none") => Rounding::None,
            Some("0.50") => Rounding::FiftyPaise,
            _ => Rounding::Rupee,
        }
    }

    /// The modes in the order set, unknown ones left out; the default if
    /// none is left (the catalogue asks for at least one).
    pub fn payment_modes(&self) -> Vec<PaymentMode> {
        let modes: Vec<PaymentMode> = self
            .values
            .get("billing.payment_modes")
            .and_then(Value::as_array)
            .map(|modes| {
                modes
                    .iter()
                    .filter_map(|mode| match mode.as_str() {
                        Some("cash") => Some(PaymentMode::Cash),
                        Some("upi") => Some(PaymentMode::Upi),
                        Some("card") => Some(PaymentMode::Card),
                        Some("credit") => Some(PaymentMode::Credit),
                        _ => None,
                    })
                    .collect()
            })
            .unwrap_or_default();
        if modes.is_empty() {
            vec![PaymentMode::Cash, PaymentMode::Upi, PaymentMode::Card]
        } else {
            modes
        }
    }

    /// The shop's UPI ID, or empty for none.
    pub fn upi_id(&self) -> String {
        self.text("billing.upi_id", "")
    }

    pub fn shifts_required(&self) -> bool {
        self.flag("shifts.required", true)
    }

    pub fn blind_count(&self) -> bool {
        self.flag("shifts.blind_count", true)
    }

    pub fn close_tolerance_paise(&self) -> i64 {
        self.values
            .get("shifts.close_tolerance_paise")
            .and_then(Value::as_i64)
            .filter(|paise| *paise >= 0)
            .unwrap_or(0)
    }

    pub fn paper(&self) -> Paper {
        match self.values.get("printing.paper").and_then(Value::as_str) {
            Some("58mm") => Paper::Thermal58,
            Some("a4") => Paper::A4,
            Some("a5") => Paper::A5,
            _ => Paper::Thermal80,
        }
    }

    /// Kept within 20 to 80, as `ScanDetector` keeps it.
    pub fn scan_max_gap_ms(&self) -> u32 {
        self.values
            .get("counter.scan_max_gap_ms")
            .and_then(Value::as_i64)
            .map_or(35, |gap| {
                gap.clamp(SCAN_GAP_MS.0.into(), SCAN_GAP_MS.1.into()) as u32
            })
    }

    /// When the screen warns that bills haven't reached the server (ADR
    /// 0047 §6, A6): hours since the oldest was saved, kept within 2 to 72.
    pub fn unpushed_warning_hours(&self) -> u32 {
        self.values
            .get("sync.unpushed_warning_hours")
            .and_then(Value::as_i64)
            .map_or(24, |hours| {
                hours.clamp(
                    UNPUSHED_WARNING_HOURS.0.into(),
                    UNPUSHED_WARNING_HOURS.1.into(),
                ) as u32
            })
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::store::migrations::migrate;
    use serde_json::json;

    const FIXTURE: &str = include_str!("../../../../server/tests/Fixtures/counter-settings.json");

    fn with(values: Value) -> CounterSettings {
        CounterSettings {
            values: values
                .as_object()
                .unwrap()
                .iter()
                .map(|(k, v)| (k.clone(), v.clone()))
                .collect(),
        }
    }

    /// Each setting's accessor, as JSON, so it compares with the fixture.
    fn read(settings: &CounterSettings, key: &str) -> Value {
        match key {
            "billing.series_format" => json!(settings.series_format()),
            "billing.credit_note_series_format" => json!(settings.credit_note_series_format()),
            "billing.bill_of_supply_series_format" => {
                json!(settings.bill_of_supply_series_format())
            }
            "billing.rounding" => json!(settings.rounding()),
            "billing.payment_modes" => json!(settings.payment_modes()),
            "billing.upi_id" => json!(settings.upi_id()),
            "shifts.required" => json!(settings.shifts_required()),
            "shifts.blind_count" => json!(settings.blind_count()),
            "shifts.close_tolerance_paise" => json!(settings.close_tolerance_paise()),
            "printing.paper" => json!(settings.paper()),
            "counter.scan_max_gap_ms" => json!(settings.scan_max_gap_ms()),
            "sync.unpushed_warning_hours" => json!(settings.unpushed_warning_hours()),
            other => panic!("{other} is a counter setting with no accessor here"),
        }
    }

    fn fixture() -> serde_json::Map<String, Value> {
        let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
        fixture["settings"].as_object().unwrap().clone()
    }

    #[test]
    fn every_counter_setting_has_an_accessor_with_the_servers_default() {
        let empty = CounterSettings::default();
        for (key, definition) in fixture() {
            assert_eq!(read(&empty, &key), definition["default"], "{key}");
        }
    }

    #[test]
    fn every_option_the_server_offers_reads_as_itself() {
        for (key, definition) in fixture() {
            let Some(options) = definition.get("options").and_then(Value::as_array) else {
                continue;
            };
            for option in options {
                let value = if definition["type"] == "list" {
                    json!([option])
                } else {
                    option.clone()
                };
                let mut one = serde_json::Map::new();
                one.insert(key.clone(), value.clone());
                assert_eq!(
                    read(&with(Value::Object(one)), &key),
                    value,
                    "{key}: {option}"
                );
            }
        }
    }

    #[test]
    fn reads_what_a_pull_stored() {
        let mut conn = Connection::open_in_memory().unwrap();
        migrate(&mut conn).unwrap();
        for (key, value) in [
            ("billing.rounding", "\"0.50\""),
            ("billing.payment_modes", "[\"upi\",\"credit\"]"),
            ("shifts.required", "false"),
            ("shifts.close_tolerance_paise", "500"),
            ("printing.paper", "\"58mm\""),
            ("counter.scan_max_gap_ms", "50"),
            ("sync.unpushed_warning_hours", "12"),
            ("billing.upi_id", "\"shop@upi\""),
        ] {
            conn.execute(
                "INSERT INTO settings (key, value) VALUES (?1, ?2)",
                [key, value],
            )
            .unwrap();
        }
        let settings = CounterSettings::load(&conn).unwrap();
        assert_eq!(settings.rounding(), Rounding::FiftyPaise);
        assert_eq!(
            settings.payment_modes(),
            [PaymentMode::Upi, PaymentMode::Credit]
        );
        assert!(!settings.shifts_required());
        assert!(settings.blind_count(), "missing: the default");
        assert_eq!(settings.close_tolerance_paise(), 500);
        assert_eq!(settings.paper(), Paper::Thermal58);
        assert_eq!(settings.scan_max_gap_ms(), 50);
        assert_eq!(settings.unpushed_warning_hours(), 12);
        assert_eq!(settings.upi_id(), "shop@upi");
    }

    #[test]
    fn a_value_of_the_wrong_kind_falls_back_to_the_default() {
        let settings = with(json!({
            "billing.rounding": "2.00",
            "billing.payment_modes": ["cheque"],
            "shifts.required": "yes",
            "shifts.close_tolerance_paise": -1,
            "printing.paper": 80,
            "billing.series_format": null,
        }));
        assert_eq!(settings.rounding(), Rounding::Rupee);
        assert_eq!(
            settings.payment_modes(),
            [PaymentMode::Cash, PaymentMode::Upi, PaymentMode::Card]
        );
        assert!(settings.shifts_required());
        assert_eq!(settings.close_tolerance_paise(), 0);
        assert_eq!(settings.paper(), Paper::Thermal80);
        assert_eq!(settings.series_format(), "{CTR}/{FY}/{SEQ:5}");
    }

    #[test]
    fn keeps_the_scan_gap_within_20_to_80() {
        assert_eq!(
            with(json!({"counter.scan_max_gap_ms": 5})).scan_max_gap_ms(),
            20
        );
        assert_eq!(
            with(json!({"counter.scan_max_gap_ms": 500})).scan_max_gap_ms(),
            80
        );
        assert_eq!(
            with(json!({"counter.scan_max_gap_ms": "40"})).scan_max_gap_ms(),
            35
        );
    }

    #[test]
    fn keeps_the_unpushed_warning_within_2_to_72_hours() {
        let hours = |value: Value| {
            with(json!({ "sync.unpushed_warning_hours": value })).unpushed_warning_hours()
        };
        assert_eq!(hours(json!(1)), 2);
        assert_eq!(hours(json!(500)), 72);
        assert_eq!(hours(json!(48)), 48);
        assert_eq!(hours(json!("6")), 24);
    }
}
