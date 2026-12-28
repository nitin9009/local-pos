//! Offline lockouts (ADR 0023 §4 and §6), the same rules as the server's:
//!
//! - **Per cashier:** 5 wrong PINs in a row lock for 5 minutes; each further
//!   lock doubles it (10, 20, 40), up to 60 minutes. A lock starts the
//!   in-a-row count again.
//! - **Per device:** 10 failed offline sign-ins within 15 minutes, any
//!   cashier, pause PIN entry for 15 minutes.
//!
//! Times run on the monotonic clock (`Duration` since the app started),
//! never the wall clock. A lock or pause in progress when the app starts
//! (after a restart of the app or the PC) begins its full time again, and
//! so do the failures still in the window: moving the clock or restarting
//! never shortens one.
//!
//! An offline success clears the in-a-row count but keeps the lock level:
//! only an online sign-in clears it, because there the server's state
//! decides (§6: "a cashier locked offline stays locked until the counter is
//! online again and the server's state decides").
//!
//! Pure: the caller loads and saves the rows (`store::pins`).

use std::collections::{HashMap, VecDeque};
use std::time::Duration;

use crate::store::pins::LockoutRow;

pub const WRONG_TO_LOCK: i64 = 5;
pub const FIRST_LOCK_SECS: i64 = 5 * 60;
pub const MOST_LOCK_SECS: i64 = 60 * 60;
pub const DEVICE_FAILURES: usize = 10;
pub const WINDOW: Duration = Duration::from_secs(15 * 60);
pub const PAUSE: Duration = Duration::from_secs(15 * 60);

/// A lock's length at `level` (0 for the first lock): 5, 10, 20, 40, then
/// 60 minutes.
pub fn lock_secs(level: i64) -> i64 {
    (FIRST_LOCK_SECS << level.clamp(0, 4)).min(MOST_LOCK_SECS)
}

/// What a failure did.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Failed {
    /// The lock it started, in seconds, with the level it started at.
    pub locked: Option<(i64, i64)>,
    /// Whether it paused PIN entry on the device.
    pub paused: bool,
}

/// The device's offline failures and pause, and when each cashier's lock
/// began on this run's clock.
#[derive(Debug, Default)]
pub struct Gate {
    failures: VecDeque<Duration>,
    paused_at: Option<Duration>,
    locked_at: HashMap<String, Duration>,
}

fn left(started: Duration, length: Duration, now: Duration) -> Option<u64> {
    let gone = now.saturating_sub(started);
    (gone < length).then(|| (length - gone).as_secs().max(1))
}

impl Gate {
    /// The gate as stored, at the app's start: every failure in the window,
    /// the pause and each lock in progress begin again at `now`.
    pub fn restore(now: Duration, failures: usize, paused: bool, locked: &[String]) -> Self {
        Self {
            failures: std::iter::repeat_n(now, failures).collect(),
            paused_at: paused.then_some(now),
            locked_at: locked.iter().map(|id| (id.clone(), now)).collect(),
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

    /// Seconds left of `id`'s lock, if locked. A lock that has run its time
    /// is cleared in `row` (the caller saves it).
    pub fn locked(&mut self, id: &str, row: &mut LockoutRow, now: Duration) -> Option<u64> {
        if row.lock_secs <= 0 {
            self.locked_at.remove(id);
            return None;
        }
        let started = *self.locked_at.entry(id.to_string()).or_insert(now);
        let length = Duration::from_secs(row.lock_secs as u64);
        match left(started, length, now) {
            Some(secs) => Some(secs),
            None => {
                self.locked_at.remove(id);
                row.lock_secs = 0;
                None
            }
        }
    }

    /// A wrong PIN for `id`: counts it, locks at the fifth in a row, and
    /// pauses the device at the tenth in the window.
    pub fn failed(&mut self, id: &str, row: &mut LockoutRow, now: Duration) -> Failed {
        let mut failed = Failed {
            locked: None,
            paused: false,
        };
        row.wrong_in_row += 1;
        if row.wrong_in_row >= WRONG_TO_LOCK {
            let secs = lock_secs(row.lock_level);
            failed.locked = Some((secs, row.lock_level + 1));
            row.lock_secs = secs;
            row.lock_level += 1;
            row.wrong_in_row = 0;
            self.locked_at.insert(id.to_string(), now);
        }
        self.failures.push_back(now);
        if self.failures(now) >= DEVICE_FAILURES && self.paused_at.is_none() {
            self.paused_at = Some(now);
            failed.paused = true;
        }
        failed
    }

    /// A right PIN offline: the in-a-row count goes, the level stays.
    pub fn succeeded_offline(&mut self, row: &mut LockoutRow) {
        row.wrong_in_row = 0;
    }

    /// An online sign-in: the server's state decides, so `id`'s lock goes.
    pub fn succeeded_online(&mut self, id: &str) {
        self.locked_at.remove(id);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const A: &str = "a";
    const B: &str = "b";

    fn mins(n: u64) -> Duration {
        Duration::from_secs(n * 60)
    }

    #[test]
    fn locks_double_from_5_minutes_up_to_60() {
        assert_eq!(
            (0..7).map(lock_secs).collect::<Vec<_>>(),
            vec![300, 600, 1200, 2400, 3600, 3600, 3600]
        );
    }

    #[test]
    fn five_wrong_in_a_row_lock_for_5_minutes() {
        let mut gate = Gate::default();
        let mut row = LockoutRow::default();
        for _ in 0..4 {
            assert_eq!(gate.failed(A, &mut row, mins(0)).locked, None);
            assert_eq!(gate.locked(A, &mut row, mins(0)), None);
        }
        assert_eq!(gate.failed(A, &mut row, mins(0)).locked, Some((300, 1)));
        assert_eq!(gate.locked(A, &mut row, mins(1)), Some(240));
        assert_eq!(gate.locked(A, &mut row, Duration::from_secs(299)), Some(1));
        assert_eq!(gate.locked(A, &mut row, mins(5)), None);
        assert_eq!(
            row,
            LockoutRow {
                wrong_in_row: 0,
                lock_level: 1,
                lock_secs: 0
            }
        );
    }

    #[test]
    fn each_further_lock_doubles_and_an_offline_success_keeps_the_level() {
        let mut gate = Gate::default();
        let mut row = LockoutRow::default();
        let mut now = mins(0);
        let mut lengths = vec![];
        for round in 0..6 {
            if round == 2 {
                // A right PIN between locks: the count goes, the level stays.
                gate.failed(A, &mut row, now);
                gate.succeeded_offline(&mut row);
                assert_eq!(row.wrong_in_row, 0);
            }
            let mut lock = None;
            for _ in 0..5 {
                lock = gate.failed(A, &mut row, now).locked;
            }
            let (secs, _) = lock.unwrap();
            lengths.push(secs);
            now += Duration::from_secs(secs as u64);
            assert_eq!(gate.locked(A, &mut row, now), None);
            // Past the device's pause, so it never interferes here.
            now += PAUSE;
            gate.paused(now);
        }
        assert_eq!(lengths, vec![300, 600, 1200, 2400, 3600, 3600]);
    }

    #[test]
    fn ten_failures_in_15_minutes_pause_the_device_for_15() {
        let mut gate = Gate::default();
        let (mut a, mut b) = (LockoutRow::default(), LockoutRow::default());
        for n in 0..9 {
            let row = if n % 2 == 0 { &mut a } else { &mut b };
            assert!(
                !gate
                    .failed(if n % 2 == 0 { A } else { B }, row, mins(n))
                    .paused
            );
        }
        assert_eq!(gate.paused(mins(9)), None);
        assert!(gate.failed(B, &mut b, mins(14)).paused);
        assert_eq!(gate.paused(mins(15)), Some(14 * 60));
        assert_eq!(gate.paused(mins(29)), None);
        assert_eq!(gate.failures(mins(29)), 0, "the window starts empty");
    }

    #[test]
    fn failures_older_than_15_minutes_leave_the_window() {
        let mut gate = Gate::default();
        let mut rows: Vec<LockoutRow> = vec![LockoutRow::default(); 10];
        for (n, row) in rows.iter_mut().enumerate().take(9) {
            gate.failed(&n.to_string(), row, mins(0));
        }
        assert!(!gate.failed("9", &mut rows[9], mins(15)).paused);
        assert_eq!(gate.failures(mins(15)), 1);
    }

    #[test]
    fn a_restart_begins_every_lock_pause_and_failure_again() {
        // Stored: a 20-minute lock, a pause and 4 failures in the window.
        let mut row = LockoutRow {
            wrong_in_row: 0,
            lock_level: 3,
            lock_secs: 1200,
        };
        let start = Duration::from_secs(3);
        let mut gate = Gate::restore(start, 4, true, &[A.to_string()]);
        assert_eq!(gate.locked(A, &mut row, start + mins(19)), Some(60));
        assert_eq!(gate.paused(start + mins(14)), Some(60));
        assert_eq!(gate.paused(start + mins(15)), None);
        let mut gate = Gate::restore(start, 4, false, &[]);
        assert_eq!(gate.failures(start + mins(14)), 4);
        assert_eq!(gate.failures(start + mins(15)), 0);
    }

    #[test]
    fn a_lock_not_seen_this_run_begins_when_first_looked_at() {
        let mut gate = Gate::default();
        let mut row = LockoutRow {
            wrong_in_row: 0,
            lock_level: 1,
            lock_secs: 300,
        };
        assert_eq!(gate.locked(A, &mut row, mins(50)), Some(300));
        assert_eq!(gate.locked(A, &mut row, mins(55)), None);
    }

    #[test]
    fn an_online_sign_in_forgets_the_lock_start() {
        let mut gate = Gate::default();
        let mut row = LockoutRow::default();
        for _ in 0..5 {
            gate.failed(A, &mut row, mins(0));
        }
        gate.succeeded_online(A);
        assert!(!gate.locked_at.contains_key(A));
    }
}
