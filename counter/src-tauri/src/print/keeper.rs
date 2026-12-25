//! Keeps the shop's default printer (ADR 0046 §6, ADR 0047 §5).
//!
//! Printing RAW to a named printer doesn't ask Windows to change the
//! default, but "Let Windows manage my default printer" makes the last
//! printer used the default once a job completes, sometimes a moment later.
//! So around every job: read the default before (`begin`), put it back
//! after (`end`), and check again about 2 seconds later. No admin rights,
//! and the Windows setting itself is never touched.
//!
//! Release builds abort on a panic, so nothing that waits for unwinding can
//! be trusted to restore it. A marker file in the app's data folder holds
//! the saved default from `begin` until the late check has run; if the app
//! stops in between, the next start puts the default back from it
//! (`restore_after_restart`).
//!
//! While a late check is pending, the next job keeps the same saved
//! default: the default Windows shows then may be the one it just moved.

use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, MutexGuard};
use std::thread;
use std::time::Duration;

use serde_json::{Map, Value};

use crate::log;

/// Windows' default printer, read and set for the current user.
pub trait DefaultPrinter: Send + Sync + 'static {
    fn get(&self) -> Option<String>;
    fn set(&self, name: &str) -> bool;
}

/// How long after a job the default is checked again.
pub const RECHECK_AFTER: Duration = Duration::from_secs(2);

#[derive(Default)]
struct State {
    /// The shop's default, saved by the first job and kept until the last
    /// job's late check has run. `None` inside `Some` means there was none.
    saved: Option<Option<String>>,
    /// Bumped by every job, so only the last job's late check clears it.
    generation: u64,
}

pub struct Keeper {
    printers: Arc<dyn DefaultPrinter>,
    marker: PathBuf,
    recheck_after: Duration,
    state: Arc<Mutex<State>>,
}

/// Holds the job open: dropping it (on every path out of the print
/// function, errors included) puts the default back and starts the late
/// check.
pub struct Held<'a> {
    keeper: &'a Keeper,
    generation: u64,
}

impl Drop for Held<'_> {
    fn drop(&mut self) {
        self.keeper.end(self.generation);
    }
}

fn lock(state: &Mutex<State>) -> MutexGuard<'_, State> {
    // A poisoned lock still holds a usable default; never panic over it.
    state
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner())
}

fn note(message: &str, fields: &[(&str, &str)]) {
    let mut map = Map::new();
    for (name, value) in fields {
        map.insert((*name).into(), Value::String((*value).into()));
    }
    log::write(log::Level::Info, "print", message, &map);
}

/// Puts `saved` back if Windows moved the default away from it. Answers
/// whether it moved.
fn put_back(printers: &dyn DefaultPrinter, saved: &Option<String>, when: &str) -> bool {
    let Some(saved) = saved else {
        // There was no default before; there is nothing to put back.
        return false;
    };
    let now = printers.get();
    if now.as_deref() == Some(saved.as_str()) {
        return false;
    }
    let restored = printers.set(saved);
    note(
        if restored {
            "The default printer moved during a print, and was put back"
        } else {
            "The default printer moved during a print, and couldn't be put back"
        },
        &[
            ("when", when),
            ("moved_to", now.as_deref().unwrap_or("none")),
            ("default", saved),
        ],
    );
    true
}

impl Keeper {
    pub fn new(printers: Arc<dyn DefaultPrinter>, data: &Path) -> Self {
        Self::with_recheck(printers, data, RECHECK_AFTER)
    }

    pub fn with_recheck(
        printers: Arc<dyn DefaultPrinter>,
        data: &Path,
        recheck_after: Duration,
    ) -> Self {
        Self {
            printers,
            marker: data.join("print-default.json"),
            recheck_after,
            state: Arc::new(Mutex::new(State::default())),
        }
    }

    /// At start: a marker left by a job the app never finished means the
    /// default may still be moved. Put it back, then clear the marker.
    pub fn restore_after_restart(&self) {
        let Ok(text) = std::fs::read_to_string(&self.marker) else {
            return;
        };
        let saved: Option<String> = serde_json::from_str::<Value>(&text).ok().and_then(|value| {
            value
                .get("default")
                .and_then(Value::as_str)
                .map(str::to_string)
        });
        put_back(self.printers.as_ref(), &saved, "after a restart");
        let _ = std::fs::remove_file(&self.marker);
    }

    /// Before a job: saves the default (unless a late check still holds
    /// it) and writes the marker.
    pub fn begin(&self) -> Held<'_> {
        let mut state = lock(&self.state);
        if state.saved.is_none() {
            let now = self.printers.get();
            let body = serde_json::json!({ "default": now });
            if std::fs::write(&self.marker, body.to_string()).is_err() {
                note("The default printer's marker couldn't be written", &[]);
            }
            state.saved = Some(now);
        }
        state.generation += 1;
        Held {
            keeper: self,
            generation: state.generation,
        }
    }

    /// The saved default, while a job or its late check holds it.
    pub fn saved(&self) -> Option<Option<String>> {
        lock(&self.state).saved.clone()
    }

    fn end(&self, generation: u64) {
        let saved = lock(&self.state).saved.clone().flatten();
        put_back(self.printers.as_ref(), &saved, "after the job");

        let printers = Arc::clone(&self.printers);
        let state = Arc::clone(&self.state);
        let marker = self.marker.clone();
        let wait = self.recheck_after;
        let spawned = thread::Builder::new()
            .name("print-default-recheck".into())
            .spawn(move || {
                thread::sleep(wait);
                let mut state = lock(&state);
                let saved = state.saved.clone().flatten();
                put_back(printers.as_ref(), &saved, "checked again");
                if state.generation == generation {
                    state.saved = None;
                    let _ = std::fs::remove_file(&marker);
                }
            });
        if spawned.is_err() {
            // No thread: the marker stays, and the next start checks.
            note("The default printer's late check couldn't start", &[]);
        }
    }
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;

    /// Windows' default as a value: `moves_to` is where "Let Windows manage
    /// my default printer" would move it.
    pub(crate) struct FakeDefault {
        pub now: Mutex<Option<String>>,
        pub sets: Mutex<Vec<String>>,
    }

    impl FakeDefault {
        pub(crate) fn new(now: &str) -> Arc<Self> {
            Arc::new(Self {
                now: Mutex::new(Some(now.into())),
                sets: Mutex::new(Vec::new()),
            })
        }

        pub(crate) fn moves_to(&self, name: &str) {
            *self.now.lock().unwrap() = Some(name.into());
        }

        pub(crate) fn current(&self) -> Option<String> {
            self.now.lock().unwrap().clone()
        }
    }

    impl DefaultPrinter for FakeDefault {
        fn get(&self) -> Option<String> {
            self.current()
        }

        fn set(&self, name: &str) -> bool {
            self.sets.lock().unwrap().push(name.into());
            *self.now.lock().unwrap() = Some(name.into());
            true
        }
    }

    pub(crate) fn folder(name: &str) -> PathBuf {
        let dir =
            std::env::temp_dir().join(format!("local-pos-counter-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(&dir).unwrap();
        dir
    }

    const QUICK: Duration = Duration::from_millis(60);

    fn settle() {
        thread::sleep(QUICK * 4);
    }

    #[test]
    fn puts_the_default_back_after_the_job_and_again_after_a_late_move() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("keeper-late");
        let keeper = Keeper::with_recheck(windows.clone(), &dir, QUICK);

        {
            let _held = keeper.begin();
            assert!(
                dir.join("print-default.json").exists(),
                "the marker is written before the job"
            );
            windows.moves_to("Receipt printer");
        }
        assert_eq!(windows.current().as_deref(), Some("Office laser"));

        // Windows moves it again after the job completes.
        windows.moves_to("Receipt printer");
        settle();
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
        assert!(
            !dir.join("print-default.json").exists(),
            "the marker goes after the late check"
        );
        assert_eq!(keeper.saved(), None);
    }

    #[test]
    fn keeps_the_saved_default_for_a_job_started_before_the_late_check() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("keeper-overlap");
        let keeper = Keeper::with_recheck(windows.clone(), &dir, QUICK);

        drop(keeper.begin());
        windows.moves_to("Receipt printer");
        // The next job starts while Windows shows the moved default.
        drop(keeper.begin());
        settle();
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    #[test]
    fn changes_nothing_when_the_default_never_moved() {
        let windows = FakeDefault::new("Office laser");
        let keeper = Keeper::with_recheck(windows.clone(), &folder("keeper-still"), QUICK);
        drop(keeper.begin());
        settle();
        assert!(
            windows.sets.lock().unwrap().is_empty(),
            "no SetDefaultPrinter call"
        );
    }

    #[test]
    fn puts_the_default_back_after_a_restart_from_the_marker() {
        let windows = FakeDefault::new("Receipt printer");
        let dir = folder("keeper-restart");
        std::fs::write(
            dir.join("print-default.json"),
            r#"{"default":"Office laser"}"#,
        )
        .unwrap();

        Keeper::with_recheck(windows.clone(), &dir, QUICK).restore_after_restart();
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
        assert!(!dir.join("print-default.json").exists());
    }
}
