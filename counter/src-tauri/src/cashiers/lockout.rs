//! Offline lockouts (ADR 0023 §4 and §6):
//!
//! - **Per cashier:** 5 wrong PINs in a row offline lock that cashier
//!   offline **until an online sign-in**, where the server's state decides
//!   (§6: "a cashier locked offline stays locked until the counter is online
//!   again and the server's state decides"). No lock runs out offline:
//!   pulling the network cable is enough to force the offline check, so
//!   the lock is the only brake on guessing there. A locked cashier's PIN
//!   isn't checked at all.
//! - **Per device:** 10 failed offline sign-ins within 15 minutes, any
//!   cashier, pause PIN entry for 15 minutes.
//!
//! The pause and the failure window run on the monotonic clock (`Duration`
//! since the app started), never the wall clock. A pause in progress when
//! the app starts (after a restart of the app or the PC) begins its full
//! time again, and so do the failures still in the window: moving the
//! clock or restarting never shortens one. A lock is kept in the encrypted
//! database and needs no clock.
//!
//! An offline success clears the in-a-row count. Only an online sign-in
//! clears a lock (the caller deletes the row, `store::pins::clear_lockout`).
//!
//! Pure: the caller loads and saves the rows (`store::pins`).

use std::collections::VecDeque;
use std::time::Duration;

use crate::store::pins::LockoutRow;

pub const WRONG_TO_LOCK: i64 = 5;
pub const DEVICE_FAILURES: usize = 10;
pub const WINDOW: Duration = Duration::from_secs(15 * 60);
pub const PAUSE: Duration = Duration::from_secs(15 * 60);

/// What a failure did.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Failed {
    /// Whether it locked the cashier offline.
    pub locked: bool,
    /// Whether it paused PIN entry on the device.
    pub paused: bool,
}

/// The device's offline failures and pause on this run's clock.
#[derive(Debug, Default)]
pub struct Gate {
    failures: VecDeque<Duration>,
    paused_at: Option<Duration>,
}

fn left(started: Duration, length: Duration, now: Duration) -> Option<u64> {
    let gone = now.saturating_sub(started);
    (gone < length).then(|| (length - gone).as_secs().max(1))
}

impl Gate {
    /// The gate as stored, at the app's start: every failure in the window
    /// and the pause begin again at `now`.
    pub fn restore(now: Duration, failures: usize, paused: bool) -> Self {
        Self {
            failures: std::iter::repeat_n(now, failures).collect(),
            paused_at: paused.then_some(now),
        }
    }

    /// Failures still inside the window, after dropping older ones.
    pub fn failures(&mut self, now: Duration) -> usize {
        while self
            .failures
            .front()
            .is_some_and(|at| now.saturating_sub(*at) >= WINDOW)
        {
            self.failures.pop_front();
        }
        self.failures.len()
    }

    pub fn is_paused(&self) -> bool {
        self.paused_at.is_some()
    }

    /// Seconds left of the device's pause, if PIN entry is paused. When it
    /// ends, the window starts empty.
    pub fn paused(&mut self, now: Duration) -> Option<u64> {
        let at = self.paused_at?;
        match left(at, PAUSE, now) {
            Some(secs) => Some(secs),
            None => {
                self.paused_at = None;
                self.failures.clear();
                None
            }
        }
    }

    /// A wrong PIN for a cashier: counts it, locks them offline at the
    /// fifth in a row, and pauses the device at the tenth in the window.
    pub fn failed(&mut self, row: &mut LockoutRow, now: Duration) -> Failed {
        let mut failed = Failed {
            locked: false,
            paused: false,
        };
        row.wrong_in_row += 1;
        if row.wrong_in_row >= WRONG_TO_LOCK {
            row.locked = true;
            failed.locked = true;
        }
        self.failures.push_back(now);
        if self.failures(now) >= DEVICE_FAILURES && self.paused_at.is_none() {
            self.paused_at = Some(now);
            failed.paused = true;
        }
        failed
    }

    /// A right PIN offline: the in-a-row count goes.
    pub fn succeeded_offline(&mut self, row: &mut LockoutRow) {
        row.wrong_in_row = 0;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn mins(n: u64) -> Duration {
        Duration::from_secs(n * 60)
    }

    #[test]
    fn five_wrong_in_a_row_lock_until_online_whatever_the_time() {
        let mut gate = Gate::default();
        let mut row = LockoutRow::default();
        for n in 0..4 {
            assert_eq!(
                gate.failed(&mut row, mins(n)),
                Failed {
                    locked: false,
                    paused: false
                }
            );
            assert!(!row.locked);
        }
        assert!(gate.failed(&mut row, mins(4)).locked);
        assert_eq!(
            row,
            LockoutRow {
                wrong_in_row: 5,
                locked: true
            }
        );
        // Nothing in the gate ends it: no time, no pause running out, no
        // offline success.
        gate.paused(mins(10_000));
        gate.succeeded_offline(&mut row);
        assert!(row.locked);
    }

    #[test]
    fn an_offline_success_clears_the_count() {
        let mut gate = Gate::default();
        let mut row = LockoutRow::default();
        for _ in 0..4 {
            gate.failed(&mut row, mins(0));
        }
        gate.succeeded_offline(&mut row);
        assert_eq!(row, LockoutRow::default());
        for _ in 0..4 {
            assert!(!gate.failed(&mut row, mins(1)).locked);
        }
    }

    #[test]
    fn ten_failures_in_15_minutes_pause_the_device_for_15() {
        let mut gate = Gate::default();
        let (mut a, mut b) = (LockoutRow::default(), LockoutRow::default());
        for n in 0..9 {
            let row = if n % 2 == 0 { &mut a } else { &mut b };
            assert!(!gate.failed(row, mins(n)).paused);
        }
        assert_eq!(gate.paused(mins(9)), None);
        assert!(gate.failed(&mut b, mins(14)).paused);
        assert_eq!(gate.paused(mins(15)), Some(14 * 60));
        assert_eq!(gate.paused(mins(29)), None);
        assert_eq!(gate.failures(mins(29)), 0, "the window starts empty");
    }

    #[test]
    fn failures_older_than_15_minutes_leave_the_window() {
        let mut gate = Gate::default();
        let mut rows: Vec<LockoutRow> = vec![LockoutRow::default(); 10];
        for row in rows.iter_mut().take(9) {
            gate.failed(row, mins(0));
        }
        assert!(!gate.failed(&mut rows[9], mins(15)).paused);
        assert_eq!(gate.failures(mins(15)), 1);
    }

    #[test]
    fn a_restart_begins_the_pause_and_the_failures_again() {
        let start = Duration::from_secs(3);
        let mut gate = Gate::restore(start, 4, true);
        assert_eq!(gate.paused(start + mins(14)), Some(60));
        assert_eq!(gate.paused(start + mins(15)), None);
        let mut gate = Gate::restore(start, 4, false);
        assert_eq!(gate.failures(start + mins(14)), 4);
        assert_eq!(gate.failures(start + mins(15)), 0);
    }
}
