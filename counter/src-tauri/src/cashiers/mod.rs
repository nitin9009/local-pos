//! Cashiers at the counter (A2-2, ADR 0023): PIN sign-in, online and
//! offline, the session, the cashier's own PIN change and signing out.
//!
//! - **Online first.** A sign-in goes to the server (`POST
//!   /counter/sessions`) whenever it can be reached; its answer decides,
//!   lockouts included. Only when the server can't be reached (no network,
//!   a timeout, or the server failing with a 5xx) is the offline check used.
//! - **The offline check** (`check`) is made after each online sign-in that
//!   doesn't need a PIN change, with that sign-in's counter permissions and
//!   limits. It is used only for a cashier who signed in online here within
//!   7 days, while the lease is valid (ADR 0023 §6).
//! - **Offline lockouts** (`lockout`): 5 wrong PINs in a row lock a
//!   cashier offline until an online sign-in, kept in the encrypted
//!   database; 10 failures in 15 minutes pause the device, on the
//!   monotonic clock.
//! - **PIN changes come only from the server:** a session that must change
//!   its PIN needs the server, and so does any change.
//! - **Wipes:** every check on a revoke or rejection (`device`) and when
//!   the lease runs out; one cashier's when the pull drops them or changes
//!   their `pin_version`, or after 7 days (`store::pins`).
//! - Offline failures, locks and sessions wait in `pin_events` for the push
//!   (A6). Never logged or stored: a PIN, a session token or a verifier.

pub mod check;
pub mod lockout;

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

use serde::Serialize;
use serde_json::{json, Value};

use crate::device::keys::{self, KeyHome};
use crate::device::lease::Lease;
use crate::device::server::{Described, Failure, SessionToken, Token};
use crate::device::{Device, Identity, NoToken};
use crate::log::Level;
use crate::store::pins::{self, LockoutRow};
use crate::store::pull;
use check::{Argon, PinKey, Salted};
use lockout::Gate;

/// How often an online session's heartbeat may reach the server: the
/// server writes its activity at most every 30 seconds anyway.
pub const HEARTBEAT_EVERY: Duration = Duration::from_secs(30);
/// An offline session's idle limit (ADR 0023 §3: 5 minutes; the server's
/// answer sets an online one's).
pub const OFFLINE_IDLE: Duration = Duration::from_secs(5 * 60);
/// A session ends 12 hours after it began, counted on the device.
pub const MOST_LENGTH: Duration = Duration::from_secs(12 * 60 * 60);
/// The longest PIN the server accepts.
pub const PIN_MAX: usize = 16;

/// A cashier on the sign-in list.
#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct CashierRow {
    pub membership_id: String,
    pub name: String,
    pub has_pin: bool,
    /// Whether they can sign in here while the server can't be reached.
    pub offline_ready: bool,
}

/// The signed-in cashier, for the screens: never the session token.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct SessionView {
    pub membership_id: String,
    pub name: String,
    pub online: bool,
    pub must_change: bool,
    pub permissions: Vec<String>,
    pub limits: Value,
    pub idle_seconds: u64,
}

/// What the screens show.
#[derive(Debug, Clone, Serialize, PartialEq)]
pub struct Desk {
    /// Only an approved device signs cashiers in.
    pub available: bool,
    pub cashiers: Vec<CashierRow>,
    pub session: Option<SessionView>,
}

/// Why something was refused, by a key the screens translate.
#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct Refusal {
    pub refused: &'static str,
    /// Minutes to wait, for a lock or a pause.
    pub minutes: Option<u64>,
    /// The field it belongs under, if any.
    pub field: Option<&'static str>,
    /// The server's own sentence (a PIN rule, say), already translated by
    /// the server.
    pub message: Option<String>,
}

impl Refusal {
    fn plain(refused: &'static str) -> Self {
        Self {
            refused,
            minutes: None,
            field: None,
            message: None,
        }
    }

    fn at(refused: &'static str, field: &'static str) -> Self {
        Self {
            field: Some(field),
            ..Self::plain(refused)
        }
    }

    fn wait(refused: &'static str, seconds: u64) -> Self {
        Self {
            minutes: Some(seconds.div_ceil(60).max(1)),
            ..Self::plain(refused)
        }
    }
}

struct Session {
    view: SessionView,
    device_id: String,
    token: Option<SessionToken>,
    started: Duration,
    touched: Duration,
    beat: Duration,
}

pub struct Cashiers {
    device: Arc<Device>,
    mono: Box<dyn Fn() -> Duration + Send + Sync>,
    gate: Mutex<Option<Gate>>,
    session: Mutex<Option<Session>>,
    busy: AtomicBool,
    argon: Argon,
}

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    match mutex.lock() {
        Ok(guard) => guard,
        Err(poisoned) => poisoned.into_inner(),
    }
}

/// A UUID as the server writes it.
fn is_id(text: &str) -> bool {
    text.len() == 36
        && text.char_indices().all(|(i, c)| match i {
            8 | 13 | 18 | 23 => c == '-',
            _ => c.is_ascii_hexdigit(),
        })
}

/// The server can't be used for this: offline, or failing on its side.
fn unreachable(failure: &Failure) -> bool {
    match failure {
        Failure::Unreachable(_) | Failure::TimedOut | Failure::Unreadable => true,
        Failure::Refused { code, .. } => *code >= 500,
    }
}

/// A refusal the server is known to give: the word the log names it by,
/// and what the screens say.
fn known_refusal(failure: &Failure) -> Option<(&'static str, Refusal)> {
    let retry = match failure {
        Failure::Refused { retry_after, .. } => retry_after.unwrap_or(60),
        _ => 60,
    };
    match (failure.code(), failure.status()) {
        (_, Some("failed")) | (Some(422), None) => {
            Some(("wrong_pin", Refusal::at("failed", "pin")))
        }
        (_, Some("locked")) => Some(("locked", Refusal::wait("locked", retry))),
        (_, Some("paused")) | (Some(429), _) => Some(("paused", Refusal::wait("paused", retry))),
        (_, Some("temporary_expired")) => {
            Some(("temporary_expired", Refusal::at("temporary_expired", "pin")))
        }
        (Some(403), _) => Some(("device_refused", Refusal::plain("device_not_ready"))),
        _ => None,
    }
}

/// Why a sign-in went to the offline check, for the log: no answer, a
/// timeout, a 5xx with its status, or an answer that couldn't be read.
pub(crate) fn offline_reason(failure: &Failure) -> (&'static str, Option<u16>) {
    match failure {
        Failure::TimedOut => ("timeout", None),
        Failure::Refused { code, .. } => ("server_error", Some(*code)),
        Failure::Unreadable => ("unreadable", None),
        Failure::Unreachable(_) => ("no_answer", None),
    }
}

/// The counter permissions and limits an offline session carries (A7-1a):
/// the pull's, when it brought them after this cashier's last online
/// sign-in here, else that sign-in's. A right taken away since that
/// sign-in is then gone offline from the next pull.
pub(crate) fn offline_rights(
    check: &pins::Check,
    pulled: Option<(String, String, String)>,
) -> (Vec<String>, Value) {
    let signed_in = crate::log::timestamp(check.online_at_ms).1;
    let (permissions, limits) = match &pulled {
        Some((permissions, limits, at)) if *at > signed_in => (permissions, limits),
        _ => (&check.permissions, &check.limits),
    };
    (
        serde_json::from_str(permissions).unwrap_or_default(),
        serde_json::from_str(limits).unwrap_or(Value::Null),
    )
}

/// A PIN's bytes are overwritten once used: cleared, then filled with
/// zeros in the same buffer (its capacity doesn't change). Best effort:
/// the screens' copy is theirs.
pub fn wipe_pin(pin: &mut String) {
    let len = pin.len();
    pin.clear();
    pin.extend(std::iter::repeat_n('\0', len));
    std::hint::black_box(&*pin);
    pin.clear();
}

impl Cashiers {
    pub fn new(device: Arc<Device>, mono: Box<dyn Fn() -> Duration + Send + Sync>) -> Self {
        Self {
            device,
            mono,
            gate: Mutex::new(None),
            session: Mutex::new(None),
            busy: AtomicBool::new(false),
            argon: check::ARGON,
        }
    }

    /// Another Argon2id cost for new checks (tests: a light one).
    pub fn with_argon(mut self, argon: Argon) -> Self {
        self.argon = argon;
        self
    }

    fn now(&self) -> Duration {
        (self.mono)()
    }

    fn note(&self, level: Level, message: &str, pairs: &[(&str, Value)]) {
        self.device.note(level, message, pairs);
    }

    fn active(&self) -> Option<Identity> {
        self.device
            .identity()
            .filter(|id| id.status == crate::device::STATUS_ACTIVE)
    }

    // --- The screens' view ---------------------------------------------

    /// The sign-in list and the signed-in cashier, after the idle and
    /// 12-hour limits.
    pub async fn desk(&self) -> Desk {
        let session = self.current().await;
        let available = self.active().is_some();
        let cashiers = if available {
            self.device
                .local()
                .with_store(|store| pins::cashier_rows(store.connection()))
                .and_then(Result::ok)
                .unwrap_or_default()
        } else {
            vec![]
        };
        Desk {
            available,
            cashiers,
            session,
        }
    }

    /// The signed-in cashier, if their session is still open. A session
    /// past its idle or 12-hour limit, or on a device that is no longer
    /// approved, ends here.
    pub async fn current(&self) -> Option<SessionView> {
        let now = self.now();
        let ending = {
            let held = lock(&self.session);
            let session = held.as_ref()?;
            let idle = Duration::from_secs(session.view.idle_seconds);
            match self.active() {
                Some(id) if id.device_id == session.device_id => {
                    if now.saturating_sub(session.started) >= MOST_LENGTH {
                        Some("expired")
                    } else if now.saturating_sub(session.touched) >= idle {
                        Some("idle")
                    } else {
                        None
                    }
                }
                _ => Some("device"),
            }
        };
        match ending {
            None => lock(&self.session).as_ref().map(|s| s.view.clone()),
            Some(reason) => {
                self.end(reason).await;
                None
            }
        }
    }

    /// The cashier did something: the idle time starts again. An online
    /// session's heartbeat goes to the server at most every 30 seconds; if
    /// the server has ended it, it ends here too.
    pub async fn touch(&self) -> Option<SessionView> {
        self.current().await?;
        let now = self.now();
        let beat = {
            let mut held = lock(&self.session);
            let session = held.as_mut()?;
            session.touched = now;
            match &session.token {
                Some(token) if now.saturating_sub(session.beat) >= HEARTBEAT_EVERY => {
                    session.beat = now;
                    Some(token.clone())
                }
                _ => None,
            }
        };
        if let Some(session_token) = beat {
            if let Ok((_, token)) = self.device.call_token().await {
                match self
                    .device
                    .server()
                    .counter_session(&token, &session_token)
                    .await
                {
                    Ok(described) => self.refresh(&described),
                    Err(failure) => self.after_session_failure(&failure).await,
                }
            }
        }
        lock(&self.session).as_ref().map(|s| s.view.clone())
    }

    /// A bill for a return, found online (A7-1a): the signed-in cashier's
    /// session token with the device's. Refused as `needs_online` for an
    /// offline session, `offline` without an answer, `not_found` (422,
    /// with the server's sentence), `not_allowed` (403), `session_ended`
    /// (401), or what else the server is known to say. What was typed is
    /// never logged.
    pub async fn return_bill(&self, number: &str) -> Result<Value, Refusal> {
        let session_token = lock(&self.session)
            .as_ref()
            .and_then(|s| s.token.clone())
            .ok_or(Refusal::plain("needs_online"))?;
        let (_, token) = match self.device.call_token().await {
            Ok(pair) => pair,
            Err(NoToken::Refused(failure)) if unreachable(&failure) => {
                return Err(Refusal::plain("offline"));
            }
            Err(_) => return Err(Refusal::plain("device_not_ready")),
        };
        match self
            .device
            .server()
            .counter_return_bill(&token, &session_token, number)
            .await
        {
            Ok(bill) => Ok(bill),
            Err(failure) if unreachable(&failure) => Err(Refusal::plain("offline")),
            Err(failure) => Err(match (failure.code(), &failure) {
                (Some(422), Failure::Refused { message, .. }) => Refusal {
                    message: message.clone(),
                    ..Refusal::at("not_found", "number")
                },
                (Some(403), _) if failure.status() == Some("not_allowed") => {
                    Refusal::plain("not_allowed")
                }
                (Some(401), _) => {
                    self.after_session_failure(&failure).await;
                    Refusal::plain("session_ended")
                }
                _ => known_refusal(&failure)
                    .map(|(_, refusal)| refusal)
                    .unwrap_or_else(|| {
                        self.note(
                            Level::Warn,
                            "A bill for a return couldn't be found online",
                            &[("failure", Value::String(failure.describe()))],
                        );
                        Refusal::plain("server_error")
                    }),
            }),
        }
    }

    fn refresh(&self, described: &Described) {
        if let Some(session) = lock(&self.session).as_mut() {
            session.view.must_change = described.session.must_change;
            session.view.permissions = described.permissions.clone();
            session.view.limits = described.limits.clone();
            session.view.idle_seconds = described.session.idle_seconds;
        }
    }

    /// A session call refused: 401 `session` means the server ended it; a
    /// plain 401 means the device token went (the loop finds out why).
    async fn after_session_failure(&self, failure: &Failure) {
        match (failure.code(), failure.status()) {
            (Some(401), Some("session")) => {
                lock(&self.session).take();
                self.note(Level::Info, "The server ended the cashier's session", &[]);
            }
            (Some(401), _) => self.device.token_refused(),
            _ => {}
        }
    }

    // --- Signing in ----------------------------------------------------

    /// Signs a cashier in with their PIN: online if the server can be
    /// reached, else by the offline check.
    pub async fn sign_in(&self, membership_id: &str, pin: &str) -> Result<SessionView, Refusal> {
        if self.busy.swap(true, Ordering::SeqCst) {
            return Err(Refusal::plain("busy"));
        }
        let result = self.sign_in_now(membership_id, pin).await;
        self.busy.store(false, Ordering::SeqCst);
        result
    }

    async fn sign_in_now(&self, membership_id: &str, pin: &str) -> Result<SessionView, Refusal> {
        let id = membership_id.trim().to_ascii_lowercase();
        if pin.is_empty() {
            return Err(Refusal::at("pin_required", "pin"));
        }
        if !is_id(&id) || pin.chars().count() > PIN_MAX {
            return Err(Refusal::at("failed", "pin"));
        }
        if self.current().await.is_some() {
            return Err(Refusal::plain("signed_in"));
        }
        if self.active().is_none() {
            return Err(Refusal::plain("device_not_ready"));
        }

        // Twice at most: a device token refused at once (401) is replaced.
        for _ in 0..2 {
            let (identity, token) = match self.device.call_token().await {
                Ok(pair) => pair,
                Err(NoToken::Refused(failure)) if unreachable(&failure) => {
                    self.going_offline(&id, &failure);
                    return self.offline(&id, pin).await;
                }
                Err(NoToken::Refused(_)) | Err(NoToken::Unsigned) => {
                    return Err(Refusal::plain("device_not_ready"));
                }
            };
            match self.device.server().counter_sign_in(&token, &id, pin).await {
                Ok(opened) => {
                    return Ok(self
                        .opened(&identity, &token, opened.token, opened.described, pin)
                        .await);
                }
                Err(failure) if unreachable(&failure) => {
                    self.going_offline(&id, &failure);
                    return self.offline(&id, pin).await;
                }
                Err(failure) if failure.code() == Some(401) => self.device.token_refused(),
                Err(failure) => return Err(self.refused(&id, &failure)),
            }
        }
        Err(Refusal::plain("server_error"))
    }

    /// Logs why a sign-in goes to the offline check: no answer, a timeout,
    /// a 5xx (with its status) or an answer it couldn't read. Never the PIN.
    fn going_offline(&self, id: &str, failure: &Failure) {
        let (reason, status) = offline_reason(failure);
        let mut pairs = vec![
            ("membership_id", Value::String(id.to_string())),
            ("reason", Value::String(reason.into())),
        ];
        if let Some(status) = status {
            pairs.push(("http_status", Value::from(status)));
        }
        self.note(
            Level::Info,
            "A PIN sign-in went to the offline check",
            &pairs,
        );
    }

    /// The server's refusal of a sign-in, as the screens say it. A known one
    /// is logged by its word only (`wrong_pin`, `locked`…), never the PIN.
    fn refused(&self, id: &str, failure: &Failure) -> Refusal {
        let Some((word, refusal)) = known_refusal(failure) else {
            return self.unexpected(failure);
        };
        let mut pairs = vec![
            ("membership_id", Value::String(id.to_string())),
            ("refused", Value::String(word.into())),
        ];
        if let Some(code) = failure.code() {
            pairs.push(("http_status", Value::from(code)));
        }
        self.note(Level::Info, "The server refused a PIN sign-in", &pairs);
        refusal
    }

    /// A refusal this app doesn't know: logged in full (never a body).
    fn unexpected(&self, failure: &Failure) -> Refusal {
        self.note(
            Level::Warn,
            "A PIN sign-in was refused unexpectedly",
            &[("failure", Value::String(failure.describe()))],
        );
        Refusal::plain("server_error")
    }

    /// An online sign-in: the session, the local lockout cleared (the
    /// server's state decides), and a fresh offline check.
    async fn opened(
        &self,
        identity: &Identity,
        token: &Token,
        session_token: SessionToken,
        described: Described,
        pin: &str,
    ) -> SessionView {
        let id = described.session.membership_id.to_ascii_lowercase();
        let _ = self
            .device
            .local()
            .with_store(|store| pins::clear_lockout(store.connection(), &id));
        if !described.session.must_change {
            self.keep_check(identity, token, &id, pin, &described).await;
        }
        let now = self.now();
        let view = SessionView {
            membership_id: id.clone(),
            name: described.session.name.clone(),
            online: true,
            must_change: described.session.must_change,
            permissions: described.permissions.clone(),
            limits: described.limits.clone(),
            idle_seconds: described.session.idle_seconds.max(60),
        };
        *lock(&self.session) = Some(Session {
            view: view.clone(),
            device_id: identity.device_id.clone(),
            token: Some(session_token),
            started: now,
            touched: now,
            beat: now,
        });
        self.note(
            Level::Info,
            "A cashier signed in online",
            &[("membership_id", Value::String(id))],
        );
        view
    }

    /// Makes and stores the offline check for this PIN. Trouble is logged;
    /// the online sign-in stands either way.
    async fn keep_check(
        &self,
        identity: &Identity,
        token: &Token,
        id: &str,
        pin: &str,
        described: &Described,
    ) {
        let version = match self.device.server().counter_cashiers(token).await {
            Ok(list) => list
                .into_iter()
                .find(|c| c.membership_id.eq_ignore_ascii_case(id))
                .and_then(|c| c.pin_version),
            Err(_) => self
                .device
                .local()
                .with_store(|store| pins::pulled_pin_version(store.connection(), id))
                .and_then(Result::ok)
                .flatten(),
        };
        let Some(version) = version else {
            self.note(
                Level::Warn,
                "No PIN version for the cashier: no offline check kept",
                &[],
            );
            return;
        };
        let made = self.make_check(identity, id, pin).await;
        let (verifier, salt, argon) = match made {
            Ok(parts) => parts,
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The offline PIN check couldn't be made",
                    &[("detail", Value::String(detail))],
                );
                return;
            }
        };
        let row = pins::Check {
            membership_id: id.to_string(),
            pin_version: version,
            verifier: check::encode(&verifier),
            salt: salt.map(|s| check::encode(&s)),
            argon: argon.map(Argon::to_text),
            online_at_ms: self.device.now(),
            permissions: Value::from(described.permissions.clone()).to_string(),
            limits: described.limits.to_string(),
        };
        let saved = self
            .device
            .local()
            .with_store(|store| pins::save_check(store.connection(), &row));
        if !matches!(saved, Some(Ok(()))) {
            self.note(Level::Error, "The offline PIN check couldn't be saved", &[]);
        }
    }

    /// The verifier, with a new salt on a software-key PC. Runs off the
    /// async threads: Argon2id takes a quarter of a second.
    async fn make_check(
        &self,
        identity: &Identity,
        id: &str,
        pin: &str,
    ) -> Result<([u8; 32], Option<[u8; check::SALT_BYTES]>, Option<Argon>), String> {
        let key = {
            let device = Arc::clone(&self.device);
            let identity = identity.clone();
            tauri::async_runtime::spawn_blocking(move || pin_key_for(&device, &identity))
                .await
                .map_err(|e| format!("the PIN key's thread failed: {e}"))??
        };
        let software = key.home() == Some(KeyHome::Software);
        let salt = if software {
            let mut salt = [0u8; check::SALT_BYTES];
            self.device.keys().random(&mut salt)?;
            Some(salt)
        } else {
            None
        };
        let argon = software.then_some(self.argon);
        let verifier = self
            .verify_off_thread(key, id, pin, salt.map(|s| s.to_vec()), argon)
            .await?;
        Ok((verifier, salt, argon))
    }

    async fn verify_off_thread(
        &self,
        key: PinKey,
        id: &str,
        pin: &str,
        salt: Option<Vec<u8>>,
        argon: Option<Argon>,
    ) -> Result<[u8; 32], String> {
        let device = Arc::clone(&self.device);
        let id = id.to_string();
        let mut pin = pin.to_string();
        let work = move || {
            let salted = match (&salt, argon) {
                (Some(salt), Some(cost)) => Salted::Argon(salt, cost),
                _ => Salted::Plain,
            };
            let verifier = check::verifier(device.keys(), &key, &id, &pin, salted);
            wipe_pin(&mut pin);
            verifier
        };
        tauri::async_runtime::spawn_blocking(work)
            .await
            .map_err(|e| format!("the check's thread failed: {e}"))?
    }

    /// The offline sign-in (ADR 0023 §6).
    async fn offline(&self, id: &str, pin: &str) -> Result<SessionView, Refusal> {
        // Refused before the PIN is checked: logged by its word alone, as
        // the screen shows it (A6-2). A wrong PIN is logged where it counts.
        let before_check = |refusal: Refusal| -> Result<SessionView, Refusal> {
            self.note(
                Level::Info,
                "The offline check refused a PIN sign-in before checking the PIN",
                &[
                    ("membership_id", Value::String(id.to_string())),
                    ("reason", Value::String(refusal.refused.into())),
                ],
            );
            Err(refusal)
        };
        let Some(identity) = self.active() else {
            return before_check(Refusal::plain("device_not_ready"));
        };
        let (lease, _) = self.device.lease_now(&identity);
        self.device.sweep_pin_checks(&identity);
        match lease {
            Lease::Valid => {}
            Lease::Expired => return before_check(Refusal::plain("lease_expired")),
            Lease::ClockBehind => return before_check(Refusal::plain("clock_behind")),
            Lease::None => return before_check(Refusal::plain("offline")),
        }
        let now = self.now();
        let local = self.device.local();

        // The device's pause, the check and the cashier's lock.
        let ready = local.with_store(|store| -> rusqlite::Result<Result<_, Refusal>> {
            let conn = store.connection();
            let mut gate = lock(&self.gate);
            if gate.is_none() {
                let (failures, paused) = pins::window(conn)?;
                *gate = Some(Gate::restore(now, failures, paused));
            }
            let gate = gate.as_mut().expect("restored above");
            if let Some(secs) = gate.paused(now) {
                return Ok(Err(Refusal::wait("paused", secs)));
            }
            pins::save_window(conn, gate.failures(now), gate.is_paused())?;
            let Some(row) = pins::check_for(conn, id)? else {
                return Ok(Err(Refusal::plain("needs_online")));
            };
            if pins::lockout_for(conn, id)?.locked {
                return Ok(Err(Refusal::plain("locked_offline")));
            }
            let key: Option<PinKey> =
                pull::meta(conn, pins::KEY)?.and_then(|text| serde_json::from_str(&text).ok());
            let pulled = pins::pulled_rights(conn, id)?;
            Ok(Ok((row, key, pulled)))
        });
        let (row, key, pulled) = match ready {
            Some(Ok(Ok(found))) => found,
            Some(Ok(Err(refusal))) => return before_check(refusal),
            Some(Err(error)) => {
                self.note(
                    Level::Error,
                    "The offline PIN check couldn't be read",
                    &[("detail", Value::String(error.to_string()))],
                );
                return Err(Refusal::plain("server_error"));
            }
            None => return Err(Refusal::plain("device_not_ready")),
        };
        let Some(key) = key.filter(|k| k.name == keys::pin_key_name(&identity.device_id)) else {
            return before_check(Refusal::plain("needs_online"));
        };
        let salt = row.salt.as_deref().and_then(check::decode);
        let argon = row.argon.as_deref().and_then(Argon::parse);
        let expected = check::decode(&row.verifier);
        let (salt, argon, expected) = match (row.salt.is_some(), salt, argon, expected) {
            (false, None, None, Some(expected)) => (None, None, expected),
            (true, Some(salt), Some(argon), Some(expected)) => (Some(salt), Some(argon), expected),
            _ => {
                // A damaged row: it can't be used, so it goes.
                let _ = local.with_store(|store| pins::forget_check(store.connection(), id));
                self.note(Level::Error, "A damaged offline PIN check was wiped", &[]);
                return Err(Refusal::plain("needs_online"));
            }
        };
        let verifier = match self.verify_off_thread(key, id, pin, salt, argon).await {
            Ok(verifier) => verifier,
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The offline PIN check couldn't be worked out",
                    &[("detail", Value::String(detail))],
                );
                return Err(Refusal::plain("server_error"));
            }
        };

        let now = self.now();
        let matched = check::same(&verifier, &expected);
        let device_time = crate::log::timestamp(self.device.now()).1;
        let outcome = local.with_store(|store| -> rusqlite::Result<Result<(), Refusal>> {
            let conn = store.connection();
            let mut gate = lock(&self.gate);
            let gate = gate.get_or_insert_with(Gate::default);
            let mut lockout: LockoutRow = pins::lockout_for(conn, id)?;
            if matched {
                gate.succeeded_offline(&mut lockout);
                pins::save_lockout(conn, id, &lockout)?;
                pins::record_event(
                    conn,
                    &self.event_id(),
                    "session_started_offline",
                    id,
                    &device_time,
                    &json!({}),
                )?;
                return Ok(Ok(()));
            }
            let failed = gate.failed(&mut lockout, now);
            pins::save_lockout(conn, id, &lockout)?;
            pins::save_window(conn, gate.failures(now), gate.is_paused())?;
            pins::record_event(
                conn,
                &self.event_id(),
                "pin_failed_offline",
                id,
                &device_time,
                &json!({}),
            )?;
            if failed.locked {
                pins::record_event(
                    conn,
                    &self.event_id(),
                    "pin_locked_offline",
                    id,
                    &device_time,
                    &json!({ "until": "online" }),
                )?;
            }
            self.note(
                Level::Info,
                "Offline PIN sign-in failed",
                &[
                    ("locked", Value::Bool(failed.locked)),
                    ("paused", Value::Bool(failed.paused)),
                ],
            );
            Ok(Err(if failed.locked {
                Refusal::plain("locked_offline")
            } else if failed.paused {
                Refusal::wait("paused", lockout::PAUSE.as_secs())
            } else {
                Refusal::at("failed", "pin")
            }))
        });
        match outcome {
            Some(Ok(Ok(()))) => {}
            Some(Ok(Err(refusal))) => return Err(refusal),
            _ => return Err(Refusal::plain("server_error")),
        }

        let (permissions, limits) = offline_rights(&row, pulled);
        let view = SessionView {
            membership_id: id.to_string(),
            name: self.pulled_name(id),
            online: false,
            must_change: false,
            permissions,
            limits,
            idle_seconds: OFFLINE_IDLE.as_secs(),
        };
        *lock(&self.session) = Some(Session {
            view: view.clone(),
            device_id: identity.device_id.clone(),
            token: None,
            started: now,
            touched: now,
            beat: now,
        });
        self.note(
            Level::Info,
            "A cashier signed in offline",
            &[("membership_id", Value::String(id.to_string()))],
        );
        Ok(view)
    }

    fn pulled_name(&self, id: &str) -> String {
        self.device
            .local()
            .with_store(|store| pins::pulled_name(store.connection(), id))
            .and_then(Result::ok)
            .flatten()
            .unwrap_or_default()
    }

    fn event_id(&self) -> String {
        let mut random = [0u8; 10];
        let _ = self.device.keys().random(&mut random);
        keys::uuid_v7(self.device.now().max(0) as u64, random)
    }

    // --- The PIN change and signing out ----------------------------------

    /// The cashier's own PIN change: online only, through the server.
    pub async fn change_pin(
        &self,
        current_pin: &str,
        new_pin: &str,
    ) -> Result<SessionView, Refusal> {
        if current_pin.is_empty() {
            return Err(Refusal::at("pin_required", "current_pin"));
        }
        if new_pin.is_empty() {
            return Err(Refusal::at("pin_required", "new_pin"));
        }
        if current_pin.chars().count() > PIN_MAX || new_pin.chars().count() > PIN_MAX {
            return Err(Refusal::at("pin_too_long", "new_pin"));
        }
        self.current()
            .await
            .ok_or(Refusal::plain("session_ended"))?;
        let session_token = lock(&self.session)
            .as_ref()
            .and_then(|s| s.token.clone())
            .ok_or(Refusal::plain("needs_online"))?;
        let (identity, token) = match self.device.call_token().await {
            Ok(pair) => pair,
            Err(NoToken::Refused(failure)) if unreachable(&failure) => {
                return Err(Refusal::plain("offline"));
            }
            Err(_) => return Err(Refusal::plain("device_not_ready")),
        };
        let server = self.device.server();
        match server
            .counter_change_pin(&token, &session_token, current_pin, new_pin)
            .await
        {
            Ok(()) => {}
            Err(failure) if unreachable(&failure) => return Err(Refusal::plain("offline")),
            Err(failure) => {
                return Err(match (failure.code(), &failure) {
                    (
                        Some(422),
                        Failure::Refused {
                            fields, message, ..
                        },
                    ) => {
                        let field = if fields.iter().any(|f| f == "current_pin") {
                            "current_pin"
                        } else {
                            "new_pin"
                        };
                        Refusal {
                            message: message.clone(),
                            ..Refusal::at("pin_refused", field)
                        }
                    }
                    (Some(401), _) => {
                        self.after_session_failure(&failure).await;
                        Refusal::plain("session_ended")
                    }
                    _ => known_refusal(&failure)
                        .map(|(_, refusal)| refusal)
                        .unwrap_or_else(|| self.unexpected(&failure)),
                });
            }
        }
        let described = match server.counter_session(&token, &session_token).await {
            Ok(described) => described,
            Err(failure) => {
                self.after_session_failure(&failure).await;
                return Err(Refusal::plain("session_ended"));
            }
        };
        self.refresh(&described);
        let id = described.session.membership_id.to_ascii_lowercase();
        self.keep_check(&identity, &token, &id, new_pin, &described)
            .await;
        self.note(Level::Info, "A cashier changed their PIN", &[]);
        lock(&self.session)
            .as_ref()
            .map(|s| s.view.clone())
            .ok_or(Refusal::plain("session_ended"))
    }

    /// Signs the cashier out (`signed_out`), or ends the session for a
    /// limit (`idle`, `expired`) or because the device is no longer
    /// approved (`device`).
    pub async fn end(&self, reason: &str) {
        let Some(session) = lock(&self.session).take() else {
            return;
        };
        match session.token {
            Some(session_token) => {
                // Told in the background: with the network down, the screen
                // shouldn't wait for the connection to time out. The server
                // ends an idle session by itself anyway.
                if reason != "device" {
                    let device = Arc::clone(&self.device);
                    tauri::async_runtime::spawn(async move {
                        if let Ok((_, token)) = device.call_token().await {
                            let _ = device
                                .server()
                                .counter_sign_out(&token, &session_token)
                                .await;
                        }
                    });
                }
            }
            None => {
                let device_time = crate::log::timestamp(self.device.now()).1;
                let id = session.view.membership_id.clone();
                let event_id = self.event_id();
                let _ = self.device.local().with_store(|store| {
                    pins::record_event(
                        store.connection(),
                        &event_id,
                        "session_ended_offline",
                        &id,
                        &device_time,
                        &json!({ "reason": reason }),
                    )
                });
            }
        }
        self.note(
            Level::Info,
            "A cashier's session ended",
            &[("reason", Value::String(reason.into()))],
        );
    }
}

/// The device's PIN key, in the same store as the device key: made by the
/// device loop once the device is approved (so the first sign-in doesn't
/// wait for a TPM to make an RSA key, which can take seconds), or at the
/// first online sign-in if that comes first. Blocking: call it off the
/// async threads.
pub fn pin_key_for(device: &Device, identity: &Identity) -> Result<PinKey, String> {
    let _making = lock(device.pin_key_lock());
    let name = keys::pin_key_name(&identity.device_id);
    let recorded: Option<PinKey> = device
        .local()
        .with_store(|store| pull::meta(store.connection(), pins::KEY))
        .and_then(Result::ok)
        .flatten()
        .and_then(|text| serde_json::from_str(&text).ok());
    if let Some(key) = recorded.filter(|key| key.name == name) {
        return Ok(key);
    }
    let home: KeyHome = identity
        .home()
        .ok_or("the device's record names no key store")?;
    // A key left by an attempt whose record wasn't saved.
    let _ = device.keys().pin_delete(&name, home);
    let (alg, why) = device.keys().pin_create(&name, home)?;
    let key = PinKey {
        name,
        home: home.as_str().into(),
        alg: alg.as_str().into(),
    };
    let text = serde_json::to_string(&key).expect("a PIN key record serialises");
    device
        .local()
        .with_store(|store| pull::set_meta(store.connection(), pins::KEY, &text))
        .ok_or("the database isn't open")?
        .map_err(|e| e.to_string())?;
    device.note(
        Level::Info,
        "The PIN key was made",
        &[
            ("store", Value::String(key.home.clone())),
            ("function", Value::String(key.alg.clone())),
            (
                "hmac_refused",
                why.map(Value::String).unwrap_or(Value::Null),
            ),
        ],
    );
    Ok(key)
}

// --- Commands --------------------------------------------------------------
//
// Async commands that borrow state answer a Result; those that never fail
// still name `Refusal` as their error.

/// The sign-in list and the signed-in cashier.
#[tauri::command]
pub async fn cashier_desk(cashiers: tauri::State<'_, Arc<Cashiers>>) -> Result<Desk, Refusal> {
    let cashiers = Arc::clone(&cashiers);
    Ok(cashiers.desk().await)
}

/// A PIN sign-in. The PIN is never logged.
#[tauri::command]
pub async fn cashier_sign_in(
    membership_id: String,
    mut pin: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
) -> Result<SessionView, Refusal> {
    let cashiers = Arc::clone(&cashiers);
    let result = cashiers.sign_in(&membership_id, &pin).await;
    wipe_pin(&mut pin);
    result
}

/// The cashier did something: the idle time starts again.
#[tauri::command]
pub async fn cashier_touch(
    cashiers: tauri::State<'_, Arc<Cashiers>>,
) -> Result<Option<SessionView>, Refusal> {
    let cashiers = Arc::clone(&cashiers);
    Ok(cashiers.touch().await)
}

/// The cashier's own PIN change, through the server.
#[tauri::command]
pub async fn cashier_change_pin(
    mut current_pin: String,
    mut new_pin: String,
    cashiers: tauri::State<'_, Arc<Cashiers>>,
) -> Result<SessionView, Refusal> {
    let cashiers = Arc::clone(&cashiers);
    let result = cashiers.change_pin(&current_pin, &new_pin).await;
    wipe_pin(&mut current_pin);
    wipe_pin(&mut new_pin);
    result
}

/// Signs the cashier out.
#[tauri::command]
pub async fn cashier_sign_out(cashiers: tauri::State<'_, Arc<Cashiers>>) -> Result<(), Refusal> {
    let cashiers = Arc::clone(&cashiers);
    cashiers.end("signed_out").await;
    Ok(())
}

#[cfg(test)]
mod tests;
