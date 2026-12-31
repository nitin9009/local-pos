//! The counter's local database (A3-1, ADR 0047 §3, §7).
//!
//! `counter.db` in the app's data folder is SQLCipher 4.21 (AES-256, page
//! HMACs), opened with a raw 32-byte key, so no passphrase step runs. The
//! key is made from Windows' random generator and kept wrapped in
//! `db-key.json` (`keyfile`):
//!
//! - by a non-exportable RSA key in this PC's TPM, made for this user;
//! - by DPAPI for this Windows user, only if no TPM key could be made when
//!   the key was first made.
//!
//! Unwrapping always uses the method recorded. If it fails, or the key is
//! refused, the database and its key file are moved aside together, never
//! deleted (`aside`), the screens say so plainly, and nothing else opens.
//!
//! The connection runs in WAL mode with full syncs, keeps temporary tables
//! in memory (`temp_store = MEMORY`, so nothing unencrypted reaches a temp
//! file), and is migrated by hand (`migrations`). The escrow blob is made
//! here and kept for A2 to send (`escrow`).
//!
//! A3-2 keeps the pulled data here: the tables a counter pulls
//! (`synced`), applied a page at a time (`pull`); items found by barcode,
//! SKU or name (`search`); the settings read by type (`settings`).
//!
//! No key, wrapped key or blob ever reaches a log line.

pub mod aside;
pub mod bill;
pub mod bills;
pub mod credit;
pub mod customers;
pub mod encoding;
pub mod escrow;
pub mod exchanges;
pub mod held;
pub mod keyfile;
pub mod migrations;
pub mod outbox;
pub mod pins;
pub mod prints;
pub mod pull;
pub mod returns;
pub mod search;
pub mod series;
pub mod settings;
pub mod shifts;
pub mod shop;
pub mod synced;
#[cfg(windows)]
pub mod win;

use std::fs;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use rusqlite::{Connection, ErrorCode, OpenFlags, OptionalExtension};
use serde::Serialize;
use serde_json::{Map, Value};

use crate::log::Level;
use aside::MovedAside;
use encoding::{hex, unhex};
use escrow::EscrowBlob;
use keyfile::{KeyFile, Method};

pub const DB_FILE: &str = "counter.db";
pub const KEY_FILE: &str = "db-key.json";

/// The TPM key's name, before `:<the database key's ID>`. The ID keeps an
/// earlier key from ever being replaced: a set moved aside keeps its own.
pub const TPM_KEY_PREFIX: &str = "com.adaptiveenterprisesolutions.localpos.counter.db-key.v1";

#[cfg(all(windows, test))]
thread_local! {
    /// A test escrow key (PEM) for `Store::blob_for` on this thread.
    pub static TEST_ESCROW_PEM: std::cell::RefCell<Option<String>> = const { std::cell::RefCell::new(None) };
}

/// A TPM that fails once is asked once more, after this pause.
const TPM_RETRY: Duration = Duration::from_millis(200);

/// Overwrites bytes that held key material, in a way the compiler keeps.
pub(crate) fn wipe(bytes: &mut [u8]) {
    bytes.fill(0);
    std::hint::black_box(&*bytes);
}

/// The raw database key, wiped when dropped and never printed.
pub struct DbKey([u8; 32]);

impl DbKey {
    fn from_slice(bytes: &[u8]) -> Option<Self> {
        let raw: [u8; 32] = bytes.try_into().ok()?;
        Some(Self(raw))
    }

    pub fn bytes(&self) -> &[u8; 32] {
        &self.0
    }
}

impl Drop for DbKey {
    fn drop(&mut self) {
        wipe(&mut self.0);
    }
}

impl std::fmt::Debug for DbKey {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("DbKey([redacted])")
    }
}

/// The Windows calls the store needs, behind a trait so tests can stand in
/// for a TPM that fails.
pub trait Protector {
    fn random(&self, out: &mut [u8]) -> Result<(), String>;
    /// Makes a new TPM key under `name` and wraps `key` with it.
    fn tpm_wrap(&self, name: &str, key: &[u8]) -> Result<Vec<u8>, String>;
    fn tpm_unwrap(&self, name: &str, wrapped: &[u8]) -> Result<Vec<u8>, String>;
    fn dpapi_wrap(&self, key: &[u8]) -> Result<Vec<u8>, String>;
    fn dpapi_unwrap(&self, wrapped: &[u8]) -> Result<Vec<u8>, String>;
}

/// The real thing: CNG and DPAPI (`win`).
#[cfg(windows)]
pub struct WinProtector;

#[cfg(windows)]
impl Protector for WinProtector {
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        win::random(out)
    }
    fn tpm_wrap(&self, name: &str, key: &[u8]) -> Result<Vec<u8>, String> {
        win::tpm_create_and_wrap(name, key)
    }
    fn tpm_unwrap(&self, name: &str, wrapped: &[u8]) -> Result<Vec<u8>, String> {
        win::tpm_unwrap(name, wrapped)
    }
    fn dpapi_wrap(&self, key: &[u8]) -> Result<Vec<u8>, String> {
        win::dpapi_protect(key)
    }
    fn dpapi_unwrap(&self, wrapped: &[u8]) -> Result<Vec<u8>, String> {
        win::dpapi_unprotect(wrapped)
    }
}

/// Where a line goes: `log::write` in the app, a list in tests.
pub type Log<'a> = &'a dyn Fn(Level, &str, Map<String, Value>);

fn fields(pairs: &[(&str, Value)]) -> Map<String, Value> {
    pairs
        .iter()
        .map(|(name, value)| ((*name).to_string(), value.clone()))
        .collect()
}

/// How opening ended.
pub enum Opened {
    Ready(Store),
    /// The key couldn't be had or was refused: the files were moved aside.
    Unopened {
        reason: &'static str,
        moved: MovedAside,
    },
    /// Something else went wrong; nothing was moved or deleted.
    Failed(&'static str),
}

pub struct Store {
    conn: Connection,
    key: DbKey,
    db_key_id: String,
    method: Method,
}

impl std::fmt::Debug for Store {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Store")
            .field("db_key_id", &self.db_key_id)
            .field("method", &self.method)
            .finish_non_exhaustive()
    }
}

#[derive(Debug, PartialEq, Eq)]
pub enum StoreError {
    Escrow(escrow::EscrowError),
    Database(String),
}

impl From<rusqlite::Error> for StoreError {
    fn from(error: rusqlite::Error) -> Self {
        StoreError::Database(error.to_string())
    }
}

enum DbOpenError {
    /// SQLCipher refused the key ("file is not a database").
    KeyRefused,
    Other(String),
}

impl Store {
    /// Opens the database in `dir`, making the key and the file on first use.
    pub fn open(
        dir: &Path,
        protector: &dyn Protector,
        now: &dyn Fn() -> String,
        log: Log,
    ) -> Opened {
        let started = Instant::now();
        if let Err(error) = fs::create_dir_all(dir) {
            log(
                Level::Error,
                "The local database's folder couldn't be made",
                fields(&[("detail", Value::String(error.to_string()))]),
            );
            return Opened::Failed("io_error");
        }
        let key_path = dir.join(KEY_FILE);
        let db_present = aside::SET[..3].iter().any(|name| dir.join(name).exists());

        let key_text = match fs::read_to_string(&key_path) {
            Ok(text) => Some(text),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => None,
            Err(error) => {
                log(
                    Level::Error,
                    "The local database's key file couldn't be read",
                    fields(&[("detail", Value::String(error.to_string()))]),
                );
                return Opened::Failed("io_error");
            }
        };

        let (key, file, created) = match key_text {
            None if db_present => return set_aside(dir, "key_file_missing", now, log),
            None => {
                let Some((key, file)) = make_key(protector, now, log) else {
                    return Opened::Failed("key_not_made");
                };
                if let Err(error) = keyfile::write_atomic(&key_path, &file.to_json()) {
                    log(
                        Level::Error,
                        "The local database's key file couldn't be written",
                        fields(&[("detail", Value::String(error.to_string()))]),
                    );
                    return Opened::Failed("io_error");
                }
                (key, file, true)
            }
            Some(text) => {
                let file = match KeyFile::parse(&text) {
                    Ok(file) => file,
                    Err(why) => {
                        log(
                            Level::Error,
                            "The local database's key file isn't readable",
                            fields(&[("why", Value::String(why.into()))]),
                        );
                        return set_aside(dir, "key_file_unreadable", now, log);
                    }
                };
                match unwrap_key(protector, &file) {
                    Ok(key) => (key, file, false),
                    Err(detail) => {
                        log(
                            Level::Error,
                            "The local database's key couldn't be unwrapped",
                            fields(&[
                                ("method", Value::String(file.method.as_str().into())),
                                ("detail", Value::String(detail)),
                            ]),
                        );
                        return set_aside(dir, "key_not_unwrapped", now, log);
                    }
                }
            }
        };

        let mut conn = match open_db(&dir.join(DB_FILE), &key) {
            Ok(conn) => conn,
            Err(DbOpenError::KeyRefused) if db_present => {
                return set_aside(dir, "key_refused", now, log);
            }
            Err(DbOpenError::KeyRefused) => {
                log(
                    Level::Error,
                    "A new local database refused its own key",
                    Map::new(),
                );
                return Opened::Failed("database_error");
            }
            Err(DbOpenError::Other(detail)) => {
                log(
                    Level::Error,
                    "The local database couldn't be opened",
                    fields(&[("detail", Value::String(detail))]),
                );
                return Opened::Failed("database_error");
            }
        };

        let (before, after) = match migrations::migrate(&mut conn) {
            Ok(versions) => versions,
            Err(migrations::MigrationError::Newer { found, known }) => {
                log(
                    Level::Error,
                    "The local database is from a newer version of the app",
                    fields(&[("found", found.into()), ("known", known.into())]),
                );
                return Opened::Failed("newer_database");
            }
            Err(migrations::MigrationError::Failed { version, detail }) => {
                log(
                    Level::Error,
                    "A local database migration failed",
                    fields(&[
                        ("version", version.into()),
                        ("detail", Value::String(detail)),
                    ]),
                );
                return Opened::Failed("migration_failed");
            }
        };

        let store = Store {
            conn,
            key,
            db_key_id: file.db_key_id.clone(),
            method: file.method,
        };
        if let Err(error) = store.record_identity(&file) {
            log(
                Level::Error,
                "The local database couldn't record its key's ID",
                fields(&[("detail", Value::String(error.to_string()))]),
            );
            return Opened::Failed("database_error");
        }
        log(
            Level::Info,
            "Local database opened",
            fields(&[
                ("method", Value::String(file.method.as_str().into())),
                ("created", created.into()),
                ("schema_before", before.into()),
                ("schema", after.into()),
                ("ms", (started.elapsed().as_millis() as u64).into()),
            ]),
        );
        Opened::Ready(store)
    }

    /// The key's ID goes into the file too, the first time; a file opened
    /// by another key file's ID is noted in the log.
    fn record_identity(&self, file: &KeyFile) -> rusqlite::Result<()> {
        self.conn.execute(
            "INSERT OR IGNORE INTO meta (key, value) VALUES ('db_key_id', ?1), ('created_at', ?2)",
            (&file.db_key_id, &file.created_at),
        )?;
        Ok(())
    }

    pub fn connection(&self) -> &Connection {
        &self.conn
    }

    pub fn connection_mut(&mut self) -> &mut Connection {
        &mut self.conn
    }

    /// The database key's ID: the UUID its escrow blob names.
    pub fn db_key_id(&self) -> &str {
        &self.db_key_id
    }

    pub fn method(&self) -> Method {
        self.method
    }

    /// Applies one page of a pull (A2 fetches them), asked for at
    /// `asked_at` and applied at `now`. Logs what it did: counts and table
    /// names, never a row.
    pub fn apply_pull(
        &mut self,
        page: &Value,
        asked_at: &str,
        now: &str,
        log: Log<'_>,
    ) -> Result<pull::Applied, pull::PullError> {
        let started = Instant::now();
        let result = pull::apply_at(&mut self.conn, page, asked_at, now);
        match &result {
            Ok(applied) => {
                let mut fields = match serde_json::to_value(applied) {
                    Ok(Value::Object(fields)) => fields,
                    _ => Map::new(),
                };
                fields.insert(
                    "ms".into(),
                    Value::from(started.elapsed().as_millis() as u64),
                );
                log(Level::Info, "Pull page applied", fields);
            }
            Err(error) => log(
                Level::Error,
                "A pull page was refused; nothing in it was kept",
                fields(&[("error", Value::String(error.to_string()))]),
            ),
        }
        result
    }

    /// Finds items to sell: barcode, SKU, then names.
    pub fn find(&self, text: &str) -> rusqlite::Result<(search::By, Vec<search::Found>)> {
        search::find(&self.conn, text)
    }

    pub fn settings(&self) -> rusqlite::Result<settings::CounterSettings> {
        settings::CounterSettings::load(&self.conn)
    }

    /// The shop the counter bills as, from the last pull's first page.
    pub fn shop(&self) -> rusqlite::Result<Option<shop::Shop>> {
        shop::load(&self.conn)
    }

    /// The blob A2 sends for this device and escrow key (`escrow_blob`).
    /// Tests may name a test escrow key for the thread they run on.
    pub fn blob_for(
        &self,
        device_id: &str,
        escrow_key_id: &str,
        now: &str,
        log: Log,
    ) -> Result<Option<EscrowBlob>, StoreError> {
        #[cfg(all(windows, test))]
        if let Some(pem) = TEST_ESCROW_PEM.with(|pem| pem.borrow().clone()) {
            return self.escrow_blob_with(device_id, escrow_key_id, Some(&pem), now, log);
        }
        #[cfg(windows)]
        return self.escrow_blob(device_id, escrow_key_id, now, log);
        #[cfg(not(windows))]
        {
            let _ = (device_id, escrow_key_id, now, log);
            Ok(None)
        }
    }

    /// The blob for this device and escrow key: the one kept, or a new one
    /// if this build carries that key. `None` when it doesn't: the app
    /// waits for a release that does (A2 sends what this returns).
    #[cfg(windows)]
    pub fn escrow_blob(
        &self,
        device_id: &str,
        escrow_key_id: &str,
        now: &str,
        log: Log,
    ) -> Result<Option<EscrowBlob>, StoreError> {
        self.escrow_blob_with(
            device_id,
            escrow_key_id,
            escrow::compiled(escrow_key_id),
            now,
            log,
        )
    }

    #[cfg(windows)]
    fn escrow_blob_with(
        &self,
        device_id: &str,
        escrow_key_id: &str,
        pem: Option<&str>,
        now: &str,
        log: Log,
    ) -> Result<Option<EscrowBlob>, StoreError> {
        if let Some(kept) = self.kept_blob(device_id, escrow_key_id)? {
            return Ok(Some(kept));
        }
        let Some(pem) = pem else {
            return Ok(None);
        };
        let blob = escrow::wrap(
            self.key.bytes(),
            escrow_key_id,
            pem,
            &self.db_key_id,
            device_id,
        )
        .map_err(StoreError::Escrow)?;
        self.conn.execute(
            "INSERT INTO escrow_blobs
                 (escrow_key_id, db_key_id, device_id, label, blob, blob_sha256, made_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7)",
            (
                &blob.escrow_key_id,
                &blob.db_key_id,
                &blob.device_id,
                &blob.label,
                &blob.blob,
                &blob.blob_sha256,
                now,
            ),
        )?;
        log(
            Level::Info,
            "Escrow blob made",
            fields(&[("escrow_id", Value::String(escrow_key_id.into()))]),
        );
        Ok(Some(blob))
    }

    /// The blob kept for this device and escrow key, if any.
    pub fn kept_blob(
        &self,
        device_id: &str,
        escrow_key_id: &str,
    ) -> Result<Option<EscrowBlob>, StoreError> {
        let device_id = device_id.to_ascii_lowercase();
        Ok(self
            .conn
            .query_row(
                "SELECT escrow_key_id, db_key_id, device_id, label, blob, blob_sha256
                 FROM escrow_blobs
                 WHERE escrow_key_id = ?1 AND db_key_id = ?2 AND device_id = ?3",
                (escrow_key_id, &self.db_key_id, &device_id),
                |row| {
                    Ok(EscrowBlob {
                        escrow_key_id: row.get(0)?,
                        db_key_id: row.get(1)?,
                        device_id: row.get(2)?,
                        label: row.get(3)?,
                        blob: row.get(4)?,
                        blob_sha256: row.get(5)?,
                    })
                },
            )
            .optional()?)
    }

    /// Records that the server holds this blob (A2, after its answer).
    pub fn mark_escrow_sent(
        &self,
        device_id: &str,
        escrow_key_id: &str,
        now: &str,
    ) -> Result<(), StoreError> {
        self.conn.execute(
            "UPDATE escrow_blobs SET sent_at = ?4
             WHERE escrow_key_id = ?1 AND db_key_id = ?2 AND device_id = ?3 AND sent_at IS NULL",
            (
                escrow_key_id,
                &self.db_key_id,
                &device_id.to_ascii_lowercase(),
                now,
            ),
        )?;
        Ok(())
    }
}

/// A new key, wrapped TPM first and checked to unwrap before anything
/// depends on it. DPAPI only if the TPM can't make and use one now.
fn make_key(
    protector: &dyn Protector,
    now: &dyn Fn() -> String,
    log: Log,
) -> Option<(DbKey, KeyFile)> {
    let fail = |what: &str, detail: String| {
        log(
            Level::Error,
            "The local database's key couldn't be made",
            fields(&[
                ("step", Value::String(what.into())),
                ("detail", Value::String(detail)),
            ]),
        );
    };
    let mut raw = [0u8; 32];
    if let Err(detail) = protector.random(&mut raw) {
        fail("random", detail);
        return None;
    }
    let key = DbKey(raw);
    wipe(&mut raw);
    let mut id = [0u8; 16];
    if let Err(detail) = protector.random(&mut id) {
        fail("random", detail);
        return None;
    }
    let db_key_id = keyfile::uuid_v4(id);
    let created_at = now();

    let tpm_name = format!("{TPM_KEY_PREFIX}:{db_key_id}");
    let by_tpm = protector
        .tpm_wrap(&tpm_name, key.bytes())
        .and_then(|wrapped| {
            let file = KeyFile {
                format: keyfile::FORMAT,
                db_key_id: db_key_id.clone(),
                method: Method::Tpm,
                tpm_key_name: Some(tpm_name.clone()),
                wrapped: hex(&wrapped),
                created_at: created_at.clone(),
            };
            check_round_trip(protector, &file, &key).map(|()| file)
        });
    let file = match by_tpm {
        Ok(file) => file,
        Err(tpm_error) => {
            log(
                Level::Warn,
                "No TPM key could be made: the local database's key is protected by DPAPI for this Windows user",
                fields(&[("tpm_error", Value::String(tpm_error))]),
            );
            let by_dpapi = protector.dpapi_wrap(key.bytes()).and_then(|wrapped| {
                let file = KeyFile {
                    format: keyfile::FORMAT,
                    db_key_id: db_key_id.clone(),
                    method: Method::Dpapi,
                    tpm_key_name: None,
                    wrapped: hex(&wrapped),
                    created_at: created_at.clone(),
                };
                check_round_trip(protector, &file, &key).map(|()| file)
            });
            match by_dpapi {
                Ok(file) => file,
                Err(detail) => {
                    fail("dpapi", detail);
                    return None;
                }
            }
        }
    };
    log(
        Level::Info,
        "Local database key made",
        fields(&[("method", Value::String(file.method.as_str().into()))]),
    );
    Some((key, file))
}

fn check_round_trip(protector: &dyn Protector, file: &KeyFile, key: &DbKey) -> Result<(), String> {
    let back = unwrap_key(protector, file)?;
    if back.bytes() == key.bytes() {
        Ok(())
    } else {
        Err("the key didn't unwrap to itself".into())
    }
}

/// Unwraps by the method recorded, and only that one.
fn unwrap_key(protector: &dyn Protector, file: &KeyFile) -> Result<DbKey, String> {
    let wrapped = unhex(&file.wrapped).ok_or("the wrapped key isn't hex")?;
    let mut plain = match file.method {
        Method::Tpm => {
            let name = file.tpm_key_name.as_deref().ok_or("no TPM key name")?;
            protector.tpm_unwrap(name, &wrapped).or_else(|_| {
                std::thread::sleep(TPM_RETRY);
                protector.tpm_unwrap(name, &wrapped)
            })?
        }
        Method::Dpapi => protector.dpapi_unwrap(&wrapped)?,
    };
    let key = DbKey::from_slice(&plain);
    wipe(&mut plain);
    key.ok_or_else(|| "the unwrapped key isn't 32 bytes".into())
}

/// Opens `path` with `key` and sets the connection up.
fn open_db(path: &Path, key: &DbKey) -> Result<Connection, DbOpenError> {
    let other = |e: rusqlite::Error| DbOpenError::Other(e.to_string());
    let conn = Connection::open_with_flags(
        path,
        OpenFlags::SQLITE_OPEN_READ_WRITE
            | OpenFlags::SQLITE_OPEN_CREATE
            | OpenFlags::SQLITE_OPEN_NO_MUTEX,
    )
    .map_err(other)?;

    // A raw key: SQLCipher uses it as is, with no passphrase step.
    let mut digits = hex(key.bytes()).into_bytes();
    let mut pragma = Vec::with_capacity(digits.len() + 20);
    pragma.extend_from_slice(b"PRAGMA key = \"x'");
    pragma.extend_from_slice(&digits);
    pragma.extend_from_slice(b"'\";");
    wipe(&mut digits);
    let keyed = conn.execute_batch(std::str::from_utf8(&pragma).expect("ASCII"));
    wipe(&mut pragma);
    keyed.map_err(other)?;

    // Plain SQLite would ignore the key and write an open file: refuse.
    let cipher: Option<String> = conn
        .query_row("PRAGMA cipher_version", [], |row| row.get(0))
        .optional()
        .map_err(other)?;
    if cipher.is_none_or(|version| version.is_empty()) {
        return Err(DbOpenError::Other("SQLCipher isn't linked".into()));
    }

    // The first read proves the key.
    match conn.query_row("SELECT count(*) FROM sqlite_master", [], |row| {
        row.get::<_, i64>(0)
    }) {
        Ok(_) => {}
        Err(rusqlite::Error::SqliteFailure(error, _)) if error.code == ErrorCode::NotADatabase => {
            return Err(DbOpenError::KeyRefused);
        }
        Err(error) => return Err(other(error)),
    }

    conn.pragma_update(None, "temp_store", "MEMORY")
        .map_err(other)?;
    let mode: String = conn
        .pragma_update_and_check(None, "journal_mode", "WAL", |row| row.get(0))
        .map_err(other)?;
    if !mode.eq_ignore_ascii_case("wal") {
        return Err(DbOpenError::Other(format!(
            "journal mode is {mode}, not WAL"
        )));
    }
    conn.pragma_update(None, "synchronous", "FULL")
        .map_err(other)?;
    conn.busy_timeout(Duration::from_secs(5)).map_err(other)?;
    Ok(conn)
}

fn set_aside(dir: &Path, reason: &'static str, now: &dyn Fn() -> String, log: Log) -> Opened {
    match aside::move_aside(dir, &now()) {
        Ok(moved) => {
            log(
                Level::Error,
                "The local database couldn't be unlocked: its files were moved aside, not deleted",
                fields(&[
                    ("reason", Value::String(reason.into())),
                    ("kept_as", Value::String(moved.suffix.clone())),
                    ("files", moved.files.len().into()),
                ]),
            );
            Opened::Unopened { reason, moved }
        }
        Err((detail, moved)) => {
            log(
                Level::Error,
                "The local database couldn't be unlocked, and its files couldn't all be moved aside",
                fields(&[
                    ("reason", Value::String(reason.into())),
                    ("detail", Value::String(detail)),
                    ("moved", moved.files.len().into()),
                ]),
            );
            Opened::Failed("files_not_moved")
        }
    }
}

/// What the screens are told about the database.
#[derive(Clone, Debug, Default, Serialize, PartialEq, Eq)]
#[serde(tag = "state", rename_all = "snake_case")]
pub enum Status {
    #[default]
    Opening,
    Ready,
    /// `kept_as` is the suffix the moved files share.
    Unopened {
        reason: &'static str,
        kept_as: String,
    },
    Failed {
        reason: &'static str,
    },
}

/// The open database, once there is one, and the screens' view of it.
#[derive(Default)]
pub struct Local {
    status: Mutex<Status>,
    store: Mutex<Option<Store>>,
}

impl Local {
    pub fn status(&self) -> Status {
        lock(&self.status).clone()
    }

    pub fn settle(&self, opened: Opened) {
        let status = match opened {
            Opened::Ready(store) => {
                *lock(&self.store) = Some(store);
                Status::Ready
            }
            Opened::Unopened { reason, moved } => Status::Unopened {
                reason,
                kept_as: moved.suffix,
            },
            Opened::Failed(reason) => Status::Failed { reason },
        };
        *lock(&self.status) = status;
    }

    /// Runs `work` on the open store; `None` if there isn't one.
    pub fn with_store<T>(&self, work: impl FnOnce(&mut Store) -> T) -> Option<T> {
        lock(&self.store).as_mut().map(work)
    }
}

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    match mutex.lock() {
        Ok(guard) => guard,
        Err(poisoned) => poisoned.into_inner(),
    }
}

/// Now, as an ISO 8601 UTC time.
pub fn now_stamp() -> String {
    let millis = std::time::SystemTime::now()
        .duration_since(std::time::UNIX_EPOCH)
        .map(|elapsed| elapsed.as_millis() as i64)
        .unwrap_or(0);
    crate::log::timestamp(millis).1
}

/// Opens the database in `dir` on its own thread, so a first-run TPM key
/// (seconds on some PCs) never holds up the window.
pub fn start(dir: PathBuf) -> Arc<Local> {
    let local = Arc::new(Local::default());
    let settling = Arc::clone(&local);
    std::thread::spawn(move || {
        let write = |level: Level, message: &str, fields: Map<String, Value>| {
            crate::log::write(level, "store", message, &fields);
        };
        #[cfg(windows)]
        let opened = Store::open(&dir, &WinProtector, &now_stamp, &write);
        #[cfg(not(windows))]
        let opened = {
            let _ = (&dir, &write);
            Opened::Failed("not_windows")
        };
        if matches!(opened, Opened::Ready(_)) {
            let ids: Vec<&str> = escrow::COMPILED_KEYS.iter().map(|(id, _)| *id).collect();
            log_escrow_keys(&ids, &write);
        }
        settling.settle(opened);
    });
    local
}

/// Says at every start whether this build can escrow the database key
/// (ADR 0047 §7). With no escrow key compiled in, the key stays unescrowed
/// and no blob is made; a release that carries the key makes it. Key IDs
/// only, never a key.
fn log_escrow_keys(ids: &[&str], log: Log<'_>) {
    if ids.is_empty() {
        log(
            Level::Warn,
            "No escrow key is compiled into this build: the database key isn't escrowed, and no escrow blob is made",
            Map::new(),
        );
    } else {
        let mut fields = Map::new();
        fields.insert("escrow_ids".into(), Value::from(ids.to_vec()));
        log(Level::Info, "Escrow keys compiled in", fields);
    }
}

/// The database's state, for the screens: opening, ready, kept aside
/// (with the suffix of the files kept) or failed.
#[tauri::command]
pub fn database_status(local: tauri::State<'_, Arc<Local>>) -> Status {
    local.status()
}

/// What `search_items` answers: what was found, how, and the query's time
/// in Rust (ADR 0047 §8's "query" part; the screens time the rest).
#[derive(Debug, Serialize)]
pub struct SearchAnswer {
    pub by: search::By,
    pub found: Vec<search::Found>,
    pub query_ms: f64,
}

/// Items for the search box. Refused while the database isn't open.
#[tauri::command]
pub fn search_items(
    text: String,
    local: tauri::State<'_, Arc<Local>>,
) -> Result<SearchAnswer, String> {
    local
        .with_store(|store| {
            let started = Instant::now();
            let (by, found) = store.find(&text)?;
            Ok::<_, rusqlite::Error>(SearchAnswer {
                by,
                found,
                query_ms: started.elapsed().as_secs_f64() * 1000.0,
            })
        })
        .ok_or_else(|| "database_not_ready".to_string())?
        .map_err(|_| "search_failed".to_string())
}

#[cfg(test)]
mod tests;
