//! The database key's escrow blob (ADR 0047 §7).
//!
//! The app wraps its database key to an escrow public key compiled into
//! this build (from `server/resources/escrow`, by `build.rs`): RSA-4096,
//! OAEP with SHA-256, and a label naming this device, so a blob can't be
//! moved onto another device's record. Only the offline escrow private key
//! opens it. The server names which key is current; it can never hand the
//! app a key. With no key compiled in yet (Nitin, 26 Dec 2026), no blob is
//! made, and a release that carries the key makes it.
//!
//! A blob is never logged, only the escrow key's ID.

use std::fmt;

use serde::Serialize;

use super::encoding::{base64, hex, pem_public_key};
use super::keyfile::is_uuid;

include!(concat!(env!("OUT_DIR"), "/escrow_keys.rs"));

/// The OAEP label before the device's ID, as the server checks it.
pub const LABEL_PREFIX: &str = "com.adaptiveenterprisesolutions.localpos.counter.db-key.v1:";

/// Escrow keys are RSA-4096, so every blob is 512 bytes.
pub const BITS: u32 = 4096;
pub const BLOB_BYTES: usize = 512;

/// The label for this device: its ID in lower case, as the server stores it.
pub fn label(device_id: &str) -> String {
    format!("{LABEL_PREFIX}{}", device_id.to_ascii_lowercase())
}

/// `v1`, `v2`, …: the escrow key IDs the server and runbook use.
pub fn is_key_id(id: &str) -> bool {
    id.strip_prefix('v').is_some_and(|digits| {
        !digits.is_empty() && !digits.starts_with('0') && digits.bytes().all(|b| b.is_ascii_digit())
    })
}

/// The compiled-in public key with this ID, if this build carries it.
pub fn compiled(id: &str) -> Option<&'static str> {
    COMPILED_KEYS
        .iter()
        .find(|(key_id, _)| *key_id == id)
        .map(|(_, pem)| *pem)
}

/// A wrapped database key, as `POST /api/v1/device/key-escrow` takes it.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct EscrowBlob {
    pub escrow_key_id: String,
    pub db_key_id: String,
    pub device_id: String,
    pub label: String,
    /// Base64 of the 512-byte blob.
    pub blob: String,
    pub blob_sha256: String,
}

/// Never the blob itself, even in a debug print.
impl fmt::Debug for EscrowBlob {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("EscrowBlob")
            .field("escrow_key_id", &self.escrow_key_id)
            .field("db_key_id", &self.db_key_id)
            .field("device_id", &self.device_id)
            .field("blob", &"[redacted]")
            .finish()
    }
}

#[derive(Debug, PartialEq, Eq)]
pub enum EscrowError {
    BadKeyId,
    BadDeviceId,
    /// The public key isn't usable: why, in a few words.
    BadPublicKey(&'static str),
    Windows(String),
}

impl fmt::Display for EscrowError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            EscrowError::BadKeyId => f.write_str("not an escrow key ID"),
            EscrowError::BadDeviceId => f.write_str("not a device ID"),
            EscrowError::BadPublicKey(why) => write!(f, "the escrow public key {why}"),
            EscrowError::Windows(detail) => write!(f, "Windows: {detail}"),
        }
    }
}

/// The key's fingerprint: SHA-256 of its DER, in hex, as in
/// `config/escrow.php` and the runbook's log.
#[cfg(windows)]
pub fn fingerprint(pem: &str) -> Result<String, EscrowError> {
    let der = pem_public_key(pem).map_err(EscrowError::BadPublicKey)?;
    let digest = super::win::sha256(&der).map_err(EscrowError::Windows)?;
    Ok(hex(&digest))
}

/// Imports `pem`, refusing anything but an RSA-4096 public key.
#[cfg(windows)]
pub fn public_key(pem: &str) -> Result<super::win::RsaPublic, EscrowError> {
    let der = pem_public_key(pem).map_err(EscrowError::BadPublicKey)?;
    let key = super::win::RsaPublic::from_spki(&der)
        .map_err(|_| EscrowError::BadPublicKey("isn't an RSA public key"))?;
    if key.bits().map_err(EscrowError::Windows)? != BITS {
        return Err(EscrowError::BadPublicKey("isn't RSA-4096"));
    }
    Ok(key)
}

/// Wraps `db_key` to the escrow key `escrow_key_id` (its PEM is `pem`).
#[cfg(windows)]
pub fn wrap(
    db_key: &[u8; 32],
    escrow_key_id: &str,
    pem: &str,
    db_key_id: &str,
    device_id: &str,
) -> Result<EscrowBlob, EscrowError> {
    if !is_key_id(escrow_key_id) {
        return Err(EscrowError::BadKeyId);
    }
    let device_id = device_id.to_ascii_lowercase();
    if !is_uuid(&device_id) || !is_uuid(db_key_id) {
        return Err(EscrowError::BadDeviceId);
    }
    let key = public_key(pem)?;
    let label = label(&device_id);
    let blob = key
        .encrypt_oaep(db_key, label.as_bytes())
        .map_err(EscrowError::Windows)?;
    if blob.len() != BLOB_BYTES {
        return Err(EscrowError::Windows(format!(
            "the blob is {} bytes, not {BLOB_BYTES}",
            blob.len()
        )));
    }
    let blob_sha256 = hex(&super::win::sha256(&blob).map_err(EscrowError::Windows)?);
    Ok(EscrowBlob {
        escrow_key_id: escrow_key_id.to_string(),
        db_key_id: db_key_id.to_string(),
        device_id,
        label,
        blob: base64(&blob),
        blob_sha256,
    })
}

#[cfg(all(test, windows))]
mod tests {
    use super::super::encoding::unbase64;
    use super::super::win::TestRsaPair;
    use super::*;

    const DEVICE: &str = "01a2b1bb-088a-714b-b75b-6672596d076e";
    const DB_KEY_ID: &str = "0b8f7a52-3c1d-4e6f-9a2b-1c3d5e7f9a0b";

    fn pem_of(der: &[u8]) -> String {
        let body = base64(der);
        let lines: Vec<&str> = body
            .as_bytes()
            .chunks(64)
            .map(|c| std::str::from_utf8(c).unwrap())
            .collect();
        format!(
            "-----BEGIN PUBLIC KEY-----\n{}\n-----END PUBLIC KEY-----\n",
            lines.join("\n")
        )
    }

    #[test]
    fn fingerprints_match_the_servers() {
        // The server's test keys and the fingerprints EscrowKeysTest expects:
        // the app and the server agree on what a fingerprint is.
        let v1 = include_str!("../../../../server/tests/Fixtures/escrow/escrow-v1.pub.pem");
        let v2 = include_str!("../../../../server/tests/Fixtures/escrow/escrow-v2.pub.pem");
        assert_eq!(
            fingerprint(v1).unwrap(),
            "5d24fff750121055485dd9bc03776e7ffe8cf60c990b5f287f7968b2c04a210a"
        );
        assert_eq!(
            fingerprint(v2).unwrap(),
            "b9d136b7b7cc3f3f05e6b85eb72e8132fa7d067c20f2ee05a2488cf8cf4cd4ef"
        );
        assert!(public_key(v1).is_ok());
    }

    #[test]
    fn refuses_a_key_that_isnt_rsa_4096() {
        let v9 = include_str!("../../../../server/tests/Fixtures/escrow/escrow-v9.pub.pem");
        assert_eq!(
            wrap(&[7u8; 32], "v9", v9, DB_KEY_ID, DEVICE).unwrap_err(),
            EscrowError::BadPublicKey("isn't RSA-4096")
        );
        assert_eq!(
            wrap(
                &[7u8; 32],
                "v1",
                "-----BEGIN PRIVATE KEY-----",
                DB_KEY_ID,
                DEVICE
            )
            .unwrap_err(),
            EscrowError::BadPublicKey("holds a private key")
        );
    }

    #[test]
    fn every_compiled_key_is_an_rsa_4096_public_key() {
        for (id, pem) in COMPILED_KEYS {
            assert!(is_key_id(id), "{id}");
            assert!(!pem.contains("PRIVATE"), "{id}");
            public_key(pem).unwrap_or_else(|e| panic!("escrow-{id}.pub.pem: {e}"));
        }
    }

    #[test]
    fn the_blob_opens_only_with_its_label() {
        let pair = TestRsaPair::generate(BITS);
        let pem = pem_of(&pair.spki_der());
        let db_key = [0x5au8; 32];

        let blob = wrap(&db_key, "v1", &pem, DB_KEY_ID, &DEVICE.to_uppercase()).unwrap();
        assert_eq!(blob.device_id, DEVICE, "the device ID in lower case");
        assert_eq!(blob.label, format!("{LABEL_PREFIX}{DEVICE}"));
        assert_eq!(
            blob.blob.len(),
            684,
            "base64 of 512 bytes, as the server stores it"
        );
        let bytes = unbase64(&blob.blob).unwrap();
        assert_eq!(bytes.len(), BLOB_BYTES);
        assert_eq!(
            blob.blob_sha256,
            hex(&super::super::win::sha256(&bytes).unwrap())
        );

        let opened = pair.decrypt_oaep(&bytes, blob.label.as_bytes()).unwrap();
        assert_eq!(opened, db_key);

        let other = label("11111111-2222-4333-8444-555555555555");
        assert!(pair.decrypt_oaep(&bytes, other.as_bytes()).is_err());
        assert!(pair.decrypt_oaep(&bytes, b"").is_err());

        let debug = format!("{blob:?}");
        assert!(!debug.contains(&blob.blob), "Debug never shows the blob");
    }

    #[test]
    fn refuses_ids_that_arent() {
        let pem = "unused";
        for id in ["", "v", "v0", "v01", "1", "V1", "v1a"] {
            assert_eq!(
                wrap(&[0; 32], id, pem, DB_KEY_ID, DEVICE).unwrap_err(),
                EscrowError::BadKeyId,
                "{id:?}"
            );
        }
        assert_eq!(
            wrap(&[0; 32], "v1", pem, DB_KEY_ID, "not-a-device").unwrap_err(),
            EscrowError::BadDeviceId
        );
    }

    /// By hand, to show OpenSSL opens what the app wraps, as the restore
    /// runbook will: wraps 32 known bytes to the public key at
    /// `ESCROW_INTEROP_PEM` and writes `blob.bin` and `label.txt` into
    /// `ESCROW_INTEROP_OUT`. Use a throwaway key, never the real one.
    #[test]
    #[ignore = "by hand, with a throwaway key and OpenSSL"]
    fn writes_a_blob_for_openssl() {
        let pem = std::fs::read_to_string(std::env::var("ESCROW_INTEROP_PEM").unwrap()).unwrap();
        let out = std::path::PathBuf::from(std::env::var("ESCROW_INTEROP_OUT").unwrap());
        let blob = wrap(&[0x5au8; 32], "v1", &pem, DB_KEY_ID, DEVICE).unwrap();
        std::fs::write(out.join("blob.bin"), unbase64(&blob.blob).unwrap()).unwrap();
        std::fs::write(out.join("label.txt"), &blob.label).unwrap();
    }
}
