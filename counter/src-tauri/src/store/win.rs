//! The Windows calls behind the local database's key (A3-1, ADR 0047 §7):
//! random bytes, SHA-256, the TPM through CNG's Platform Crypto Provider,
//! DPAPI, and RSA-OAEP to an escrow public key. The only module with
//! `unsafe` code in the store; each block says why it holds.
//!
//! Every call is the current Windows user's own: nothing runs elevated.
//! No key, wrapped key or blob is ever logged; errors carry only Windows'
//! own code and message.
#![allow(unsafe_code)]

use windows::core::{HSTRING, PCWSTR};
use windows::Win32::Foundation::{LocalFree, HLOCAL, NTSTATUS};
use windows::Win32::Security::Cryptography::{
    BCryptDestroyKey, BCryptEncrypt, BCryptGenRandom, BCryptGetProperty, BCryptHash,
    CryptDecodeObjectEx, CryptImportPublicKeyInfoEx2, CryptProtectData, CryptUnprotectData,
    NCryptCreatePersistedKey, NCryptDecrypt, NCryptEncrypt, NCryptFinalizeKey, NCryptFreeObject,
    NCryptOpenKey, NCryptOpenStorageProvider, NCryptSetProperty, BCRYPT_HANDLE, BCRYPT_KEY_HANDLE,
    BCRYPT_KEY_LENGTH, BCRYPT_OAEP_PADDING_INFO, BCRYPT_PAD_OAEP, BCRYPT_RSA_ALGORITHM,
    BCRYPT_SHA256_ALGORITHM, BCRYPT_SHA256_ALG_HANDLE, BCRYPT_USE_SYSTEM_PREFERRED_RNG,
    CERT_KEY_SPEC, CERT_PUBLIC_KEY_INFO, CRYPTPROTECT_UI_FORBIDDEN, CRYPT_DECODE_ALLOC_FLAG,
    CRYPT_IMPORT_PUBLIC_KEY_FLAGS, CRYPT_INTEGER_BLOB, MS_PLATFORM_CRYPTO_PROVIDER, NCRYPT_FLAGS,
    NCRYPT_HANDLE, NCRYPT_KEY_HANDLE, NCRYPT_LENGTH_PROPERTY, NCRYPT_PAD_OAEP_FLAG,
    NCRYPT_PROV_HANDLE, NCRYPT_SILENT_FLAG, X509_ASN_ENCODING, X509_PUBLIC_KEY_INFO,
};

/// What went wrong, in Windows' own words: never any key material.
fn describe(error: &windows::core::Error) -> String {
    format!("0x{:08X} {}", error.code().0 as u32, error.message().trim())
}

fn status(result: NTSTATUS) -> Result<(), String> {
    result.ok().map_err(|e| describe(&e))
}

/// Random bytes from Windows' system-preferred generator.
pub fn random(out: &mut [u8]) -> Result<(), String> {
    // SAFETY: `out` is a valid, writable buffer of its own length.
    status(unsafe { BCryptGenRandom(None, out, BCRYPT_USE_SYSTEM_PREFERRED_RNG) })
}

/// SHA-256, for the escrow key's fingerprint and the blob's hash.
pub fn sha256(data: &[u8]) -> Result<[u8; 32], String> {
    let mut out = [0u8; 32];
    // SAFETY: the SHA-256 pseudo-handle needs no opening; `out` is 32 bytes,
    // SHA-256's length.
    status(unsafe { BCryptHash(BCRYPT_SHA256_ALG_HANDLE, None, data, &mut out) })?;
    Ok(out)
}

// ---------------------------------------------------------------------------
// The TPM: a persisted RSA-2048 key in the Platform Crypto Provider.

struct Provider(NCRYPT_PROV_HANDLE);

impl Drop for Provider {
    fn drop(&mut self) {
        // SAFETY: the handle came from NCryptOpenStorageProvider and is freed once.
        let _ = unsafe { NCryptFreeObject(NCRYPT_HANDLE(self.0 .0)) };
    }
}

struct TpmKey(NCRYPT_KEY_HANDLE);

impl Drop for TpmKey {
    fn drop(&mut self) {
        if self.0 .0 != 0 {
            // SAFETY: the handle came from NCrypt*Key and is freed once.
            let _ = unsafe { NCryptFreeObject(NCRYPT_HANDLE(self.0 .0)) };
        }
    }
}

fn platform_provider() -> Result<Provider, String> {
    let mut provider = NCRYPT_PROV_HANDLE::default();
    // SAFETY: `provider` receives the handle; the name is a static wide string.
    unsafe { NCryptOpenStorageProvider(&mut provider, MS_PLATFORM_CRYPTO_PROVIDER, 0) }
        .map_err(|e| describe(&e))?;
    Ok(Provider(provider))
}

fn oaep_sha256(label: &mut [u8]) -> BCRYPT_OAEP_PADDING_INFO {
    BCRYPT_OAEP_PADDING_INFO {
        pszAlgId: BCRYPT_SHA256_ALGORITHM,
        pbLabel: if label.is_empty() {
            std::ptr::null_mut()
        } else {
            label.as_mut_ptr()
        },
        cbLabel: label.len() as u32,
    }
}

/// Makes a new, non-exportable TPM key under `name` (never replacing one
/// already there) and wraps `data` with it.
pub fn tpm_create_and_wrap(name: &str, data: &[u8]) -> Result<Vec<u8>, String> {
    let provider = platform_provider()?;
    let wide = HSTRING::from(name);
    let mut handle = NCRYPT_KEY_HANDLE::default();
    // SAFETY: `handle` receives the new key; the strings live for the call.
    // No NCRYPT_OVERWRITE_KEY_FLAG: an existing key of that name is an error.
    unsafe {
        NCryptCreatePersistedKey(
            provider.0,
            &mut handle,
            BCRYPT_RSA_ALGORITHM,
            PCWSTR(wide.as_ptr()),
            CERT_KEY_SPEC(0),
            NCRYPT_FLAGS(0),
        )
    }
    .map_err(|e| describe(&e))?;
    let key = TpmKey(handle);
    // SAFETY: a valid, not yet finalised key handle and a 4-byte length.
    unsafe {
        NCryptSetProperty(
            NCRYPT_HANDLE(key.0 .0),
            NCRYPT_LENGTH_PROPERTY,
            &2048u32.to_le_bytes(),
            NCRYPT_FLAGS(0),
        )
    }
    .map_err(|e| describe(&e))?;
    // SAFETY: a valid key handle; silent, so no UI is shown.
    unsafe { NCryptFinalizeKey(key.0, NCRYPT_SILENT_FLAG) }.map_err(|e| describe(&e))?;
    tpm_encrypt(&key, data)
}

fn tpm_open(name: &str) -> Result<(Provider, TpmKey), String> {
    let provider = platform_provider()?;
    let wide = HSTRING::from(name);
    let mut handle = NCRYPT_KEY_HANDLE::default();
    // SAFETY: `handle` receives the key; the name lives for the call.
    unsafe {
        NCryptOpenKey(
            provider.0,
            &mut handle,
            PCWSTR(wide.as_ptr()),
            CERT_KEY_SPEC(0),
            NCRYPT_SILENT_FLAG,
        )
    }
    .map_err(|e| describe(&e))?;
    Ok((provider, TpmKey(handle)))
}

fn tpm_encrypt(key: &TpmKey, data: &[u8]) -> Result<Vec<u8>, String> {
    let mut label: [u8; 0] = [];
    let padding = oaep_sha256(&mut label);
    let padding_ptr = std::ptr::from_ref(&padding).cast();
    let mut size = 0u32;
    // SAFETY: a size query (no output buffer); `padding` outlives the call.
    unsafe {
        NCryptEncrypt(
            key.0,
            Some(data),
            Some(padding_ptr),
            None,
            &mut size,
            NCRYPT_PAD_OAEP_FLAG,
        )
    }
    .map_err(|e| describe(&e))?;
    let mut out = vec![0u8; size as usize];
    // SAFETY: `out` holds `size` bytes, as the size query said.
    unsafe {
        NCryptEncrypt(
            key.0,
            Some(data),
            Some(padding_ptr),
            Some(&mut out),
            &mut size,
            NCRYPT_PAD_OAEP_FLAG,
        )
    }
    .map_err(|e| describe(&e))?;
    out.truncate(size as usize);
    Ok(out)
}

/// Unwraps with the TPM key `name`. The caller wipes the result.
pub fn tpm_unwrap(name: &str, wrapped: &[u8]) -> Result<Vec<u8>, String> {
    let (_provider, key) = tpm_open(name)?;
    let mut label: [u8; 0] = [];
    let padding = oaep_sha256(&mut label);
    let padding_ptr = std::ptr::from_ref(&padding).cast();
    let flags = NCRYPT_PAD_OAEP_FLAG | NCRYPT_SILENT_FLAG;
    let mut size = 0u32;
    // SAFETY: a size query (no output buffer); `padding` outlives the call.
    unsafe {
        NCryptDecrypt(
            key.0,
            Some(wrapped),
            Some(padding_ptr),
            None,
            &mut size,
            flags,
        )
    }
    .map_err(|e| describe(&e))?;
    let mut out = vec![0u8; size as usize];
    // SAFETY: `out` holds `size` bytes, as the size query said.
    unsafe {
        NCryptDecrypt(
            key.0,
            Some(wrapped),
            Some(padding_ptr),
            Some(&mut out),
            &mut size,
            flags,
        )
    }
    .map_err(|e| describe(&e))?;
    out.truncate(size as usize);
    Ok(out)
}

/// Deletes the TPM key `name`: tests only, for the keys they make.
#[cfg(test)]
pub fn tpm_delete(name: &str) -> Result<(), String> {
    use windows::Win32::Security::Cryptography::NCryptDeleteKey;
    let (_provider, key) = tpm_open(name)?;
    // SAFETY: a valid key handle. The Platform Crypto Provider refuses
    // NCRYPT_SILENT_FLAG here (seen in C0), so no flags. On success the call
    // frees the handle, so it is forgotten rather than freed again.
    unsafe { NCryptDeleteKey(key.0, 0) }.map_err(|e| describe(&e))?;
    std::mem::forget(key);
    Ok(())
}

// ---------------------------------------------------------------------------
// DPAPI, for the current Windows user, only when the key is first made
// without a TPM.

/// Ties a DPAPI blob to this use, so another app's call can't open it by
/// accident (it is not a secret).
const DPAPI_ENTROPY: &[u8] = b"com.adaptiveenterprisesolutions.localpos.counter.db-key.v1";

fn blob(data: &[u8]) -> CRYPT_INTEGER_BLOB {
    CRYPT_INTEGER_BLOB {
        cbData: data.len() as u32,
        pbData: data.as_ptr().cast_mut(),
    }
}

/// Copies a buffer Windows allocated, wipes it and frees it.
///
/// # Safety
/// `output` must come from a successful CryptProtectData or
/// CryptUnprotectData call, not yet freed.
unsafe fn take_local(output: &CRYPT_INTEGER_BLOB) -> Vec<u8> {
    // SAFETY: as the caller promises, pbData holds cbData bytes from Windows.
    let bytes = unsafe { std::slice::from_raw_parts_mut(output.pbData, output.cbData as usize) };
    let copy = bytes.to_vec();
    super::wipe(bytes);
    // SAFETY: the buffer was allocated with LocalAlloc by the call, freed once.
    let _ = unsafe { LocalFree(Some(HLOCAL(output.pbData.cast()))) };
    copy
}

pub fn dpapi_protect(data: &[u8]) -> Result<Vec<u8>, String> {
    let input = blob(data);
    let entropy = blob(DPAPI_ENTROPY);
    let mut output = CRYPT_INTEGER_BLOB::default();
    // SAFETY: the blobs point at live slices; Windows only reads them. No UI.
    unsafe {
        CryptProtectData(
            &input,
            windows::core::w!("Local POS Counter database key"),
            Some(&entropy),
            None,
            None,
            CRYPTPROTECT_UI_FORBIDDEN,
            &mut output,
        )
    }
    .map_err(|e| describe(&e))?;
    // SAFETY: `output` comes from the successful call above.
    Ok(unsafe { take_local(&output) })
}

/// Unwraps with DPAPI. The caller wipes the result.
pub fn dpapi_unprotect(data: &[u8]) -> Result<Vec<u8>, String> {
    let input = blob(data);
    let entropy = blob(DPAPI_ENTROPY);
    let mut output = CRYPT_INTEGER_BLOB::default();
    // SAFETY: the blobs point at live slices; Windows only reads them. No UI.
    unsafe {
        CryptUnprotectData(
            &input,
            None,
            Some(&entropy),
            None,
            None,
            CRYPTPROTECT_UI_FORBIDDEN,
            &mut output,
        )
    }
    .map_err(|e| describe(&e))?;
    // SAFETY: `output` comes from the successful call above.
    Ok(unsafe { take_local(&output) })
}

// ---------------------------------------------------------------------------
// RSA-OAEP with SHA-256 to an escrow public key (DER SubjectPublicKeyInfo).

/// An RSA public key imported into CNG.
pub struct RsaPublic(BCRYPT_KEY_HANDLE);

impl Drop for RsaPublic {
    fn drop(&mut self) {
        // SAFETY: the handle came from CryptImportPublicKeyInfoEx2, freed once.
        let _ = unsafe { BCryptDestroyKey(self.0) };
    }
}

impl RsaPublic {
    /// Imports a DER SubjectPublicKeyInfo, as in an escrow key's PEM.
    pub fn from_spki(der: &[u8]) -> Result<Self, String> {
        let mut info: *mut CERT_PUBLIC_KEY_INFO = std::ptr::null_mut();
        let mut size = 0u32;
        // SAFETY: Windows allocates the decoded structure (ALLOC flag) and
        // writes its address to `info`; `der` is only read.
        unsafe {
            CryptDecodeObjectEx(
                X509_ASN_ENCODING,
                X509_PUBLIC_KEY_INFO,
                der,
                CRYPT_DECODE_ALLOC_FLAG,
                None,
                Some(std::ptr::from_mut(&mut info).cast()),
                &mut size,
            )
        }
        .map_err(|e| describe(&e))?;
        let mut handle = BCRYPT_KEY_HANDLE::default();
        // SAFETY: `info` is the structure decoded above, alive until freed below.
        let imported = unsafe {
            CryptImportPublicKeyInfoEx2(
                X509_ASN_ENCODING,
                info,
                CRYPT_IMPORT_PUBLIC_KEY_FLAGS(0),
                None,
                &mut handle,
            )
        };
        // SAFETY: allocated by CryptDecodeObjectEx with LocalAlloc, freed once.
        let _ = unsafe { LocalFree(Some(HLOCAL(info.cast()))) };
        imported.map_err(|e| describe(&e))?;
        Ok(Self(handle))
    }

    /// The key's length in bits.
    pub fn bits(&self) -> Result<u32, String> {
        let mut out = [0u8; 4];
        let mut size = 0u32;
        // SAFETY: a valid key handle; `out` is the 4 bytes KeyLength takes.
        status(unsafe {
            BCryptGetProperty(
                BCRYPT_HANDLE(self.0 .0),
                BCRYPT_KEY_LENGTH,
                Some(&mut out),
                &mut size,
                0,
            )
        })?;
        Ok(u32::from_le_bytes(out))
    }

    /// RSA-OAEP, SHA-256 for both the hash and MGF1, with `label`.
    pub fn encrypt_oaep(&self, data: &[u8], label: &[u8]) -> Result<Vec<u8>, String> {
        let mut label = label.to_vec();
        let padding = oaep_sha256(&mut label);
        let padding_ptr = std::ptr::from_ref(&padding).cast();
        let mut size = 0u32;
        // SAFETY: a size query (no output buffer); `padding` and `label` live
        // for the call.
        status(unsafe {
            BCryptEncrypt(
                self.0,
                Some(data),
                Some(padding_ptr),
                None,
                None,
                &mut size,
                BCRYPT_PAD_OAEP,
            )
        })?;
        let mut out = vec![0u8; size as usize];
        // SAFETY: `out` holds `size` bytes, as the size query said.
        status(unsafe {
            BCryptEncrypt(
                self.0,
                Some(data),
                Some(padding_ptr),
                None,
                Some(&mut out),
                &mut size,
                BCRYPT_PAD_OAEP,
            )
        })?;
        out.truncate(size as usize);
        Ok(out)
    }
}

/// A throwaway RSA key pair, for tests only: it stands in for the escrow
/// private key, which never comes near the app.
#[cfg(test)]
pub struct TestRsaPair(BCRYPT_KEY_HANDLE);

#[cfg(test)]
impl Drop for TestRsaPair {
    fn drop(&mut self) {
        // SAFETY: the handle came from BCryptGenerateKeyPair, freed once.
        let _ = unsafe { BCryptDestroyKey(self.0) };
    }
}

#[cfg(test)]
impl TestRsaPair {
    pub fn generate(bits: u32) -> Self {
        use windows::Win32::Security::Cryptography::{
            BCryptFinalizeKeyPair, BCryptGenerateKeyPair, BCRYPT_RSA_ALG_HANDLE,
        };
        let mut handle = BCRYPT_KEY_HANDLE::default();
        // SAFETY: the RSA pseudo-handle needs no opening; `handle` receives the key.
        status(unsafe { BCryptGenerateKeyPair(BCRYPT_RSA_ALG_HANDLE, &mut handle, bits, 0) })
            .expect("BCryptGenerateKeyPair");
        let pair = Self(handle);
        // SAFETY: a key handle not yet finalised.
        status(unsafe { BCryptFinalizeKeyPair(pair.0, 0) }).expect("BCryptFinalizeKeyPair");
        pair
    }

    /// The public half as DER SubjectPublicKeyInfo, as a PEM file holds it.
    pub fn spki_der(&self) -> Vec<u8> {
        use windows::Win32::Security::Cryptography::{
            szOID_RSA_RSA, CryptEncodeObjectEx, CryptExportPublicKeyInfoFromBCryptKeyHandle,
            CRYPT_ENCODE_OBJECT_FLAGS,
        };
        let mut size = 0u32;
        // SAFETY: a size query (no output buffer) on a valid key handle.
        unsafe {
            CryptExportPublicKeyInfoFromBCryptKeyHandle(
                self.0,
                X509_ASN_ENCODING,
                szOID_RSA_RSA,
                0,
                None,
                None,
                &mut size,
            )
        }
        .ok()
        .expect("export size");
        // CERT_PUBLIC_KEY_INFO holds pointers into the same buffer: align it.
        let words = (size as usize).div_ceil(std::mem::size_of::<usize>());
        let mut aligned = vec![0usize; words];
        let info = aligned.as_mut_ptr().cast::<CERT_PUBLIC_KEY_INFO>();
        // SAFETY: `aligned` is at least `size` bytes and suitably aligned.
        unsafe {
            CryptExportPublicKeyInfoFromBCryptKeyHandle(
                self.0,
                X509_ASN_ENCODING,
                szOID_RSA_RSA,
                0,
                None,
                Some(info),
                &mut size,
            )
        }
        .ok()
        .expect("export");
        let mut der_size = 0u32;
        // SAFETY: a size query; `info` is the structure exported above.
        unsafe {
            CryptEncodeObjectEx(
                X509_ASN_ENCODING,
                X509_PUBLIC_KEY_INFO,
                info.cast(),
                CRYPT_ENCODE_OBJECT_FLAGS(0),
                None,
                None,
                &mut der_size,
            )
        }
        .expect("encode size");
        let mut der = vec![0u8; der_size as usize];
        // SAFETY: `der` holds `der_size` bytes, as the size query said.
        unsafe {
            CryptEncodeObjectEx(
                X509_ASN_ENCODING,
                X509_PUBLIC_KEY_INFO,
                info.cast(),
                CRYPT_ENCODE_OBJECT_FLAGS(0),
                None,
                Some(der.as_mut_ptr().cast()),
                &mut der_size,
            )
        }
        .expect("encode");
        der.truncate(der_size as usize);
        der
    }

    /// RSA-OAEP decryption with SHA-256 and `label`, as the restore runbook's
    /// `openssl pkeyutl -decrypt` does.
    pub fn decrypt_oaep(&self, data: &[u8], label: &[u8]) -> Result<Vec<u8>, String> {
        use windows::Win32::Security::Cryptography::BCryptDecrypt;
        let mut label = label.to_vec();
        let padding = oaep_sha256(&mut label);
        let padding_ptr = std::ptr::from_ref(&padding).cast();
        let mut size = 0u32;
        // SAFETY: a size query; `padding` and `label` live for the call.
        status(unsafe {
            BCryptDecrypt(
                self.0,
                Some(data),
                Some(padding_ptr),
                None,
                None,
                &mut size,
                BCRYPT_PAD_OAEP,
            )
        })?;
        let mut out = vec![0u8; size as usize];
        // SAFETY: `out` holds `size` bytes, as the size query said.
        status(unsafe {
            BCryptDecrypt(
                self.0,
                Some(data),
                Some(padding_ptr),
                None,
                Some(&mut out),
                &mut size,
                BCRYPT_PAD_OAEP,
            )
        })?;
        out.truncate(size as usize);
        Ok(out)
    }
}
