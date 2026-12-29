//! The device against a stub of our server on 127.0.0.1: sign-up,
//! approval, tokens, live pulls, the escrow upload and the wipe on revoke.
//! The key store is a stand-in here; `win`'s own tests sign with CNG.
//! The stub, the stand-in keys and the rig serve `cashiers`' tests too.

use std::io::{BufRead, BufReader, Read, Write};
use std::net::TcpListener;
use std::path::PathBuf;
use std::sync::atomic::AtomicUsize;

use serde_json::json;

use super::*;
use crate::store::encoding::base64;
use crate::store::{win, Opened, Protector, Store};
use keys::PinKeyAlg;

pub(crate) const TENANT: &str = "01a2b1bb-0000-7000-8000-000000000001";
const PAGES: &str = include_str!("../../../../server/tests/Fixtures/sync/pull-answers.json");

/// A request the stub received.
#[derive(Debug, Clone)]
pub(crate) struct Seen {
    pub method: String,
    pub path: String,
    pub query: String,
    pub auth: Option<String>,
    /// `X-Batch-Signature`, on a push.
    pub signature: Option<String>,
    /// The body as sent, for a signature to be checked.
    pub raw: String,
    /// `X-Counter-Session`.
    pub session: Option<String>,
    pub body: Value,
}

/// A reply; a `__retry_after` member of an object answer is sent as the
/// `Retry-After` header instead, and code 0 closes the connection unanswered.
pub(crate) type Answer = Box<dyn Fn(&Seen) -> (u16, Value) + Send + Sync>;

pub(crate) struct Stub {
    pub base: String,
    seen: Arc<Mutex<Vec<Seen>>>,
}

impl Stub {
    pub(crate) fn start(answer: Answer) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}/", listener.local_addr().unwrap());
        let seen = Arc::new(Mutex::new(Vec::new()));
        let record = Arc::clone(&seen);
        std::thread::spawn(move || {
            for stream in listener.incoming() {
                let Ok(mut stream) = stream else { continue };
                let mut reader = BufReader::new(stream.try_clone().unwrap());
                let mut line = String::new();
                if reader.read_line(&mut line).is_err() || line.is_empty() {
                    continue;
                }
                let mut parts = line.split_whitespace();
                let method = parts.next().unwrap_or_default().to_string();
                let target = parts.next().unwrap_or_default().to_string();
                let (path, query) = target.split_once('?').unwrap_or((&target, ""));
                let (mut length, mut auth, mut session, mut signature) = (0usize, None, None, None);
                loop {
                    let mut header = String::new();
                    reader.read_line(&mut header).unwrap();
                    let header = header.trim_end();
                    if header.is_empty() {
                        break;
                    }
                    let (name, value) = header.split_once(':').unwrap();
                    match name.to_ascii_lowercase().as_str() {
                        "content-length" => length = value.trim().parse().unwrap(),
                        "authorization" => auth = Some(value.trim().to_string()),
                        "x-counter-session" => session = Some(value.trim().to_string()),
                        "x-batch-signature" => signature = Some(value.trim().to_string()),
                        _ => {}
                    }
                }
                let mut body = vec![0u8; length];
                reader.read_exact(&mut body).unwrap();
                let seen = Seen {
                    method,
                    path: path.to_string(),
                    query: query.to_string(),
                    auth,
                    session,
                    signature,
                    raw: String::from_utf8_lossy(&body).into_owned(),
                    body: serde_json::from_slice(&body).unwrap_or(Value::Null),
                };
                let (code, mut reply) = answer(&seen);
                record.lock().unwrap().push(seen);
                if code == 0 {
                    // No answer at all: the connection just closes.
                    continue;
                }
                let retry = reply
                    .as_object_mut()
                    .and_then(|object| object.remove("__retry_after"))
                    .map(|value| format!("Retry-After: {value}\r\n"))
                    .unwrap_or_default();
                let text = reply.to_string();
                let _ = write!(
                    stream,
                    "HTTP/1.1 {code} X\r\nContent-Type: application/json\r\n{retry}Content-Length: {}\r\nConnection: close\r\n\r\n{text}",
                    text.len()
                );
            }
        });
        Self { base, seen }
    }

    pub(crate) fn seen(&self) -> Vec<Seen> {
        self.seen.lock().unwrap().clone()
    }

    pub(crate) fn paths(&self) -> Vec<String> {
        self.seen().into_iter().map(|s| s.path).collect()
    }
}

/// A key store stand-in: a fixed public point, and a "signature" that is
/// the digest twice, so a test can tell what was signed.
#[derive(Default)]
pub(crate) struct FakeKeys {
    pub made: Mutex<Vec<String>>,
    pub deleted: Mutex<Vec<String>>,
    counter: AtomicUsize,
    /// PIN keys made and deleted, and how often one was applied.
    pub pin_made: Mutex<Vec<String>>,
    pub pin_deleted: Mutex<Vec<String>>,
    pub pin_applied: AtomicUsize,
    pin_live: Mutex<Vec<String>>,
    /// Where `create` puts device keys: software unless a test says TPM.
    pub tpm: std::sync::atomic::AtomicBool,
}

const POINT: [u8; 64] = [7; 64];

impl DeviceKeys for FakeKeys {
    fn create(&self, name: &str) -> Result<KeyHome, String> {
        self.made.lock().unwrap().push(name.into());
        Ok(if self.tpm.load(Ordering::SeqCst) {
            KeyHome::Tpm
        } else {
            KeyHome::Software
        })
    }
    fn public(&self, _: &str, _: KeyHome) -> Result<[u8; 64], String> {
        Ok(POINT)
    }
    fn sign(&self, _: &str, _: KeyHome, digest: &[u8; 32]) -> Result<[u8; 64], String> {
        let mut out = [0u8; 64];
        out[..32].copy_from_slice(digest);
        out[32..].copy_from_slice(digest);
        Ok(out)
    }
    fn delete(&self, name: &str, _: KeyHome) -> Result<(), String> {
        self.deleted.lock().unwrap().push(name.into());
        Ok(())
    }
    fn sha256(&self, data: &[u8]) -> Result<[u8; 32], String> {
        win::sha256(data)
    }
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        let n = self.counter.fetch_add(1, Ordering::SeqCst) as u8;
        out.fill(n.wrapping_add(1));
        Ok(())
    }
    /// Like this PC's stores: HMAC refused, so RSA PKCS#1 v1.5.
    fn pin_create(&self, name: &str, _: KeyHome) -> Result<(PinKeyAlg, Option<String>), String> {
        self.pin_made.lock().unwrap().push(name.into());
        self.pin_live.lock().unwrap().push(name.into());
        Ok((
            PinKeyAlg::RsaPkcs1,
            Some("The requested operation is not supported.".into()),
        ))
    }
    /// A deterministic stand-in for the signature: SHA-256 of the key's
    /// name and the input, eight times over (256 bytes, like RSA-2048).
    fn pin_apply(
        &self,
        name: &str,
        _: KeyHome,
        alg: PinKeyAlg,
        input: &[u8; 32],
    ) -> Result<Vec<u8>, String> {
        assert_eq!(alg, PinKeyAlg::RsaPkcs1);
        if !self
            .pin_live
            .lock()
            .unwrap()
            .iter()
            .any(|live| live == name)
        {
            return Err("no such key".into());
        }
        self.pin_applied.fetch_add(1, Ordering::SeqCst);
        let mut data = name.as_bytes().to_vec();
        data.extend_from_slice(input);
        Ok(win::sha256(&data)?.repeat(8))
    }
    fn pin_delete(&self, name: &str, _: KeyHome) -> Result<(), String> {
        let mut live = self.pin_live.lock().unwrap();
        if !live.iter().any(|l| l == name) {
            return Err("no such key".into());
        }
        live.retain(|l| l != name);
        self.pin_deleted.lock().unwrap().push(name.into());
        Ok(())
    }
}

/// DPAPI stood in for: the database key is kept as is, so no Windows key
/// is made by these tests.
pub(crate) struct PlainProtector;

impl Protector for PlainProtector {
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        win::random(out)
    }
    fn tpm_wrap(&self, _: &str, _: &[u8]) -> Result<Vec<u8>, String> {
        Err("no TPM in tests".into())
    }
    fn tpm_unwrap(&self, _: &str, _: &[u8]) -> Result<Vec<u8>, String> {
        Err("no TPM in tests".into())
    }
    fn dpapi_wrap(&self, key: &[u8]) -> Result<Vec<u8>, String> {
        Ok(key.to_vec())
    }
    fn dpapi_unwrap(&self, wrapped: &[u8]) -> Result<Vec<u8>, String> {
        Ok(wrapped.to_vec())
    }
}

pub(crate) fn scratch(name: &str) -> PathBuf {
    let dir = std::env::temp_dir().join(format!(
        "local-pos-device-test-{name}-{}",
        std::process::id()
    ));
    let _ = std::fs::remove_dir_all(&dir);
    dir
}

pub(crate) type Lines = Arc<Mutex<Vec<String>>>;

pub(crate) struct Rig {
    pub device: Device,
    pub keys: Arc<FakeKeys>,
    pub lines: Lines,
    pub now: Arc<Mutex<i64>>,
}

/// Lets a test keep a handle on the fake keys the device owns.
pub(crate) struct SharedKeys(pub Arc<FakeKeys>);

impl DeviceKeys for SharedKeys {
    fn create(&self, name: &str) -> Result<KeyHome, String> {
        self.0.create(name)
    }
    fn public(&self, name: &str, home: KeyHome) -> Result<[u8; 64], String> {
        self.0.public(name, home)
    }
    fn sign(&self, name: &str, home: KeyHome, digest: &[u8; 32]) -> Result<[u8; 64], String> {
        self.0.sign(name, home, digest)
    }
    fn delete(&self, name: &str, home: KeyHome) -> Result<(), String> {
        self.0.delete(name, home)
    }
    fn sha256(&self, data: &[u8]) -> Result<[u8; 32], String> {
        self.0.sha256(data)
    }
    fn random(&self, out: &mut [u8]) -> Result<(), String> {
        self.0.random(out)
    }
    fn pin_create(&self, name: &str, home: KeyHome) -> Result<(PinKeyAlg, Option<String>), String> {
        self.0.pin_create(name, home)
    }
    fn pin_apply(
        &self,
        name: &str,
        home: KeyHome,
        alg: PinKeyAlg,
        input: &[u8; 32],
    ) -> Result<Vec<u8>, String> {
        self.0.pin_apply(name, home, alg, input)
    }
    fn pin_delete(&self, name: &str, home: KeyHome) -> Result<(), String> {
        self.0.pin_delete(name, home)
    }
}

/// 3 Jan 2027, 10:15 UTC.
pub(crate) const START: i64 = 1_798_971_300_000;

pub(crate) fn rig(name: &str, base: &str) -> Rig {
    let dir = scratch(name);
    let quiet = |_: Level, _: &str, _: Map<String, Value>| {};
    let Opened::Ready(store) = Store::open(
        &dir,
        &PlainProtector,
        &|| "2027-01-03T10:15:00.000Z".into(),
        &quiet,
    ) else {
        panic!("the test database didn't open");
    };
    let local = Arc::new(Local::default());
    local.settle(Opened::Ready(store));
    let keys = Arc::new(FakeKeys::default());
    let lines: Lines = Arc::default();
    let now = Arc::new(Mutex::new(START));
    let written = Arc::clone(&lines);
    let clock = Arc::clone(&now);
    let device = Device::new(
        local,
        Box::new(SharedKeys(Arc::clone(&keys))),
        Server::new(base, "0.2.0").unwrap(),
        "0.2.0".into(),
        Box::new(move || *clock.lock().unwrap()),
        Box::new(move |level, message: &str, fields| {
            written
                .lock()
                .unwrap()
                .push(format!("{level:?} {message} {}", Value::Object(fields)));
        }),
    );
    Rig {
        device,
        keys,
        lines,
        now,
    }
}

pub(crate) fn run<T>(future: impl std::future::Future<Output = T>) -> T {
    tauri::async_runtime::block_on(future)
}

fn fingerprint_of_point() -> String {
    keys::fingerprint(&win::sha256(&keys::spki(&POINT)).unwrap())
}

/// The recorded first pull page (cashiers, settings, items), as the whole
/// pull: `has_more` false.
pub(crate) fn first_page() -> Value {
    let fixture: Value = serde_json::from_str(PAGES).unwrap();
    let mut page = fixture["pages"][0]["answer"].clone();
    page["has_more"] = json!(false);
    page
}

pub(crate) fn device_json(status: &str) -> Value {
    json!({
        "id": "x", "tenant_id": TENANT, "kind": "counter", "name": "Front PC",
        "status": status, "fingerprint": fingerprint_of_point(),
        "branch": { "id": "b", "name": "Main branch" },
        "counter": { "id": "c", "name": "Counter 1" },
    })
}

pub(crate) fn enrolled(seen: &Seen) -> (u16, Value) {
    (
        201,
        json!({
            "tenant_id": TENANT,
            "device_id": seen.body["device_id"],
            "fingerprint": fingerprint_of_point(),
            "status": "pending",
        }),
    )
}

/// A server where the device's status is `status` (shared, so a test can
/// approve or revoke it), with `page` as every pull's answer.
fn server(
    status: Arc<Mutex<&'static str>>,
    page: Value,
    escrow: Arc<Mutex<(u16, Value)>>,
) -> Answer {
    Box::new(move |seen| {
        let now = *status.lock().unwrap();
        match (seen.method.as_str(), seen.path.as_str()) {
            ("POST", "/api/v1/devices/enrol") => enrolled(seen),
            ("POST", "/api/v1/devices/challenge") => (
                200,
                json!({ "nonce": "nonce-1", "expires_at": "2027-01-03T10:16:00+00:00" }),
            ),
            ("POST", "/api/v1/devices/token") if now == "active" => (
                200,
                json!({
                    "token": "1|secret",
                    "expires_at": "2027-01-03T11:15:00+00:00",
                    "offline_until": "2027-01-10T10:15:00+00:00",
                    "device": device_json("active"),
                }),
            ),
            ("POST", "/api/v1/devices/token") => (403, json!({ "message": "No", "status": now })),
            (_, "/api/v1/device" | "/api/v1/sync/pull" | "/api/v1/device/key-escrow")
                if now != "active" =>
            {
                (401, json!({ "message": "Token gone" }))
            }
            ("GET", "/api/v1/device") => (
                200,
                json!({ "device": device_json("active"), "offline_until": "2027-01-10T10:20:00+00:00" }),
            ),
            ("GET", "/api/v1/sync/pull") => (200, page.clone()),
            ("POST", "/api/v1/device/key-escrow") => escrow.lock().unwrap().clone(),
            _ => (404, json!({})),
        }
    })
}

pub(crate) fn count(device: &Device, table: &str) -> i64 {
    device
        .local
        .with_store(|store| {
            store
                .connection()
                .query_row(&format!("SELECT count(*) FROM {table}"), [], |row| {
                    row.get(0)
                })
                .unwrap()
        })
        .unwrap()
}

fn found(device: &Device, text: &str) -> Vec<String> {
    device
        .local
        .with_store(|store| {
            store
                .find(text)
                .unwrap()
                .1
                .into_iter()
                .map(|f| f.name)
                .collect()
        })
        .unwrap()
}

fn no_escrow() -> Arc<Mutex<(u16, Value)>> {
    Arc::new(Mutex::new((
        409,
        json!({ "message": "No key", "status": "no_escrow_key" }),
    )))
}

#[test]
fn signs_up_with_its_public_key_and_waits_for_approval() {
    let status = Arc::new(Mutex::new("pending"));
    let stub = Stub::start(server(Arc::clone(&status), first_page(), no_escrow()));
    let rig = rig("sign-up", &stub.base);

    let shown = run(rig.device.sign_up(" ABCD-1234 ", " Front PC ")).unwrap();
    assert_eq!(shown.state, "pending");
    assert_eq!(
        shown.fingerprint.as_deref(),
        Some(fingerprint_of_point().as_str())
    );
    assert_eq!(shown.key_home.as_deref(), Some("software"));
    assert_eq!(shown.lease, Lease::None);

    let sent = &stub.seen()[0];
    assert_eq!(sent.path, "/api/v1/devices/enrol");
    assert_eq!(sent.body["code"], "ABCD-1234");
    assert_eq!(sent.body["name"], "Front PC");
    assert_eq!(sent.body["public_key"], base64(&keys::spki(&POINT)));
    assert_eq!(sent.body["key_protection"], "software");
    assert_eq!(sent.body["app_version"], "0.2.0");
    let device_id = sent.body["device_id"].as_str().unwrap();
    assert_eq!(&device_id[14..15], "7", "a version 7 UUID");
    assert_eq!(*rig.keys.made.lock().unwrap(), [keys::key_name(device_id)]);

    // Until approved, each round asks for a token and hears "pending".
    assert_eq!(run(rig.device.cycle()), PENDING_EVERY);
    assert_eq!(rig.device.status().state, "pending");
    assert_eq!(
        stub.paths()[1..],
        ["/api/v1/devices/challenge", "/api/v1/devices/token"]
    );

    // A second sign-up is refused while this one stands.
    let again = run(rig.device.sign_up("WXYZ-9999", "Front PC")).unwrap_err();
    assert_eq!(again.refused, "already_signed_up");
}

#[test]
fn once_approved_it_signs_the_challenge_and_pulls_into_the_tables() {
    let status = Arc::new(Mutex::new("pending"));
    let stub = Stub::start(server(Arc::clone(&status), first_page(), no_escrow()));
    let rig = rig("approved", &stub.base);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    let device_id = stub.seen()[0].body["device_id"]
        .as_str()
        .unwrap()
        .to_string();

    *status.lock().unwrap() = "active";
    assert_eq!(run(rig.device.cycle()), PULL_EVERY);

    let seen = stub.seen();
    let token = seen
        .iter()
        .find(|s| s.path == "/api/v1/devices/token")
        .unwrap();
    let message = keys::token_message(TENANT, &device_id, "nonce-1");
    let digest = win::sha256(message.as_bytes()).unwrap();
    assert_eq!(
        token.body["signature"],
        keys::base64url(&[digest, digest].concat())
    );
    assert_eq!(token.body["nonce"], "nonce-1");

    let pull = seen.iter().find(|s| s.path == "/api/v1/sync/pull").unwrap();
    assert_eq!(pull.auth.as_deref(), Some("Bearer 1|secret"));
    // A full pull sends no cursor; every pull reports the outbox (A6-1).
    assert_eq!(pull.query, "outbox_count=0");

    let shown = rig.device.status();
    assert_eq!(shown.state, "active");
    assert_eq!(shown.branch.as_deref(), Some("Main branch"));
    assert_eq!(shown.counter.as_deref(), Some("Counter 1"));
    assert_eq!(shown.lease, Lease::Valid);
    assert_eq!(
        shown.offline_until.as_deref(),
        Some("2027-01-10T10:20:00+00:00")
    );
    assert!(shown.last_pull_at.is_some());
    assert_eq!(shown.problem, None);
    assert_eq!(found(&rig.device, "बासमती"), ["बासमती चावल"]);
    assert_eq!(count(&rig.device, "cashiers"), 2);

    // The next round keeps the token and sends the cursor it stopped at.
    assert_eq!(run(rig.device.cycle()), PULL_EVERY);
    let seen = stub.seen();
    assert_eq!(
        seen.iter()
            .filter(|s| s.path == "/api/v1/devices/token")
            .count(),
        1
    );
    let last = seen
        .iter()
        .rev()
        .find(|s| s.path == "/api/v1/sync/pull")
        .unwrap();
    assert_eq!(last.query, "cursor=recorded-cursor-1&outbox_count=0");

    // Nothing in the log carries the token, the nonce or the signature.
    let lines = rig.lines.lock().unwrap().join("\n");
    for secret in [
        "1|secret",
        "nonce-1",
        token.body["signature"].as_str().unwrap(),
    ] {
        assert!(!lines.contains(secret), "{secret} reached the log");
    }
}

#[test]
fn a_revoke_wipes_everything_pulled_and_keeps_the_key() {
    let status = Arc::new(Mutex::new("active"));
    let stub = Stub::start(server(Arc::clone(&status), first_page(), no_escrow()));
    let rig = rig("revoked", &stub.base);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    run(rig.device.cycle());
    assert!(count(&rig.device, "item_variants") > 0);
    let old = rig.device.identity().unwrap();

    // Revoked: the token is gone (401), and the next challenge says why.
    // (A token refused within a minute of being issued waits instead.)
    *status.lock().unwrap() = "revoked";
    rig.device.age_token(FRESH_TOKEN);
    assert_eq!(run(rig.device.cycle()), Duration::ZERO);
    assert_eq!(
        rig.device.status().state,
        "active",
        "a 401 alone wipes nothing"
    );
    run(rig.device.cycle());

    assert_eq!(rig.device.status().state, "revoked");
    for table in [
        "items",
        "item_variants",
        "item_barcodes",
        "customers",
        "cashiers",
        "settings",
    ] {
        assert_eq!(count(&rig.device, table), 0, "{table} wasn't wiped");
    }
    assert!(found(&rig.device, "बासमती").is_empty());
    let cursor = rig
        .device
        .local
        .with_store(|store| pull::next_cursor(store.connection()).unwrap())
        .unwrap();
    assert_eq!(cursor, None, "the next sign-up pulls in full");
    assert!(
        rig.keys.deleted.lock().unwrap().is_empty(),
        "the device key stays for A6"
    );
    assert!(rig
        .lines
        .lock()
        .unwrap()
        .iter()
        .any(|l| l.contains("everything pulled was wiped")));

    // Nothing more is asked of the server while revoked.
    let asked = stub.seen().len();
    assert_eq!(run(rig.device.cycle()), PULL_EVERY);
    assert_eq!(stub.seen().len(), asked);

    // A new sign-up retires the old record, with its key named.
    *status.lock().unwrap() = "pending";
    run(rig.device.sign_up("NEW-CODE", "Front PC")).unwrap();
    let retired = rig
        .device
        .local
        .with_store(|store| pull::meta(store.connection(), RETIRED).unwrap())
        .unwrap()
        .unwrap();
    let retired: Value = serde_json::from_str(&retired).unwrap();
    assert_eq!(retired[0]["device_id"], old.device_id.as_str());
    assert_eq!(retired[0]["key_name"], old.key_name.as_str());
    assert_eq!(retired[0]["status"], "revoked");
    assert_ne!(rig.device.identity().unwrap().device_id, old.device_id);
}

#[test]
fn a_rejection_wipes_too_and_an_inactive_business_keeps_the_data() {
    let status = Arc::new(Mutex::new("active"));
    let stub = Stub::start(server(Arc::clone(&status), first_page(), no_escrow()));
    let rig = rig("rejected", &stub.base);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    run(rig.device.cycle());
    let rows = count(&rig.device, "item_variants");

    *status.lock().unwrap() = "tenant_inactive";
    assert_eq!(
        run(rig.device.cycle()),
        BACKOFF_FIRST,
        "refused at once: waits"
    );
    run(rig.device.cycle());
    assert_eq!(rig.device.status().state, "tenant_inactive");
    assert_eq!(
        count(&rig.device, "item_variants"),
        rows,
        "kept: the business may come back"
    );

    *status.lock().unwrap() = "rejected";
    run(rig.device.cycle());
    assert_eq!(rig.device.status().state, "rejected");
    assert_eq!(count(&rig.device, "item_variants"), 0);
}

#[test]
fn a_refused_code_shows_under_its_field_and_forgets_the_key() {
    let stub = Stub::start(Box::new(|_| {
        (
            422,
            json!({ "message": "The sign-up code is wrong", "status": "invalid" }),
        )
    }));
    let rig = rig("refused", &stub.base);
    let refused = run(rig.device.sign_up("WRONG", "Front PC")).unwrap_err();
    assert_eq!(refused, SignUpError::at("code_refused", "code"));
    assert_eq!(
        *rig.keys.deleted.lock().unwrap(),
        *rig.keys.made.lock().unwrap()
    );
    assert_eq!(rig.device.identity(), None);
    assert_eq!(rig.device.status().state, "not_signed_up");

    assert_eq!(
        run(rig.device.sign_up("  ", "Front PC")).unwrap_err(),
        SignUpError::at("code_required", "code")
    );
    assert_eq!(
        run(rig.device.sign_up("ABCD", "")).unwrap_err(),
        SignUpError::at("name_required", "name")
    );
}

#[test]
fn offline_it_backs_off_from_30_seconds_to_5_minutes() {
    // A port nothing listens on.
    let free = TcpListener::bind("127.0.0.1:0").unwrap();
    let base = format!("http://{}/", free.local_addr().unwrap());
    drop(free);
    let rig = rig("offline", &base);

    let refused = run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap_err();
    assert_eq!(refused.refused, "offline");
    assert_eq!(
        *rig.keys.deleted.lock().unwrap(),
        *rig.keys.made.lock().unwrap()
    );

    // A device signed up earlier, now offline.
    let identity = Identity {
        tenant_id: TENANT.into(),
        device_id: "01a2b1bb-0000-7000-8000-0000000000aa".into(),
        key_name: keys::key_name("01a2b1bb-0000-7000-8000-0000000000aa"),
        key_home: "software".into(),
        name: "Front PC".into(),
        fingerprint: fingerprint_of_point(),
        status: STATUS_ACTIVE.into(),
        branch: None,
        counter: None,
        offline_until: Some("2027-01-10T10:15:00+00:00".into()),
        signed_up_at: "2027-01-01T10:15:00.000Z".into(),
        finished_at: None,
    };
    assert!(rig.device.save(&identity));
    let waits: Vec<u64> = (0..6).map(|_| run(rig.device.cycle()).as_secs()).collect();
    assert_eq!(waits, [30, 60, 120, 240, 300, 300]);
    let shown = rig.device.status();
    assert_eq!(shown.problem, Some("offline"));
    assert_eq!(shown.lease, Lease::Valid);

    // The lease runs out on its day, and a clock moved back fails closed.
    *rig.now.lock().unwrap() = lease::parse_iso("2027-01-10T10:15:00Z").unwrap();
    assert_eq!(rig.device.status().lease, Lease::Expired);
    *rig.now.lock().unwrap() = START - lease::DAY_MS;
    assert_eq!(rig.device.status().lease, Lease::ClockBehind);
}

#[test]
fn the_escrow_blob_waits_through_no_escrow_key_and_goes_once_the_server_has_one() {
    use crate::store::win::TestRsaPair;

    let pair = TestRsaPair::generate(crate::store::escrow::BITS);
    let pem = format!(
        "-----BEGIN PUBLIC KEY-----\n{}\n-----END PUBLIC KEY-----\n",
        base64(&pair.spki_der())
    );
    crate::store::TEST_ESCROW_PEM.with(|slot| *slot.borrow_mut() = Some(pem));

    let mut page = first_page();
    page["escrow"] = json!({ "key_id": "v1", "stored_db_key_ids": [] });
    let status = Arc::new(Mutex::new("active"));
    let escrow = no_escrow();
    let stub = Stub::start(server(Arc::clone(&status), page, Arc::clone(&escrow)));
    let rig = rig("escrow", &stub.base);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    let device_id = rig.device.identity().unwrap().device_id;

    // 409: kept, not marked sent, said in the log; the round still succeeds.
    assert_eq!(run(rig.device.cycle()), PULL_EVERY);
    let sent = stub
        .seen()
        .into_iter()
        .filter(|s| s.path == "/api/v1/device/key-escrow")
        .collect::<Vec<_>>();
    assert_eq!(sent.len(), 1);
    let db_key_id = rig
        .device
        .local
        .with_store(|s| s.db_key_id().to_string())
        .unwrap();
    assert_eq!(sent[0].body["escrow_key_id"], "v1");
    assert_eq!(sent[0].body["db_key_id"], db_key_id.as_str());
    assert_eq!(
        sent[0].body["label"],
        crate::store::escrow::label(&device_id).as_str()
    );
    assert_eq!(sent[0].body["blob"].as_str().unwrap().len(), 684);
    let sent_at = |rig: &Rig| -> Option<String> {
        rig.device
            .local
            .with_store(|s| {
                s.connection()
                    .query_row("SELECT sent_at FROM escrow_blobs", [], |row| row.get(0))
                    .unwrap()
            })
            .unwrap()
    };
    assert_eq!(sent_at(&rig), None);
    assert!(rig
        .lines
        .lock()
        .unwrap()
        .iter()
        .any(|l| l.contains("no escrow key yet")));

    // The server has its key now: stored, and the same blob was sent.
    *escrow.lock().unwrap() = (
        201,
        json!({ "status": "stored", "escrow_key_id": "v1", "db_key_id": db_key_id, "blob_sha256": "x" }),
    );
    run(rig.device.cycle());
    let sent = stub
        .seen()
        .into_iter()
        .filter(|s| s.path == "/api/v1/device/key-escrow")
        .collect::<Vec<_>>();
    assert_eq!(sent.len(), 2);
    assert_eq!(sent[0].body["blob"], sent[1].body["blob"]);
    assert!(sent_at(&rig).is_some());

    // No line carries the blob.
    let blob = sent[0].body["blob"].as_str().unwrap();
    assert!(!rig.lines.lock().unwrap().join("\n").contains(&blob[..40]));
    crate::store::TEST_ESCROW_PEM.with(|slot| *slot.borrow_mut() = None);
}

#[test]
fn the_client_talks_only_https() {
    assert!(Server::new("http://pos.adaptiveenterprisesolutions.com/", "1").is_err());
    assert!(Server::new("ftp://127.0.0.1/", "1").is_err());
    assert!(Server::new("not a url", "1").is_err());
    assert!(Server::new(SERVER, "1").is_ok());
    assert!(SERVER.starts_with("https://"));
}

#[test]
fn the_key_code_and_key_match_the_servers_rules() {
    // SPKI: the fixed P-256 header, 0x04, then X and Y.
    let der = keys::spki(&POINT);
    assert_eq!(der.len(), 91);
    assert_eq!(&der[..4], &[0x30, 0x59, 0x30, 0x13]);
    assert_eq!(der[26], 0x04);
    // Base32 of the first 80 bits, in fours.
    let code = keys::fingerprint(&[0xff; 32]);
    assert_eq!(code, "7777-7777-7777-7777");
    let code = keys::fingerprint(&[0; 32]);
    assert_eq!(code, "AAAA-AAAA-AAAA-AAAA");
    let mut digest = [0u8; 32];
    digest[9] = 1; // the 80th bit
    assert_eq!(keys::fingerprint(&digest), "AAAA-AAAA-AAAA-AAAB");
    assert_eq!(keys::base64url(&[0xfb, 0xff]), "-_8");
    assert_eq!(
        keys::uuid_v7(0x0123_4567_89ab, [0xff; 10]),
        "01234567-89ab-7fff-bfff-ffffffffffff"
    );
}

/// The device key in CNG for real, and the signature fixture the server's
/// `DeviceKey` verifies too (`server/tests/Fixtures/devices/cng-signature.json`,
/// `CngSignatureFixtureTest`).
mod cng {
    use super::*;
    use crate::store::encoding::unbase64;

    const FIXTURE_PATH: &str = "../../server/tests/Fixtures/devices/cng-signature.json";
    const FIXTURE: &str =
        include_str!("../../../../server/tests/Fixtures/devices/cng-signature.json");

    fn test_key_name(what: &str) -> String {
        format!("{}:test-{what}-{}", keys::KEY_PREFIX, std::process::id())
    }

    fn signs_and_verifies(name: &str, home: KeyHome) {
        let point = win::ecdsa_public(name, home).unwrap();
        let digest = win::sha256(b"local-pos/device-token/v1\nsigned by a test").unwrap();
        let signature = win::ecdsa_sign(name, home, &digest).unwrap();
        assert!(win::ecdsa_verify(&point, &digest, &signature).unwrap());
        let other = win::sha256(b"something else").unwrap();
        assert!(!win::ecdsa_verify(&point, &other, &signature).unwrap());
        assert!(
            !win::ecdsa_private_exportable(name, home),
            "the private key must not be exportable"
        );
    }

    /// The path every PC without a TPM takes. Runs in CI.
    #[test]
    fn a_software_device_key_signs_and_cant_be_exported() {
        let name = test_key_name("software");
        let _ = win::ecdsa_delete(&name, KeyHome::Software);
        win::ecdsa_create_in(KeyHome::Software, &name).unwrap();
        signs_and_verifies(&name, KeyHome::Software);
        win::ecdsa_delete(&name, KeyHome::Software).unwrap();
        assert!(win::ecdsa_public(&name, KeyHome::Software).is_err());
    }

    /// `cargo test -- --ignored the_tpm_holds_a_device_key_for_real`.
    #[test]
    #[ignore = "needs a TPM; run on the dev PC"]
    fn the_tpm_holds_a_device_key_for_real() {
        let name = test_key_name("tpm");
        let _ = win::ecdsa_delete(&name, KeyHome::Tpm);
        assert_eq!(win::ecdsa_create(&name).unwrap(), KeyHome::Tpm);
        signs_and_verifies(&name, KeyHome::Tpm);
        win::ecdsa_delete(&name, KeyHome::Tpm).unwrap();
    }

    #[test]
    fn the_signature_fixture_is_what_this_app_makes_and_checks() {
        let fixture: Value = serde_json::from_str(FIXTURE).unwrap();
        let spki = unbase64(fixture["public_key"].as_str().unwrap()).unwrap();
        let point: [u8; 64] = spki[27..].try_into().unwrap();
        assert_eq!(keys::spki(&point), spki);
        assert_eq!(
            keys::fingerprint(&win::sha256(&spki).unwrap()),
            fixture["fingerprint"].as_str().unwrap()
        );
        let message = keys::token_message(
            fixture["tenant_id"].as_str().unwrap(),
            fixture["device_id"].as_str().unwrap(),
            fixture["nonce"].as_str().unwrap(),
        );
        assert_eq!(message, fixture["message"].as_str().unwrap());
        let text = fixture["signature"].as_str().unwrap();
        let standard = text.replace('-', "+").replace('_', "/");
        let padded = format!("{standard}{}", "=".repeat((4 - standard.len() % 4) % 4));
        let signature: [u8; 64] = unbase64(&padded).unwrap().try_into().unwrap();
        assert_eq!(keys::base64url(&signature), text);
        let digest = win::sha256(message.as_bytes()).unwrap();
        assert!(win::ecdsa_verify(&point, &digest, &signature).unwrap());
    }

    /// Writes the fixture from a new software key (then deleted):
    /// `cargo test -- --ignored writes_the_signature_fixture`.
    #[test]
    #[ignore = "writes server/tests/Fixtures/devices/cng-signature.json"]
    fn writes_the_signature_fixture() {
        let name = test_key_name("fixture");
        let _ = win::ecdsa_delete(&name, KeyHome::Software);
        win::ecdsa_create_in(KeyHome::Software, &name).unwrap();
        let point = win::ecdsa_public(&name, KeyHome::Software).unwrap();
        let spki = keys::spki(&point);
        let (tenant, device, nonce) = (
            "01a2b1bb-0000-7000-8000-000000000001",
            "01a2b1bb-0000-7000-8000-000000000002",
            "2Cq2Xh8b1wqzL0m3n4p5r6s7t8u9v0w1x2y3z4A5B6C",
        );
        let message = keys::token_message(tenant, device, nonce);
        let digest = win::sha256(message.as_bytes()).unwrap();
        let signature = win::ecdsa_sign(&name, KeyHome::Software, &digest).unwrap();
        win::ecdsa_delete(&name, KeyHome::Software).unwrap();
        let fixture = json!({
            "about": "A device token signature made by CNG (the counter app's software key store), for the server's DeviceKey to verify. Written by the counter's `writes_the_signature_fixture` test from a key it then deleted.",
            "public_key": base64(&spki),
            "fingerprint": keys::fingerprint(&win::sha256(&spki).unwrap()),
            "tenant_id": tenant,
            "device_id": device,
            "nonce": nonce,
            "message": message,
            "signature": keys::base64url(&signature),
        });
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join(FIXTURE_PATH);
        std::fs::create_dir_all(path.parent().unwrap()).unwrap();
        std::fs::write(
            &path,
            serde_json::to_string_pretty(&fixture).unwrap() + "\n",
        )
        .unwrap();
    }
}

impl Device {
    /// Makes the held token look issued `by` ago.
    pub(crate) fn age_token(&self, by: Duration) {
        if let Some(held) = lock(&self.token).as_mut() {
            held.got = Instant::now() - by;
        }
    }
}
