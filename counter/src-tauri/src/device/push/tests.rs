//! The push against a stub of our server that keeps what it received, as
//! the real one does (ADR 0039 §3, §11): signed batches, entries accepted
//! once, a resend after a killed app or a restored server, a batch too
//! large, a sequence conflict, a revoked device's last entries, and a new
//! sign-up on the same database never sending the old device's.

use std::collections::BTreeMap;

use rusqlite::params;
use serde_json::json;

use super::*;
use crate::device::tests::{device_json, enrolled, first_page, rig, run, Rig, Seen, Stub, START};
use crate::store::{outbox::CURRENT_DEVICE, win};

/// What the stub server holds and how it answers; tests change it.
#[derive(Default)]
struct World {
    status: &'static str,
    /// What it has of the device, by number: the entry's ID and data.
    stored: BTreeMap<i64, (String, Value)>,
    /// A batch with more entries than this gets a 413.
    max_entries: Option<usize>,
    /// Every batch gets a 409.
    conflict: bool,
    /// The next push is received, then the connection closes unanswered.
    drop_answer: bool,
    /// Every call gets a 503: the server can't be used.
    down: bool,
}

impl World {
    fn through(&self) -> i64 {
        let mut through = 0;
        while self.stored.contains_key(&(through + 1)) {
            through += 1;
        }
        through
    }
}

type Shared = Arc<Mutex<World>>;

fn world() -> Shared {
    Arc::new(Mutex::new(World {
        status: "active",
        ..World::default()
    }))
}

fn push_answer(world: &mut World, seen: &Seen) -> (u16, Value) {
    let entries = seen.body["entries"].as_array().cloned().unwrap_or_default();
    if world.conflict {
        return (
            409,
            json!({ "message": "Used", "status": "sequence_conflict", "seq": entries[0]["seq"], "accepted_through": world.through() }),
        );
    }
    if world.max_entries.is_some_and(|max| entries.len() > max) {
        return (413, json!({ "message": "Too large" }));
    }
    let revoked = seen.auth.is_none();
    let mut results = Vec::new();
    for entry in &entries {
        let seq = entry["seq"].as_i64().unwrap();
        let id = entry["id"].as_str().unwrap().to_string();
        match world.stored.get(&seq) {
            Some((had, data)) => assert!(had == &id && data == &entry["data"], "same entry again"),
            None => {
                world
                    .stored
                    .insert(seq, (id.clone(), entry["data"].clone()));
            }
        }
        results.push(json!({
            "id": id,
            "seq": seq,
            "result": if revoked { "held" } else { "stored" },
            "reason": if revoked { json!("device_revoked") } else { Value::Null },
        }));
    }
    let answer =
        json!({ "accepted_through": world.through(), "results": results, "server_time": "now" });
    if std::mem::take(&mut world.drop_answer) {
        return (0, answer);
    }
    (200, answer)
}

fn server(world: Shared) -> crate::device::tests::Answer {
    Box::new(move |seen| {
        let mut world = world.lock().unwrap();
        if world.down {
            return (503, json!({ "message": "Down" }));
        }
        let active = world.status == "active";
        match (seen.method.as_str(), seen.path.as_str()) {
            ("POST", "/api/v1/devices/enrol") => enrolled(seen),
            ("POST", "/api/v1/devices/challenge") => {
                (200, json!({ "nonce": "n", "expires_at": "x" }))
            }
            ("POST", "/api/v1/devices/token") if active => (
                200,
                json!({
                    "token": "1|secret",
                    "expires_at": "2027-01-03T11:15:00+00:00",
                    "offline_until": "2027-01-10T10:15:00+00:00",
                    "device": device_json("active"),
                }),
            ),
            ("POST", "/api/v1/devices/token") => {
                (403, json!({ "message": "No", "status": world.status }))
            }
            ("POST", "/api/v1/sync/push") if seen.auth.is_none() || active => {
                push_answer(&mut world, seen)
            }
            (_, _) if !active => (401, json!({ "message": "Token gone" })),
            ("GET", "/api/v1/device") => (
                200,
                json!({ "device": device_json("active"), "offline_until": "2027-01-10T10:20:00+00:00" }),
            ),
            ("GET", "/api/v1/sync/pull") => {
                let mut page = first_page();
                page["accepted_through"] = json!(world.through());
                (200, page)
            }
            ("POST", "/api/v1/device/key-escrow") => (409, json!({ "status": "no_escrow_key" })),
            _ => (404, json!({})),
        }
    })
}

/// A device signed up, approved and pulled once.
fn approved(name: &str, world: &Shared) -> (Stub, Rig) {
    let stub = Stub::start(server(Arc::clone(world)));
    let rig = rig(name, &stub.base);
    run(rig.device.sign_up("ABCD-1234", "Front PC")).unwrap();
    run(rig.device.cycle());
    (stub, rig)
}

/// `n` bills written to the outbox for the device signed up now.
fn bills(rig: &Rig, n: usize) {
    rig.device
        .local
        .with_store(|store| {
            let conn = store.connection();
            let have: i64 = conn
                .query_row("SELECT count(*) FROM outbox", [], |row| row.get(0))
                .unwrap();
            for i in 1..=n as i64 {
                let k = have + i;
                conn.execute(
                    &format!(
                        "INSERT INTO outbox (id, kind, at, data, device_id)
                         VALUES (?1, 'sales_invoice', ?2, ?3, {CURRENT_DEVICE})"
                    ),
                    params![
                        format!("01a2c0aa-0000-7000-8000-{k:012}"),
                        format!("2027-01-03T10:{k:02}:00.000Z"),
                        json!({ "bill": k, "total_paise": 100 * k }).to_string(),
                    ],
                )
                .unwrap();
            }
        })
        .unwrap();
}

fn pushes(stub: &Stub) -> Vec<Seen> {
    stub.seen()
        .into_iter()
        .filter(|seen| seen.path == "/api/v1/sync/push")
        .collect()
}

fn seqs(seen: &Seen) -> Vec<i64> {
    seen.body["entries"]
        .as_array()
        .unwrap()
        .iter()
        .map(|entry| entry["seq"].as_i64().unwrap())
        .collect()
}

fn waiting(rig: &Rig) -> i64 {
    rig.device
        .local
        .with_store(|store| {
            store
                .connection()
                .query_row(
                    "SELECT count(*) FROM outbox WHERE accepted_at IS NULL",
                    [],
                    |row| row.get(0),
                )
                .unwrap()
        })
        .unwrap()
}

#[test]
fn pushes_signed_batches_with_the_token_and_marks_what_the_server_has() {
    let world = world();
    let (stub, rig) = approved("push-signed", &world);
    assert!(pushes(&stub).is_empty(), "nothing waits: nothing is sent");
    bills(&rig, 3);

    run(rig.device.cycle());

    let sent = pushes(&stub);
    assert_eq!(sent.len(), 1);
    let batch = &sent[0];
    assert_eq!(batch.auth.as_deref(), Some("Bearer 1|secret"));
    let identity = rig.device.identity().unwrap();
    assert_eq!(batch.body["v"], 1);
    assert_eq!(batch.body["tenant_id"], identity.tenant_id.as_str());
    assert_eq!(batch.body["device_id"], identity.device_id.as_str());
    assert_eq!(
        batch.body["outbox"],
        json!({ "count": 3, "oldest_at": "2027-01-03T10:01:00.000Z" })
    );
    assert_eq!(seqs(batch), [1, 2, 3]);
    assert_eq!(batch.body["entries"][0]["kind"], "sales_invoice");
    assert_eq!(batch.body["entries"][0]["at"], "2027-01-03T10:01:00.000Z");
    assert_eq!(
        batch.body["entries"][1]["data"],
        json!({ "bill": 2, "total_paise": 200 })
    );

    // Signed over the prefix and the body as sent (the stand-in key's
    // signature is the digest twice).
    let mut message = SIGNED_PREFIX.as_bytes().to_vec();
    message.extend_from_slice(batch.raw.as_bytes());
    let digest = win::sha256(&message).unwrap();
    assert_eq!(
        batch.signature.as_deref(),
        Some(keys::base64url(&[digest, digest].concat()).as_str())
    );

    assert_eq!(waiting(&rig), 0);
    // The pull after it reports an empty outbox.
    let pull = stub
        .seen()
        .into_iter()
        .rev()
        .find(|seen| seen.path == "/api/v1/sync/pull")
        .unwrap();
    assert!(pull.query.contains("outbox_count=0"), "{}", pull.query);

    let lines = rig.lines.lock().unwrap().join("\n");
    assert!(lines.contains("A batch reached the server"));
    assert!(lines.contains("\"accepted_through\":3"));
    assert!(!lines.contains("total_paise"), "never an entry's data");
    assert!(
        !lines.contains(batch.signature.as_deref().unwrap()),
        "never a signature"
    );

    // Nothing more to send.
    run(rig.device.cycle());
    assert_eq!(pushes(&stub).len(), 1);
}

#[test]
fn a_killed_push_goes_again_and_is_stored_once() {
    let world = world();
    let (stub, rig) = approved("push-killed", &world);
    bills(&rig, 2);

    // The server stores the batch, but the app never hears back.
    world.lock().unwrap().drop_answer = true;
    run(rig.device.cycle());
    assert_eq!(waiting(&rig), 2, "not marked: no answer came");
    assert_eq!(world.lock().unwrap().stored.len(), 2);

    run(rig.device.cycle());
    let sent = pushes(&stub);
    assert_eq!(sent.len(), 2);
    assert_eq!(
        sent[0].body["entries"], sent[1].body["entries"],
        "the same entries again"
    );
    assert_eq!(world.lock().unwrap().stored.len(), 2, "stored once");
    assert_eq!(waiting(&rig), 0);
}

#[test]
fn sends_again_what_a_restored_server_lost() {
    let world = world();
    let (stub, rig) = approved("push-restore", &world);
    bills(&rig, 3);
    run(rig.device.cycle());
    assert_eq!(waiting(&rig), 0);

    // The server's database is restored to before entries 2 and 3.
    world.lock().unwrap().stored.retain(|seq, _| *seq < 2);
    bills(&rig, 1);
    run(rig.device.cycle());

    let sent = pushes(&stub);
    let after: Vec<Vec<i64>> = sent[1..].iter().map(seqs).collect();
    assert_eq!(after, [vec![4], vec![2, 3, 4]]);
    assert_eq!(world.lock().unwrap().through(), 4);
    assert_eq!(waiting(&rig), 0);
    assert!(rig
        .lines
        .lock()
        .unwrap()
        .iter()
        .any(|line| line.contains("The server lacks entries it had")
            && line.contains("\"resend\":3")));
}

#[test]
fn a_pull_s_accepted_through_sends_again_what_the_server_lacks() {
    let world = world();
    let (stub, rig) = approved("push-pull-settles", &world);
    bills(&rig, 2);
    run(rig.device.cycle());
    world.lock().unwrap().stored.clear();

    // Nothing new: the pull says the server has nothing, so both go next round.
    run(rig.device.cycle());
    assert_eq!(waiting(&rig), 2);
    run(rig.device.cycle());
    assert_eq!(seqs(pushes(&stub).last().unwrap()), [1, 2]);
    assert_eq!(waiting(&rig), 0);
}

#[test]
fn halves_a_batch_the_server_finds_too_large() {
    let world = world();
    let (stub, rig) = approved("push-413", &world);
    bills(&rig, 5);
    world.lock().unwrap().max_entries = Some(2);

    run(rig.device.cycle());

    let sizes: Vec<usize> = pushes(&stub).iter().map(|seen| seqs(seen).len()).collect();
    assert_eq!(sizes, [5, 2, 2, 1]);
    assert_eq!(world.lock().unwrap().through(), 5);
    assert_eq!(waiting(&rig), 0);
}

#[test]
fn a_sequence_conflict_stops_the_push_and_needs_attention() {
    let world = world();
    let (stub, rig) = approved("push-409", &world);
    bills(&rig, 2);
    world.lock().unwrap().conflict = true;

    run(rig.device.cycle());
    run(rig.device.cycle());

    assert_eq!(pushes(&stub).len(), 1, "not tried again");
    assert_eq!(waiting(&rig), 2, "kept");
    let device_id = rig.device.identity().unwrap().device_id;
    let attention = rig
        .device
        .local
        .with_store(|store| outbox::attention(store.connection(), &device_id).unwrap())
        .unwrap();
    assert_eq!(attention.as_deref(), Some("sequence_conflict"));
    assert!(rig
        .lines
        .lock()
        .unwrap()
        .iter()
        .any(|line| line.contains("needs attention") && line.contains("\"seq\":1")));
}

#[test]
fn a_revoked_device_sends_its_last_entries_by_its_signature_alone() {
    let world = world();
    let (stub, rig) = approved("push-revoked", &world);
    world.lock().unwrap().status = "revoked";
    // The token goes, then the next challenge says why: the wipe.
    run(rig.device.cycle());
    run(rig.device.cycle());
    assert_eq!(rig.device.status().state, "revoked");

    // Entries it wrote before the revoke, not yet sent.
    bills(&rig, 2);
    run(rig.device.cycle());

    let sent = pushes(&stub);
    assert_eq!(sent.len(), 1);
    assert_eq!(sent[0].auth, None, "no token");
    assert!(sent[0].signature.is_some());
    assert_eq!(seqs(&sent[0]), [1, 2]);
    assert_eq!(waiting(&rig), 0, "held by the server: accepted");

    // Signed up again: the old device's entries stay its own, and the new
    // device numbers its own from 1.
    world.lock().unwrap().status = "active";
    let old = rig.device.identity().unwrap().device_id;
    run(rig.device.sign_up("NEW-CODE", "Front PC")).unwrap();
    run(rig.device.cycle());
    world.lock().unwrap().stored.clear();
    bills(&rig, 1);
    run(rig.device.cycle());
    let last = pushes(&stub).pop().unwrap();
    assert_ne!(last.body["device_id"], old.as_str());
    assert_eq!(seqs(&last), [1]);
    assert!(last.auth.is_some());
}

/// Every PIN event sent, as (the entry's ID, the device it went as).
fn pin_events_sent(stub: &Stub) -> Vec<(String, String)> {
    let mut sent = Vec::new();
    for seen in pushes(stub) {
        let device = seen.body["device_id"].as_str().unwrap().to_string();
        for entry in seen.body["entries"].as_array().unwrap() {
            if entry["kind"] == "pin_event" {
                sent.push((entry["id"].as_str().unwrap().to_string(), device.clone()));
            }
        }
    }
    sent
}

fn pin_event(rig: &Rig, id: &str) {
    rig.device
        .local
        .with_store(|store| {
            crate::store::pins::record_event(
                store.connection(),
                id,
                "pin_failed_offline",
                "01a2c000-0000-7000-8000-0000000000c1",
                "2027-01-03T10:30:00.000Z",
                &json!({}),
            )
            .unwrap();
        })
        .unwrap();
}

#[test]
fn a_new_sign_up_never_sends_the_old_device_s_pin_events() {
    const OLD_1: &str = "01a2c0ee-0000-7000-8000-0000000000a1";
    const OLD_2: &str = "01a2c0ee-0000-7000-8000-0000000000a2";
    const NOBODYS: &str = "01a2c0ee-0000-7000-8000-0000000000a3";
    const NEW: &str = "01a2c0ee-0000-7000-8000-0000000000b1";

    let world = world();
    let (stub, rig) = approved("push-old-pins", &world);
    let old = rig.device.identity().unwrap().device_id;
    // Revoked while two offline PIN events wait on the PC, and one from
    // before migration 8 that no device recorded.
    world.lock().unwrap().status = "revoked";
    pin_event(&rig, OLD_1);
    pin_event(&rig, OLD_2);
    rig.device
        .local
        .with_store(|store| {
            store
                .connection()
                .execute(
                    "INSERT INTO pin_events (id, kind, membership_id, device_time, detail)
                     VALUES (?1, 'pin_failed_offline', 'm', '2020-01-01T00:00:00.000Z', '{}')",
                    [NOBODYS],
                )
                .unwrap();
        })
        .unwrap();
    for _ in 0..3 {
        run(rig.device.cycle());
    }
    assert_eq!(rig.device.status().state, "revoked");

    // Signed up again on the same database.
    world.lock().unwrap().status = "active";
    world.lock().unwrap().stored.clear();
    run(rig.device.sign_up("NEW-CODE", "Front PC")).unwrap();
    run(rig.device.cycle());
    let new = rig.device.identity().unwrap().device_id;
    assert_ne!(new, old);
    pin_event(&rig, NEW);
    run(rig.device.cycle());

    let sent = pin_events_sent(&stub);
    for (id, device) in &sent {
        if id == OLD_1 || id == OLD_2 {
            assert_eq!(
                device, &old,
                "the old device's events go only as the old device"
            );
        }
        assert_ne!(
            id, NOBODYS,
            "a row no device recorded, from before the sign-up, stays"
        );
    }
    assert!(
        sent.iter().any(|(id, device)| id == NEW && device == &new),
        "the new device's own event goes: {sent:?}"
    );
    assert!(sent.iter().all(|(id, device)| device != &new || id == NEW));
}

const HOUR: i64 = 60 * 60 * 1000;

fn set_now(rig: &Rig, at: i64) {
    *rig.now.lock().unwrap() = at;
}

#[test]
fn the_screen_notes_bills_waiting_an_hour_and_warns_beyond_the_setting() {
    let world = world();
    let (_stub, rig) = approved("push-screen", &world);
    let shown = rig.device.status().outbox;
    assert_eq!((shown.bills, shown.entries, shown.level), (0, 0, "none"));
    let hours = i64::from(shown.warning_hours);
    assert!(hours >= 2, "the counter's setting, pulled");

    // Two bills saved at 10:01 and 10:02; it is 10:15.
    bills(&rig, 2);
    let shown = rig.device.status().outbox;
    assert_eq!(shown.bills, 2);
    assert_eq!(shown.oldest_at.as_deref(), Some("2027-01-03T10:01:00.000Z"));
    assert_eq!(shown.level, "none", "under an hour: nothing on screen");

    set_now(&rig, START + HOUR);
    assert_eq!(rig.device.status().outbox.level, "note");
    set_now(&rig, START + hours * HOUR - 14 * 60 * 1000);
    assert_eq!(
        rig.device.status().outbox.level,
        "warning",
        "the oldest has waited the setting's hours"
    );
    set_now(&rig, START + hours * HOUR - 15 * 60 * 1000);
    assert_eq!(rig.device.status().outbox.level, "note");

    // Sent: nothing waits.
    run(rig.device.cycle());
    let shown = rig.device.status().outbox;
    assert_eq!((shown.bills, shown.level), (0, "none"));
}

#[test]
fn a_sequence_conflict_shows_as_needing_attention() {
    let world = world();
    let (_stub, rig) = approved("push-screen-409", &world);
    world.lock().unwrap().conflict = true;
    bills(&rig, 1);
    run(rig.device.cycle());
    let shown = rig.device.status().outbox;
    assert_eq!(shown.attention.as_deref(), Some("sequence_conflict"));
    assert_eq!(shown.bills, 1, "the bill stays on the PC");
}

#[test]
fn tries_again_within_a_minute_while_entries_wait() {
    let world = world();
    let (_stub, rig) = approved("push-retry", &world);
    world.lock().unwrap().down = true;
    bills(&rig, 1);
    let waits: Vec<u64> = (0..4).map(|_| run(rig.device.cycle()).as_secs()).collect();
    assert_eq!(waits, [30, 60, 60, 60]);
    // Back: it goes, and the loop returns to its usual round.
    world.lock().unwrap().down = false;
    assert_eq!(run(rig.device.cycle()), PULL_EVERY);
    assert_eq!(waiting(&rig), 0);
}

#[test]
fn a_sign_up_after_a_revoke_waits_for_the_old_device_s_entries() {
    let world = world();
    let (_stub, rig) = approved("push-sign-up-waits", &world);
    world.lock().unwrap().status = "revoked";
    run(rig.device.cycle());
    run(rig.device.cycle());
    assert_eq!(rig.device.status().state, "revoked");
    let seen_at = rig.device.identity().unwrap().finished_at;
    assert_eq!(seen_at.as_deref(), Some("2027-01-03T10:15:00.000Z"));

    // A bill it saved before the revoke, and the server can't be reached.
    world.lock().unwrap().down = true;
    bills(&rig, 1);
    let shown = rig.device.status().outbox;
    assert_eq!((shown.entries, shown.sign_up_waits), (1, true));
    world.lock().unwrap().status = "active";
    let refused = run(rig.device.sign_up("NEW-CODE", "Front PC")).unwrap_err();
    assert_eq!(refused.refused, "old_entries_waiting");
    assert_eq!(rig.device.status().state, "revoked", "still the old device");

    // 90 days after the PC saw the revoke, it no longer waits.
    set_now(&rig, START + REVOKED_HEARD_MS);
    assert!(!rig.device.status().outbox.sign_up_waits);
    set_now(&rig, START + HOUR);

    // Once they've gone, it doesn't wait.
    world.lock().unwrap().down = false;
    run(rig.device.cycle());
    let shown = rig.device.status().outbox;
    assert_eq!((shown.entries, shown.sign_up_waits), (0, false));
    run(rig.device.sign_up("NEW-CODE", "Front PC")).unwrap();
}

#[test]
fn shows_when_items_were_updated_after_a_restart() {
    let world = world();
    let (_stub, rig) = approved("push-last-pull", &world);
    let seen = rig.device.status().last_pull_at;
    assert!(seen.is_some());
    // A restart forgets the round's own record; the database keeps it.
    *lock(&rig.device.link) = Link::default();
    assert_eq!(rig.device.status().last_pull_at, seen);
}
