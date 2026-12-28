//! Calls to our server's device and sync API, version 1 (ADR 0022 §8,
//! ADR 0038, ADR 0047 §7).
//!
//! - **HTTPS only.** The client refuses any other scheme
//!   (`https_only`), and certificates are checked by Windows (schannel,
//!   through native-tls) as for any HTTPS site: nothing here turns that off.
//!   Tests alone may talk plain HTTP, to a stub on 127.0.0.1.
//! - **Time limits:** 10 seconds to connect, 30 seconds between reads, and
//!   a minute for a whole request, so a dead network never hangs a loop.
//! - A plain User-Agent, `LocalPOS-Counter/<version>`: nothing about the PC.
//! - Errors carry the HTTP status, the server's `status` word and the names
//!   of fields it refused. Never a URL (a pull's carries the cursor), a
//!   body, a token, a nonce or a signature.

use std::time::Duration;

use reqwest::{Client, StatusCode, Url};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

pub const CONNECT_TIMEOUT: Duration = Duration::from_secs(10);
pub const READ_TIMEOUT: Duration = Duration::from_secs(30);
pub const REQUEST_TIMEOUT: Duration = Duration::from_secs(60);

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

/// Why a call didn't get the answer it wanted.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Failure {
    /// No answer: offline, a timeout, a certificate the PC doesn't trust.
    Unreachable(String),
    /// An answer, but not a good one: its HTTP status, the server's
    /// `status` word if it sent one, and the fields it refused (422).
    Refused {
        code: u16,
        status: Option<String>,
        fields: Vec<String>,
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
            Failure::Refused {
                code,
                status,
                fields,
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
            .map_err(|e| Failure::Unreachable(e.without_url().to_string()))?;
        let code = response.status();
        let body = response
            .bytes()
            .await
            .map_err(|e| Failure::Unreachable(e.without_url().to_string()))?;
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

    /// `GET /api/v1/sync/pull`: one page, from `cursor` (none: a full pull).
    pub async fn pull(&self, token: &Token, cursor: Option<&str>) -> Result<Value, Failure> {
        let mut url = self.url("api/v1/sync/pull");
        if let Some(cursor) = cursor {
            url.query_pairs_mut().append_pair("cursor", cursor);
        }
        let request = self.client.get(url).bearer_auth(&token.0);
        let (_, value) = self.send(request).await?;
        Ok(value)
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
