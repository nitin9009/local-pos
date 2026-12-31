//! Sending a job's bytes to a printer, with the shop's default printer kept
//! around it (`keeper`). The spooler is a trait so tests can use a printer
//! that fails partway; the Windows one is in `win`.
//!
//! A5-2 (ADR 0047 amendment "printing bills"): the printer's state is read
//! before a job, and the job is watched after it until it leaves the queue
//! or prints. A job that reports a problem, or is still waiting when the
//! watch runs out, is deleted, so a stuck original can't print by itself
//! later, after the cashier has printed it again. On many USB drivers a job
//! leaving the queue doesn't prove the paper came out: the reprint question
//! lets the cashier say nothing did.

use std::time::{Duration, Instant};

use super::keeper::Keeper;

/// Why a job didn't print, by a key the screens translate.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Problem {
    Offline,
    PaperOut,
    PaperJam,
    DoorOpen,
    Attention,
    Error,
    /// Still waiting in the queue when the watch ran out: deleted.
    Stuck,
    /// The spooler refused the job or a write.
    Failed,
}

impl Problem {
    pub fn key(self) -> &'static str {
        match self {
            Problem::Offline => "printer_offline",
            Problem::PaperOut => "paper_out",
            Problem::PaperJam => "paper_jam",
            Problem::DoorOpen => "door_open",
            Problem::Attention => "printer_attention",
            Problem::Error => "printer_error",
            Problem::Stuck => "printer_stuck",
            Problem::Failed => "printer_failed",
        }
    }
}

/// A job as the spooler reports it.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct JobView {
    /// No longer in the queue: done, or removed.
    pub gone: bool,
    pub printed: bool,
    pub printing: bool,
    pub problem: Option<Problem>,
}

/// Starts RAW print jobs on a named printer, and reports on them.
pub trait Spooler {
    /// What the printer reports before a job, if anything is wrong. Many
    /// USB drivers report nothing, so the watch after the job is the net.
    fn problem(&self, _printer: &str) -> Option<Problem> {
        None
    }
    fn start(&self, printer: &str, document: &str) -> Result<Box<dyn Job>, String>;
    /// A job by the ID `finish` gave.
    fn job(&self, _printer: &str, _id: u32) -> JobView {
        JobView {
            gone: true,
            ..JobView::default()
        }
    }
    /// Deletes a job from the queue; whether the spooler took the request.
    fn delete(&self, _printer: &str, _id: u32) -> bool {
        false
    }
}

/// One job, written in chunks, then finished (giving its ID in the queue)
/// or abandoned.
pub trait Job {
    /// Writes some of `bytes`, answering how many were taken.
    fn write(&mut self, bytes: &[u8]) -> Result<usize, String>;
    fn finish(self: Box<Self>) -> Result<u32, String>;
    fn abort(self: Box<Self>);
}

/// How long a finished job is watched: every `every`, up to `queued`
/// while it waits, or `printing` once the printer has started on it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Watch {
    pub every: Duration,
    pub queued: Duration,
    pub printing: Duration,
}

impl Watch {
    pub const STANDARD: Watch = Watch {
        every: Duration::from_millis(250),
        queued: Duration::from_secs(8),
        printing: Duration::from_secs(20),
    };
}

/// A job that didn't print: why, for the screen, and the spooler's words,
/// for the log.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Failure {
    pub problem: Problem,
    pub detail: String,
}

impl Failure {
    fn new(problem: Problem, detail: impl Into<String>) -> Self {
        Self {
            problem,
            detail: detail.into(),
        }
    }
}

/// Bytes go to the spooler in pieces this size, so a printer that stops
/// partway is noticed partway.
const CHUNK: usize = 512;

/// Prints `bytes` as one job on `printer`, and watches it. The default
/// printer is saved before the job and put back on every way out, success
/// or failure (the `Held` guard), with the late check after. Nothing is
/// sent to a printer that reports a problem; a job that fails partway is
/// abandoned; one that reports a problem or stays in the queue is deleted.
/// Answers the bytes the printer took.
pub fn send(
    spooler: &dyn Spooler,
    keeper: &Keeper,
    printer: &str,
    document: &str,
    bytes: &[u8],
    watch: Watch,
) -> Result<usize, Failure> {
    if let Some(problem) = spooler.problem(printer) {
        return Err(Failure::new(
            problem,
            "the printer reported it before the job",
        ));
    }
    let _held = keeper.begin();
    let mut job = spooler
        .start(printer, document)
        .map_err(|e| Failure::new(Problem::Failed, e))?;
    let mut sent = 0;
    while sent < bytes.len() {
        let end = (sent + CHUNK).min(bytes.len());
        match job.write(&bytes[sent..end]) {
            Ok(0) => {
                job.abort();
                return Err(Failure::new(
                    Problem::Failed,
                    format!("the printer stopped taking bytes after {sent}"),
                ));
            }
            Ok(taken) => sent += taken,
            Err(error) => {
                job.abort();
                return Err(Failure::new(
                    Problem::Failed,
                    format!("{error} (after {sent} bytes)"),
                ));
            }
        }
    }
    let id = job.finish().map_err(|e| Failure::new(Problem::Failed, e))?;

    let started = Instant::now();
    loop {
        let view = spooler.job(printer, id);
        if view.gone || view.printed {
            return Ok(sent);
        }
        if let Some(problem) = view.problem {
            let deleted = spooler.delete(printer, id);
            return Err(Failure::new(
                problem,
                format!("the job reported it in the queue; deleted: {deleted}"),
            ));
        }
        let limit = if view.printing {
            watch.printing
        } else {
            watch.queued
        };
        if started.elapsed() >= limit {
            let deleted = spooler.delete(printer, id);
            return Err(Failure::new(
                Problem::Stuck,
                format!(
                    "still in the queue after {} ms; deleted: {deleted}",
                    limit.as_millis()
                ),
            ));
        }
        std::thread::sleep(watch.every);
    }
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
    use std::sync::{Arc, Mutex};
    use std::time::Duration;

    use crate::print::keeper::tests::{folder, FakeDefault};

    /// A printer that takes `fail_after` bytes, then fails. Starting a job
    /// moves the fake default to it, as "Let Windows manage my default
    /// printer" does.
    #[derive(Clone)]
    pub(crate) struct FakeSpooler {
        fail_after: usize,
        windows: Arc<FakeDefault>,
        name: String,
        taken: Arc<AtomicUsize>,
        started: Arc<AtomicUsize>,
        aborted: Arc<AtomicBool>,
        /// What the printer reports before a job.
        before: Arc<Mutex<Option<Problem>>>,
        /// What the job reports at each look, the last one repeating; none
        /// means it left the queue at once.
        states: Arc<Mutex<Vec<JobView>>>,
        looks: Arc<AtomicUsize>,
        deleted: Arc<AtomicUsize>,
        /// Every byte the printer took, across jobs.
        written: Arc<Mutex<Vec<u8>>>,
    }

    /// A short watch for tests.
    pub(crate) const QUICK: Watch = Watch {
        every: Duration::from_millis(5),
        queued: Duration::from_millis(40),
        printing: Duration::from_millis(400),
    };

    pub(crate) fn waiting() -> JobView {
        JobView::default()
    }

    pub(crate) fn printing() -> JobView {
        JobView {
            printing: true,
            ..JobView::default()
        }
    }

    pub(crate) fn gone() -> JobView {
        JobView {
            gone: true,
            ..JobView::default()
        }
    }

    pub(crate) fn reporting(problem: Problem) -> JobView {
        JobView {
            problem: Some(problem),
            ..JobView::default()
        }
    }

    impl FakeSpooler {
        pub(crate) fn new(fail_after: usize, windows: Arc<FakeDefault>, name: &str) -> Self {
            Self {
                fail_after,
                windows,
                name: name.into(),
                taken: Arc::new(AtomicUsize::new(0)),
                started: Arc::new(AtomicUsize::new(0)),
                aborted: Arc::new(AtomicBool::new(false)),
                before: Arc::new(Mutex::new(None)),
                states: Arc::new(Mutex::new(Vec::new())),
                looks: Arc::new(AtomicUsize::new(0)),
                deleted: Arc::new(AtomicUsize::new(0)),
                written: Arc::new(Mutex::new(Vec::new())),
            }
        }

        /// What the printer took, as text (ESC/POS commands included).
        pub(crate) fn written(&self) -> Vec<u8> {
            self.written.lock().unwrap().clone()
        }

        /// The printer reports `problem` before any job.
        pub(crate) fn reports(&self, problem: Option<Problem>) {
            *self.before.lock().unwrap() = problem;
        }

        /// The job reports these, one a look, the last one repeating.
        pub(crate) fn job_reports(&self, states: Vec<JobView>) {
            self.looks.store(0, Ordering::SeqCst);
            *self.states.lock().unwrap() = states;
        }

        pub(crate) fn deletes(&self) -> usize {
            self.deleted.load(Ordering::SeqCst)
        }

        pub(crate) fn bytes(&self) -> usize {
            self.taken.load(Ordering::SeqCst)
        }

        pub(crate) fn jobs(&self) -> usize {
            self.started.load(Ordering::SeqCst)
        }

        pub(crate) fn aborted(&self) -> bool {
            self.aborted.load(Ordering::SeqCst)
        }
    }

    struct FakeJob(FakeSpooler);

    impl Spooler for FakeSpooler {
        fn problem(&self, _printer: &str) -> Option<Problem> {
            *self.before.lock().unwrap()
        }

        fn start(&self, _printer: &str, _document: &str) -> Result<Box<dyn Job>, String> {
            self.started.fetch_add(1, Ordering::SeqCst);
            self.windows.moves_to(&self.name);
            Ok(Box::new(FakeJob(self.clone())))
        }

        fn job(&self, _printer: &str, _id: u32) -> JobView {
            let states = self.states.lock().unwrap();
            let look = self.looks.fetch_add(1, Ordering::SeqCst);
            states
                .get(look)
                .or(states.last())
                .copied()
                .unwrap_or_else(gone)
        }

        fn delete(&self, _printer: &str, _id: u32) -> bool {
            self.deleted.fetch_add(1, Ordering::SeqCst);
            true
        }
    }

    impl Job for FakeJob {
        fn write(&mut self, bytes: &[u8]) -> Result<usize, String> {
            let taken = self.0.taken.load(Ordering::SeqCst);
            let room = self.0.fail_after.saturating_sub(taken);
            if room == 0 {
                return Err("the printer went offline".into());
            }
            let now = bytes.len().min(room);
            self.0.taken.fetch_add(now, Ordering::SeqCst);
            self.0
                .written
                .lock()
                .unwrap()
                .extend_from_slice(&bytes[..now]);
            Ok(now)
        }

        fn finish(self: Box<Self>) -> Result<u32, String> {
            Ok(u32::try_from(self.0.jobs()).unwrap_or(1))
        }

        fn abort(self: Box<Self>) {
            self.0.aborted.store(true, Ordering::SeqCst);
        }
    }

    /// Wraps a real spooler, failing its job after `fail_after` bytes.
    pub(crate) struct FailingAfter<S: Spooler> {
        pub inner: S,
        pub fail_after: usize,
    }

    impl<S: Spooler> FailingAfter<S> {
        pub(crate) fn started(&self) -> bool {
            STARTED.with(|started| started.get())
        }
    }

    thread_local! {
        static STARTED: std::cell::Cell<bool> = const { std::cell::Cell::new(false) };
    }

    struct FailingJob {
        inner: Box<dyn Job>,
        left: usize,
    }

    impl<S: Spooler> Spooler for FailingAfter<S> {
        fn problem(&self, printer: &str) -> Option<Problem> {
            self.inner.problem(printer)
        }

        fn job(&self, printer: &str, id: u32) -> JobView {
            self.inner.job(printer, id)
        }

        fn delete(&self, printer: &str, id: u32) -> bool {
            self.inner.delete(printer, id)
        }

        fn start(&self, printer: &str, document: &str) -> Result<Box<dyn Job>, String> {
            let inner = self.inner.start(printer, document)?;
            STARTED.with(|started| started.set(true));
            Ok(Box::new(FailingJob {
                inner,
                left: self.fail_after,
            }))
        }
    }

    impl Job for FailingJob {
        fn write(&mut self, bytes: &[u8]) -> Result<usize, String> {
            if self.left == 0 {
                return Err("the test stopped the printer".into());
            }
            let now = bytes.len().min(self.left);
            let taken = self.inner.write(&bytes[..now])?;
            self.left -= taken;
            Ok(taken)
        }

        fn finish(self: Box<Self>) -> Result<u32, String> {
            self.inner.finish()
        }

        fn abort(self: Box<Self>) {
            self.inner.abort();
        }
    }

    /// ADR 0047 §5's test: a fake printer that fails after N bytes. The job
    /// is abandoned, the error says how far it got, and the default printer
    /// is put back at once and again after the late check.
    #[test]
    fn keeps_the_default_when_the_printer_fails_after_n_bytes() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("fails-after");
        let keeper = Keeper::with_recheck(windows.clone(), &dir, Duration::from_millis(50));
        let printer = FakeSpooler::new(700, windows.clone(), "Receipt printer");

        let sent = send(
            &printer,
            &keeper,
            "Receipt printer",
            "bill-1",
            &vec![b'x'; 2_000],
            QUICK,
        );

        assert_eq!(
            sent,
            Err(Failure::new(
                Problem::Failed,
                "the printer went offline (after 700 bytes)"
            ))
        );
        assert_eq!(printer.bytes(), 700);
        assert!(printer.aborted(), "the job was abandoned, not left open");
        assert_eq!(
            windows.current().as_deref(),
            Some("Office laser"),
            "put back at once"
        );

        windows.moves_to("Receipt printer");
        std::thread::sleep(Duration::from_millis(200));
        assert_eq!(
            windows.current().as_deref(),
            Some("Office laser"),
            "put back after the late check"
        );
        assert!(!dir.join("print-default.json").exists());
    }

    #[test]
    fn sends_every_byte_in_chunks_when_the_printer_keeps_up() {
        let windows = FakeDefault::new("Office laser");
        let keeper = Keeper::with_recheck(
            windows.clone(),
            &folder("sends-all"),
            Duration::from_millis(20),
        );
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");

        assert_eq!(
            send(
                &printer,
                &keeper,
                "Receipt printer",
                "bill-1",
                &vec![b'x'; 1_300],
                QUICK,
            ),
            Ok(1_300)
        );
        assert!(!printer.aborted());
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    fn quick_keeper(name: &str, windows: &Arc<FakeDefault>) -> Keeper {
        Keeper::with_recheck(windows.clone(), &folder(name), Duration::from_millis(20))
    }

    #[test]
    fn sends_nothing_to_a_printer_that_reports_a_problem() {
        let windows = FakeDefault::new("Office laser");
        let keeper = quick_keeper("reports-before", &windows);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        for problem in [
            Problem::Offline,
            Problem::PaperOut,
            Problem::PaperJam,
            Problem::DoorOpen,
            Problem::Attention,
            Problem::Error,
        ] {
            printer.reports(Some(problem));
            let sent = send(&printer, &keeper, "Receipt printer", "bill-1", b"x", QUICK);
            assert_eq!(sent.map_err(|f| f.problem), Err(problem));
        }
        assert_eq!(printer.jobs(), 0, "no job was started");
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    #[test]
    fn deletes_a_job_that_reports_a_problem_in_the_queue() {
        let windows = FakeDefault::new("Office laser");
        let keeper = quick_keeper("reports-in-queue", &windows);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        printer.job_reports(vec![waiting(), reporting(Problem::PaperOut)]);

        let sent = send(&printer, &keeper, "Receipt printer", "bill-1", b"x", QUICK);

        assert_eq!(sent.map_err(|f| f.problem), Err(Problem::PaperOut));
        assert_eq!(printer.deletes(), 1, "the stuck original can't print later");
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    #[test]
    fn deletes_a_job_still_waiting_when_the_watch_runs_out() {
        let windows = FakeDefault::new("Office laser");
        let keeper = quick_keeper("stuck", &windows);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        printer.job_reports(vec![waiting()]);

        let sent = send(&printer, &keeper, "Receipt printer", "bill-1", b"x", QUICK);

        assert_eq!(sent.map_err(|f| f.problem), Err(Problem::Stuck));
        assert_eq!(printer.deletes(), 1);
    }

    #[test]
    fn waits_longer_for_a_job_the_printer_has_started_on() {
        let windows = FakeDefault::new("Office laser");
        let keeper = quick_keeper("printing", &windows);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let watch = Watch {
            queued: Duration::ZERO,
            ..QUICK
        };
        printer.job_reports(vec![printing(), printing(), printing(), gone()]);

        assert_eq!(
            send(&printer, &keeper, "Receipt printer", "bill-1", b"x", watch),
            Ok(1)
        );
        assert_eq!(printer.deletes(), 0);
    }

    #[test]
    fn a_job_that_leaves_the_queue_or_says_printed_has_printed() {
        let windows = FakeDefault::new("Office laser");
        let keeper = quick_keeper("printed", &windows);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        for states in [
            vec![waiting(), gone()],
            vec![JobView {
                printed: true,
                ..JobView::default()
            }],
        ] {
            printer.job_reports(states);
            assert_eq!(
                send(&printer, &keeper, "Receipt printer", "bill-1", b"x", QUICK),
                Ok(1)
            );
        }
        assert_eq!(printer.deletes(), 0);
    }
}
