//! Cashiers against a stub of our server on 127.0.0.1 (ADR 0023 §3, §4 and
//! §6): online sign-in, the offline check, lockouts until online, the
//! device's pause on the monotonic clock,
//! the wipes, the PIN change and the session's limits. The key store is a
//! stand-in, except in `cng`, which makes real PIN keys.

use std::sync::atomic::Ordering;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use serde_json::{json, Value};

use super::*;
use crate::device::keys::{DeviceKeys, PinKeyAlg};
use crate::device::tests::{
    count, device_json, enrolled, first_page, rig, run, FakeKeys, Lines, Seen, Stub, START,
};
use crate::device::{Device, FRESH_TOKEN};

const CHHAYA: &str = "0194f3a0-0000-7000-8000-000000000001";
const RAJU: &str = "0194f3a0-0000-7000-8000-000000000002";
const PIN: &str = "246810";
const WRONG: &str = "111111";
const LIGHT: Argon = Argon {
    m_kib: 8 * 1024,
    t: 1,
    p: 1,
};

/// What the stub server does; tests change it as they go.
struct World {
    /// `up`, `down` (connections close unanswered) or `failing` (503).
    mode: &'static str,
    status: &'static str,
    pin: String,
    pin_version: i64,
    must_change: bool,
    /// A 423 for the next sign-in.
    locked: bool,
    session_open: bool,
    page: Value,
}

type Shared = Arc<Mutex<World>>;

fn described(world: &World) -> Value {
    json!({
        "session": {
            "id": "0194f3a0-0000-7000-8000-0000000000aa",
            "membership_id": CHHAYA,
            "name": "Chhaya Cashier",
            "must_change": world.must_change,
            "expires_at": "2027-01-03T22:15:00+00:00",
            "idle_seconds": 300,
        },
        "permissions": if world.must_change { json!([]) } else { json!(["sales.bill", "sales.return"]) },
        "limits": { "max_discount_percent": 10 },
    })
}

fn answer(world: Shared) -> crate::device::tests::Answer {
    Box::new(move |seen: &Seen| {
        let mut w = world.lock().unwrap();
        let counter = seen.path.starts_with("/api/v1/counter");
        match w.mode {
            "down" if counter || seen.path.starts_with("/api/v1/devices") => return (0, json!({})),
            "failing" if counter => return (503, json!({ "message": "Down" })),
            _ => {}
        }
        let active = w.status == "active";
        match (seen.method.as_str(), seen.path.as_str()) {
            ("POST", "/api/v1/devices/enrol") => enrolled(seen),
            ("POST", "/api/v1/devices/challenge") => (200, json!({ "nonce": "n" })),
            ("POST", "/api/v1/devices/token") if active => (
                200,
                json!({
                    "token": "1|secret",
                    "offline_until": "2027-01-10T10:15:00+00:00",
                    "device": device_json("active"),
                }),
            ),
            ("POST", "/api/v1/devices/token") => (403, json!({ "status": w.status })),
            _ if !active => (401, json!({ "message": "Token gone" })),
            ("GET", "/api/v1/device") => (
                200,
                json!({ "device": device_json("active"), "offline_until": "2027-01-10T10:15:00+00:00" }),
            ),
            ("GET", "/api/v1/sync/pull") => (200, w.page.clone()),
            ("GET", "/api/v1/counter/cashiers") => (
                200,
                json!({ "cashiers": [{ "membership_id": CHHAYA, "name": "Chhaya Cashier", "has_pin": true, "pin_version": w.pin_version }] }),
            ),
            ("POST", "/api/v1/counter/sessions") => {
                if w.locked {
                    return (
                        423,
                        json!({ "message": "Too many wrong PINs.", "status": "locked", "__retry_after": 280 }),
                    );
                }
                if seen.body["pin"] != json!(w.pin) || seen.body["membership_id"] != json!(CHHAYA) {
                    return (
                        422,
                        json!({ "message": "PIN sign-in failed.", "status": "failed" }),
                    );
                }
                w.session_open = true;
                let mut body = described(&w);
                body["token"] = json!("0194f3a0-0000-7000-8000-0000000000aa|session-secret");
                (201, body)
            }
            (
                _,
                "/api/v1/counter/session"
                | "/api/v1/counter/pin"
                | "/api/v1/counter/sessions/current",
            ) if !w.session_open || seen.session.is_none() => {
                (401, json!({ "message": "Ended.", "status": "session" }))
            }
            ("GET", "/api/v1/counter/session") => (200, described(&w)),
            ("PUT", "/api/v1/counter/pin") => {
                if seen.body["current_pin"] != json!(w.pin) {
                    return (
                        422,
                        json!({ "message": "The current PIN isn’t right.", "errors": { "new_pin": ["The current PIN isn’t right."] } }),
                    );
                }
                let new = seen.body["new_pin"]
                    .as_str()
                    .unwrap_or_default()
                    .to_string();
                if new.len() < 6 {
                    return (
                        422,
                        json!({ "message": "A PIN is 6 to 8 digits.", "errors": { "new_pin": ["A PIN is 6 to 8 digits."] } }),
                    );
                }
                w.pin = new;
                w.pin_version += 1;
                w.must_change = false;
                (200, json!({ "must_change": false }))
            }
            ("DELETE", "/api/v1/counter/sessions/current") => {
                w.session_open = false;
                (200, json!({ "signed_out": true }))
            }
            _ => (404, json!({})),
        }
    })
}

struct Bench {
    stub: Stub,
    world: Shared,
    device: Arc<Device>,
    keys: Arc<FakeKeys>,
    lines: Lines,
    now: Arc<Mutex<i64>>,
    mono: Arc<Mutex<Duration>>,
    cashiers: Cashiers,
}

impl Bench {
    fn set(&self, change: impl FnOnce(&mut World)) {
        change(&mut self.world.lock().unwrap());
    }

    fn later(&self, by: Duration) {
        *self.mono.lock().unwrap() += by;
    }

    /// Another `Cashiers` on the same device, as after a restart of the
    /// app: its monotonic clock starts somewhere else entirely.
    fn restarted(&self, at: Duration) -> Cashiers {
        let mono = Arc::new(Mutex::new(at));
        let clock = Arc::clone(&mono);
        Cashiers::new(
            Arc::clone(&self.device),
            Box::new(move || *clock.lock().unwrap()),
        )
        .with_argon(LIGHT)
    }

    fn sign_in(&self, pin: &str) -> Result<SessionView, Refusal> {
        run(self.cashiers.sign_in(CHHAYA, pin))
    }

    fn sign_out(&self) {
        run(self.cashiers.end("signed_out"));
    }

    fn checks(&self) -> i64 {
        count(&self.device, "pin_checks")
    }

    fn check(&self) -> Option<pins::Check> {
        self.device
            .local()
            .with_store(|store| pins::check_for(store.connection(), CHHAYA).unwrap())
            .unwrap()
    }

    fn events(&self) -> Vec<String> {
        self.device
            .local()
            .with_store(|store| pins::events(store.connection()).unwrap())
            .unwrap()
            .into_iter()
            .map(|(kind, _)| kind)
            .collect()
    }

    fn counter_calls(&self, path: &str) -> usize {
        self.stub.paths().iter().filter(|p| *p == path).count()
    }
}

/// An approved device that has pulled the recorded first page: Chhaya has
/// a PIN (version 1), Raju has none.
fn desk(name: &str, tpm: bool) -> Bench {
    let world: Shared = Arc::new(Mutex::new(World {
        mode: "up",
        status: "active",
        pin: PIN.into(),
        pin_version: 1,
        must_change: false,
        locked: false,
        session_open: false,
        page: first_page(),
    }));
    let stub = Stub::start(answer(Arc::clone(&world)));
    let rig = rig(&format!("cashiers-{name}"), &stub.base);
    rig.keys.tpm.store(tpm, Ordering::SeqCst);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    run(rig.device.cycle());
    let device = Arc::new(rig.device);
    let mono = Arc::new(Mutex::new(Duration::from_secs(1)));
    let clock = Arc::clone(&mono);
    let cashiers = Cashiers::new(
        Arc::clone(&device),
        Box::new(move || *clock.lock().unwrap()),
    )
    .with_argon(LIGHT);
    let desk = Bench {
        stub,
        world,
        device,
        keys: rig.keys,
        lines: rig.lines,
        now: rig.now,
        mono,
        cashiers,
    };
    assert_eq!(count(&desk.device, "cashiers"), 2);
    desk
}

/// Signed in online once, then signed out, with the server out of reach.
fn offline_desk(name: &str) -> Bench {
    let desk = desk(name, false);
    desk.sign_in(PIN).unwrap();
    desk.sign_out();
    desk.set(|w| w.mode = "down");
    desk
}

#[test]
fn an_online_sign_in_opens_a_session_and_keeps_an_offline_check() {
    let desk = desk("online", false);
    assert_eq!(
        desk.keys.pin_made.lock().unwrap().len(),
        1,
        "the loop makes the PIN key once the device is approved"
    );
    let view = desk.sign_in(PIN).unwrap();
    assert!(view.online);
    assert_eq!(view.name, "Chhaya Cashier");
    assert_eq!(view.permissions, vec!["sales.bill", "sales.return"]);
    assert_eq!(view.idle_seconds, 300);

    let check = desk.check().unwrap();
    assert_eq!(check.pin_version, 1);
    assert!(check.salt.is_some(), "a software-key PC salts its check");
    assert_eq!(check.argon.as_deref(), Some("m=8192,t=1,p=1"));
    assert_eq!(check.online_at_ms, START);
    assert_eq!(check::decode(&check.verifier).unwrap().len(), 32);
    assert!(!check.verifier.contains(PIN));

    let made = desk.keys.pin_made.lock().unwrap().clone();
    let identity = desk.device.identity().unwrap();
    assert_eq!(made, vec![keys::pin_key_name(&identity.device_id)]);

    let desk_view = run(desk.cashiers.desk());
    assert!(desk_view.available);
    assert_eq!(desk_view.session, Some(view));
    let rows: Vec<(&str, bool, bool)> = desk_view
        .cashiers
        .iter()
        .map(|c| (c.name.as_str(), c.has_pin, c.offline_ready))
        .collect();
    assert_eq!(
        rows,
        vec![("Chhaya Cashier", true, true), ("Raju Verma", false, false)]
    );

    // The PIN key is made once, not at each sign-in.
    desk.sign_out();
    desk.sign_in(PIN).unwrap();
    assert_eq!(desk.keys.pin_made.lock().unwrap().len(), 1);
    assert!(desk
        .lines
        .lock()
        .unwrap()
        .iter()
        .any(|l| l.contains("The PIN key was made") && l.contains("rsa-pkcs1")));
}

#[test]
fn a_tpm_pc_keeps_the_plain_keyed_check() {
    let desk = desk("tpm", true);
    desk.sign_in(PIN).unwrap();
    let check = desk.check().unwrap();
    assert_eq!((check.salt, check.argon), (None, None));
    desk.sign_out();
    desk.set(|w| w.mode = "down");
    assert!(!desk.sign_in(PIN).unwrap().online);
}

#[test]
fn the_same_pin_gives_the_same_check_value_twice() {
    let keys = FakeKeys::default();
    keys.pin_create("k", KeyHome::Software).unwrap();
    let key = PinKey {
        name: "k".into(),
        home: "software".into(),
        alg: "rsa-pkcs1".into(),
    };
    for salted in [false, true] {
        let make = |pin: &str| {
            let salt = [9u8; 16];
            let mode = if salted {
                Salted::Argon(&salt, LIGHT)
            } else {
                Salted::Plain
            };
            check::verifier(&keys, &key, CHHAYA, pin, mode).unwrap()
        };
        assert_eq!(make(PIN), make(PIN), "salted: {salted}");
        assert_ne!(make(PIN), make(WRONG), "salted: {salted}");
    }
}

#[test]
fn the_stored_verifier_is_a_hash_of_the_signature_never_the_signature() {
    for tpm in [false, true] {
        let desk = desk(if tpm { "hashed-tpm" } else { "hashed" }, tpm);
        desk.sign_in(PIN).unwrap();
        let row = desk.check().unwrap();
        let stored = check::decode(&row.verifier).unwrap();
        let identity = desk.device.identity().unwrap();
        let key = PinKey {
            name: keys::pin_key_name(&identity.device_id),
            home: if tpm { "tpm" } else { "software" }.into(),
            alg: "rsa-pkcs1".into(),
        };
        let salt = row.salt.as_deref().and_then(check::decode);
        let salted = match &salt {
            Some(salt) => Salted::Argon(salt, LIGHT),
            None => Salted::Plain,
        };
        let signature = check::keyed_output(&*desk.keys, &key, CHHAYA, PIN, salted);
        assert_eq!(signature.len(), 256, "an RSA-2048 signature");
        assert_eq!(stored.len(), 32);
        assert_ne!(stored, signature);
        assert!(
            !signature.windows(32).any(|w| w == stored.as_slice()),
            "no part of the signature is stored"
        );
        assert!(!row.verifier.contains(&check::encode(&signature)));
        assert_eq!(stored, desk.keys.sha256(&signature).unwrap().to_vec());
    }
}

#[test]
fn nothing_secret_reaches_the_log() {
    let desk = desk("log", false);
    desk.sign_in(PIN).unwrap();
    run(desk.cashiers.change_pin(PIN, "13579246")).unwrap();
    desk.sign_out();
    desk.set(|w| w.mode = "down");
    desk.sign_in(WRONG).unwrap_err();
    desk.sign_in("13579246").unwrap();
    let verifier = desk.check().unwrap().verifier;
    for line in desk.lines.lock().unwrap().iter() {
        for secret in [
            PIN,
            WRONG,
            "13579246",
            "session-secret",
            "1|secret",
            verifier.as_str(),
        ] {
            assert!(!line.contains(secret), "{line}");
        }
    }
}

#[test]
fn online_refusals_come_from_the_server() {
    let desk = desk("refused", false);
    let refused = desk.sign_in(WRONG).unwrap_err();
    assert_eq!(refused, Refusal::at("failed", "pin"));
    assert_eq!(count(&desk.device, "pin_lockouts"), 0, "the server counts");
    assert!(desk.events().is_empty());

    desk.set(|w| w.locked = true);
    assert_eq!(desk.sign_in(PIN).unwrap_err(), Refusal::wait("locked", 280));
    assert_eq!(Refusal::wait("locked", 280).minutes, Some(5));

    assert_eq!(
        run(desk.cashiers.sign_in(CHHAYA, "")).unwrap_err(),
        Refusal::at("pin_required", "pin")
    );
    assert_eq!(
        run(desk.cashiers.sign_in("not-an-id", PIN)).unwrap_err(),
        Refusal::at("failed", "pin")
    );
}

#[test]
fn an_online_sign_in_clears_a_lock_made_offline() {
    let desk = offline_desk("clears");
    for _ in 0..5 {
        desk.sign_in(WRONG).unwrap_err();
    }
    assert_eq!(desk.sign_in(PIN).unwrap_err().refused, "locked_offline");
    desk.set(|w| w.mode = "up");
    assert!(
        desk.sign_in(PIN).unwrap().online,
        "the server's state decides"
    );
    assert_eq!(count(&desk.device, "pin_lockouts"), 0);
}

#[test]
fn offline_the_check_signs_a_cashier_in_with_that_sign_ins_permissions() {
    let desk = offline_desk("offline");
    let view = desk.sign_in(PIN).unwrap();
    assert!(!view.online);
    assert_eq!(view.name, "Chhaya Cashier");
    assert_eq!(view.permissions, vec!["sales.bill", "sales.return"]);
    assert_eq!(view.limits, json!({ "max_discount_percent": 10 }));
    assert_eq!(view.idle_seconds, 300);
    desk.sign_out();
    assert_eq!(
        desk.events(),
        vec!["session_started_offline", "session_ended_offline"]
    );
}

#[test]
fn a_server_failing_with_a_5xx_counts_as_out_of_reach() {
    let desk = desk("failing", false);
    desk.sign_in(PIN).unwrap();
    desk.sign_out();
    desk.set(|w| w.mode = "failing");
    assert!(!desk.sign_in(PIN).unwrap().online);
}

#[test]
fn five_wrong_offline_lock_the_cashier_until_an_online_sign_in() {
    let desk = offline_desk("lock");
    for n in 1..=4 {
        assert_eq!(
            desk.sign_in(WRONG).unwrap_err(),
            Refusal::at("failed", "pin"),
            "{n}"
        );
    }
    assert_eq!(
        desk.sign_in(WRONG).unwrap_err(),
        Refusal::plain("locked_offline")
    );
    assert_eq!(
        Refusal::plain("locked_offline").minutes,
        None,
        "no wait to show"
    );
    // Locked: even the right PIN is refused, and isn't checked.
    let applied = desk.keys.pin_applied.load(Ordering::SeqCst);
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("locked_offline")
    );
    assert_eq!(desk.keys.pin_applied.load(Ordering::SeqCst), applied);

    // No time ends it offline, on either clock.
    *desk.now.lock().unwrap() += 3_600_000;
    desk.later(Duration::from_secs(7 * 24 * 3600));
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("locked_offline")
    );
    assert_eq!(desk.keys.pin_applied.load(Ordering::SeqCst), applied);
    assert_eq!(
        desk.events(),
        vec![
            "pin_failed_offline",
            "pin_failed_offline",
            "pin_failed_offline",
            "pin_failed_offline",
            "pin_failed_offline",
            "pin_locked_offline",
        ],
        "refusals while locked aren't failures"
    );
}

#[test]
fn a_restart_keeps_the_lock() {
    let desk = offline_desk("restart");
    for _ in 0..5 {
        desk.sign_in(WRONG).unwrap_err();
    }
    let again = desk.restarted(Duration::from_secs(5));
    assert_eq!(
        run(again.sign_in(CHHAYA, PIN)).unwrap_err(),
        Refusal::plain("locked_offline")
    );
}

#[test]
fn a_right_pin_offline_clears_the_count_not_a_lock() {
    let desk = offline_desk("count");
    for _ in 0..4 {
        desk.sign_in(WRONG).unwrap_err();
    }
    assert!(!desk.sign_in(PIN).unwrap().online);
    desk.sign_out();
    for _ in 0..4 {
        assert_eq!(desk.sign_in(WRONG).unwrap_err().refused, "failed");
    }
    assert_eq!(desk.sign_in(WRONG).unwrap_err().refused, "locked_offline");
}

#[test]
fn ten_failures_in_15_minutes_pause_pin_entry_on_the_device() {
    let desk = offline_desk("pause");
    // 4, a right PIN, 4, a right PIN, then 2: ten failures, no lock.
    for _ in 0..2 {
        for _ in 0..4 {
            desk.sign_in(WRONG).unwrap_err();
        }
        desk.sign_in(PIN).unwrap();
        desk.sign_out();
    }
    desk.sign_in(WRONG).unwrap_err();
    assert_eq!(
        desk.sign_in(WRONG).unwrap_err(),
        Refusal::wait("paused", 900)
    );
    assert_eq!(desk.sign_in(PIN).unwrap_err(), Refusal::wait("paused", 900));
    assert_eq!(
        run(desk.cashiers.sign_in(RAJU, PIN)).unwrap_err(),
        Refusal::wait("paused", 900)
    );
    // A restart doesn't end the pause.
    let again = desk.restarted(Duration::from_secs(7));
    assert_eq!(
        run(again.sign_in(CHHAYA, PIN)).unwrap_err(),
        Refusal::wait("paused", 900)
    );
    // It ends after 15 minutes on the monotonic clock.
    desk.later(lockout::PAUSE);
    assert!(!desk.sign_in(PIN).unwrap().online);
}

#[test]
fn offline_only_a_cashier_with_a_check_signs_in() {
    let desk = desk("needs-online", false);
    desk.set(|w| w.mode = "down");
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("needs_online")
    );
    assert_eq!(
        run(desk.cashiers.sign_in(RAJU, PIN)).unwrap_err(),
        Refusal::plain("needs_online")
    );
    assert!(desk.events().is_empty(), "no check, so nothing was tried");
    // The log says why, by the word the screen shows, and never the PIN.
    let lines = desk.lines.lock().unwrap();
    let refused: Vec<&String> = lines
        .iter()
        .filter(|l| l.contains("refused a PIN sign-in before checking the PIN"))
        .collect();
    assert_eq!(refused.len(), 2);
    assert!(refused
        .iter()
        .all(|l| l.contains("\"reason\":\"needs_online\"") && !l.contains(PIN)));
}

#[test]
fn a_temporary_pin_keeps_no_check_and_must_be_changed_online() {
    let desk = desk("temporary", false);
    desk.set(|w| {
        w.must_change = true;
        w.pin = "908172".into();
    });
    let view = desk.sign_in("908172").unwrap();
    assert!(view.must_change);
    assert!(view.permissions.is_empty());
    assert_eq!(desk.checks(), 0, "no offline check for a temporary PIN");

    let refused = run(desk.cashiers.change_pin("908172", "12")).unwrap_err();
    assert_eq!(refused.refused, "pin_refused");
    assert_eq!(refused.field, Some("new_pin"));
    assert_eq!(refused.message.as_deref(), Some("A PIN is 6 to 8 digits."));

    let changed = run(desk.cashiers.change_pin("908172", "13579246")).unwrap();
    assert!(!changed.must_change);
    assert_eq!(changed.permissions, vec!["sales.bill", "sales.return"]);
    assert_eq!(desk.check().unwrap().pin_version, 2);

    desk.sign_out();
    desk.set(|w| w.mode = "down");
    assert!(!desk.sign_in("13579246").unwrap().online);
}

#[test]
fn an_offline_session_cant_change_the_pin() {
    let desk = offline_desk("offline-change");
    desk.sign_in(PIN).unwrap();
    assert_eq!(
        run(desk.cashiers.change_pin(PIN, "13579246")).unwrap_err(),
        Refusal::plain("needs_online")
    );
}

#[test]
fn the_pull_wipes_a_check_when_the_pin_changes_or_the_cashier_goes() {
    let desk = desk("pull", false);
    desk.sign_in(PIN).unwrap();
    desk.sign_out();
    assert_eq!(desk.checks(), 1);

    let mut page = first_page();
    page["cashiers"][0]["pin_version"] = json!(2);
    desk.set(|w| w.page = page);
    run(desk.device.cycle());
    assert_eq!(desk.checks(), 0, "a reset or change elsewhere");

    desk.set(|w| w.pin_version = 2);
    let mut page = first_page();
    page["cashiers"][0]["pin_version"] = json!(2);
    desk.set(|w| w.page = page.clone());
    desk.sign_in(PIN).unwrap();
    desk.sign_out();
    assert_eq!(desk.checks(), 1);

    page["cashiers"] = json!([page["cashiers"][1].clone()]);
    desk.set(|w| w.page = page);
    run(desk.device.cycle());
    assert_eq!(desk.checks(), 0, "deactivated or no longer assigned here");
}

#[test]
fn a_check_older_than_7_days_is_wiped() {
    let desk = offline_desk("aged");
    desk.device.local().with_store(|store| {
        store
            .connection()
            .execute(
                "UPDATE pin_checks SET online_at_ms = ?1",
                [START - pins::CHECK_DAYS_MS - 1],
            )
            .unwrap();
    });
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("needs_online")
    );
    assert_eq!(desk.checks(), 0);
}

#[test]
fn when_the_lease_runs_out_every_check_is_wiped() {
    let desk = offline_desk("lease");
    // The lease ends 2027-01-10T10:15:00Z.
    *desk.now.lock().unwrap() = 1_799_576_100_000;
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("lease_expired")
    );
    assert_eq!(desk.checks(), 0);
}

#[test]
fn a_clock_moved_back_refuses_offline_sign_in() {
    let desk = offline_desk("clock");
    *desk.now.lock().unwrap() = START - 3_600_000;
    assert_eq!(
        desk.sign_in(PIN).unwrap_err(),
        Refusal::plain("clock_behind")
    );
}

#[test]
fn a_revoke_wipes_every_check_ends_the_session_and_deletes_the_pin_key() {
    let desk = desk("revoke", false);
    desk.sign_in(PIN).unwrap();
    assert_eq!(desk.checks(), 1);
    desk.set(|w| w.status = "revoked");
    desk.device.age_token(FRESH_TOKEN);
    run(desk.device.cycle());
    run(desk.device.cycle());
    assert_eq!(desk.device.identity().unwrap().status, "revoked");
    assert_eq!(desk.checks(), 0);
    let name = keys::pin_key_name(&desk.device.identity().unwrap().device_id);
    assert_eq!(*desk.keys.pin_deleted.lock().unwrap().last().unwrap(), name);
    let shown = run(desk.cashiers.desk());
    assert!(!shown.available);
    assert_eq!(shown.session, None);
    assert!(shown.cashiers.is_empty());
}

#[test]
fn a_session_ends_when_idle_and_after_12_hours() {
    let desk = offline_desk("idle");
    desk.sign_in(PIN).unwrap();
    desk.later(Duration::from_secs(299));
    assert!(run(desk.cashiers.touch()).is_some());
    desk.later(Duration::from_secs(299));
    assert!(
        run(desk.cashiers.current()).is_some(),
        "touched: idle again"
    );
    desk.later(Duration::from_secs(1));
    assert_eq!(run(desk.cashiers.current()), None);
    assert_eq!(desk.events().last().unwrap(), "session_ended_offline");

    desk.sign_in(PIN).unwrap();
    for _ in 0..(12 * 60) {
        desk.later(Duration::from_secs(60));
        if run(desk.cashiers.touch()).is_none() {
            break;
        }
    }
    assert_eq!(run(desk.cashiers.current()), None);
}

#[test]
fn an_online_sessions_heartbeat_goes_at_most_every_30_seconds() {
    let desk = desk("heartbeat", false);
    desk.sign_in(PIN).unwrap();
    desk.later(Duration::from_secs(10));
    run(desk.cashiers.touch());
    assert_eq!(desk.counter_calls("/api/v1/counter/session"), 0);
    desk.later(Duration::from_secs(21));
    run(desk.cashiers.touch());
    assert_eq!(desk.counter_calls("/api/v1/counter/session"), 1);
    let sent = desk
        .stub
        .seen()
        .into_iter()
        .find(|s| s.path == "/api/v1/counter/session")
        .unwrap();
    assert!(sent.session.unwrap().ends_with("|session-secret"));

    // The server ended it (an Admin's reset, say): it ends here too.
    desk.set(|w| w.session_open = false);
    desk.later(Duration::from_secs(31));
    assert_eq!(run(desk.cashiers.touch()), None);
}

#[test]
fn signing_out_online_tells_the_server() {
    let desk = desk("sign-out", false);
    desk.sign_in(PIN).unwrap();
    assert_eq!(desk.sign_in(PIN).unwrap_err(), Refusal::plain("signed_in"));
    desk.sign_out();
    // Told in the background.
    for _ in 0..200 {
        if desk.counter_calls("/api/v1/counter/sessions/current") > 0 {
            break;
        }
        std::thread::sleep(Duration::from_millis(10));
    }
    assert_eq!(desk.counter_calls("/api/v1/counter/sessions/current"), 1);
    assert!(!desk.world.lock().unwrap().session_open);
    assert!(desk.events().is_empty(), "online sessions are the server's");
}

/// A line as the log file gets it: the rig keeps lines before redaction,
/// so they go through the logger's own `log::line` here.
fn written(desk: &Bench, message: &str) -> Vec<String> {
    desk.lines
        .lock()
        .unwrap()
        .iter()
        .filter_map(|line| {
            let at = line.find(" {")?;
            let (head, json) = line.split_at(at);
            let said = head.split_once(' ')?.1;
            (said == message).then(|| {
                let fields = match serde_json::from_str::<Value>(json.trim()) {
                    Ok(Value::Object(fields)) => fields,
                    _ => serde_json::Map::new(),
                };
                crate::log::line("t", crate::log::Level::Info, "test", said, &fields)
            })
        })
        .collect()
}

#[test]
fn the_log_names_a_servers_refusal_and_each_switch_to_the_offline_check() {
    let desk = desk("why", false);
    desk.sign_in(WRONG).unwrap_err();
    desk.set(|w| w.locked = true);
    desk.sign_in(PIN).unwrap_err();
    let refusals = written(&desk, "The server refused a PIN sign-in");
    assert_eq!(refusals.len(), 2);
    assert!(
        refusals[0].contains(r#""refused":"wrong_pin""#),
        "{}",
        refusals[0]
    );
    assert!(refusals[0].contains(r#""http_status":422"#));
    assert!(refusals[1].contains(r#""refused":"locked""#));
    assert!(refusals[1].contains(r#""http_status":423"#));
    assert!(refusals[0].contains(CHHAYA));

    desk.set(|w| w.locked = false);
    desk.sign_in(PIN).unwrap();
    desk.sign_out();
    desk.set(|w| w.mode = "failing");
    assert!(!desk.sign_in(PIN).unwrap().online);
    desk.sign_out();
    desk.set(|w| w.mode = "down");
    assert!(!desk.sign_in(PIN).unwrap().online);
    let switches = written(&desk, "A PIN sign-in went to the offline check");
    assert_eq!(switches.len(), 2);
    assert!(
        switches[0].contains(r#""reason":"server_error""#),
        "{}",
        switches[0]
    );
    assert!(switches[0].contains(r#""http_status":503"#));
    assert!(
        switches[1].contains(r#""reason":"no_answer""#),
        "{}",
        switches[1]
    );
    assert!(!switches[1].contains("http_status"));

    for line in refusals.iter().chain(&switches) {
        assert!(!line.contains("[redacted]"), "{line}");
        assert!(!line.contains(PIN) && !line.contains(WRONG), "{line}");
        assert!(!line.contains("Chhaya"), "no cashier's name: {line}");
    }
}

#[test]
fn a_timeout_and_an_unreadable_answer_are_named_too() {
    use crate::device::server::Failure;
    assert_eq!(offline_reason(&Failure::TimedOut), ("timeout", None));
    assert_eq!(offline_reason(&Failure::Unreadable), ("unreadable", None));
    assert_eq!(
        offline_reason(&Failure::Unreachable("connection refused".into())),
        ("no_answer", None)
    );
}

#[test]
fn the_logged_store_and_check_counts_survive_redaction() {
    let desk = desk("fields", false);
    desk.sign_in(PIN).unwrap();
    for message in ["Signed up: waiting for approval", "The PIN key was made"] {
        let lines = written(&desk, message);
        assert_eq!(lines.len(), 1, "{message}");
        assert!(lines[0].contains(r#""store":"software""#), "{}", lines[0]);
    }
    let pulls = written(&desk, "Pull page applied");
    assert!(!pulls.is_empty());
    assert!(
        pulls.iter().all(|l| l.contains(r#""checks_dropped":0"#)),
        "{pulls:?}"
    );

    desk.set(|w| w.status = "revoked");
    desk.device.age_token(FRESH_TOKEN);
    run(desk.device.cycle());
    run(desk.device.cycle());
    let wiped = written(&desk, "The device was refused: everything pulled was wiped");
    assert_eq!(wiped.len(), 1);
    assert!(wiped[0].contains(r#""checks":1"#), "{}", wiped[0]);
    assert!(wiped[0].contains(r#""lockouts":0"#), "{}", wiped[0]);
    for line in written(&desk, "The PIN key was made")
        .iter()
        .chain(&pulls)
        .chain(&wiped)
    {
        assert!(!line.contains("[redacted]"), "{line}");
    }
}

/// Real PIN keys in Windows' key stores.
mod cng {
    use super::*;
    use crate::device::keys::WinKeys;

    fn same_twice(home: KeyHome) -> (PinKeyAlg, Option<String>) {
        let name = format!(
            "{}:test-{}-{}",
            keys::PIN_KEY_PREFIX,
            home.as_str(),
            std::process::id()
        );
        let keys = WinKeys;
        let _ = keys.pin_delete(&name, home);
        let (alg, why) = keys.pin_create(&name, home).unwrap();
        let key = PinKey {
            name: name.clone(),
            home: home.as_str().into(),
            alg: alg.as_str().into(),
        };
        let salt = [3u8; 16];
        let check = |pin: &str| {
            let salted = if home == KeyHome::Software {
                Salted::Argon(&salt, LIGHT)
            } else {
                Salted::Plain
            };
            check::verifier(&keys, &key, CHHAYA, pin, salted).unwrap()
        };
        let (a, b, c) = (check(PIN), check(PIN), check(WRONG));
        let raw = check::keyed_output(
            &keys,
            &key,
            CHHAYA,
            PIN,
            if home == KeyHome::Software {
                Salted::Argon(&salt, LIGHT)
            } else {
                Salted::Plain
            },
        );
        keys.pin_delete(&name, home).unwrap();
        if alg == PinKeyAlg::RsaPkcs1 {
            assert_eq!(raw.len(), 256, "an RSA-2048 signature");
            assert!(
                !raw.windows(32).any(|w| w == a.as_slice()),
                "the verifier is no part of the signature"
            );
            assert_eq!(a, keys.sha256(&raw).unwrap(), "the verifier is its SHA-256");
        }
        assert_eq!(a, b, "the same PIN gives the same check value twice");
        assert_ne!(a, c);
        (alg, why)
    }

    #[test]
    fn a_software_pin_key_answers_the_same_twice() {
        let (alg, why) = same_twice(KeyHome::Software);
        println!("software store: {} (HMAC refused: {why:?})", alg.as_str());
    }

    /// Run by hand on a PC with a TPM 2.0:
    /// `cargo test -- --ignored --nocapture a_tpm_pin_key`.
    #[test]
    #[ignore = "needs a TPM 2.0"]
    fn a_tpm_pin_key_answers_the_same_twice() {
        let (alg, why) = same_twice(KeyHome::Tpm);
        println!("TPM: {} (HMAC refused: {why:?})", alg.as_str());
    }
}

#[test]
fn an_offline_session_takes_the_fresher_of_the_pull_s_rights_and_its_own_check_s() {
    let check = pins::Check {
        membership_id: CHHAYA.into(),
        pin_version: 1,
        verifier: String::new(),
        salt: None,
        argon: None,
        // 26 December 2026, 10:00 UTC.
        online_at_ms: crate::device::lease::parse_iso("2026-12-26T10:00:00Z").unwrap(),
        permissions: r#"["sales.bill","sales.return"]"#.into(),
        limits: r#"{"max_return_paise":200000}"#.into(),
    };
    let pulled = |at: &str| {
        Some((
            r#"["sales.bill"]"#.to_string(),
            r#"{"max_return_paise":0}"#.to_string(),
            at.to_string(),
        ))
    };
    // Pulled after the sign-in: the pull's, so a right taken away is gone.
    assert_eq!(
        offline_rights(&check, pulled("2026-12-26T10:00:00.001Z")),
        (
            vec!["sales.bill".to_string()],
            json!({"max_return_paise": 0})
        )
    );
    // Pulled before it, or never: the sign-in's.
    let own = (
        vec!["sales.bill".to_string(), "sales.return".to_string()],
        json!({"max_return_paise": 200_000}),
    );
    assert_eq!(
        offline_rights(&check, pulled("2026-12-26T09:59:59.999Z")),
        own
    );
    assert_eq!(offline_rights(&check, None), own);
}
