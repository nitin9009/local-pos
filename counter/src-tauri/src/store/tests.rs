use std::cell::{Cell, RefCell};

use super::*;

/// A stand-in for the TPM and DPAPI: wrapping is a reversible scramble, and
/// each half can be made to fail.
#[derive(Default)]
struct Fake {
    tpm_cant_wrap: Cell<bool>,
    tpm_cant_unwrap: Cell<bool>,
    next: Cell<u8>,
    calls: RefCell<Vec<&'static str>>,
}

fn scramble(tag: u8, data: &[u8]) -> Vec<u8> {
    let mut out = vec![tag];
    out.extend(data.iter().map(|b| b ^ 0xa5));
    out
}

fn unscramble(tag: u8, data: &[u8]) -> Result<Vec<u8>, String> {
    match data.split_first() {
        Some((first, rest)) if *first == tag => Ok(rest.iter().map(|b| b ^ 0xa5).collect()),
        _ => Err("0x80090016 Keyset does not exist".into()),
    }
}

impl Protector for Fake {
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        for byte in out.iter_mut() {
            self.next.set(self.next.get().wrapping_add(37));
            *byte = self.next.get();
        }
        Ok(())
    }
    fn tpm_wrap(&self, _name: &str, key: &[u8]) -> Result<Vec<u8>, String> {
        self.calls.borrow_mut().push("tpm_wrap");
        if self.tpm_cant_wrap.get() {
            return Err("0x80090030 The device that is required by this cryptographic provider is not ready for use".into());
        }
        Ok(scramble(1, key))
    }
    fn tpm_unwrap(&self, _name: &str, wrapped: &[u8]) -> Result<Vec<u8>, String> {
        self.calls.borrow_mut().push("tpm_unwrap");
        if self.tpm_cant_unwrap.get() || self.tpm_cant_wrap.get() {
            return Err("0x80090030 The device that is required by this cryptographic provider is not ready for use".into());
        }
        unscramble(1, wrapped)
    }
    fn dpapi_wrap(&self, key: &[u8]) -> Result<Vec<u8>, String> {
        self.calls.borrow_mut().push("dpapi_wrap");
        Ok(scramble(2, key))
    }
    fn dpapi_unwrap(&self, wrapped: &[u8]) -> Result<Vec<u8>, String> {
        self.calls.borrow_mut().push("dpapi_unwrap");
        unscramble(2, wrapped)
    }
}

const STAMP: &str = "2026-12-26T10:15:00.000Z";

fn now() -> String {
    STAMP.to_string()
}

/// Every line the store writes, as the log would write it.
#[derive(Default)]
struct Lines(RefCell<Vec<String>>);

impl Lines {
    fn log(&self) -> impl Fn(Level, &str, Map<String, Value>) + '_ {
        move |level, message, fields| {
            self.0
                .borrow_mut()
                .push(crate::log::line(STAMP, level, "store", message, &fields));
        }
    }

    fn all(&self) -> String {
        self.0.borrow().join("\n")
    }
}

fn scratch(name: &str) -> PathBuf {
    let dir = std::env::temp_dir().join(format!("store-{name}-{}", std::process::id()));
    let _ = fs::remove_dir_all(&dir);
    dir
}

fn open(dir: &Path, protector: &dyn Protector, lines: &Lines) -> Opened {
    Store::open(dir, protector, &now, &lines.log())
}

fn ready(opened: Opened) -> Store {
    match opened {
        Opened::Ready(store) => store,
        Opened::Unopened { reason, .. } => panic!("unopened: {reason}"),
        Opened::Failed(reason) => panic!("failed: {reason}"),
    }
}

fn unopened(opened: Opened) -> (&'static str, MovedAside) {
    match opened {
        Opened::Unopened { reason, moved } => (reason, moved),
        Opened::Ready(_) => panic!("opened"),
        Opened::Failed(reason) => panic!("failed: {reason}"),
    }
}

fn key_file(dir: &Path) -> KeyFile {
    KeyFile::parse(&fs::read_to_string(dir.join(KEY_FILE)).unwrap()).unwrap()
}

fn pragma<T: rusqlite::types::FromSql>(store: &Store, name: &str) -> T {
    store
        .connection()
        .pragma_query_value(None, name, |row| row.get(0))
        .unwrap()
}

#[test]
fn makes_an_encrypted_database_whose_key_the_tpm_wraps() {
    let dir = scratch("tpm");
    let fake = Fake::default();
    let lines = Lines::default();
    let store = ready(open(&dir, &fake, &lines));

    let file = key_file(&dir);
    assert_eq!(file.method, Method::Tpm);
    assert_eq!(
        file.tpm_key_name.as_deref(),
        Some(format!("{TPM_KEY_PREFIX}:{}", file.db_key_id).as_str())
    );
    assert_eq!(store.db_key_id(), file.db_key_id);
    assert_eq!(store.method(), Method::Tpm);

    // WAL, full syncs, temporary tables in memory, migrated.
    assert_eq!(pragma::<String>(&store, "journal_mode"), "wal");
    assert_eq!(pragma::<i64>(&store, "synchronous"), 2, "FULL");
    assert_eq!(pragma::<i64>(&store, "temp_store"), 2, "MEMORY");
    assert_eq!(pragma::<u32>(&store, "user_version"), migrations::latest());
    let cipher: String = pragma(&store, "cipher_version");
    assert!(cipher.starts_with("4.21.0"), "{cipher}");
    let provider: String = pragma(&store, "cipher_provider");
    assert_eq!(provider, "openssl");
    let recorded: String = store
        .connection()
        .query_row(
            "SELECT value FROM meta WHERE key = 'db_key_id'",
            [],
            |row| row.get(0),
        )
        .unwrap();
    assert_eq!(recorded, file.db_key_id);
    store
        .connection()
        .execute_batch("CREATE TABLE probe (x TEXT); INSERT INTO probe VALUES ('a bill');")
        .unwrap();
    drop(store);

    // Opened again: the same key, nothing made.
    let fake_calls_before = fake.calls.borrow().len();
    let store = ready(open(&dir, &fake, &lines));
    assert_eq!(store.db_key_id(), file.db_key_id);
    let found: String = store
        .connection()
        .query_row("SELECT x FROM probe", [], |row| row.get(0))
        .unwrap();
    assert_eq!(found, "a bill");
    assert_eq!(&fake.calls.borrow()[fake_calls_before..], ["tpm_unwrap"]);
    drop(store);
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn the_file_is_unreadable_without_its_key() {
    let dir = scratch("unreadable");
    let fake = Fake::default();
    let lines = Lines::default();
    let store = ready(open(&dir, &fake, &lines));
    store
        .connection()
        .execute_batch(
            "CREATE TABLE probe (x TEXT); INSERT INTO probe VALUES ('MARKER-a-bill-total');",
        )
        .unwrap();
    store
        .connection()
        .query_row("PRAGMA wal_checkpoint(TRUNCATE)", [], |_| Ok(()))
        .unwrap();
    drop(store);

    let bytes = fs::read(dir.join(DB_FILE)).unwrap();
    assert!(bytes.len() >= 4096);
    assert_ne!(&bytes[..16], b"SQLite format 3\0", "no plain SQLite header");
    assert!(
        !bytes.windows(19).any(|w| w == b"MARKER-a-bill-total"),
        "no plain text in the file"
    );

    // Without a key, and with the wrong key, nothing can be read.
    let plain = Connection::open(dir.join(DB_FILE)).unwrap();
    let error = plain
        .query_row("SELECT count(*) FROM sqlite_master", [], |row| {
            row.get::<_, i64>(0)
        })
        .unwrap_err();
    assert_eq!(error.sqlite_error_code(), Some(ErrorCode::NotADatabase));
    drop(plain);
    let wrong = DbKey([9u8; 32]);
    assert!(matches!(
        open_db(&dir.join(DB_FILE), &wrong),
        Err(DbOpenError::KeyRefused)
    ));
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn falls_back_to_dpapi_only_when_the_key_is_first_made() {
    let dir = scratch("dpapi");
    let fake = Fake::default();
    fake.tpm_cant_wrap.set(true);
    let lines = Lines::default();
    let store = ready(open(&dir, &fake, &lines));
    assert_eq!(store.method(), Method::Dpapi);
    assert_eq!(key_file(&dir).method, Method::Dpapi);
    assert_eq!(key_file(&dir).tpm_key_name, None);
    assert!(lines.all().contains("protected by DPAPI"));
    drop(store);

    // A TPM that works later changes nothing: the method recorded is used.
    fake.tpm_cant_wrap.set(false);
    fake.calls.borrow_mut().clear();
    let store = ready(open(&dir, &fake, &lines));
    assert_eq!(store.method(), Method::Dpapi);
    assert_eq!(*fake.calls.borrow(), ["dpapi_unwrap"]);
    drop(store);
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn a_tpm_that_fails_later_moves_the_files_aside_and_never_switches() {
    let dir = scratch("tpm-later");
    let fake = Fake::default();
    let lines = Lines::default();
    let store = ready(open(&dir, &fake, &lines));
    store
        .connection()
        .execute_batch("CREATE TABLE probe (x TEXT)")
        .unwrap();
    drop(store);
    let names: Vec<&str> = aside::SET
        .iter()
        .copied()
        .filter(|name| dir.join(name).exists())
        .collect();
    let before: Vec<Vec<u8>> = names
        .iter()
        .map(|n| fs::read(dir.join(n)).unwrap())
        .collect();

    fake.tpm_cant_unwrap.set(true);
    fake.calls.borrow_mut().clear();
    let (reason, moved) = unopened(open(&dir, &fake, &lines));
    assert_eq!(reason, "key_not_unwrapped");
    assert_eq!(moved.suffix, "unopened-20261226-101500");
    assert_eq!(
        *fake.calls.borrow(),
        ["tpm_unwrap", "tpm_unwrap"],
        "asked twice, DPAPI never"
    );

    // Every file kept, byte for byte, under the same suffix.
    for (name, bytes) in names.iter().zip(&before) {
        assert!(!dir.join(name).exists(), "{name} moved");
        let kept = fs::read(dir.join(format!("{name}.{}", moved.suffix))).unwrap();
        assert_eq!(&kept, bytes, "{name} unchanged");
    }
    assert!(names.contains(&"db-key.json"));
    assert!(lines.all().contains("moved aside, not deleted"));
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn a_missing_or_unreadable_key_file_moves_the_database_aside() {
    let fake = Fake::default();
    let lines = Lines::default();

    let dir = scratch("no-key-file");
    drop(ready(open(&dir, &fake, &lines)));
    fs::remove_file(dir.join(KEY_FILE)).unwrap();
    let (reason, moved) = unopened(open(&dir, &fake, &lines));
    assert_eq!(reason, "key_file_missing");
    assert!(moved
        .files
        .contains(&"counter.db.unopened-20261226-101500".to_string()));
    fs::remove_dir_all(&dir).unwrap();

    let dir = scratch("bad-key-file");
    drop(ready(open(&dir, &fake, &lines)));
    fs::write(dir.join(KEY_FILE), "{ not what was written").unwrap();
    let (reason, moved) = unopened(open(&dir, &fake, &lines));
    assert_eq!(reason, "key_file_unreadable");
    assert!(moved
        .files
        .contains(&"db-key.json.unopened-20261226-101500".to_string()));
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn a_key_the_database_refuses_moves_it_aside() {
    let dir = scratch("refused");
    let fake = Fake::default();
    let lines = Lines::default();
    drop(ready(open(&dir, &fake, &lines)));

    // Another valid key file, as if the folder were mixed up.
    let mut file = key_file(&dir);
    file.wrapped = hex(&scramble(1, &[3u8; 32]));
    fs::write(dir.join(KEY_FILE), file.to_json()).unwrap();
    let (reason, _) = unopened(open(&dir, &fake, &lines));
    assert_eq!(reason, "key_refused");
    assert!(dir.join("counter.db.unopened-20261226-101500").exists());

    // The next start begins a new database; the set kept stays as it was.
    let store = ready(open(&dir, &fake, &lines));
    assert_ne!(store.db_key_id(), "");
    assert!(dir.join("counter.db.unopened-20261226-101500").exists());
    drop(store);
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn a_newer_database_is_left_alone() {
    let dir = scratch("newer");
    let fake = Fake::default();
    let lines = Lines::default();
    let store = ready(open(&dir, &fake, &lines));
    store
        .connection()
        .pragma_update(None, "user_version", migrations::latest() + 1)
        .unwrap();
    drop(store);
    assert!(matches!(
        open(&dir, &fake, &lines),
        Opened::Failed("newer_database")
    ));
    assert!(dir.join(DB_FILE).exists(), "nothing moved");
    assert!(dir.join(KEY_FILE).exists(), "nothing moved");
    fs::remove_dir_all(&dir).unwrap();
}

#[test]
fn the_screens_see_where_the_files_went() {
    let local = Local::default();
    assert_eq!(local.status(), Status::Opening);
    local.settle(Opened::Unopened {
        reason: "key_not_unwrapped",
        moved: MovedAside {
            suffix: "unopened-20261226-101500".into(),
            files: vec![],
        },
    });
    assert_eq!(
        serde_json::to_value(local.status()).unwrap(),
        serde_json::json!({
            "state": "unopened",
            "reason": "key_not_unwrapped",
            "kept_as": "unopened-20261226-101500"
        })
    );
    assert!(local.with_store(|_| ()).is_none(), "nothing else opens");
    local.settle(Opened::Failed("newer_database"));
    assert_eq!(
        serde_json::to_value(local.status()).unwrap(),
        serde_json::json!({ "state": "failed", "reason": "newer_database" })
    );
}

#[test]
fn keys_are_wiped_and_never_printed() {
    let key = DbKey([0x42; 32]);
    assert_eq!(format!("{key:?}"), "DbKey([redacted])");
    let mut bytes = vec![1u8, 2, 3];
    wipe(&mut bytes);
    assert_eq!(bytes, [0, 0, 0]);
}

#[cfg(windows)]
mod windows {
    use super::*;
    use crate::store::encoding::{base64, unbase64};
    use crate::store::win::TestRsaPair;

    const DEVICE: &str = "01a2b1bb-088a-714b-b75b-6672596d076e";

    fn pem_of(der: &[u8]) -> String {
        format!(
            "-----BEGIN PUBLIC KEY-----\n{}\n-----END PUBLIC KEY-----\n",
            base64(der)
        )
    }

    /// The real DPAPI, with a TPM that can't make a key: the path every
    /// PC without a TPM takes. Runs in CI.
    struct DpapiOnly;

    impl Protector for DpapiOnly {
        fn random(&self, out: &mut [u8]) -> Result<(), String> {
            win::random(out)
        }
        fn tpm_wrap(&self, _: &str, _: &[u8]) -> Result<Vec<u8>, String> {
            Err("no TPM here".into())
        }
        fn tpm_unwrap(&self, _: &str, _: &[u8]) -> Result<Vec<u8>, String> {
            Err("no TPM here".into())
        }
        fn dpapi_wrap(&self, key: &[u8]) -> Result<Vec<u8>, String> {
            win::dpapi_protect(key)
        }
        fn dpapi_unwrap(&self, wrapped: &[u8]) -> Result<Vec<u8>, String> {
            win::dpapi_unprotect(wrapped)
        }
    }

    #[test]
    fn dpapi_protects_the_key_for_real() {
        let dir = scratch("real-dpapi");
        let lines = Lines::default();
        let store = ready(open(&dir, &DpapiOnly, &lines));
        assert_eq!(store.method(), Method::Dpapi);
        let key_hex = hex(store.key.bytes());
        drop(store);
        let text = fs::read_to_string(dir.join(KEY_FILE)).unwrap();
        assert!(
            !text.contains(&key_hex),
            "the raw key is never in the key file"
        );
        let store = ready(open(&dir, &DpapiOnly, &lines));
        assert_eq!(hex(store.key.bytes()), key_hex);
        drop(store);
        fs::remove_dir_all(&dir).unwrap();
    }

    /// This PC's real TPM. CI's runners have none, so it runs here by hand:
    /// `cargo test -- --ignored the_tpm_wraps_the_key_for_real`.
    #[test]
    #[ignore = "needs a TPM; run on the dev PC"]
    fn the_tpm_wraps_the_key_for_real() {
        let dir = scratch("real-tpm");
        let lines = Lines::default();
        let store = ready(open(&dir, &WinProtector, &lines));
        assert_eq!(store.method(), Method::Tpm, "{}", lines.all());
        let name = key_file(&dir).tpm_key_name.unwrap();
        let key_hex = hex(store.key.bytes());
        drop(store);
        let store = ready(open(&dir, &WinProtector, &lines));
        assert_eq!(hex(store.key.bytes()), key_hex);
        drop(store);
        win::tpm_delete(&name).unwrap();
        // With its TPM key gone, the set is moved aside, not deleted.
        let (reason, _) = unopened(open(&dir, &WinProtector, &lines));
        assert_eq!(reason, "key_not_unwrapped");
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn the_escrow_blob_is_made_once_kept_and_opens_with_the_private_key() {
        let dir = scratch("escrow");
        let lines = Lines::default();
        let store = ready(open(&dir, &Fake::default(), &lines));
        let log = lines.log();

        // No key for that ID in this build, nothing kept: no blob yet.
        assert_eq!(
            store.escrow_blob_with(DEVICE, "v1", None, STAMP, &log),
            Ok(None)
        );

        let pair = TestRsaPair::generate(escrow::BITS);
        let pem = pem_of(&pair.spki_der());
        let blob = store
            .escrow_blob_with(DEVICE, "v1", Some(&pem), STAMP, &log)
            .unwrap()
            .unwrap();
        assert_eq!(blob.db_key_id, store.db_key_id());
        let opened = pair
            .decrypt_oaep(&unbase64(&blob.blob).unwrap(), blob.label.as_bytes())
            .unwrap();
        assert_eq!(opened, store.key.bytes());

        // Asked again, the kept blob comes back: OAEP is randomised, and the
        // server keeps the first it receives.
        let again = store
            .escrow_blob_with(DEVICE, "v1", Some(&pem), STAMP, &log)
            .unwrap()
            .unwrap();
        assert_eq!(again, blob);
        assert_eq!(
            store.escrow_blob_with(DEVICE, "v1", None, STAMP, &log),
            Ok(Some(blob.clone()))
        );
        assert_eq!(
            store.kept_blob(&DEVICE.to_uppercase(), "v1"),
            Ok(Some(blob.clone()))
        );

        store.mark_escrow_sent(DEVICE, "v1", STAMP).unwrap();
        let sent: Option<String> = store
            .connection()
            .query_row("SELECT sent_at FROM escrow_blobs", [], |row| row.get(0))
            .unwrap();
        assert_eq!(sent.as_deref(), Some(STAMP));

        // This build carries no key with an ID it wasn't built with.
        assert_eq!(escrow::compiled("v999"), None);
        drop(store);
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn no_key_wrapped_key_or_blob_reaches_a_log_line() {
        let dir = scratch("log");
        let lines = Lines::default();
        let fake = Fake::default();
        fake.tpm_cant_wrap.set(true);

        let store = ready(open(&dir, &fake, &lines));
        let key_hex = hex(store.key.bytes());
        let wrapped = key_file(&dir).wrapped;
        let pair = TestRsaPair::generate(escrow::BITS);
        let pem = pem_of(&pair.spki_der());
        let blob = store
            .escrow_blob_with(DEVICE, "v1", Some(&pem), STAMP, &lines.log())
            .unwrap()
            .unwrap();
        drop(store);
        fake.tpm_cant_wrap.set(false);
        let _ = ready(open(&dir, &fake, &lines));
        fs::write(dir.join(KEY_FILE), "garbage").unwrap();
        let _ = unopened(open(&dir, &fake, &lines));

        let all = lines.all();
        assert!(all.contains("Escrow blob made"), "{all}");
        assert!(
            all.contains("\"escrow_id\":\"v1\""),
            "the escrow ID survives redaction: {all}"
        );
        assert!(all.contains("moved aside"), "{all}");
        for (what, secret) in [
            ("the key", key_hex.as_str()),
            ("the key in upper case", &key_hex.to_uppercase()),
            ("the wrapped key", wrapped.as_str()),
            ("the blob", blob.blob.as_str()),
            ("part of the blob", &blob.blob[100..140]),
        ] {
            assert!(!all.contains(secret), "{what} reached a log line");
        }
        fs::remove_dir_all(&dir).unwrap();
    }
}

#[test]
fn every_start_says_whether_the_key_can_be_escrowed() {
    let lines = Lines(RefCell::new(Vec::new()));
    log_escrow_keys(&[], &lines.log());
    log_escrow_keys(&["v1", "v2"], &lines.log());
    let all = lines.all();
    assert!(all.contains("\"level\":\"warn\""), "{all}");
    assert!(
        all.contains("No escrow key is compiled into this build: the database key isn't escrowed, and no escrow blob is made"),
        "{all}"
    );
    assert!(all.contains("\"escrow_ids\":[\"v1\",\"v2\"]"), "{all}");
}

#[test]
fn this_build_carries_no_escrow_key_yet() {
    // Until the v1 key PR (ADR 0047 §7): that PR changes this test with it.
    assert!(escrow::COMPILED_KEYS.is_empty());
}

mod timing;
