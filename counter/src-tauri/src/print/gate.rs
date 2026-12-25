//! No print without the window and a deliberate action (ADR 0046 §7,
//! ADR 0047 §5).
//!
//! Rust refuses a print unless the counter's window is visible, not
//! minimised, focused and the foreground window, both when the action
//! starts and when the print runs. Every print takes a one-use token,
//! issued when the user starts the action (Print, Save and print, or the
//! reprint confirmation opening) and bound to its purpose and document.
//!
//! A reprint's token is accepted only after `REPRINT_DELAY`, so held or
//! injected keys can't open the confirmation and confirm it in one burst;
//! pressed too soon, the token stays and the user presses again. Tokens
//! expire after `TOKEN_LIFE` and are never logged.

use std::collections::HashMap;
use std::sync::{Mutex, MutexGuard};
use std::time::{Duration, Instant};

use serde::Deserialize;

/// What a print is for.
#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq)]
#[serde(rename_all = "snake_case")]
pub enum Purpose {
    /// The first print of a saved document, or of a test receipt.
    Print,
    /// A later print, after the confirmation.
    Reprint,
}

/// The window's state as Windows reports it.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct WindowFacts {
    pub visible: bool,
    pub minimised: bool,
    pub focused: bool,
    pub foreground: bool,
}

/// Something that can say what state the counter's window is in.
pub trait WindowState {
    fn facts(&self) -> WindowFacts;
}

/// Why a print was refused. The screens translate each by its key.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Refusal {
    /// The window is hidden, minimised, or not in front with the keyboard.
    NotInFront,
    /// No such token, used already, or for another purpose or document.
    NoAction,
    /// The token is older than `TOKEN_LIFE`.
    Expired,
    /// A reprint confirmed before `REPRINT_DELAY`.
    TooSoon,
}

impl Refusal {
    pub fn key(self) -> &'static str {
        match self {
            Refusal::NotInFront => "not_in_front",
            Refusal::NoAction => "no_action",
            Refusal::Expired => "expired",
            Refusal::TooSoon => "too_soon",
        }
    }
}

pub const REPRINT_DELAY: Duration = Duration::from_millis(600);
pub const TOKEN_LIFE: Duration = Duration::from_secs(60);

/// The window may print only when all four hold.
pub fn in_front(facts: WindowFacts) -> Result<(), Refusal> {
    if facts.visible && !facts.minimised && facts.focused && facts.foreground {
        Ok(())
    } else {
        Err(Refusal::NotInFront)
    }
}

struct Issued {
    purpose: Purpose,
    document: String,
    at: Instant,
}

pub struct Tokens {
    issued: Mutex<HashMap<String, Issued>>,
    reprint_delay: Duration,
    life: Duration,
}

impl Default for Tokens {
    fn default() -> Self {
        Self::new(REPRINT_DELAY, TOKEN_LIFE)
    }
}

impl Tokens {
    pub fn new(reprint_delay: Duration, life: Duration) -> Self {
        Self {
            issued: Mutex::new(HashMap::new()),
            reprint_delay,
            life,
        }
    }

    fn lock(&self) -> MutexGuard<'_, HashMap<String, Issued>> {
        self.issued
            .lock()
            .unwrap_or_else(|poisoned| poisoned.into_inner())
    }

    /// Issues a token for `purpose` on `document`, only while the window is
    /// in front. `fresh` makes the token's random value.
    pub fn issue(
        &self,
        window: &dyn WindowState,
        purpose: Purpose,
        document: &str,
        fresh: impl FnOnce() -> String,
    ) -> Result<String, Refusal> {
        in_front(window.facts())?;
        let mut issued = self.lock();
        let life = self.life;
        issued.retain(|_, one| one.at.elapsed() <= life);
        let token = fresh();
        issued.insert(
            token.clone(),
            Issued {
                purpose,
                document: document.to_string(),
                at: Instant::now(),
            },
        );
        Ok(token)
    }

    /// Takes the token for one print: the window must still be in front,
    /// the token match its purpose and document, and a reprint's be old
    /// enough. Used once, whatever happens to the print after.
    pub fn take(
        &self,
        window: &dyn WindowState,
        token: &str,
        purpose: Purpose,
        document: &str,
    ) -> Result<(), Refusal> {
        let mut issued = self.lock();
        let Some(found) = issued.get(token) else {
            return Err(Refusal::NoAction);
        };
        if found.purpose != purpose || found.document != document {
            issued.remove(token);
            return Err(Refusal::NoAction);
        }
        if found.at.elapsed() > self.life {
            issued.remove(token);
            return Err(Refusal::Expired);
        }
        if purpose == Purpose::Reprint && found.at.elapsed() < self.reprint_delay {
            // Kept: the user presses again a moment later.
            return Err(Refusal::TooSoon);
        }
        in_front(window.facts())?;
        issued.remove(token);
        Ok(())
    }
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use std::cell::Cell;

    pub(crate) struct Fake(pub Cell<WindowFacts>);

    impl WindowState for Fake {
        fn facts(&self) -> WindowFacts {
            self.0.get()
        }
    }

    pub(crate) const FRONT: WindowFacts = WindowFacts {
        visible: true,
        minimised: false,
        focused: true,
        foreground: true,
    };

    fn counter() -> impl FnMut() -> String {
        let mut n = 0;
        move || {
            n += 1;
            format!("token-{n}")
        }
    }

    #[test]
    fn prints_only_from_a_visible_focused_window_in_front() {
        assert_eq!(in_front(FRONT), Ok(()));
        for facts in [
            WindowFacts {
                visible: false,
                ..FRONT
            },
            WindowFacts {
                minimised: true,
                ..FRONT
            },
            WindowFacts {
                focused: false,
                ..FRONT
            },
            WindowFacts {
                foreground: false,
                ..FRONT
            },
        ] {
            assert_eq!(in_front(facts), Err(Refusal::NotInFront), "{facts:?}");
        }
    }

    #[test]
    fn takes_each_token_once_for_its_purpose_and_document() {
        let tokens = Tokens::new(Duration::ZERO, TOKEN_LIFE);
        let window = Fake(Cell::new(FRONT));
        let mut fresh = counter();

        let token = tokens
            .issue(&window, Purpose::Print, "bill-1", &mut fresh)
            .unwrap();
        assert_eq!(
            tokens.take(&window, &token, Purpose::Print, "bill-1"),
            Ok(())
        );
        assert_eq!(
            tokens.take(&window, &token, Purpose::Print, "bill-1"),
            Err(Refusal::NoAction)
        );

        let other = tokens
            .issue(&window, Purpose::Print, "bill-1", &mut fresh)
            .unwrap();
        assert_eq!(
            tokens.take(&window, &other, Purpose::Print, "bill-2"),
            Err(Refusal::NoAction)
        );
        let reprint = tokens
            .issue(&window, Purpose::Print, "bill-1", &mut fresh)
            .unwrap();
        assert_eq!(
            tokens.take(&window, &reprint, Purpose::Reprint, "bill-1"),
            Err(Refusal::NoAction)
        );
        assert_eq!(
            tokens.take(&window, "made-up", Purpose::Print, "bill-1"),
            Err(Refusal::NoAction)
        );
    }

    #[test]
    fn refuses_a_token_while_the_window_is_minimised_or_behind() {
        let tokens = Tokens::new(Duration::ZERO, TOKEN_LIFE);
        let window = Fake(Cell::new(WindowFacts {
            minimised: true,
            ..FRONT
        }));
        let mut fresh = counter();
        assert_eq!(
            tokens.issue(&window, Purpose::Print, "bill-1", &mut fresh),
            Err(Refusal::NotInFront)
        );

        window.0.set(FRONT);
        let token = tokens
            .issue(&window, Purpose::Print, "bill-1", &mut fresh)
            .unwrap();
        window.0.set(WindowFacts {
            foreground: false,
            ..FRONT
        });
        assert_eq!(
            tokens.take(&window, &token, Purpose::Print, "bill-1"),
            Err(Refusal::NotInFront)
        );
    }

    #[test]
    fn makes_a_reprint_wait_a_moment_and_keeps_the_token_meanwhile() {
        let tokens = Tokens::new(Duration::from_millis(80), TOKEN_LIFE);
        let window = Fake(Cell::new(FRONT));
        let token = tokens
            .issue(&window, Purpose::Reprint, "bill-1", counter())
            .unwrap();

        assert_eq!(
            tokens.take(&window, &token, Purpose::Reprint, "bill-1"),
            Err(Refusal::TooSoon)
        );
        std::thread::sleep(Duration::from_millis(120));
        assert_eq!(
            tokens.take(&window, &token, Purpose::Reprint, "bill-1"),
            Ok(())
        );
    }

    #[test]
    fn expires_an_old_token() {
        let tokens = Tokens::new(Duration::ZERO, Duration::from_millis(30));
        let window = Fake(Cell::new(FRONT));
        let token = tokens
            .issue(&window, Purpose::Print, "bill-1", counter())
            .unwrap();
        std::thread::sleep(Duration::from_millis(60));
        assert_eq!(
            tokens.take(&window, &token, Purpose::Print, "bill-1"),
            Err(Refusal::Expired)
        );
    }
}
