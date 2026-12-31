//! The device: sign-up, approval, tokens, the lease, live pulls, the escrow
//! upload and the wipe on revoke (A2-1; ADR 0022, ADR 0038, ADR 0047 §7).
//!
//! - **Sign-up.** Someone with `devices.manage` makes a code in the back
//!   office and types it here with a name for this PC. The app makes the
//!   device's key (`keys`: TPM first, else software), sends its public key
//!   and shows the key code to compare on the Devices page.
//! - **Approval** is awaited by asking for a token every 15 seconds: until
//!   then the server answers 403 `pending`.
//! - **Tokens** last an hour and are kept in memory only. Each comes from a
//!   one-use challenge signed with the device's key. A 401 drops the token,
//!   and the next challenge says why (403 `revoked`, say).
//! - **The lease** (`lease`) is `offline_until` from the last token or
//!   heartbeat, checked against a clock that may not go backwards.
//! - **Pulls** run every 5 minutes, and at once after approval: page after
//!   page into A3-2's tables (`Store::apply_pull`) until the server has no
//!   more. Failures back off from 30 seconds to 5 minutes.
//! - **The escrow blob** goes up when a pull's first page names an escrow
//!   key and doesn't list this database key as held (ADR 0047 §7). A 409
//!   `no_escrow_key` is logged and tried again at the next pull.
//! - **Revoked or rejected:** everything pulled is wiped before anything
//!   else (`pull::wipe`), with every offline PIN check, and then the PIN
//!   key is deleted. The device's key and records stay, so a revoked
//!   device can still send its last batches (ADR 0039 §4, from A6); the
//!   screens then offer a new sign-up, which retires the old record.
//! - **Offline PIN checks** (`crate::cashiers`) are swept each round: all
//!   of them once the lease has run out, and any whose cashier last signed
//!   in online here more than 7 days ago (ADR 0023 §6).
//!
//! Its records live in the encrypted database's `meta` table. Never logged:
//! codes, nonces, signatures, tokens, the cursor.

pub mod keys;
pub mod lease;
pub mod push;
pub mod server;

use std::sync::atomic::{AtomicBool, AtomicU32, Ordering};
use std::sync::{Arc, Condvar, Mutex};
use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};
use serde_json::{json, Map, Value};

use crate::log::Level;
use crate::store::{outbox, pins, pull, settings::CounterSettings, Local};
use keys::{DeviceKeys, KeyHome};
use lease::Lease;
use server::{Failure, Named, Pushed, Server, Token};

/// Our server. The updater asks the same host (`tauri.conf.json`).
pub const SERVER: &str = "https://pos.adaptiveenterprisesolutions.com";

/// While a sign-up waits for approval.
pub const PENDING_EVERY: Duration = Duration::from_secs(15);
/// Between pulls when all is well.
pub const PULL_EVERY: Duration = Duration::from_secs(300);
/// The first wait after a failure; it doubles up to `PULL_EVERY`.
pub const BACKOFF_FIRST: Duration = Duration::from_secs(30);
/// The longest wait between tries while entries wait to go (A6-2): a bill
/// goes within a minute of the network coming back.
pub const RETRY_WHILE_WAITING: Duration = Duration::from_secs(60);
/// A bill waiting this long gets a plain note on screen (A6-2).
pub const WAITING_NOTE_AFTER_MS: i64 = 60 * 60 * 1000;
/// A revoked device is heard by its signature for this long (ADR 0039 §4);
/// after it, a sign-up no longer waits for its entries.
pub const REVOKED_HEARD_MS: i64 = 90 * 24 * 60 * 60 * 1000;
/// A token is replaced this long after it was issued (it lasts 60 minutes).
pub const TOKEN_REFRESH: Duration = Duration::from_secs(50 * 60);
/// Most pages one round of pulling takes, so a server that never says
/// "no more" can't hold the loop.
pub const MAX_PAGES: usize = 1000;

/// A token refused this soon after it was issued means a backoff.
pub const FRESH_TOKEN: Duration = Duration::from_secs(60);
const SEEN_WRITE_STEP_MS: i64 = 60_000;

const IDENTITY: &str = "device.identity";
const RETIRED: &str = "device.retired";
const LATEST_SEEN: &str = "device.latest_seen_ms";

pub const STATUS_PENDING: &str = "pending";
pub const STATUS_ACTIVE: &str = "active";
pub const STATUS_REJECTED: &str = "rejected";
pub const STATUS_REVOKED: &str = "revoked";
pub const STATUS_TENANT_INACTIVE: &str = "tenant_inactive";

/// This PC's device, as signed up. Kept in `meta`; nothing secret in it.
#[derive(Debug, Clone, Serialize, Deserialize, PartialEq, Eq)]
pub struct Identity {
    pub tenant_id: String,
    pub device_id: String,
    pub key_name: String,
    pub key_home: String,
    pub name: String,
    pub fingerprint: String,
    pub status: String,
    pub branch: Option<Named>,
    pub counter: Option<Named>,
    pub offline_until: Option<String>,
    pub signed_up_at: String,
    /// When this PC saw the revoke or rejection, by its own clock (A6-2).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub finished_at: Option<String>,
}

impl Identity {
    pub fn home(&self) -> Option<KeyHome> {
        KeyHome::parse(&self.key_home)
    }

    fn finished(&self) -> bool {
        self.status == STATUS_REJECTED || self.status == STATUS_REVOKED
    }
}

/// What the screens show about the device.
#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct DeviceStatus {
    /// `no_database`, `not_signed_up`, `pending`, `active`, `rejected`,
    /// `revoked` or `tenant_inactive`.
    pub state: String,
    pub name: Option<String>,
    pub fingerprint: Option<String>,
    pub key_home: Option<String>,
    pub branch: Option<String>,
    pub counter: Option<String>,
    pub lease: Lease,
    pub offline_until: Option<String>,
    pub last_pull_at: Option<String>,
    /// The last round's trouble, if it had any: `offline`, `refused`,
    /// `pull_refused`.
    pub problem: Option<&'static str>,
    /// What waits to go to the server (A6-2).
    pub outbox: OutboxStatus,
}

/// The outbox as the screens show it (A6-2, ADR 0047 §16).
#[derive(Debug, Clone, Default, Serialize, PartialEq, Eq)]
pub struct OutboxStatus {
    /// Bills and notes the server hasn't accepted.
    pub bills: i64,
    /// When the oldest of them was saved.
    pub oldest_at: Option<String>,
    /// Entries of every kind the server hasn't accepted.
    pub entries: i64,
    /// `none`; `note` once a bill has waited an hour; `warning` beyond
    /// the counter's `sync.unpushed_warning_hours`.
    pub level: &'static str,
    pub warning_hours: u32,
    /// Why this device's push stopped, if it has: `sequence_conflict` or
    /// `not_heard`.
    pub attention: Option<String>,
    /// A revoked device: a new sign-up waits for its entries.
    pub sign_up_waits: bool,
}

/// Why a sign-up didn't happen, by a key the screens translate.
#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct SignUpError {
    pub refused: &'static str,
    /// The field it belongs under, if any.
    pub field: Option<&'static str>,
}

impl SignUpError {
    fn at(refused: &'static str, field: &'static str) -> Self {
        Self {
            refused,
            field: Some(field),
        }
    }

    fn plain(refused: &'static str) -> Self {
        Self {
            refused,
            field: None,
        }
    }
}

/// Why there is no token for a call.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum NoToken {
    /// Not an approved device, or its key couldn't sign.
    Unsigned,
    /// The server was out of reach, or refused.
    Refused(Failure),
}

/// Where a line goes: `log::write` in the app, a list in tests.
pub type LogFn = Box<dyn Fn(Level, &str, Map<String, Value>) + Send + Sync>;

struct Held {
    device_id: String,
    token: Token,
    got: Instant,
}

#[derive(Default, Clone)]
struct Link {
    last_pull_at: Option<String>,
    problem: Option<&'static str>,
}

pub struct Device {
    local: Arc<Local>,
    keys: Box<dyn DeviceKeys>,
    server: Server,
    version: String,
    now_ms: Box<dyn Fn() -> i64 + Send + Sync>,
    log: LogFn,
    token: Mutex<Option<Held>>,
    link: Mutex<Link>,
    failures: AtomicU32,
    signing_up: AtomicBool,
    escrow_unbuilt_logged: AtomicBool,
    wake: (Mutex<bool>, Condvar),
    pin_key_lock: Mutex<()>,
}

fn fields(pairs: &[(&str, Value)]) -> Map<String, Value> {
    pairs
        .iter()
        .map(|(name, value)| ((*name).to_string(), value.clone()))
        .collect()
}

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    match mutex.lock() {
        Ok(guard) => guard,
        Err(poisoned) => poisoned.into_inner(),
    }
}

fn stamp(millis: i64) -> String {
    crate::log::timestamp(millis).1
}

impl Device {
    pub fn new(
        local: Arc<Local>,
        keys: Box<dyn DeviceKeys>,
        server: Server,
        version: String,
        now_ms: Box<dyn Fn() -> i64 + Send + Sync>,
        log: LogFn,
    ) -> Self {
        Self {
            local,
            keys,
            server,
            version,
            now_ms,
            log,
            token: Mutex::new(None),
            link: Mutex::new(Link::default()),
            failures: AtomicU32::new(0),
            signing_up: AtomicBool::new(false),
            escrow_unbuilt_logged: AtomicBool::new(false),
            wake: (Mutex::new(false), Condvar::new()),
            pin_key_lock: Mutex::new(()),
        }
    }

    pub fn note(&self, level: Level, message: &str, pairs: &[(&str, Value)]) {
        (self.log)(level, message, fields(pairs));
    }

    /// Now, by the PC's clock, in milliseconds since 1970.
    pub fn now(&self) -> i64 {
        (self.now_ms)()
    }

    pub fn local(&self) -> &Arc<Local> {
        &self.local
    }

    pub fn keys(&self) -> &dyn DeviceKeys {
        self.keys.as_ref()
    }

    pub fn server(&self) -> &Server {
        &self.server
    }

    /// Held while the PIN key is made, so the loop and a sign-in never
    /// make it twice (`cashiers::pin_key_for`).
    pub fn pin_key_lock(&self) -> &Mutex<()> {
        &self.pin_key_lock
    }

    /// The lease now, and the latest time seen (never behind the clock).
    pub fn lease_now(&self, identity: &Identity) -> (Lease, i64) {
        let latest = self.see(None);
        let lease = lease::state(
            self.now(),
            identity.offline_until.as_deref().and_then(lease::parse_iso),
            latest,
        );
        (lease, latest)
    }

    /// Wipes the offline PIN checks the lease or their age no longer allow.
    pub fn sweep_pin_checks(&self, identity: &Identity) {
        let (lease, latest) = self.lease_now(identity);
        let over = lease == Lease::Expired;
        let swept = self
            .local
            .with_store(|store| pins::sweep(store.connection(), latest.max(self.now()), over));
        match swept {
            Some(Ok(swept)) if swept.aged + swept.lease > 0 => self.note(
                Level::Info,
                "Offline PIN checks wiped",
                &[
                    ("aged", Value::from(swept.aged)),
                    ("lease_over", Value::from(swept.lease)),
                ],
            ),
            Some(Err(error)) => self.note(
                Level::Error,
                "Offline PIN checks couldn't be swept",
                &[("detail", Value::String(error.to_string()))],
            ),
            _ => {}
        }
    }

    // --- Records -------------------------------------------------------

    /// The device's record; `None` before a sign-up, or with no database.
    pub fn identity(&self) -> Option<Identity> {
        self.local
            .with_store(|store| pull::meta(store.connection(), IDENTITY))
            .and_then(Result::ok)
            .flatten()
            .and_then(|text| serde_json::from_str(&text).ok())
    }

    fn save(&self, identity: &Identity) -> bool {
        let text = serde_json::to_string(identity).expect("an identity serialises");
        let saved = self
            .local
            .with_store(|store| pull::set_meta(store.connection(), IDENTITY, &text));
        match saved {
            Some(Ok(())) => true,
            Some(Err(error)) => {
                self.note(
                    Level::Error,
                    "The device's record couldn't be saved",
                    &[("detail", Value::String(error.to_string()))],
                );
                false
            }
            None => false,
        }
    }

    /// Changes the record of `device_id`, if it is still this PC's.
    fn update(&self, device_id: &str, change: impl FnOnce(&mut Identity)) -> Option<Identity> {
        let mut identity = self.identity().filter(|id| id.device_id == device_id)?;
        change(&mut identity);
        self.save(&identity).then_some(identity)
    }

    /// Moves a revoked or rejected record into the retired list, with its
    /// key kept: A6 sends a revoked device's last batches with it.
    fn retire(&self, identity: &Identity) -> bool {
        // What it recorded stays its own, to go by its signature.
        self.adopt_outbox();
        let at = stamp(self.now());
        let done = self.local.with_store(|store| {
            let conn = store.connection();
            let mut retired: Vec<Value> = pull::meta(conn, RETIRED)?
                .and_then(|text| serde_json::from_str(&text).ok())
                .unwrap_or_default();
            retired.push(serde_json::json!({
                "tenant_id": identity.tenant_id,
                "device_id": identity.device_id,
                "key_name": identity.key_name,
                "key_home": identity.key_home,
                "status": identity.status,
                "retired_at": at,
            }));
            pull::set_meta(conn, RETIRED, &Value::Array(retired).to_string())?;
            conn.execute("DELETE FROM meta WHERE key = ?1", [IDENTITY])?;
            Ok::<_, rusqlite::Error>(())
        });
        matches!(done, Some(Ok(())))
    }

    fn latest_seen(&self) -> i64 {
        self.local
            .with_store(|store| pull::meta(store.connection(), LATEST_SEEN))
            .and_then(Result::ok)
            .flatten()
            .and_then(|text| text.parse().ok())
            .unwrap_or(0)
    }

    /// Moves the latest time seen forward (never back) and returns it.
    /// Written only when it moves by a minute or more, so the screens'
    /// two-second status checks don't write to disk each time; well inside
    /// the 5 minutes' slack.
    fn see(&self, offline_until: Option<&str>) -> i64 {
        let until = offline_until.and_then(lease::parse_iso);
        let previous = self.latest_seen();
        let latest = lease::latest_seen(previous, self.now(), until);
        if latest - previous >= SEEN_WRITE_STEP_MS {
            let _ = self.local.with_store(|store| {
                pull::set_meta(store.connection(), LATEST_SEEN, &latest.to_string())
            });
        }
        latest
    }

    // --- The screens' view ---------------------------------------------

    pub fn status(&self) -> DeviceStatus {
        let link = lock(&self.link).clone();
        let mut shown = DeviceStatus {
            state: "not_signed_up".into(),
            name: None,
            fingerprint: None,
            key_home: None,
            branch: None,
            counter: None,
            lease: Lease::None,
            offline_until: None,
            last_pull_at: link.last_pull_at,
            problem: link.problem,
            outbox: OutboxStatus {
                level: "none",
                ..OutboxStatus::default()
            },
        };
        if self.local.with_store(|_| ()).is_none() {
            shown.state = "no_database".into();
            return shown;
        }
        let Some(identity) = self.identity() else {
            return shown;
        };
        shown.lease = self.lease_now(&identity).0;
        shown.outbox = self.outbox_status(&identity);
        shown.state = identity.status;
        shown.name = Some(identity.name);
        shown.fingerprint = Some(identity.fingerprint);
        shown.key_home = Some(identity.key_home);
        shown.branch = identity.branch.map(|b| b.name);
        shown.counter = identity.counter.map(|c| c.name);
        shown.offline_until = identity.offline_until;
        if shown.last_pull_at.is_none() {
            // After a restart: the last finished pull, kept with the data.
            shown.last_pull_at = self
                .local
                .with_store(|store| pull::meta(store.connection(), pull::FINISHED_AT))
                .and_then(Result::ok)
                .flatten();
        }
        shown
    }

    /// What waits to go for `identity`, and how long the oldest bill has.
    fn outbox_status(&self, identity: &Identity) -> OutboxStatus {
        let now = self.now();
        let read = self.local.with_store(|store| {
            let conn = store.connection();
            let (bills, oldest_at) = outbox::report(conn, &identity.device_id)?;
            let entries = outbox::waiting(conn, &identity.device_id)?;
            let attention = outbox::attention(conn, &identity.device_id)?;
            let hours = CounterSettings::load(conn)?.unpushed_warning_hours();
            Ok::<_, rusqlite::Error>((bills, oldest_at, entries, attention, hours))
        });
        let Some(Ok((bills, oldest_at, entries, attention, warning_hours))) = read else {
            return OutboxStatus {
                level: "none",
                ..OutboxStatus::default()
            };
        };
        let waited = oldest_at
            .as_deref()
            .and_then(lease::parse_iso)
            .map(|oldest| now - oldest);
        let level = match waited {
            Some(ms) if ms >= i64::from(warning_hours) * 60 * 60 * 1000 => "warning",
            Some(ms) if ms >= WAITING_NOTE_AFTER_MS => "note",
            _ => "none",
        };
        let sign_up_waits = self.sign_up_waits(identity, entries, attention.as_deref());
        OutboxStatus {
            bills,
            oldest_at,
            entries,
            level,
            warning_hours,
            attention,
            sign_up_waits,
        }
    }

    /// A revoked device's entries go by its signature for 90 days after
    /// the revoke: until they have, or that time has passed, a new sign-up
    /// waits (Nitin, 29 Dec 2026). Not after a rejection (it never billed),
    /// nor once the server stops hearing it or its push stopped.
    fn sign_up_waits(&self, identity: &Identity, entries: i64, attention: Option<&str>) -> bool {
        if identity.status != STATUS_REVOKED || entries == 0 || attention.is_some() {
            return false;
        }
        let since = identity.finished_at.as_deref().and_then(lease::parse_iso);
        !since.is_some_and(|at| self.now() - at >= REVOKED_HEARD_MS)
    }

    /// Whether entries wait that this round could still send.
    fn entries_to_send(&self) -> bool {
        let Some(identity) = self.identity() else {
            return false;
        };
        self.local
            .with_store(|store| {
                let conn = store.connection();
                Ok::<_, rusqlite::Error>(
                    outbox::waiting(conn, &identity.device_id)? > 0
                        && outbox::attention(conn, &identity.device_id)?.is_none(),
                )
            })
            .and_then(Result::ok)
            .unwrap_or(false)
    }

    // --- Sign-up -------------------------------------------------------

    /// Signs this PC up with a code from the back office.
    pub async fn sign_up(&self, code: &str, name: &str) -> Result<DeviceStatus, SignUpError> {
        if self.signing_up.swap(true, Ordering::SeqCst) {
            return Err(SignUpError::plain("busy"));
        }
        let result = self.sign_up_now(code.trim(), name.trim()).await;
        self.signing_up.store(false, Ordering::SeqCst);
        if result.is_ok() {
            self.wake();
        }
        result.map(|()| self.status())
    }

    async fn sign_up_now(&self, code: &str, name: &str) -> Result<(), SignUpError> {
        if code.is_empty() {
            return Err(SignUpError::at("code_required", "code"));
        }
        if code.chars().count() > 20 {
            return Err(SignUpError::at("code_refused", "code"));
        }
        if name.is_empty() {
            return Err(SignUpError::at("name_required", "name"));
        }
        if name.chars().count() > 100 {
            return Err(SignUpError::at("name_too_long", "name"));
        }
        if self.local.with_store(|_| ()).is_none() {
            return Err(SignUpError::plain("database_not_ready"));
        }
        if let Some(existing) = self.identity() {
            if !existing.finished() {
                return Err(SignUpError::plain("already_signed_up"));
            }
            // The old device's last entries go first (ADR 0047 §16).
            self.adopt_outbox();
            if self.outbox_status(&existing).sign_up_waits {
                return Err(SignUpError::plain("old_entries_waiting"));
            }
            if !self.retire(&existing) {
                return Err(SignUpError::plain("database_error"));
            }
            *lock(&self.token) = None;
        }

        let mut random = [0u8; 10];
        self.keys
            .random(&mut random)
            .map_err(|_| SignUpError::plain("key_not_made"))?;
        let device_id = keys::uuid_v7(self.now().max(0) as u64, random);
        let key_name = keys::key_name(&device_id);
        let home = match self.keys.create(&key_name) {
            Ok(home) => home,
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The device's key couldn't be made",
                    &[("detail", Value::String(detail))],
                );
                return Err(SignUpError::plain("key_not_made"));
            }
        };
        let forget = |why: &str| {
            if let Err(detail) = self.keys.delete(&key_name, home) {
                self.note(
                    Level::Warn,
                    "A device key from a sign-up that failed couldn't be deleted",
                    &[
                        ("why", Value::String(why.into())),
                        ("detail", Value::String(detail)),
                    ],
                );
            }
        };
        let public = match self.keys.public(&key_name, home) {
            Ok(point) => point,
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The device's public key couldn't be read",
                    &[("detail", Value::String(detail))],
                );
                forget("public_key");
                return Err(SignUpError::plain("key_not_made"));
            }
        };
        let spki = keys::spki(&public);
        let digest = match self.keys.sha256(&spki) {
            Ok(digest) => digest,
            Err(_) => {
                forget("sha256");
                return Err(SignUpError::plain("key_not_made"));
            }
        };
        let fingerprint = keys::fingerprint(&digest);

        let answer = self
            .server
            .enrol(&server::Enrolment {
                code,
                public_key: &keys::spki_base64(&public),
                device_id: &device_id,
                name,
                app_version: &self.version,
                key_protection: home.as_str(),
            })
            .await;
        let enrolled = match answer {
            Ok(enrolled) => enrolled,
            Err(failure) => {
                self.note(
                    Level::Warn,
                    "Sign-up refused or not sent",
                    &[("failure", Value::String(failure.describe()))],
                );
                forget("refused");
                return Err(match failure {
                    Failure::Unreachable(_) | Failure::TimedOut => SignUpError::plain("offline"),
                    Failure::Refused { code: 429, .. } => SignUpError::plain("too_many"),
                    Failure::Refused {
                        code: 422, fields, ..
                    } if fields.iter().any(|f| f == "name") => {
                        SignUpError::at("name_refused", "name")
                    }
                    Failure::Refused { code: 422, .. } => SignUpError::at("code_refused", "code"),
                    _ => SignUpError::plain("server_error"),
                });
            }
        };
        if !enrolled.device_id.eq_ignore_ascii_case(&device_id)
            || enrolled.fingerprint != fingerprint
        {
            self.note(
                Level::Error,
                "The server's sign-up answer names another device or key",
                &[],
            );
            forget("mismatch");
            return Err(SignUpError::plain("server_error"));
        }
        let identity = Identity {
            tenant_id: enrolled.tenant_id.to_ascii_lowercase(),
            device_id,
            key_name,
            key_home: home.as_str().into(),
            name: name.into(),
            fingerprint,
            status: enrolled.status,
            branch: None,
            counter: None,
            offline_until: None,
            signed_up_at: stamp(self.now()),
            finished_at: None,
        };
        if !self.save(&identity) {
            // The server has it as pending; the key stays, but without a
            // record this PC can't use it. An Admin rejects the stray one.
            return Err(SignUpError::plain("database_error"));
        }
        self.note(
            Level::Info,
            "Signed up: waiting for approval",
            &[
                ("device_id", Value::String(identity.device_id.clone())),
                ("store", Value::String(identity.key_home.clone())),
            ],
        );
        Ok(())
    }

    // --- The loop ------------------------------------------------------

    /// Wakes the loop now (after a sign-up).
    pub fn wake(&self) {
        let (flag, signal) = &self.wake;
        *lock(flag) = true;
        signal.notify_all();
    }

    fn sleep(&self, wait: Duration) {
        let (flag, signal) = &self.wake;
        let mut woken = lock(flag);
        if !*woken && !wait.is_zero() {
            woken = match signal.wait_timeout(woken, wait) {
                Ok((guard, _)) => guard,
                Err(poisoned) => poisoned.into_inner().0,
            };
        }
        *woken = false;
    }

    fn backoff(&self, problem: &'static str) -> Duration {
        lock(&self.link).problem = Some(problem);
        let n = self.failures.fetch_add(1, Ordering::SeqCst).min(8);
        let longest = if self.entries_to_send() {
            RETRY_WHILE_WAITING
        } else {
            PULL_EVERY
        };
        (BACKOFF_FIRST * 2u32.pow(n)).min(longest)
    }

    fn settled(&self) {
        self.failures.store(0, Ordering::SeqCst);
        lock(&self.link).problem = None;
    }

    /// One round: a token if needed, the heartbeat, the pull and the escrow
    /// blob. Returns how long to wait before the next.
    pub async fn cycle(&self) -> Duration {
        if self.local.with_store(|_| ()).is_none() {
            return Duration::from_secs(1);
        }
        let Some(identity) = self.identity() else {
            return PULL_EVERY;
        };
        if self.signing_up.load(Ordering::SeqCst) {
            return PULL_EVERY;
        }
        if identity.finished() {
            // Its last entries go by its signature alone (ADR 0039 §4).
            self.adopt_outbox();
            self.push_leftovers(None).await;
            return if self.entries_to_send() {
                RETRY_WHILE_WAITING
            } else {
                PULL_EVERY
            };
        }
        let Some(home) = identity.home() else {
            self.note(Level::Error, "The device's record names no key store", &[]);
            return PULL_EVERY;
        };
        self.sweep_pin_checks(&identity);

        let token = match self.held_token(&identity.device_id) {
            Some(token) => token,
            None => match self.new_token(&identity, home).await {
                Ok(token) => token,
                Err(NoToken::Refused(failure)) => return self.after_failure(&identity, failure),
                Err(NoToken::Unsigned) => return self.backoff("refused"),
            },
        };

        match self.server.device(&token).await {
            Ok(shown) => {
                self.see(Some(&shown.offline_until));
                self.update(&identity.device_id, |id| {
                    id.offline_until = Some(shown.offline_until.clone());
                    id.name = shown.device.name.clone();
                    id.branch = Some(shown.device.branch.clone());
                    id.counter = shown.device.counter.clone();
                });
            }
            Err(failure) => return self.after_failure(&identity, failure),
        }

        // The outbox first, then the pull, whose `accepted_through` says
        // what the server has (ADR 0039 §11).
        if let Err(failure) = self.push_current(&identity, &token).await {
            return self.after_failure(&identity, failure);
        }
        if let Err(wait) = self.pull_all(&identity, &token).await {
            return wait;
        }
        self.settle_from_pull(&identity);
        self.push_leftovers(Some(&identity.device_id)).await;
        self.send_escrow(&identity, &token).await;
        // The PIN key, once, on the loop's own thread (A2-2).
        if let Err(detail) = crate::cashiers::pin_key_for(self, &identity) {
            self.note(
                Level::Warn,
                "The PIN key couldn't be made: tried again next round",
                &[("detail", Value::String(detail))],
            );
        }
        self.settled();
        PULL_EVERY
    }

    fn held_token(&self, device_id: &str) -> Option<Token> {
        let held = lock(&self.token);
        held.as_ref()
            .filter(|held| held.device_id == device_id && held.got.elapsed() < TOKEN_REFRESH)
            .map(|held| held.token.clone())
    }

    /// A token for a call the screens asked for (a PIN sign-in, say): the
    /// one held, else a new one. Only an approved device gets one. A
    /// refusal that says something about the device (401, 403) is acted on
    /// as in the loop.
    pub async fn call_token(&self) -> Result<(Identity, Token), NoToken> {
        let identity = self
            .identity()
            .filter(|id| id.status == STATUS_ACTIVE)
            .ok_or(NoToken::Unsigned)?;
        if let Some(token) = self.held_token(&identity.device_id) {
            return Ok((identity, token));
        }
        let home = identity.home().ok_or(NoToken::Unsigned)?;
        match self.new_token(&identity, home).await {
            Ok(token) => Ok((identity, token)),
            Err(NoToken::Refused(failure)) => {
                if matches!(failure.code(), Some(401 | 403)) {
                    self.after_failure(&identity, failure.clone());
                }
                Err(NoToken::Refused(failure))
            }
            Err(other) => Err(other),
        }
    }

    /// A call the screens made was refused with 401: the device token is
    /// gone (a revoke, say), so the loop finds out why at once.
    pub fn token_refused(&self) {
        *lock(&self.token) = None;
        self.wake();
    }

    async fn new_token(&self, identity: &Identity, home: KeyHome) -> Result<Token, NoToken> {
        let nonce = self
            .server
            .challenge(&identity.tenant_id, &identity.device_id)
            .await
            .map_err(NoToken::Refused)?;
        let message = keys::token_message(&identity.tenant_id, &identity.device_id, &nonce);
        let signature = self
            .keys
            .sha256(message.as_bytes())
            .and_then(|digest| self.keys.sign(&identity.key_name, home, &digest));
        let signature = match signature {
            Ok(signature) => keys::base64url(&signature),
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The device's key couldn't sign a challenge",
                    &[("detail", Value::String(detail))],
                );
                return Err(NoToken::Unsigned);
            }
        };
        match self
            .server
            .token(&identity.tenant_id, &identity.device_id, &nonce, &signature)
            .await
        {
            Ok(issued) => {
                self.see(Some(&issued.offline_until));
                let was_pending = identity.status != STATUS_ACTIVE;
                self.update(&identity.device_id, |id| {
                    id.status = STATUS_ACTIVE.into();
                    id.offline_until = Some(issued.offline_until.clone());
                    id.name = issued.device.name.clone();
                    id.branch = Some(issued.device.branch.clone());
                    id.counter = issued.device.counter.clone();
                });
                if was_pending {
                    self.note(Level::Info, "The device is approved", &[]);
                }
                *lock(&self.token) = Some(Held {
                    device_id: identity.device_id.clone(),
                    token: issued.token.clone(),
                    got: Instant::now(),
                });
                Ok(issued.token)
            }
            Err(failure) => Err(NoToken::Refused(failure)),
        }
    }

    /// What a refusal means for the device, and how long to wait.
    fn after_failure(&self, identity: &Identity, failure: Failure) -> Duration {
        match (failure.code(), failure.status()) {
            (Some(401), _) => {
                // The token was deleted (a revoke) or expired: the next
                // challenge says which. A token refused within a minute of
                // being issued waits instead, so a confused server can't
                // keep the loop asking.
                let fresh = lock(&self.token)
                    .take()
                    .is_some_and(|held| held.got.elapsed() < FRESH_TOKEN);
                if fresh {
                    self.note(Level::Warn, "A new token was refused at once", &[]);
                    self.backoff("refused")
                } else {
                    Duration::ZERO
                }
            }
            (Some(403), Some(STATUS_PENDING)) => {
                self.update(&identity.device_id, |id| id.status = STATUS_PENDING.into());
                self.settled();
                PENDING_EVERY
            }
            (Some(403), Some(status @ (STATUS_REJECTED | STATUS_REVOKED))) => {
                self.finish(identity, status);
                PULL_EVERY
            }
            (Some(403), Some(STATUS_TENANT_INACTIVE)) => {
                *lock(&self.token) = None;
                self.update(&identity.device_id, |id| {
                    id.status = STATUS_TENANT_INACTIVE.into();
                });
                self.settled();
                PULL_EVERY
            }
            _ => {
                let problem = match failure {
                    Failure::Unreachable(_) | Failure::TimedOut => "offline",
                    _ => "refused",
                };
                self.note(
                    Level::Warn,
                    "The server couldn't be used this round",
                    &[("failure", Value::String(failure.describe()))],
                );
                self.backoff(problem)
            }
        }
    }

    /// Revoked or rejected: wipe everything pulled, then record it. A wipe
    /// that fails leaves the record as it was, so the next round tries
    /// again before anything else.
    fn finish(&self, identity: &Identity, status: &str) {
        *lock(&self.token) = None;
        let pin_key = self
            .local
            .with_store(|store| pull::meta(store.connection(), pins::KEY))
            .and_then(Result::ok)
            .flatten();
        let wiped = self
            .local
            .with_store(|store| pull::wipe(store.connection_mut()));
        match wiped {
            Some(Ok(wiped)) => {
                let mut pairs = match serde_json::to_value(&wiped) {
                    Ok(Value::Object(map)) => map,
                    _ => Map::new(),
                };
                pairs.insert("status".into(), Value::String(status.into()));
                (self.log)(
                    Level::Warn,
                    "The device was refused: everything pulled was wiped",
                    pairs,
                );
                let at = stamp(self.now());
                self.update(&identity.device_id, |id| {
                    id.status = status.into();
                    id.finished_at.get_or_insert(at);
                });
                *lock(&self.link) = Link::default();
                self.settled();
                self.delete_pin_key(pin_key.as_deref());
            }
            Some(Err(error)) => self.note(
                Level::Error,
                "The device was refused, but the wipe failed: trying again next round",
                &[("detail", Value::String(error.to_string()))],
            ),
            None => {}
        }
    }

    /// Deletes the PIN key its record names, once its checks are wiped.
    fn delete_pin_key(&self, record: Option<&str>) {
        let Some(key) = record
            .and_then(|text| serde_json::from_str::<crate::cashiers::check::PinKey>(text).ok())
        else {
            return;
        };
        let Some(home) = key.home() else {
            return;
        };
        if let Err(detail) = self.keys.pin_delete(&key.name, home) {
            self.note(
                Level::Warn,
                "The PIN key couldn't be deleted",
                &[("detail", Value::String(detail))],
            );
        }
    }

    async fn pull_all(&self, identity: &Identity, token: &Token) -> Result<(), Duration> {
        for _ in 0..MAX_PAGES {
            let cursor = self
                .local
                .with_store(|store| pull::next_cursor(store.connection()))
                .and_then(Result::ok)
                .flatten();
            let report = self
                .local
                .with_store(|store| {
                    crate::store::outbox::report(store.connection(), &identity.device_id)
                })
                .and_then(Result::ok);
            let outbox = report
                .as_ref()
                .map(|(count, oldest)| (*count, oldest.as_deref()));
            // When the page was asked for: a first page's credit balances
            // were read after it (store::credit).
            let asked_at = stamp(self.now());
            let page = match self.server.pull(token, cursor.as_deref(), outbox).await {
                Ok(page) => page,
                Err(failure) => return Err(self.after_failure(identity, failure)),
            };
            let now = stamp(self.now());
            let write = |level: Level, message: &str, map: Map<String, Value>| {
                (self.log)(level, message, map);
            };
            let applied = self
                .local
                .with_store(|store| store.apply_pull(&page, &asked_at, &now, &write));
            match applied {
                Some(Ok(applied)) if applied.resync || !applied.finished => continue,
                Some(Ok(_)) => {
                    lock(&self.link).last_pull_at = Some(now);
                    return Ok(());
                }
                Some(Err(_)) => return Err(self.backoff("pull_refused")),
                None => return Err(Duration::from_secs(1)),
            }
        }
        self.note(Level::Warn, "A pull didn't end within its page limit", &[]);
        Err(self.backoff("pull_refused"))
    }

    /// Sends the database key's escrow blob when the server names an escrow
    /// key and doesn't list this key as held. Never logs the blob.
    async fn send_escrow(&self, identity: &Identity, token: &Token) {
        let wanted = self.local.with_store(|store| {
            let conn = store.connection();
            let key_id = pull::meta(conn, pull::ESCROW_KEY_ID).ok().flatten()?;
            let held: Vec<String> = pull::meta(conn, pull::ESCROW_STORED)
                .ok()
                .flatten()
                .and_then(|text| serde_json::from_str(&text).ok())
                .unwrap_or_default();
            let db_key_id = store.db_key_id().to_string();
            (!held.iter().any(|id| id.eq_ignore_ascii_case(&db_key_id))).then_some(key_id)
        });
        let Some(Some(escrow_key_id)) = wanted else {
            return;
        };
        let now = stamp(self.now());
        let write = |level: Level, message: &str, map: Map<String, Value>| {
            (self.log)(level, message, map);
        };
        let blob = self
            .local
            .with_store(|store| store.blob_for(&identity.device_id, &escrow_key_id, &now, &write));
        let blob = match blob {
            Some(Ok(Some(blob))) => blob,
            Some(Ok(None)) => {
                if !self.escrow_unbuilt_logged.swap(true, Ordering::SeqCst) {
                    self.note(
                        Level::Warn,
                        "The server names an escrow key this build doesn't carry: the blob waits for a release that does",
                        &[("escrow_id", Value::String(escrow_key_id))],
                    );
                }
                return;
            }
            Some(Err(error)) => {
                self.note(
                    Level::Error,
                    "The escrow blob couldn't be made",
                    &[("detail", Value::String(format!("{error:?}")))],
                );
                return;
            }
            None => return,
        };
        let sent = self
            .server
            .key_escrow(
                token,
                &blob.escrow_key_id,
                &blob.db_key_id,
                &blob.label,
                &blob.blob,
            )
            .await;
        match sent {
            Ok(status) => {
                let _ = self.local.with_store(|store| {
                    store.mark_escrow_sent(&identity.device_id, &blob.escrow_key_id, &now)
                });
                self.note(
                    Level::Info,
                    "The escrow blob reached the server",
                    &[
                        ("escrow_id", Value::String(blob.escrow_key_id.clone())),
                        ("status", Value::String(status)),
                        ("blob_sha256", Value::String(blob.blob_sha256.clone())),
                    ],
                );
            }
            Err(failure) if failure.status() == Some("no_escrow_key") => self.note(
                Level::Warn,
                "The server has no escrow key yet: the blob is kept and sent again at the next pull",
                &[("escrow_id", Value::String(blob.escrow_key_id.clone()))],
            ),
            Err(failure) => self.note(
                Level::Warn,
                "The escrow blob wasn't stored: sent again at the next pull",
                &[("failure", Value::String(failure.describe()))],
            ),
        }
    }
}

/// Runs the loop on its own thread for as long as the app runs.
pub fn start(device: Arc<Device>) {
    std::thread::spawn(move || loop {
        let wait = tauri::async_runtime::block_on(device.cycle());
        device.sleep(wait);
    });
}

/// The device's state, for the screens.
#[tauri::command]
pub fn device_status(device: tauri::State<'_, Arc<Device>>) -> DeviceStatus {
    device.status()
}

/// Signs this PC up with a code from the back office.
#[tauri::command]
pub async fn device_sign_up(
    code: String,
    name: String,
    device: tauri::State<'_, Arc<Device>>,
) -> Result<DeviceStatus, SignUpError> {
    let device = Arc::clone(&device);
    device.sign_up(&code, &name).await
}

#[cfg(test)]
pub(crate) mod tests;
