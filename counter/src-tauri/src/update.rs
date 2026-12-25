//! Signed updates (A1c, ADR 0047 §10).
//!
//! The app asks one address, over HTTPS only, which version is current:
//! `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json`
//! (`plugins.updater` in `tauri.conf.json`). An update installs only if its
//! installer carries a valid signature from our update key, and the signature
//! names the version announced (`requireSignedVersion`), so an older signed
//! installer can't be passed off as a newer one.
//!
//! The screens reach the updater only through the two commands here. The
//! capability grants none of the plugin's own commands (a test below checks).
//! Installing closes the app, runs the installer (passive: a progress bar, no
//! questions, no admin) and opens the new version.

use std::sync::Mutex;

use serde::Serialize;
use serde_json::{Map, Value};
use tauri::{AppHandle, Manager, State};
use tauri_plugin_updater::{Update, UpdaterExt};

use crate::log;
use crate::print::gate::{in_front, WindowState};
use crate::print::AppWindow;

/// The update found by the last check, kept for "Install and restart".
#[derive(Default)]
pub struct Pending(Mutex<Option<Update>>);

#[derive(Serialize, Debug, PartialEq)]
pub struct Found {
    /// The running version.
    current: String,
    /// The newer version on the host, if there is one.
    available: Option<String>,
}

/// Why a check or an install didn't happen, by a key the screens translate.
#[derive(Serialize, Debug, PartialEq)]
pub struct UpdateError {
    refused: &'static str,
}

impl UpdateError {
    /// The host couldn't be reached or answered something unreadable.
    const UNREACHABLE: Self = Self {
        refused: "unreachable",
    };
    /// "Install" without an update found first.
    const NOTHING_TO_INSTALL: Self = Self {
        refused: "nothing_to_install",
    };
    /// The download failed, or its signature didn't verify.
    const NOT_INSTALLED: Self = Self {
        refused: "not_installed",
    };
    /// The window isn't the one in front (ADR 0047 §5's rule, for a step
    /// that closes the app).
    const NOT_IN_FRONT: Self = Self {
        refused: "not_in_front",
    };
}

fn note(level: log::Level, message: &str, fields: &[(&str, Value)]) {
    let fields: Map<String, Value> = fields
        .iter()
        .map(|(key, value)| ((*key).to_string(), value.clone()))
        .collect();
    log::write(level, "update", message, &fields);
}

/// Asks the host whether a newer version is there.
#[tauri::command]
pub async fn check_update(
    app: AppHandle,
    pending: State<'_, Pending>,
) -> Result<Found, UpdateError> {
    let current = app.package_info().version.to_string();
    let checked = match app.updater() {
        Ok(updater) => updater.check().await,
        Err(error) => Err(error),
    };
    match checked {
        Ok(Some(update)) => {
            let version = update.version.clone();
            note(
                log::Level::Info,
                "An update is available",
                &[
                    ("current", Value::String(current.clone())),
                    ("available", Value::String(version.clone())),
                ],
            );
            *pending.0.lock().unwrap_or_else(|e| e.into_inner()) = Some(update);
            Ok(Found {
                current,
                available: Some(version),
            })
        }
        Ok(None) => {
            *pending.0.lock().unwrap_or_else(|e| e.into_inner()) = None;
            Ok(Found {
                current,
                available: None,
            })
        }
        Err(error) => {
            note(
                log::Level::Warn,
                "An update check failed",
                &[("detail", Value::String(error.to_string()))],
            );
            Err(UpdateError::UNREACHABLE)
        }
    }
}

/// Downloads the update found by the last check, verifies its signature and
/// installs it. On success the app closes here and the installer takes over.
#[tauri::command]
pub async fn install_update(
    app: AppHandle,
    pending: State<'_, Pending>,
) -> Result<(), UpdateError> {
    let window = app
        .get_webview_window(crate::MAIN_WINDOW)
        .map(AppWindow)
        .ok_or(UpdateError::NOT_IN_FRONT)?;
    in_front(window.facts()).map_err(|_| UpdateError::NOT_IN_FRONT)?;

    let Some(update) = pending.0.lock().unwrap_or_else(|e| e.into_inner()).take() else {
        return Err(UpdateError::NOTHING_TO_INSTALL);
    };
    let version = update.version.clone();
    note(
        log::Level::Info,
        "Installing an update",
        &[("version", Value::String(version.clone()))],
    );
    update
        .download_and_install(|_, _| {}, || {})
        .await
        .map_err(|error| {
            note(
                log::Level::Error,
                "An update wasn't installed",
                &[
                    ("version", Value::String(version)),
                    ("detail", Value::String(error.to_string())),
                ],
            );
            UpdateError::NOT_INSTALLED
        })
}

#[cfg(test)]
mod tests {
    use serde_json::Value;

    const CONFIG: &str = include_str!("../tauri.conf.json");
    const CAPABILITY: &str = include_str!("../capabilities/default.json");
    const ENDPOINT: &str =
        "https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json";

    fn updater() -> Value {
        let config: Value = serde_json::from_str(CONFIG).expect("tauri.conf.json is JSON");
        config["plugins"]["updater"].clone()
    }

    #[test]
    fn asks_only_our_host_over_https() {
        let updater = updater();
        assert_eq!(
            updater["endpoints"],
            serde_json::json!([ENDPOINT]),
            "one endpoint, ours, over HTTPS"
        );
        for key in [
            "dangerousInsecureTransportProtocol",
            "dangerousAcceptInvalidCerts",
            "dangerousAcceptInvalidHostnames",
            "allowDowngrades",
        ] {
            assert!(
                updater.get(key).is_none_or(|value| value == false),
                "{key} stays off"
            );
        }
    }

    #[test]
    fn installs_only_what_is_signed_for_its_version() {
        let updater = updater();
        assert_eq!(updater["requireSignedVersion"], true);
        assert_eq!(updater["windows"]["installMode"], "passive");

        // A minisign public key: base64 of "untrusted comment: …\nRW…".
        let pubkey = updater["pubkey"].as_str().unwrap_or_default();
        let decoded = decode_base64(pubkey).unwrap_or_default();
        let text = String::from_utf8(decoded).unwrap_or_default();
        let mut lines = text.lines();
        assert!(
            lines
                .next()
                .is_some_and(|line| line.starts_with("untrusted comment:")),
            "tauri.conf.json carries the update key's public half (Nitin's .pub)"
        );
        assert!(
            lines.next().is_some_and(|line| line.starts_with("RW")),
            "an Ed25519 minisign key"
        );
    }

    #[test]
    fn the_screens_get_none_of_the_plugins_own_commands() {
        let capability: Value = serde_json::from_str(CAPABILITY).expect("the capability is JSON");
        let permissions = capability["permissions"]
            .as_array()
            .expect("a list of permissions");
        for permission in permissions {
            let name = permission.as_str().unwrap_or_default();
            assert!(
                !name.starts_with("updater:"),
                "{name}: the screens use check_update and install_update only"
            );
        }
        for ours in ["allow-check-update", "allow-install-update"] {
            assert!(permissions.iter().any(|p| p == ours), "{ours} is allowed");
        }
    }

    #[test]
    fn reads_base64_as_the_key_check_needs() {
        assert_eq!(decode_base64("aGVsbG8="), Some(b"hello".to_vec()));
        assert_eq!(decode_base64("UlcK"), Some(b"RW\n".to_vec()));
        assert_eq!(decode_base64("not base64!"), None);
    }

    /// Standard base64, enough to read a public key in a test.
    fn decode_base64(text: &str) -> Option<Vec<u8>> {
        let mut bits = 0u32;
        let mut count = 0;
        let mut out = Vec::new();
        for byte in text.bytes().filter(|b| *b != b'=') {
            let value = match byte {
                b'A'..=b'Z' => byte - b'A',
                b'a'..=b'z' => byte - b'a' + 26,
                b'0'..=b'9' => byte - b'0' + 52,
                b'+' => 62,
                b'/' => 63,
                _ => return None,
            };
            bits = (bits << 6) | u32::from(value);
            count += 6;
            if count >= 8 {
                count -= 8;
                out.push((bits >> count) as u8);
                bits &= (1 << count) - 1;
            }
        }
        Some(out)
    }
}
