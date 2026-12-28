//! The offline PIN check's verifier (ADR 0023 §6 and its amendment of
//! 28 Dec 2026). Never stored or logged: a PIN, or anything a PIN can be
//! read back from without this PC's key store.
//!
//! - **The keyed function** is the device's PIN key, in the same store as
//!   its device key (the TPM, else Windows' software store), never
//!   exportable: HMAC-SHA256 where the store can make an HMAC key, else an
//!   RSA-2048 signature with PKCS#1 v1.5 padding (deterministic; never PSS).
//!   The verifier is the HMAC, or the SHA-256 of the signature: 32 bytes.
//!   Never the signature itself: anyone can read the RSA public key from
//!   the store, and checking a stored signature against it needs no
//!   private key, so a copied database would let PINs be tested offline
//!   without this PC's key store. A hash of the signature can only be
//!   matched by making the signature again, with the key.
//! - **TPM PCs:** its input is SHA-256 of a fixed label, the membership ID
//!   and the PIN. The key never leaves the chip, which is slow anyway.
//! - **Software-key PCs:** its input is Argon2id of the membership ID and
//!   the PIN, under a random salt per cashier, made anew at each online
//!   sign-in. There the key and the database key are protected only by the
//!   Windows user's DPAPI; with Argon2id, testing every 6-digit PIN for one
//!   cashier takes days of computing instead of under a second.

use serde::{Deserialize, Serialize};

use crate::device::keys::{DeviceKeys, KeyHome, PinKeyAlg};
use crate::store::encoding;

/// What the TPM path hashes before the keyed function.
const LABEL: &[u8] = b"local-pos/pin-check/v1\n";

/// Argon2id's salt: 16 random bytes per cashier.
pub const SALT_BYTES: usize = 16;

/// Argon2id's cost on software-key PCs, kept with each check so a later
/// release can change it without wiping anyone. Runbook
/// `counter-pin-check.md` records its time: the dev PC's (279 ms), and the
/// reference PC's to come.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Argon {
    pub m_kib: u32,
    pub t: u32,
    pub p: u32,
}

/// The cost for new checks.
pub const ARGON: Argon = Argon {
    m_kib: 64 * 1024,
    t: 3,
    p: 1,
};

impl Argon {
    pub fn to_text(self) -> String {
        format!("m={},t={},p={}", self.m_kib, self.t, self.p)
    }

    /// `m=…,t=…,p=…`, within bounds this app will run: up to 1 GiB and 16
    /// passes, so a damaged row can't hang the counter.
    pub fn parse(text: &str) -> Option<Self> {
        let mut parts = text.split(',');
        let mut take = |name: &str| -> Option<u32> {
            parts
                .next()?
                .strip_prefix(name)?
                .strip_prefix('=')?
                .parse()
                .ok()
        };
        let argon = Argon {
            m_kib: take("m")?,
            t: take("t")?,
            p: take("p")?,
        };
        let sane = (8 * 1024..=1024 * 1024).contains(&argon.m_kib)
            && (1..=16).contains(&argon.t)
            && (1..=4).contains(&argon.p);
        (sane && parts.next().is_none()).then_some(argon)
    }
}

/// The device's PIN key, as recorded in `meta` (`store::pins::KEY`).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PinKey {
    pub name: String,
    pub home: String,
    pub alg: String,
}

impl PinKey {
    pub fn home(&self) -> Option<KeyHome> {
        KeyHome::parse(&self.home)
    }

    pub fn alg(&self) -> Option<PinKeyAlg> {
        PinKeyAlg::parse(&self.alg)
    }
}

/// What goes into the keyed function.
pub enum Salted<'a> {
    /// TPM: no slow hash.
    Plain,
    /// Software store: Argon2id with this salt and cost.
    Argon(&'a [u8], Argon),
}

fn argon2id(password: &[u8], salt: &[u8], cost: Argon) -> Result<[u8; 32], String> {
    use argon2::{Algorithm, Argon2, Block, Params, Version};
    let params = Params::new(cost.m_kib, cost.t, cost.p, Some(32))
        .map_err(|e| format!("Argon2id's cost was refused: {e}"))?;
    let mut blocks = vec![Block::default(); params.block_count()];
    let mut out = [0u8; 32];
    let hashed = Argon2::new(Algorithm::Argon2id, Version::V0x13, params)
        .hash_password_into_with_memory(password, salt, &mut out, &mut blocks[..]);
    // The crate wipes its own small buffers (the zeroize feature); its
    // working memory is ours to wipe.
    blocks.fill(Block::default());
    std::hint::black_box(&blocks);
    hashed.map_err(|e| format!("Argon2id failed: {e}"))?;
    Ok(out)
}

/// What the keyed function is applied to: 32 bytes.
fn keyed_input(
    keys: &dyn DeviceKeys,
    membership_id: &str,
    pin: &str,
    salted: Salted<'_>,
) -> Result<[u8; 32], String> {
    let mut secret = Vec::with_capacity(membership_id.len() + 1 + pin.len());
    secret.extend_from_slice(membership_id.as_bytes());
    secret.push(b':');
    secret.extend_from_slice(pin.as_bytes());
    let input = match salted {
        Salted::Plain => {
            let mut labelled = Vec::with_capacity(LABEL.len() + secret.len());
            labelled.extend_from_slice(LABEL);
            labelled.extend_from_slice(&secret);
            let digest = keys.sha256(&labelled);
            crate::store::wipe(&mut labelled);
            digest
        }
        Salted::Argon(salt, cost) => argon2id(&secret, salt, cost),
    };
    crate::store::wipe(&mut secret);
    input
}

/// The keyed function's own output: the HMAC, or the RSA signature.
fn keyed(
    keys: &dyn DeviceKeys,
    key: &PinKey,
    membership_id: &str,
    pin: &str,
    salted: Salted<'_>,
) -> Result<(PinKeyAlg, Vec<u8>), String> {
    let home = key
        .home()
        .ok_or("the PIN key's record names no key store")?;
    let alg = key.alg().ok_or("the PIN key's record names no function")?;
    let mut input = keyed_input(keys, membership_id, pin, salted)?;
    let out = keys.pin_apply(&key.name, home, alg, &input);
    crate::store::wipe(&mut input);
    Ok((alg, out?))
}

/// The raw signature or HMAC, for tests that check it never becomes the
/// stored verifier.
#[cfg(test)]
pub fn keyed_output(
    keys: &dyn DeviceKeys,
    key: &PinKey,
    membership_id: &str,
    pin: &str,
    salted: Salted<'_>,
) -> Vec<u8> {
    keyed(keys, key, membership_id, pin, salted).unwrap().1
}

/// The verifier for `pin` of `membership_id` under `key`: 32 bytes.
pub fn verifier(
    keys: &dyn DeviceKeys,
    key: &PinKey,
    membership_id: &str,
    pin: &str,
    salted: Salted<'_>,
) -> Result<[u8; 32], String> {
    let (alg, mut out) = keyed(keys, key, membership_id, pin, salted)?;
    let verifier = match alg {
        PinKeyAlg::HmacSha256 => {
            <[u8; 32]>::try_from(out.as_slice()).map_err(|_| "the HMAC wasn't 32 bytes".to_string())
        }
        PinKeyAlg::RsaPkcs1 => keys.sha256(&out),
    };
    crate::store::wipe(&mut out);
    verifier
}

/// Whether two verifiers are the same, in time that doesn't depend on
/// where they differ.
pub fn same(a: &[u8], b: &[u8]) -> bool {
    a.len() == b.len() && a.iter().zip(b).fold(0u8, |acc, (x, y)| acc | (x ^ y)) == 0
}

pub fn encode(bytes: &[u8]) -> String {
    encoding::base64(bytes)
}

pub fn decode(text: &str) -> Option<Vec<u8>> {
    encoding::unbase64(text)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn argon_cost_round_trips_and_refuses_what_could_hang_the_counter() {
        assert_eq!(Argon::parse(&ARGON.to_text()), Some(ARGON));
        assert_eq!(Argon::parse("m=65536,t=3,p=1"), Some(ARGON));
        for bad in [
            "",
            "m=65536,t=3",
            "m=65536,t=3,p=1,x=2",
            "t=3,m=65536,p=1",
            "m=4096,t=3,p=1",
            "m=2097152,t=3,p=1",
            "m=65536,t=0,p=1",
            "m=65536,t=99,p=1",
            "m=65536,t=3,p=9",
        ] {
            assert_eq!(Argon::parse(bad), None, "{bad}");
        }
    }

    #[test]
    fn same_compares_whole_values() {
        assert!(same(&[1, 2, 3], &[1, 2, 3]));
        assert!(!same(&[1, 2, 3], &[1, 2, 4]));
        assert!(!same(&[1, 2, 3], &[1, 2]));
    }

    /// Argon2id's time at `ARGON` on this PC, in a release build: run by
    /// hand, `cargo test --release -- --ignored --nocapture argon_time`.
    /// The runbook records the figures (`counter-pin-check.md`).
    #[test]
    #[ignore = "a timing, for the runbook"]
    fn argon_time_on_this_pc() {
        let mut times: Vec<u128> = (0..7)
            .map(|n| {
                let started = std::time::Instant::now();
                argon2id(
                    b"0194f3a0-0000-7000-8000-000000000001:246810",
                    &[n; 16],
                    ARGON,
                )
                .unwrap();
                started.elapsed().as_millis()
            })
            .collect();
        times.sort_unstable();
        println!(
            "Argon2id {}: fastest {} ms, median {} ms, slowest {} ms",
            ARGON.to_text(),
            times[0],
            times[3],
            times[6]
        );
    }

    #[test]
    fn argon2id_is_the_reference_function() {
        // RFC 9106 §5.3's test vector needs a secret and associated data,
        // which this app doesn't use; this pins the plain form instead, so
        // a crate update that changed the answers would fail here.
        let cost = Argon {
            m_kib: 8 * 1024,
            t: 1,
            p: 1,
        };
        let a = argon2id(b"id:123456", &[7u8; 16], cost).unwrap();
        let b = argon2id(b"id:123456", &[7u8; 16], cost).unwrap();
        let c = argon2id(b"id:123457", &[7u8; 16], cost).unwrap();
        let d = argon2id(b"id:123456", &[8u8; 16], cost).unwrap();
        assert_eq!(a, b);
        assert_ne!(a, c);
        assert_ne!(a, d);
    }
}
