//! Sending a job's bytes to a printer, with the shop's default printer kept
//! around it (`keeper`). The spooler is a trait so tests can use a printer
//! that fails partway; the Windows one is in `win`.

use super::keeper::Keeper;

/// Starts RAW print jobs on a named printer.
pub trait Spooler {
    fn start(&self, printer: &str, document: &str) -> Result<Box<dyn Job>, String>;
}

/// One job, written in chunks, then finished or abandoned.
pub trait Job {
    /// Writes some of `bytes`, answering how many were taken.
    fn write(&mut self, bytes: &[u8]) -> Result<usize, String>;
    fn finish(self: Box<Self>) -> Result<(), String>;
    fn abort(self: Box<Self>);
}

/// Bytes go to the spooler in pieces this size, so a printer that stops
/// partway is noticed partway.
const CHUNK: usize = 512;

/// Prints `bytes` as one job on `printer`. The default printer is saved
/// before the job and put back on every way out, success or failure (the
/// `Held` guard), with the late check after. A job that fails partway is
/// abandoned. Answers the bytes the printer took.
pub fn send(
    spooler: &dyn Spooler,
    keeper: &Keeper,
    printer: &str,
    document: &str,
    bytes: &[u8],
) -> Result<usize, String> {
    let _held = keeper.begin();
    let mut job = spooler.start(printer, document)?;
    let mut sent = 0;
    while sent < bytes.len() {
        let end = (sent + CHUNK).min(bytes.len());
        match job.write(&bytes[sent..end]) {
            Ok(0) => {
                job.abort();
                return Err(format!("the printer stopped taking bytes after {sent}"));
            }
            Ok(taken) => sent += taken,
            Err(error) => {
                job.abort();
                return Err(format!("{error} (after {sent} bytes)"));
            }
        }
    }
    job.finish()?;
    Ok(sent)
}

#[cfg(test)]
pub(crate) mod tests {
    use super::*;
    use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
    use std::sync::Arc;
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
            }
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
        fn start(&self, _printer: &str, _document: &str) -> Result<Box<dyn Job>, String> {
            self.started.fetch_add(1, Ordering::SeqCst);
            self.windows.moves_to(&self.name);
            Ok(Box::new(FakeJob(self.clone())))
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
            Ok(now)
        }

        fn finish(self: Box<Self>) -> Result<(), String> {
            Ok(())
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

        fn finish(self: Box<Self>) -> Result<(), String> {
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
        );

        assert_eq!(
            sent,
            Err("the printer went offline (after 700 bytes)".into())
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
                &vec![b'x'; 1_300]
            ),
            Ok(1_300)
        );
        assert!(!printer.aborted());
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }
}
