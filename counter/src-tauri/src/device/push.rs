//! Pushing the outbox (A6-1; ADR 0039, ADR 0047 amendment "pushing the
//! outbox"). Each round of the device's loop, and at once after a bill is
//! saved:
//!
//! - **What goes.** PIN events, discarded held bills and reprints are
//!   adopted into the outbox, and every entry not yet numbered is numbered
//!   for its device (`store::outbox`). Then each device's entries the
//!   server hasn't accepted go, oldest first, in batches of up to 200
//!   entries and under 1 MiB, signed with that device's key over
//!   `local-pos/sync-batch/v1\n` and the body (ADR 0039 §2).
//! - **The device signed up now** pushes with its token. A device revoked
//!   or retired since its entries were written pushes them by its
//!   signature alone (ADR 0039 §4), into the server's quarantine.
//! - **Answers.** Stored or held: accepted. `accepted_through` below what
//!   was marked: those go again (a restored server). 413: half the batch.
//!   409 `sequence_conflict`: that device's push stops and needs attention
//!   (ADR 0039 §3). A revoked device's batch refused as unproven (past its
//!   90 days, say): its push stops. No answer, 401, 403, 429 or a 5xx: the
//!   loop's own handling (a new token, the wipe, a back-off).
//! - **A killed app** resends what it had sent: the server answers the
//!   same and stores nothing twice (ADR 0039 §3).
//!
//! Logged: counts, sequence numbers and `accepted_through`. Never a body,
//! an entry's data, a signature or a token.

use super::*;
use crate::store::outbox;

/// The most entries a batch carries (ADR 0039 §2, `sync.push_max_entries`).
pub const MAX_ENTRIES: usize = 200;
/// Batches stay under the server's 1 MiB (`sync.push_max_bytes`).
pub const MAX_BYTES: usize = 1_000_000;
/// The most batches one device sends a round, so the pull isn't held up.
const MAX_BATCHES: usize = 25;
/// What a batch's signature covers before its body.
pub const SIGNED_PREFIX: &str = "local-pos/sync-batch/v1\n";

/// Who is pushing: the device, its tenant and its key.
pub(crate) struct Pusher<'a> {
    pub tenant_id: &'a str,
    pub device_id: &'a str,
    pub key_name: &'a str,
    pub home: KeyHome,
    /// The device's token; none for a revoked or retired device.
    pub token: Option<&'a Token>,
}

impl Device {
    /// A new entry's UUID (version 7).
    fn entry_id(&self) -> String {
        let mut random = [0u8; 10];
        let _ = self.keys.random(&mut random);
        keys::uuid_v7(self.now().max(0) as u64, random)
    }

    /// Puts PIN events, discards and reprints into the outbox for the
    /// device signed up now. Logged only when something was added.
    pub(crate) fn adopt_outbox(&self) {
        let adopted = self
            .local
            .with_store(|store| outbox::adopt(store.connection_mut(), &mut || self.entry_id()));
        match adopted {
            Some(Ok(0)) | None => {}
            Some(Ok(added)) => self.note(
                Level::Info,
                "Entries were put in the outbox",
                &[("entries", Value::from(added))],
            ),
            Some(Err(error)) => self.note(
                Level::Error,
                "The outbox couldn't take the PIN events, discards and reprints: tried again next round",
                &[("detail", Value::String(error.to_string()))],
            ),
        }
    }

    /// The device signed up now pushes its entries with its token. A
    /// failure the loop must act on (no answer, 401, 403, 429, a 5xx)
    /// comes back for `after_failure`.
    pub(crate) async fn push_current(
        &self,
        identity: &Identity,
        token: &Token,
    ) -> Result<(), Failure> {
        let Some(home) = identity.home() else {
            return Ok(());
        };
        self.adopt_outbox();
        self.push_device(&Pusher {
            tenant_id: &identity.tenant_id,
            device_id: &identity.device_id,
            key_name: &identity.key_name,
            home,
            token: Some(token),
        })
        .await
    }

    /// Entries of a device revoked or retired since they were written go
    /// by its signature alone (ADR 0039 §4). Failures wait for the next
    /// round.
    pub(crate) async fn push_leftovers(&self, active: Option<&str>) {
        let waiting = self
            .local
            .with_store(|store| outbox::devices_waiting(store.connection()))
            .and_then(Result::ok)
            .unwrap_or_default();
        for device_id in waiting {
            if Some(device_id.as_str()) == active {
                continue;
            }
            let Some((tenant_id, key_name, home)) = self.key_of(&device_id) else {
                continue;
            };
            let pusher = Pusher {
                tenant_id: &tenant_id,
                device_id: &device_id,
                key_name: &key_name,
                home,
                token: None,
            };
            if let Err(failure) = self.push_device(&pusher).await {
                self.note(
                    Level::Warn,
                    "A revoked device's entries didn't reach the server this round",
                    &[
                        ("device_id", Value::String(device_id.clone())),
                        ("failure", Value::String(failure.describe())),
                    ],
                );
            }
        }
    }

    /// The tenant, key name and key store of `device_id`: the device signed
    /// up now (once revoked or rejected), or one retired by a sign-up.
    fn key_of(&self, device_id: &str) -> Option<(String, String, KeyHome)> {
        if let Some(identity) = self.identity().filter(|id| id.device_id == device_id) {
            return Some((
                identity.tenant_id.clone(),
                identity.key_name.clone(),
                identity.home()?,
            ));
        }
        let retired: Vec<Value> = self
            .local
            .with_store(|store| pull::meta(store.connection(), RETIRED))
            .and_then(Result::ok)
            .flatten()
            .and_then(|text| serde_json::from_str(&text).ok())
            .unwrap_or_default();
        let found = retired
            .iter()
            .find(|record| record["device_id"].as_str() == Some(device_id))?;
        Some((
            found["tenant_id"].as_str()?.to_string(),
            found["key_name"].as_str()?.to_string(),
            KeyHome::parse(found["key_home"].as_str()?)?,
        ))
    }

    /// Settles the device signed up now on the pull's `accepted_through`.
    pub(crate) fn settle_from_pull(&self, identity: &Identity) {
        let through = self
            .local
            .with_store(|store| pull::meta(store.connection(), pull::ACCEPTED_THROUGH))
            .and_then(Result::ok)
            .flatten()
            .and_then(|text| text.parse::<i64>().ok());
        if let Some(through) = through {
            self.settle(&identity.device_id, through, false);
        }
    }

    /// What the server has of `device_id`; logs what goes again.
    fn settle(&self, device_id: &str, through: i64, revoked: bool) {
        let at = stamp(self.now());
        let settled = self
            .local
            .with_store(|store| outbox::settle(store.connection_mut(), device_id, through, &at));
        if let Some(Ok(settled)) = settled {
            if settled.resend > 0 {
                self.note(
                    Level::Warn,
                    "The server lacks entries it had: they go again",
                    &[
                        ("device_id", Value::String(device_id.into())),
                        ("accepted_through", Value::from(through)),
                        ("resend", Value::from(settled.resend)),
                        ("revoked", Value::Bool(revoked)),
                    ],
                );
            }
        }
    }

    /// Sends `pusher`'s entries until none wait, its push stops, or the
    /// round's batches are used.
    async fn push_device(&self, pusher: &Pusher<'_>) -> Result<(), Failure> {
        let device_id = pusher.device_id;
        let revoked = pusher.token.is_none();
        let numbered = self
            .local
            .with_store(|store| outbox::claim(store.connection_mut(), device_id));
        if let Some(Err(error)) = numbered {
            self.note(
                Level::Error,
                "The outbox couldn't number its entries: tried again next round",
                &[("detail", Value::String(error.to_string()))],
            );
            return Ok(());
        }
        let mut limit = MAX_ENTRIES;
        for _ in 0..MAX_BATCHES {
            let read = self.local.with_store(|store| {
                let conn = store.connection();
                if outbox::attention(conn, device_id)?.is_some() {
                    return Ok(None);
                }
                let entries = outbox::next_batch(conn, device_id, limit)?;
                let report = outbox::report(conn, device_id)?;
                Ok::<_, rusqlite::Error>(Some((entries, report)))
            });
            let Some(Ok(Some((entries, (count, oldest))))) = read else {
                return Ok(());
            };
            if entries.is_empty() {
                return Ok(());
            }
            let body = batch_body(pusher, &entries, count, oldest.as_deref());
            if body.len() > MAX_BYTES && limit > 1 {
                limit = (entries.len() / 2).max(1);
                continue;
            }
            let Some(signature) = self.sign_batch(pusher, &body) else {
                return Ok(());
            };
            let answer = self.server.push(pusher.token, body, &signature).await?;
            match answer.code {
                200 => self.accepted(pusher, &entries, &answer),
                409 => {
                    let seq = answer.body.get("seq").and_then(Value::as_i64);
                    let _ = self.local.with_store(|store| {
                        outbox::set_attention(store.connection(), device_id, "sequence_conflict")
                    });
                    if let Some(through) = answer.accepted_through() {
                        self.settle(device_id, through, revoked);
                    }
                    self.note(
                        Level::Error,
                        "The server refused a batch: an entry's number was already used with other content. This PC needs attention: an Admin must revoke it and record its last numbers",
                        &[
                            ("device_id", Value::String(device_id.into())),
                            ("seq", seq.map_or(Value::Null, Value::from)),
                            ("revoked", Value::Bool(revoked)),
                        ],
                    );
                    return Ok(());
                }
                413 if limit > 1 => {
                    limit = (entries.len() / 2).max(1);
                }
                413 | 422 => {
                    if let Some(through) = answer.accepted_through() {
                        self.settle(device_id, through, revoked);
                    }
                    let status = answer.status().unwrap_or_default().to_string();
                    if revoked && status == "invalid" {
                        // Unproven: past its 90 days, or the business is
                        // closed. Its push stops; the entries stay.
                        let _ = self.local.with_store(|store| {
                            outbox::set_attention(store.connection(), device_id, "not_heard")
                        });
                    }
                    self.note(
                        Level::Error,
                        "The server refused a batch",
                        &[
                            ("device_id", Value::String(device_id.into())),
                            ("code", Value::from(answer.code)),
                            ("status", Value::String(status)),
                            ("first_seq", Value::from(entries[0].seq)),
                            ("entries", Value::from(entries.len())),
                            ("revoked", Value::Bool(revoked)),
                        ],
                    );
                    return Ok(());
                }
                _ => return Err(answer.failure()),
            }
        }
        Ok(())
    }

    /// A 200: each entry stored or held is accepted; then what the server
    /// says it has.
    fn accepted(&self, pusher: &Pusher<'_>, entries: &[outbox::Entry], answer: &Pushed) {
        let results = answer
            .body
            .get("results")
            .and_then(Value::as_array)
            .cloned()
            .unwrap_or_default();
        let mut seqs = Vec::new();
        let mut held = 0;
        for result in &results {
            let (Some(id), Some(seq), Some(outcome)) = (
                result.get("id").and_then(Value::as_str),
                result.get("seq").and_then(Value::as_i64),
                result.get("result").and_then(Value::as_str),
            ) else {
                continue;
            };
            let ours = entries
                .iter()
                .any(|entry| entry.seq == seq && entry.id.eq_ignore_ascii_case(id));
            if ours && matches!(outcome, "stored" | "held") {
                seqs.push(seq);
                held += usize::from(outcome == "held");
            }
        }
        let at = stamp(self.now());
        let _ = self.local.with_store(|store| {
            outbox::mark_accepted(store.connection_mut(), pusher.device_id, &seqs, &at)
        });
        let through = answer.accepted_through();
        if let Some(through) = through {
            self.settle(pusher.device_id, through, pusher.token.is_none());
        }
        self.note(
            Level::Info,
            "A batch reached the server",
            &[
                ("device_id", Value::String(pusher.device_id.into())),
                ("first_seq", Value::from(entries[0].seq)),
                ("last_seq", Value::from(entries[entries.len() - 1].seq)),
                ("accepted", Value::from(seqs.len())),
                ("held", Value::from(held)),
                ("accepted_through", through.map_or(Value::Null, Value::from)),
                ("revoked", Value::Bool(pusher.token.is_none())),
            ],
        );
    }

    /// The batch's signature (ADR 0039 §2), or none when the key couldn't
    /// sign (logged).
    fn sign_batch(&self, pusher: &Pusher<'_>, body: &str) -> Option<String> {
        let mut message = SIGNED_PREFIX.as_bytes().to_vec();
        message.extend_from_slice(body.as_bytes());
        let signed = self
            .keys
            .sha256(&message)
            .and_then(|digest| self.keys.sign(pusher.key_name, pusher.home, &digest));
        match signed {
            Ok(signature) => Some(keys::base64url(&signature)),
            Err(detail) => {
                self.note(
                    Level::Error,
                    "The device's key couldn't sign a batch: tried again next round",
                    &[("detail", Value::String(detail))],
                );
                None
            }
        }
    }
}

/// A batch's body, version 1 (ADR 0039 §2).
pub(crate) fn batch_body(
    pusher: &Pusher<'_>,
    entries: &[outbox::Entry],
    count: i64,
    oldest: Option<&str>,
) -> String {
    let entries: Vec<Value> = entries
        .iter()
        .map(|entry| {
            json!({
                "id": entry.id,
                "seq": entry.seq,
                "kind": entry.kind,
                "at": entry.at,
                "data": entry.data,
            })
        })
        .collect();
    json!({
        "v": 1,
        "tenant_id": pusher.tenant_id,
        "device_id": pusher.device_id,
        "outbox": { "count": count, "oldest_at": oldest },
        "entries": entries,
    })
    .to_string()
}

#[cfg(test)]
mod tests;
