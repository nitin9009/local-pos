//! Protecting the local database's key (C0 spike), unelevated.
//!
//! First choice: the TPM through CNG's Microsoft Platform Crypto Provider.
//! An RSA-2048 key is made in the TPM (non-exportable, per user), and the
//! random 32-byte database key is wrapped with it (RSA-OAEP, SHA-256). Only
//! this user on this PC's TPM can unwrap it.
//!
//! Fallback: DPAPI (CryptProtectData, current user). The wrapped key can be
//! opened by this Windows user on this PC; DPAPI's master key is protected
//! by the user's password, not by hardware.

use std::time::Instant;

use serde::{Deserialize, Serialize};
use windows::core::{w, HSTRING, PCWSTR};
use windows::Win32::Foundation::{LocalFree, HLOCAL};
use windows::Win32::Security::OBJECT_SECURITY_INFORMATION;
use windows::Win32::Security::Cryptography::{
    BCryptGenRandom, CryptProtectData, CryptUnprotectData, NCryptCreatePersistedKey, NCryptDecrypt,
    NCryptDeleteKey, NCryptEncrypt, NCryptFinalizeKey, NCryptFreeObject, NCryptGetProperty,
    NCryptOpenKey, NCryptOpenStorageProvider, NCryptSetProperty, BCRYPT_OAEP_PADDING_INFO,
    BCRYPT_RSA_ALGORITHM, BCRYPT_SHA256_ALGORITHM, BCRYPT_USE_SYSTEM_PREFERRED_RNG,
    CERT_KEY_SPEC, CRYPTPROTECT_UI_FORBIDDEN, CRYPT_INTEGER_BLOB, MS_PLATFORM_CRYPTO_PROVIDER,
    NCRYPT_FLAGS, NCRYPT_HANDLE, NCRYPT_KEY_HANDLE, NCRYPT_LENGTH_PROPERTY,
    NCRYPT_OVERWRITE_KEY_FLAG, NCRYPT_PAD_OAEP_FLAG, NCRYPT_PROV_HANDLE, NCRYPT_SILENT_FLAG,

};

pub const KEY_NAME: &str = "LocalPOS-C0-spike-db-key";

pub fn random_key() -> [u8; 32] {
    let mut key = [0u8; 32];
    unsafe {
        BCryptGenRandom(None, &mut key, BCRYPT_USE_SYSTEM_PREFERRED_RNG)
            .ok()
            .expect("BCryptGenRandom");
    }
    key
}

/// How a wrapped key is stored beside the database.
#[derive(Debug, Serialize, Deserialize)]
pub struct Wrapped {
    /// "tpm-pcp" or "dpapi"
    pub method: String,
    pub key_name: Option<String>,
    pub blob_hex: String,
}

#[derive(Debug, Serialize)]
pub struct Step {
    pub step: String,
    pub ok: bool,
    pub millis: f64,
    pub detail: String,
}

fn hresult(e: &windows::core::Error) -> String {
    format!("0x{:08X} {}", e.code().0 as u32, e.message().trim())
}

struct Provider(NCRYPT_PROV_HANDLE);
impl Drop for Provider {
    fn drop(&mut self) {
        unsafe {
            let _ = NCryptFreeObject(NCRYPT_HANDLE(self.0 .0));
        }
    }
}

struct Key(NCRYPT_KEY_HANDLE);
impl Drop for Key {
    fn drop(&mut self) {
        if self.0 .0 != 0 {
            unsafe {
                let _ = NCryptFreeObject(NCRYPT_HANDLE(self.0 .0));
            }
        }
    }
}

fn timed<T>(steps: &mut Vec<Step>, name: &str, f: impl FnOnce() -> Result<(T, String), String>) -> Option<T> {
    let started = Instant::now();
    let result = f();
    let millis = started.elapsed().as_secs_f64() * 1000.0;
    match result {
        Ok((value, detail)) => {
            steps.push(Step { step: name.into(), ok: true, millis, detail });
            Some(value)
        }
        Err(detail) => {
            steps.push(Step { step: name.into(), ok: false, millis, detail });
            None
        }
    }
}

fn open_pcp() -> Result<Provider, String> {
    let mut provider = NCRYPT_PROV_HANDLE::default();
    unsafe { NCryptOpenStorageProvider(&mut provider, MS_PLATFORM_CRYPTO_PROVIDER, 0) }
        .map_err(|e| hresult(&e))?;
    Ok(Provider(provider))
}

/// The provider's "PCP_PLATFORM_TYPE": the TPM's version, read unelevated.
fn platform_type(provider: &Provider) -> Result<String, String> {
    let property = w!("PCP_PLATFORM_TYPE");
    let mut needed = 0u32;
    unsafe {
        NCryptGetProperty(NCRYPT_HANDLE(provider.0 .0), property, None, &mut needed, OBJECT_SECURITY_INFORMATION(0))
            .map_err(|e| hresult(&e))?;
        let mut buffer = vec![0u8; needed as usize];
        NCryptGetProperty(
            NCRYPT_HANDLE(provider.0 .0),
            property,
            Some(&mut buffer),
            &mut needed,
            OBJECT_SECURITY_INFORMATION(0),
        )
        .map_err(|e| hresult(&e))?;
        let wide: Vec<u16> = buffer.chunks_exact(2).map(|c| u16::from_le_bytes([c[0], c[1]])).collect();
        Ok(String::from_utf16_lossy(&wide).trim_end_matches('\0').to_string())
    }
}

fn oaep() -> BCRYPT_OAEP_PADDING_INFO {
    BCRYPT_OAEP_PADDING_INFO { pszAlgId: BCRYPT_SHA256_ALGORITHM, pbLabel: std::ptr::null_mut(), cbLabel: 0 }
}

fn create_key(provider: &Provider, name: &str) -> Result<Key, String> {
    let mut key = NCRYPT_KEY_HANDLE::default();
    let name = HSTRING::from(name);
    unsafe {
        NCryptCreatePersistedKey(
            provider.0,
            &mut key,
            BCRYPT_RSA_ALGORITHM,
            PCWSTR(name.as_ptr()),
            CERT_KEY_SPEC(0),
            NCRYPT_OVERWRITE_KEY_FLAG,
        )
        .map_err(|e| hresult(&e))?;
        let key = Key(key);
        NCryptSetProperty(NCRYPT_HANDLE(key.0 .0), NCRYPT_LENGTH_PROPERTY, &2048u32.to_le_bytes(), NCRYPT_FLAGS(0))
            .map_err(|e| hresult(&e))?;
        NCryptFinalizeKey(key.0, NCRYPT_SILENT_FLAG).map_err(|e| hresult(&e))?;
        Ok(key)
    }
}

fn open_key(provider: &Provider, name: &str) -> Result<Key, String> {
    let mut key = NCRYPT_KEY_HANDLE::default();
    let name = HSTRING::from(name);
    unsafe {
        NCryptOpenKey(provider.0, &mut key, PCWSTR(name.as_ptr()), CERT_KEY_SPEC(0), NCRYPT_SILENT_FLAG)
            .map_err(|e| hresult(&e))?;
    }
    Ok(Key(key))
}

fn encrypt(key: &Key, data: &[u8]) -> Result<Vec<u8>, String> {
    let padding = oaep();
    let mut size = 0u32;
    unsafe {
        NCryptEncrypt(key.0, Some(data), Some(std::ptr::from_ref(&padding).cast()), None, &mut size, NCRYPT_PAD_OAEP_FLAG)
            .map_err(|e| hresult(&e))?;
        let mut out = vec![0u8; size as usize];
        NCryptEncrypt(
            key.0,
            Some(data),
            Some(std::ptr::from_ref(&padding).cast()),
            Some(&mut out),
            &mut size,
            NCRYPT_PAD_OAEP_FLAG,
        )
        .map_err(|e| hresult(&e))?;
        out.truncate(size as usize);
        Ok(out)
    }
}

fn decrypt(key: &Key, data: &[u8]) -> Result<Vec<u8>, String> {
    let padding = oaep();
    let mut size = 0u32;
    unsafe {
        NCryptDecrypt(
            key.0,
            Some(data),
            Some(std::ptr::from_ref(&padding).cast()),
            None,
            &mut size,
            NCRYPT_PAD_OAEP_FLAG | NCRYPT_SILENT_FLAG,
        )
        .map_err(|e| hresult(&e))?;
        let mut out = vec![0u8; size as usize];
        NCryptDecrypt(
            key.0,
            Some(data),
            Some(std::ptr::from_ref(&padding).cast()),
            Some(&mut out),
            &mut size,
            NCRYPT_PAD_OAEP_FLAG | NCRYPT_SILENT_FLAG,
        )
        .map_err(|e| hresult(&e))?;
        out.truncate(size as usize);
        Ok(out)
    }
}

fn delete_key(key: Key) -> Result<(), String> {
    // The Platform Crypto Provider refuses NCRYPT_SILENT_FLAG here
    // (0x80090009, seen in C0), so no flags. On success NCryptDeleteKey
    // frees the handle; on failure `key` is dropped and frees it.
    unsafe { NCryptDeleteKey(key.0, 0) }.map_err(|e| hresult(&e))?;
    std::mem::forget(key);
    Ok(())
}

/// Deletes a TPM key by name (the spike's cleanup).
pub fn delete_named(name: &str) -> Result<(), String> {
    let provider = open_pcp()?;
    delete_key(open_key(&provider, name)?)
}

pub fn dpapi_protect(data: &[u8]) -> Result<Vec<u8>, String> {
    unsafe {
        let input = CRYPT_INTEGER_BLOB { cbData: data.len() as u32, pbData: data.as_ptr().cast_mut() };
        let mut output = CRYPT_INTEGER_BLOB::default();
        CryptProtectData(&input, w!("LocalPOS C0 spike"), None, None, None, CRYPTPROTECT_UI_FORBIDDEN, &mut output)
            .map_err(|e| hresult(&e))?;
        let out = std::slice::from_raw_parts(output.pbData, output.cbData as usize).to_vec();
        let _ = LocalFree(Some(HLOCAL(output.pbData.cast())));
        Ok(out)
    }
}

pub fn dpapi_unprotect(data: &[u8]) -> Result<Vec<u8>, String> {
    unsafe {
        let input = CRYPT_INTEGER_BLOB { cbData: data.len() as u32, pbData: data.as_ptr().cast_mut() };
        let mut output = CRYPT_INTEGER_BLOB::default();
        CryptUnprotectData(&input, None, None, None, None, CRYPTPROTECT_UI_FORBIDDEN, &mut output)
            .map_err(|e| hresult(&e))?;
        let out = std::slice::from_raw_parts(output.pbData, output.cbData as usize).to_vec();
        let _ = LocalFree(Some(HLOCAL(output.pbData.cast())));
        Ok(out)
    }
}

pub fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

pub fn unhex(text: &str) -> Option<Vec<u8>> {
    (0..text.len())
        .step_by(2)
        .map(|i| text.get(i..i + 2).and_then(|h| u8::from_str_radix(h, 16).ok()))
        .collect()
}

/// The whole test: TPM first, step by step, then DPAPI. A test key is made
/// under its own name and deleted at the end; `simulate_no_tpm` skips the
/// TPM as if the provider were missing, to exercise the fallback.
pub fn probe(simulate_no_tpm: bool) -> (Vec<Step>, Vec<Step>) {
    let secret = random_key();
    let name = format!("{KEY_NAME}-probe");
    let mut tpm = Vec::new();

    if simulate_no_tpm {
        tpm.push(Step {
            step: "open Platform Crypto Provider".into(),
            ok: false,
            millis: 0.0,
            detail: "skipped: simulating no TPM".into(),
        });
    } else if let Some(provider) = timed(&mut tpm, "open Platform Crypto Provider", || open_pcp().map(|p| (p, String::new()))) {
        timed(&mut tpm, "read PCP_PLATFORM_TYPE", || platform_type(&provider).map(|t| ((), t)));
        if let Some(key) = timed(&mut tpm, "create persisted RSA-2048 key in the TPM", || {
            create_key(&provider, &name).map(|k| (k, format!("name {name}")))
        }) {
            let wrapped = timed(&mut tpm, "wrap 32-byte key (RSA-OAEP SHA-256)", || {
                encrypt(&key, &secret).map(|w| {
                    let len = w.len();
                    (w, format!("{len} bytes"))
                })
            });
            drop(key);
            // As after a restart: open the key by name, then unwrap.
            if let Some(wrapped) = wrapped {
                if let Some(key) = timed(&mut tpm, "reopen key by name", || open_key(&provider, &name).map(|k| (k, String::new()))) {
                    timed(&mut tpm, "unwrap and compare", || {
                        decrypt(&key, &wrapped).and_then(|plain| {
                            if plain == secret {
                                Ok(((), "matches".into()))
                            } else {
                                Err("different bytes".into())
                            }
                        })
                    });
                    timed(&mut tpm, "delete test key", || delete_key(key).map(|()| ((), String::new())));
                }
            }
        }
    }

    let mut dpapi = Vec::new();
    if let Some(blob) = timed(&mut dpapi, "CryptProtectData (current user)", || {
        dpapi_protect(&secret).map(|b| {
            let len = b.len();
            (b, format!("{len} bytes"))
        })
    }) {
        timed(&mut dpapi, "CryptUnprotectData and compare", || {
            dpapi_unprotect(&blob).and_then(|plain| {
                if plain == secret {
                    Ok(((), "matches".into()))
                } else {
                    Err("different bytes".into())
                }
            })
        });
    }

    (tpm, dpapi)
}

/// The app's key: unwrap the stored one, or make one and wrap it, TPM first.
pub fn database_key(stored: Option<Wrapped>) -> Result<([u8; 32], Wrapped, bool), String> {
    if let Some(wrapped) = stored {
        let blob = unhex(&wrapped.blob_hex).ok_or("bad stored key")?;
        let plain = match wrapped.method.as_str() {
            "tpm-pcp" => {
                let provider = open_pcp()?;
                let key = open_key(&provider, wrapped.key_name.as_deref().unwrap_or(KEY_NAME))?;
                decrypt(&key, &blob)?
            }
            _ => dpapi_unprotect(&blob)?,
        };
        let key: [u8; 32] = plain.try_into().map_err(|_| "stored key is not 32 bytes")?;
        return Ok((key, wrapped, false));
    }

    let key = random_key();
    let tpm = open_pcp().and_then(|provider| {
        let handle = create_key(&provider, KEY_NAME)?;
        encrypt(&handle, &key)
    });
    let wrapped = match tpm {
        Ok(blob) => Wrapped { method: "tpm-pcp".into(), key_name: Some(KEY_NAME.into()), blob_hex: hex(&blob) },
        Err(_) => Wrapped { method: "dpapi".into(), key_name: None, blob_hex: hex(&dpapi_protect(&key)?) },
    };
    Ok((key, wrapped, true))
}

/// Deletes the app's own TPM key (the spike's cleanup).
pub fn delete_app_key() -> Result<(), String> {
    delete_named(KEY_NAME)
}
