//! The device's key and what it signs (ADR 0022 §3–§4).
//!
//! The key is ECDSA P-256, made on this PC and never exported: in the TPM
//! where the PC has one, else in Windows' software key store (`win`). The
//! server gets only the public key, as SubjectPublicKeyInfo DER in base64,
//! and checks signatures as raw r‖s in base64url. The key code people
//! compare on the Devices page is the first 80 bits of SHA-256(SPKI) in
//! base32, as `DeviceKey::fingerprint()` works it out.

use crate::store::encoding::base64;

#[cfg(windows)]
pub use crate::store::win::KeyHome;

/// Where a device key lives (non-Windows builds compile, but never run).
#[cfg(not(windows))]
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum KeyHome {
    Tpm,
    Software,
}

#[cfg(not(windows))]
impl KeyHome {
    pub fn as_str(self) -> &'static str {
        match self {
            KeyHome::Tpm => "tpm",
            KeyHome::Software => "software",
        }
    }

    pub fn parse(text: &str) -> Option<Self> {
        match text {
            "tpm" => Some(KeyHome::Tpm),
            "software" => Some(KeyHome::Software),
            _ => None,
        }
    }
}

/// Device keys are named with the app's prefix and the device's ID, so a
/// key made for an earlier sign-up is never replaced: a revoked device
/// still signs its last batches with its own (ADR 0039 §4).
pub const KEY_PREFIX: &str = "com.adaptiveenterprisesolutions.localpos.counter.device.v1";

pub fn key_name(device_id: &str) -> String {
    format!("{KEY_PREFIX}:{device_id}")
}

/// Which keyed function a PIN key is (A2-2, ADR 0023 §6 and its amendment
/// of 28 Dec 2026): HMAC-SHA256 where the key store can make one, else an
/// RSA-2048 signature with PKCS#1 v1.5 padding, which is deterministic.
/// Never PSS, whose random salt would give a new answer each time.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum PinKeyAlg {
    HmacSha256,
    RsaPkcs1,
}

impl PinKeyAlg {
    pub fn as_str(self) -> &'static str {
        match self {
            PinKeyAlg::HmacSha256 => "hmac-sha256",
            PinKeyAlg::RsaPkcs1 => "rsa-pkcs1",
        }
    }

    pub fn parse(text: &str) -> Option<Self> {
        match text {
            "hmac-sha256" => Some(PinKeyAlg::HmacSha256),
            "rsa-pkcs1" => Some(PinKeyAlg::RsaPkcs1),
            _ => None,
        }
    }
}

/// The PIN key is named like the device key, with its own prefix, so each
/// sign-up has its own.
pub const PIN_KEY_PREFIX: &str = "com.adaptiveenterprisesolutions.localpos.counter.pin.v1";

pub fn pin_key_name(device_id: &str) -> String {
    format!("{PIN_KEY_PREFIX}:{device_id}")
}

/// The calls a device makes with its keys, behind a trait so tests can
/// stand in for the key store.
pub trait DeviceKeys: Send + Sync {
    /// Makes the key `name`; says where it went.
    fn create(&self, name: &str) -> Result<KeyHome, String>;
    /// The public point, X then Y.
    fn public(&self, name: &str, home: KeyHome) -> Result<[u8; 64], String>;
    /// Signs a SHA-256 digest: raw r‖s.
    fn sign(&self, name: &str, home: KeyHome, digest: &[u8; 32]) -> Result<[u8; 64], String>;
    fn delete(&self, name: &str, home: KeyHome) -> Result<(), String>;
    fn sha256(&self, data: &[u8]) -> Result<[u8; 32], String>;
    fn random(&self, out: &mut [u8]) -> Result<(), String>;
    /// Makes the PIN key `name` in `home`; says which function it is, and
    /// why HMAC wasn't, if it isn't.
    fn pin_create(&self, name: &str, home: KeyHome) -> Result<(PinKeyAlg, Option<String>), String>;
    /// The PIN key's function over a 32-byte input.
    fn pin_apply(
        &self,
        name: &str,
        home: KeyHome,
        alg: PinKeyAlg,
        input: &[u8; 32],
    ) -> Result<Vec<u8>, String>;
    fn pin_delete(&self, name: &str, home: KeyHome) -> Result<(), String>;
}

/// The real thing: CNG (`store::win`).
#[cfg(windows)]
pub struct WinKeys;

#[cfg(windows)]
impl DeviceKeys for WinKeys {
    fn create(&self, name: &str) -> Result<KeyHome, String> {
        crate::store::win::ecdsa_create(name)
    }
    fn public(&self, name: &str, home: KeyHome) -> Result<[u8; 64], String> {
        crate::store::win::ecdsa_public(name, home)
    }
    fn sign(&self, name: &str, home: KeyHome, digest: &[u8; 32]) -> Result<[u8; 64], String> {
        crate::store::win::ecdsa_sign(name, home, digest)
    }
    fn delete(&self, name: &str, home: KeyHome) -> Result<(), String> {
        crate::store::win::ecdsa_delete(name, home)
    }
    fn sha256(&self, data: &[u8]) -> Result<[u8; 32], String> {
        crate::store::win::sha256(data)
    }
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        crate::store::win::random(out)
    }
    fn pin_create(&self, name: &str, home: KeyHome) -> Result<(PinKeyAlg, Option<String>), String> {
        crate::store::win::pin_key_create(home, name).map(|(hmac, why)| {
            let alg = if hmac {
                PinKeyAlg::HmacSha256
            } else {
                PinKeyAlg::RsaPkcs1
            };
            (alg, why)
        })
    }
    fn pin_apply(
        &self,
        name: &str,
        home: KeyHome,
        alg: PinKeyAlg,
        input: &[u8; 32],
    ) -> Result<Vec<u8>, String> {
        crate::store::win::pin_key_apply(name, home, alg == PinKeyAlg::HmacSha256, input)
    }
    fn pin_delete(&self, name: &str, home: KeyHome) -> Result<(), String> {
        crate::store::win::key_delete(name, home)
    }
}

/// SubjectPublicKeyInfo for an EC P-256 key: the fixed DER header
/// (id-ecPublicKey, prime256v1), then the uncompressed point.
const SPKI_P256_PREFIX: [u8; 26] = [
    0x30, 0x59, 0x30, 0x13, 0x06, 0x07, 0x2a, 0x86, 0x48, 0xce, 0x3d, 0x02, 0x01, 0x06, 0x08, 0x2a,
    0x86, 0x48, 0xce, 0x3d, 0x03, 0x01, 0x07, 0x03, 0x42, 0x00,
];

pub fn spki(point: &[u8; 64]) -> Vec<u8> {
    let mut der = Vec::with_capacity(91);
    der.extend_from_slice(&SPKI_P256_PREFIX);
    der.push(0x04);
    der.extend_from_slice(point);
    der
}

/// The key as the server takes it: SPKI DER in standard base64.
pub fn spki_base64(point: &[u8; 64]) -> String {
    base64(&spki(point))
}

const BASE32: &[u8; 32] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";

/// The key code, `XXXX-XXXX-XXXX-XXXX`, from SHA-256 of the SPKI.
pub fn fingerprint(spki_digest: &[u8; 32]) -> String {
    let mut bits: u128 = 0;
    for byte in &spki_digest[..10] {
        bits = bits << 8 | u128::from(*byte);
    }
    let mut out = String::with_capacity(19);
    for index in 0..16 {
        if index > 0 && index % 4 == 0 {
            out.push('-');
        }
        let chunk = (bits >> (75 - 5 * index)) & 0x1f;
        out.push(BASE32[chunk as usize] as char);
    }
    out
}

/// What the device signs for a token (`DeviceTokens::message`).
pub fn token_message(tenant_id: &str, device_id: &str, nonce: &str) -> String {
    format!("local-pos/device-token/v1\n{tenant_id}\n{device_id}\n{nonce}")
}

/// Base64url without padding, as the server reads signatures.
pub fn base64url(bytes: &[u8]) -> String {
    base64(bytes)
        .trim_end_matches('=')
        .replace('+', "-")
        .replace('/', "_")
}

/// A version 7 UUID: the time in milliseconds, then random bits. The
/// server takes a device's ID only as `uuid:7`.
pub fn uuid_v7(millis: u64, random: [u8; 10]) -> String {
    let mut bytes = [0u8; 16];
    bytes[..6].copy_from_slice(&millis.to_be_bytes()[2..]);
    bytes[6..].copy_from_slice(&random);
    bytes[6] = bytes[6] & 0x0f | 0x70;
    bytes[8] = bytes[8] & 0x3f | 0x80;
    let hex = crate::store::encoding::hex(&bytes);
    format!(
        "{}-{}-{}-{}-{}",
        &hex[0..8],
        &hex[8..12],
        &hex[12..16],
        &hex[16..20],
        &hex[20..32]
    )
}
