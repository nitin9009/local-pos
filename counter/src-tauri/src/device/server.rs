//! Calls to our server's device, sync and counter API, version 1 (ADR 0022
//! §8, ADR 0023 §7, ADR 0038, ADR 0047 §7).
//!
//! - **HTTPS only.** The client refuses any other scheme
//!   (`https_only`), and certificates are checked by Windows (schannel,
//!   through native-tls) as for any HTTPS site: nothing here turns that off.
//!   Tests alone may talk plain HTTP, to a stub on 127.0.0.1.
//! - **Time limits:** 10 seconds to connect, 30 seconds between reads, and
//!   a minute for a whole request, so a dead network never hangs a loop.
//! - A plain User-Agent, `LocalPOS-Counter/<version>`: nothing about the PC.
//! - Errors carry the HTTP status, the server's `status` word, the names
//!   of fields it refused, `Retry-After` and the server's own sentence (to
//!   show, never to log). Never a URL (a pull's carries the cursor), a
//!   body, a token, a nonce, a signature or a PIN.

use std::time::Duration;

use reqwest::{Client, StatusCode, Url};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

pub const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
pub const READ_TIMEOUT: Duration = Duration::from_secs(30);
pub const REQUEST_TIMEOUT: Duration = Duration::from_secs(60);

/// A push's answer, whatever its code. Never logged whole.
#[derive(Debug, Clone, PartialEq)]
pub struct Pushed {
    pub code: u16,
    pub body: Value,
}

impl Pushed {
    /// The server's `status` word, on a refusal.
    pub fn status(&self) -> Option<&str> {
        self.body.get("status").and_then(Value::as_str)
    }

    /// Where the server has every entry of the device (ADR 0039 §11).
    pub fn accepted_through(&self) -> Option<i64> {
        self.body.get("accepted_through").and_then(Value::as_i64)
    }

    /// The same answer as a failure, for the loop's own handling.
    pub fn failure(&self) -> Failure {
        Failure::Refused {
            code: self.code,
            status: self
                .status()
                .map(|status| status.chars().take(40).collect()),
            fields: Vec::new(),
            retry_after: None,
            message: self
                .body
                .get("message")
                .and_then(Value::as_str)
                .map(|text| text.chars().take(300).collect()),
        }
    }
}

/// A device token: an hour's access, kept in memory only and never logged.
#[derive(Clone, PartialEq, Eq)]
pub struct Token(String);

impl Token {
    pub fn new(text: String) -> Self {
        Self(text)
    }
}

impl std::fmt::Debug for Token {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Token([redacted])")
    }
}

/// A call that got no answer: timed out, or never reached the server.
fn no_answer(error: reqwest::Error) -> Failure {
    if error.is_timeout() {
        Failure::TimedOut
    } else {
        Failure::Unreachable(error.without_url().to_string())
    }
}

/// Why a call didn't get the answer it wanted.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Failure {
    /// No answer: offline, a refused connection, a certificate the PC
    /// doesn't trust.
    Unreachable(String),
    /// No answer within the time limits (connect, read or the whole request).
    TimedOut,
    /// An answer, but not a good one: its HTTP status, the server's
    /// `status` word if it sent one, and the fields it refused (422).
    Refused {
        code: u16,
        status: Option<String>,
        fields: Vec<String>,
        /// `Retry-After`, in seconds.
        retry_after: Option<u64>,
        /// The first refusal's sentence (a field's, else the message), in
        /// the server's words, for the screens only: `describe` leaves it
        /// out of the log.
        message: Option<String>,
    },
    /// A good status with a body this app can't read.
    Unreadable,
}

impl Failure {
    pub fn code(&self) -> Option<u16> {
        match self {
            Failure::Refused { code, .. } => Some(*code),
            _ => None,
        }
    }

    pub fn status(&self) -> Option<&str> {
        match self {
            Failure::Refused { status, .. } => status.as_deref(),
            _ => None,
        }
    }

    /// For the log: never a URL or a body.
    pub fn describe(&self) -> String {
        match self {
            Failure::Unreachable(detail) => format!("unreachable: {detail}"),
            Failure::TimedOut => "timed out".into(),
            Failure::Refused {
                code,
                status,
                fields,
                ..
            } => {
                let mut text = format!("HTTP {code}");
                if let Some(status) = status {
                    text.push_str(&format!(" ({status})"));
                }
                if !fields.is_empty() {
                    text.push_str(&format!(" fields: {}", fields.join(", ")));
                }
                text
            }
            Failure::Unreadable => "unreadable answer".into(),
        }
    }
}

#[derive(Debug, Clone, Deserialize, Serialize, PartialEq, Eq)]
pub struct Named {
    pub id: String,
    pub name: String,
}

/// The device as the server describes it.
#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct DeviceInfo {
    pub id: String,
    pub tenant_id: String,
    pub name: String,
    pub status: String,
    pub fingerprint: String,
    pub branch: Named,
    pub counter: Option<Named>,
}

#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct Enrolled {
    pub tenant_id: String,
    pub device_id: String,
    pub fingerprint: String,
    pub status: String,
}

#[derive(Deserialize)]
struct Challenge {
    nonce: String,
}

#[derive(Deserialize)]
struct IssuedBody {
    token: String,
    offline_until: String,
    device: DeviceInfo,
}

#[derive(Debug)]
pub struct Issued {
    pub token: Token,
    pub offline_until: String,
    pub device: DeviceInfo,
}

#[derive(Debug, Deserialize)]
pub struct Shown {
    pub device: DeviceInfo,
    pub offline_until: String,
}

/// A counter session's token (`{id}|{secret}`): kept in memory only and
/// never logged.
#[derive(Clone, PartialEq, Eq)]
pub struct SessionToken(String);

impl SessionToken {
    pub fn new(text: String) -> Self {
        Self(text)
    }
}

impl std::fmt::Debug for SessionToken {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("SessionToken([redacted])")
    }
}

/// A cashier as `GET /counter/cashiers` lists them.
#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct CashierInfo {
    pub membership_id: String,
    pub name: String,
    pub has_pin: bool,
    pub pin_version: Option<i64>,
}

#[derive(Deserialize)]
struct CashierList {
    cashiers: Vec<CashierInfo>,
}

/// A counter session as the server describes it.
#[derive(Debug, Clone, Deserialize, PartialEq, Eq)]
pub struct SessionInfo {
    pub id: String,
    pub membership_id: String,
    pub name: String,
    pub must_change: bool,
    pub expires_at: String,
    pub idle_seconds: u64,
}

/// `GET /counter/session`'s answer, and the rest of a sign-in's.
#[derive(Debug, Clone, Deserialize, PartialEq)]
pub struct Described {
    pub session: SessionInfo,
    pub permissions: Vec<String>,
    pub limits: Value,
}

#[derive(Deserialize)]
struct OpenedBody {
    token: String,
    #[serde(flatten)]
    described: Described,
}

/// A PIN sign-in's answer.
#[derive(Debug)]
pub struct Opened {
    pub token: SessionToken,
    pub described: Described,
}

/// What a sign-up sends.
pub struct Enrolment<'a> {
    pub code: &'a str,
    pub public_key: &'a str,
    pub device_id: &'a str,
    pub name: &'a str,
    pub app_version: &'a str,
    pub key_protection: &'a str,
}

pub struct Server {
    client: Client,
    base: Url,
}

impl Server {
    /// A client for `base`, which must be HTTPS (tests: plain HTTP to
    /// 127.0.0.1 only).
    pub fn new(base: &str, version: &str) -> Result<Self, String> {
        let base = Url::parse(base).map_err(|_| "the server address isn't a URL".to_string())?;
        let https = base.scheme() == "https";
        let test_stub =
            cfg!(test) && base.scheme() == "http" && base.host_str() == Some("127.0.0.1");
        if !https && !test_stub {
            return Err("the server address must be HTTPS".into());
        }
        let mut builder = Client::builder()
            .https_only(!test_stub)
            .connect_timeout(CONNECT_TIMEOUT)
            .read_timeout(READ_TIMEOUT)
            .timeout(REQUEST_TIMEOUT)
            .user_agent(format!("LocalPOS-Counter/{version}"));
        if test_stub {
            builder = builder.no_proxy();
        }
        let client = builder
            .build()
            .map_err(|e| format!("the HTTP client couldn't start: {}", e.without_url()))?;
        Ok(Self { client, base })
    }

    fn url(&self, path: &str) -> Url {
        self.base
            .join(path)
            .expect("API paths are fixed and relative")
    }

    async fn send(&self, request: reqwest::RequestBuilder) -> Result<(StatusCode, Value), Failure> {
        let response = request
            .header("Accept", "application/json")
            .send()
            .await
            .map_err(no_answer)?;
        let code = response.status();
        let retry_after = response
            .headers()
            .get("Retry-After")
            .and_then(|value| value.to_str().ok())
            .and_then(|value| value.trim().parse::<u64>().ok());
        let body = response.bytes().await.map_err(no_answer)?;
        let value: Value = serde_json::from_slice(&body).unwrap_or(Value::Null);
        if code.is_success() {
            if value.is_null() {
                return Err(Failure::Unreadable);
            }
            return Ok((code, value));
        }
        Err(Failure::Refused {
            code: code.as_u16(),
            status: value
                .get("status")
                .and_then(Value::as_str)
                .map(|status| status.chars().take(40).collect()),
            fields: value
                .get("errors")
                .and_then(Value::as_object)
                .map(|errors| errors.keys().take(10).cloned().collect())
                .unwrap_or_default(),
            retry_after,
            message: value
                .get("errors")
                .and_then(Value::as_object)
                .and_then(|errors| errors.values().next())
                .and_then(|first| first.get(0))
                .or_else(|| value.get("message"))
                .and_then(Value::as_str)
                .map(|text| text.chars().take(300).collect()),
        })
    }

    fn read<T: serde::de::DeserializeOwned>(value: Value) -> Result<T, Failure> {
        serde_json::from_value(value).map_err(|_| Failure::Unreadable)
    }

    /// `POST /api/v1/devices/enrol`.
    pub async fn enrol(&self, enrolment: &Enrolment<'_>) -> Result<Enrolled, Failure> {
        let request = self
            .client
            .post(self.url("api/v1/devices/enrol"))
            .json(&json!({
                "code": enrolment.code,
                "public_key": enrolment.public_key,
                "device_id": enrolment.device_id,
                "name": enrolment.name,
                "app_version": enrolment.app_version,
                "key_protection": enrolment.key_protection,
            }));
        let (_, value) = self.send(request).await?;
        Self::read(value)
    }

    /// `POST /api/v1/devices/challenge`: a nonce to sign.
    pub async fn challenge(&self, tenant_id: &str, device_id: &str) -> Result<String, Failure> {
        let request = self
            .client
            .post(self.url("api/v1/devices/challenge"))
            .json(&json!({ "tenant_id": tenant_id, "device_id": device_id }));
        let (_, value) = self.send(request).await?;
        Self::read::<Challenge>(value).map(|challenge| challenge.nonce)
    }

    /// `POST /api/v1/devices/token`.
    pub async fn token(
        &self,
        tenant_id: &str,
        device_id: &str,
        nonce: &str,
        signature: &str,
    ) -> Result<Issued, Failure> {
        let request = self
            .client
            .post(self.url("api/v1/devices/token"))
            .json(&json!({
                "tenant_id": tenant_id,
                "device_id": device_id,
                "nonce": nonce,
                "signature": signature,
            }));
        let (_, value) = self.send(request).await?;
        let body: IssuedBody = Self::read(value)?;
        Ok(Issued {
            token: Token(body.token),
            offline_until: body.offline_until,
            device: body.device,
        })
    }

    /// `GET /api/v1/device`: the device and its lease; also the heartbeat.
    pub async fn device(&self, token: &Token) -> Result<Shown, Failure> {
        let request = self
            .client
            .get(self.url("api/v1/device"))
            .bearer_auth(&token.0);
        let (_, value) = self.send(request).await?;
        Self::read(value)
    }

    /// `GET /api/v1/sync/pull`: one page, from `cursor` (none: a full pull),
    /// with the outbox report (ADR 0039 §8): how many bills wait, and when
    /// the oldest was saved.
    pub async fn pull(
        &self,
        token: &Token,
        cursor: Option<&str>,
        outbox: Option<(i64, Option<&str>)>,
    ) -> Result<Value, Failure> {
        let mut url = self.url("api/v1/sync/pull");
        if let Some(cursor) = cursor {
            url.query_pairs_mut().append_pair("cursor", cursor);
        }
        if let Some((count, oldest)) = outbox {
            url.query_pairs_mut()
                .append_pair("outbox_count", &count.to_string());
            if let Some(oldest) = oldest {
                url.query_pairs_mut()
                    .append_pair("outbox_oldest_at", oldest);
            }
        }
        let request = self.client.get(url).bearer_auth(&token.0);
        let (_, value) = self.send(request).await?;
        Ok(value)
    }

    /// `POST /api/v1/sync/push`: a signed batch (ADR 0039 §2), with the
    /// device's token, or without one for a revoked device's last batches
    /// (§4). Answers whatever the server said, refusals included: they
    /// carry `accepted_through` (§11). Only a call with no answer fails.
    pub async fn push(
        &self,
        token: Option<&Token>,
        body: String,
        signature: &str,
    ) -> Result<Pushed, Failure> {
        let mut request = self
            .client
            .post(self.url("api/v1/sync/push"))
            .header("Accept", "application/json")
            .header("Content-Type", "application/json")
            .header("X-Batch-Signature", signature)
            .body(body);
        if let Some(token) = token {
            request = request.bearer_auth(&token.0);
        }
        let response = request.send().await.map_err(no_answer)?;
        let code = response.status().as_u16();
        let bytes = response.bytes().await.map_err(no_answer)?;
        Ok(Pushed {
            code,
            body: serde_json::from_slice(&bytes).unwrap_or(Value::Null),
        })
    }

    /// `GET /api/v1/counter/cashiers`: who may sign in at this counter.
    pub async fn counter_cashiers(&self, token: &Token) -> Result<Vec<CashierInfo>, Failure> {
        let request = self
            .client
            .get(self.url("api/v1/counter/cashiers"))
            .bearer_auth(&token.0);
        let (_, value) = self.send(request).await?;
        Self::read::<CashierList>(value).map(|list| list.cashiers)
    }

    /// `POST /api/v1/counter/sessions`: a PIN sign-in.
    pub async fn counter_sign_in(
        &self,
        token: &Token,
        membership_id: &str,
        pin: &str,
    ) -> Result<Opened, Failure> {
        let request = self
            .client
            .post(self.url("api/v1/counter/sessions"))
            .bearer_auth(&token.0)
            .json(&json!({ "membership_id": membership_id, "pin": pin }));
        let (_, value) = self.send(request).await?;
        let body: OpenedBody = Self::read(value)?;
        Ok(Opened {
            token: SessionToken(body.token),
            described: body.described,
        })
    }

    fn with_session(
        &self,
        request: reqwest::RequestBuilder,
        token: &Token,
        session: &SessionToken,
    ) -> reqwest::RequestBuilder {
        request
            .bearer_auth(&token.0)
            .header("X-Counter-Session", &session.0)
    }

    /// `GET /api/v1/counter/session`: the session, and its heartbeat.
    pub async fn counter_session(
        &self,
        token: &Token,
        session: &SessionToken,
    ) -> Result<Described, Failure> {
        let request = self.with_session(
            self.client.get(self.url("api/v1/counter/session")),
            token,
            session,
        );
        let (_, value) = self.send(request).await?;
        Self::read(value)
    }

    /// `GET /api/v1/counter/return-bill`: a bill for a return, found as the
    /// server finds one (A7-0, `DeviceReturnBills`). A 422 says why not, in
    /// the server's words under `number`; a 403 `not_allowed`, that the
    /// session lacks `sales.return`. What was typed goes in the URL: it is
    /// never logged here.
    pub async fn counter_return_bill(
        &self,
        token: &Token,
        session: &SessionToken,
        number: &str,
    ) -> Result<Value, Failure> {
        let mut url = self.url("api/v1/counter/return-bill");
        url.query_pairs_mut().append_pair("number", number);
        let request = self.with_session(self.client.get(url), token, session);
        let (_, value) = self.send(request).await?;
        value
            .get("bill")
            .filter(|bill| bill.is_object())
            .cloned()
            .ok_or(Failure::Unreadable)
    }

    /// `PUT /api/v1/counter/pin`: the cashier's own PIN change.
    pub async fn counter_change_pin(
        &self,
        token: &Token,
        session: &SessionToken,
        current_pin: &str,
        new_pin: &str,
    ) -> Result<(), Failure> {
        let request = self
            .with_session(
                self.client.put(self.url("api/v1/counter/pin")),
                token,
                session,
            )
            .json(&json!({ "current_pin": current_pin, "new_pin": new_pin }));
        self.send(request).await.map(|_| ())
    }

    /// `DELETE /api/v1/counter/sessions/current`: signing out, or locking.
    pub async fn counter_sign_out(
        &self,
        token: &Token,
        session: &SessionToken,
    ) -> Result<(), Failure> {
        let request = self.with_session(
            self.client
                .delete(self.url("api/v1/counter/sessions/current")),
            token,
            session,
        );
        self.send(request).await.map(|_| ())
    }

    /// `POST /api/v1/device/key-escrow`. Answers whether the server now
    /// holds the blob (201 stored, 200 already held).
    pub async fn key_escrow(
        &self,
        token: &Token,
        escrow_key_id: &str,
        db_key_id: &str,
        label: &str,
        blob: &str,
    ) -> Result<String, Failure> {
        let request = self
            .client
            .post(self.url("api/v1/device/key-escrow"))
            .bearer_auth(&token.0)
            .json(&json!({
                "escrow_key_id": escrow_key_id,
                "db_key_id": db_key_id,
                "label": label,
                "blob": blob,
            }));
        let (_, value) = self.send(request).await?;
        value
            .get("status")
            .and_then(Value::as_str)
            .map(str::to_string)
            .ok_or(Failure::Unreadable)
    }
}
