//! `db-key.json`: the database key, wrapped, and how (ADR 0047 §7, A3-1).
//!
//! The raw key is never in it. It holds the key's ID (the UUID the escrow
//! blob names), the method that wrapped it, the TPM key's name for that
//! method, the wrapped bytes and when it was made. Unwrapping always uses
//! the method recorded here: a TPM that later fails is a failure, never a
//! quiet switch to DPAPI.

use std::fs;
use std::io::Write as _;
use std::path::Path;

use serde::{Deserialize, Serialize};

use super::encoding::unhex;

/// The file's format; another number is refused, never guessed at.
pub const FORMAT: u32 = 1;

#[derive(Clone, Copy, Debug, Deserialize, Serialize, PartialEq, Eq)]
#[serde(rename_all = "lowercase")]
pub enum Method {
    /// RSA-OAEP with a non-exportable key in this PC's TPM, for this user.
    Tpm,
    /// DPAPI for this Windows user, only when there was no TPM at first.
    Dpapi,
}

impl Method {
    pub fn as_str(self) -> &'static str {
        match self {
            Method::Tpm => "tpm",
            Method::Dpapi => "dpapi",
        }
    }
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
#[serde(deny_unknown_fields)]
pub struct KeyFile {
    pub format: u32,
    pub db_key_id: String,
    pub method: Method,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tpm_key_name: Option<String>,
    /// The wrapped key, in hex.
    pub wrapped: String,
    pub created_at: String,
}

impl KeyFile {
    /// Reads the file's text, refusing anything not exactly as written.
    pub fn parse(text: &str) -> Result<Self, &'static str> {
        let file: KeyFile = serde_json::from_str(text).map_err(|_| "not_json")?;
        if file.format != FORMAT {
            return Err("unknown_format");
        }
        if !is_uuid(&file.db_key_id) {
            return Err("bad_key_id");
        }
        if unhex(&file.wrapped).is_none_or(|bytes| bytes.is_empty()) {
            return Err("bad_wrapped_key");
        }
        match (file.method, &file.tpm_key_name) {
            (Method::Tpm, Some(name)) if !name.is_empty() => {}
            (Method::Dpapi, None) => {}
            _ => return Err("bad_method"),
        }
        Ok(file)
    }

    pub fn to_json(&self) -> String {
        let mut text = serde_json::to_string_pretty(self).expect("a key file serialises");
        text.push('\n');
        text
    }
}

/// A lower-case hyphenated UUID, as the server stores them.
pub fn is_uuid(text: &str) -> bool {
    text.len() == 36
        && text.bytes().enumerate().all(|(i, c)| match i {
            8 | 13 | 18 | 23 => c == b'-',
            _ => c.is_ascii_digit() || (b'a'..=b'f').contains(&c),
        })
}

/// A version 4 UUID from 16 random bytes.
pub fn uuid_v4(mut bytes: [u8; 16]) -> String {
    bytes[6] = bytes[6] & 0x0f | 0x40;
    bytes[8] = bytes[8] & 0x3f | 0x80;
    let hex = super::encoding::hex(&bytes);
    format!(
        "{}-{}-{}-{}-{}",
        &hex[0..8],
        &hex[8..12],
        &hex[12..16],
        &hex[16..20],
        &hex[20..32]
    )
}

/// Writes `text` to `path` whole or not at all: a temporary file beside
/// it, flushed to disk, then renamed over.
pub fn write_atomic(path: &Path, text: &str) -> std::io::Result<()> {
    let temporary = path.with_extension("json.tmp");
    {
        let mut file = fs::File::create(&temporary)?;
        file.write_all(text.as_bytes())?;
        file.sync_all()?;
    }
    fs::rename(&temporary, path)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn tpm_file() -> KeyFile {
        KeyFile {
            format: FORMAT,
            db_key_id: "0b8f7a52-3c1d-4e6f-9a2b-1c3d5e7f9a0b".into(),
            method: Method::Tpm,
            tpm_key_name: Some("com.example.db-key.v1:0b8f7a52-3c1d-4e6f-9a2b-1c3d5e7f9a0b".into()),
            wrapped: "a1b2c3".into(),
            created_at: "2026-12-26T10:00:00.000Z".into(),
        }
    }

    #[test]
    fn round_trips_and_names_its_method() {
        let file = tpm_file();
        let text = file.to_json();
        assert!(text.contains("\"method\": \"tpm\""));
        assert_eq!(KeyFile::parse(&text), Ok(file));

        let dpapi = KeyFile {
            method: Method::Dpapi,
            tpm_key_name: None,
            ..tpm_file()
        };
        let text = dpapi.to_json();
        assert!(!text.contains("tpm_key_name"));
        assert_eq!(KeyFile::parse(&text), Ok(dpapi));
    }

    #[test]
    fn refuses_anything_not_exactly_as_written() {
        let good = tpm_file();
        let cases: Vec<(String, &str)> = vec![
            ("not json".into(), "not_json"),
            (
                good.to_json().replace("\"format\": 1", "\"format\": 2"),
                "unknown_format",
            ),
            (
                good.to_json().replace("0b8f7a52-3c1d", "0B8F7A52-3C1D"),
                "bad_key_id",
            ),
            (good.to_json().replace("a1b2c3", "xyz"), "bad_wrapped_key"),
            (good.to_json().replace("a1b2c3", ""), "bad_wrapped_key"),
            (
                good.to_json()
                    .replace("\"method\": \"tpm\"", "\"method\": \"dpapi\""),
                "bad_method",
            ),
            (
                good.to_json()
                    .replace("\"method\": \"tpm\"", "\"method\": \"other\""),
                "not_json",
            ),
            (
                good.to_json()
                    .replace("\"format\": 1,", "\"format\": 1, \"extra\": 1,"),
                "not_json",
            ),
        ];
        for (text, expected) in cases {
            assert_eq!(KeyFile::parse(&text), Err(expected), "{text}");
        }
    }

    #[test]
    fn uuids() {
        let id = uuid_v4([0xff; 16]);
        assert_eq!(id, "ffffffff-ffff-4fff-bfff-ffffffffffff");
        assert!(is_uuid(&id));
        assert!(!is_uuid("ffffffff-ffff-4fff-bfff-fffffffffff"));
        assert!(!is_uuid("FFFFFFFF-FFFF-4FFF-BFFF-FFFFFFFFFFFF"));
    }

    #[test]
    fn writes_whole_files() {
        let dir = std::env::temp_dir().join(format!("keyfile-test-{}", std::process::id()));
        fs::create_dir_all(&dir).unwrap();
        let path = dir.join("db-key.json");
        write_atomic(&path, "first").unwrap();
        write_atomic(&path, "second").unwrap();
        assert_eq!(fs::read_to_string(&path).unwrap(), "second");
        assert!(!dir.join("db-key.json.tmp").exists());
        fs::remove_dir_all(&dir).unwrap();
    }
}
