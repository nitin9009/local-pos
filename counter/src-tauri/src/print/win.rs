//! The Win32 calls behind printing: the spooler, the default printer, the
//! window's state, random tokens and the local time. The only module with
//! `unsafe` code in A1b; each block says why it holds.
//!
//! Every call is the current user's own: no admin rights, and the setting
//! "Let Windows manage my default printer" is never read or changed.
#![allow(unsafe_code)]

use windows::core::{HSTRING, PCWSTR, PWSTR};
use windows::Win32::Foundation::HWND;
use windows::Win32::Graphics::Printing::{
    AbortPrinter, ClosePrinter, EndDocPrinter, EndPagePrinter, EnumPrintersW, GetDefaultPrinterW,
    GetJobW, GetPrinterW, OpenPrinterW, SetDefaultPrinterW, SetJobW, StartDocPrinterW,
    StartPagePrinter, WritePrinter, DOC_INFO_1W, JOB_CONTROL_DELETE, JOB_INFO_1W,
    JOB_STATUS_BLOCKED_DEVQ, JOB_STATUS_COMPLETE, JOB_STATUS_DELETED, JOB_STATUS_DELETING,
    JOB_STATUS_ERROR, JOB_STATUS_OFFLINE, JOB_STATUS_PAPEROUT, JOB_STATUS_PRINTED,
    JOB_STATUS_PRINTING, JOB_STATUS_USER_INTERVENTION, PRINTER_ATTRIBUTE_WORK_OFFLINE,
    PRINTER_ENUM_CONNECTIONS, PRINTER_ENUM_LOCAL, PRINTER_HANDLE, PRINTER_INFO_2W, PRINTER_INFO_4W,
    PRINTER_STATUS_DOOR_OPEN, PRINTER_STATUS_ERROR, PRINTER_STATUS_NOT_AVAILABLE,
    PRINTER_STATUS_OFFLINE, PRINTER_STATUS_PAPER_JAM, PRINTER_STATUS_PAPER_OUT,
    PRINTER_STATUS_PAPER_PROBLEM, PRINTER_STATUS_PAUSED, PRINTER_STATUS_SERVER_OFFLINE,
    PRINTER_STATUS_USER_INTERVENTION,
};
use windows::Win32::Security::Cryptography::{BCryptGenRandom, BCRYPT_USE_SYSTEM_PREFERRED_RNG};
use windows::Win32::System::SystemInformation::GetLocalTime;
use windows::Win32::UI::WindowsAndMessaging::{GetForegroundWindow, IsIconic, IsWindowVisible};

use super::gate::{WindowFacts, WindowState};
use super::keeper::DefaultPrinter;
use super::spool::{Job, JobView, Problem, Spooler};

fn wide(text: &str) -> Vec<u16> {
    text.encode_utf16().chain(std::iter::once(0)).collect()
}

fn from_wide(buffer: &[u16]) -> String {
    let end = buffer.iter().position(|c| *c == 0).unwrap_or(buffer.len());
    String::from_utf16_lossy(&buffer[..end])
}

/// The current user's default printer.
pub struct WinDefault;

impl DefaultPrinter for WinDefault {
    fn get(&self) -> Option<String> {
        let mut needed = 0u32;
        // SAFETY: a null buffer asks only for the size, written to `needed`.
        let _ = unsafe { GetDefaultPrinterW(None, &mut needed) };
        if needed == 0 {
            return None;
        }
        let mut buffer = vec![0u16; needed as usize];
        // SAFETY: `buffer` holds `needed` UTF-16 units, as `needed` says.
        let found = unsafe { GetDefaultPrinterW(Some(PWSTR(buffer.as_mut_ptr())), &mut needed) };
        found.as_bool().then(|| from_wide(&buffer))
    }

    fn set(&self, name: &str) -> bool {
        let name = HSTRING::from(name);
        // SAFETY: `name` is a NUL-terminated wide string alive for the call.
        unsafe { SetDefaultPrinterW(PCWSTR(name.as_ptr())) }.as_bool()
    }
}

/// The printers this user can print to: local ones and connections.
pub fn printers() -> Vec<String> {
    let flags = PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS;
    let (mut needed, mut count) = (0u32, 0u32);
    // SAFETY: no buffer: the call only writes the size needed and a count.
    let _ = unsafe { EnumPrintersW(flags, PCWSTR::null(), 4, None, &mut needed, &mut count) };
    if needed == 0 {
        return Vec::new();
    }
    // PRINTER_INFO_4W holds pointers: keep the buffer aligned for them.
    let words = (needed as usize).div_ceil(std::mem::size_of::<usize>());
    let mut aligned = vec![0usize; words];
    // SAFETY: the byte view covers exactly the `aligned` allocation.
    let bytes = unsafe {
        std::slice::from_raw_parts_mut(
            aligned.as_mut_ptr().cast::<u8>(),
            words * std::mem::size_of::<usize>(),
        )
    };
    // SAFETY: `bytes` is at least `needed` long, as the first call asked.
    let listed = unsafe {
        EnumPrintersW(
            flags,
            PCWSTR::null(),
            4,
            Some(bytes),
            &mut needed,
            &mut count,
        )
    };
    if listed.is_err() {
        return Vec::new();
    }
    // SAFETY: on success the buffer starts with `count` PRINTER_INFO_4W
    // records, whose name pointers point into the same buffer.
    let infos = unsafe {
        std::slice::from_raw_parts(aligned.as_ptr().cast::<PRINTER_INFO_4W>(), count as usize)
    };
    let mut names: Vec<String> = infos
        .iter()
        .filter(|info| !info.pPrinterName.is_null())
        // SAFETY: a non-null name is a NUL-terminated string in the buffer.
        .map(|info| unsafe { info.pPrinterName.to_string() }.unwrap_or_default())
        .filter(|name| !name.is_empty())
        .collect();
    names.sort();
    names.dedup();
    names
}

/// What a printer's status and attributes say is wrong, if anything
/// (A5-2). Many USB drivers set none of these, whatever the printer is
/// doing: the watch on the job is the net.
pub fn printer_problem(status: u32, attributes: u32) -> Option<Problem> {
    if status & PRINTER_STATUS_PAPER_OUT != 0 {
        Some(Problem::PaperOut)
    } else if status & (PRINTER_STATUS_PAPER_JAM | PRINTER_STATUS_PAPER_PROBLEM) != 0 {
        Some(Problem::PaperJam)
    } else if status & PRINTER_STATUS_DOOR_OPEN != 0 {
        Some(Problem::DoorOpen)
    } else if status
        & (PRINTER_STATUS_OFFLINE
            | PRINTER_STATUS_NOT_AVAILABLE
            | PRINTER_STATUS_SERVER_OFFLINE
            | PRINTER_STATUS_PAUSED)
        != 0
        || attributes & PRINTER_ATTRIBUTE_WORK_OFFLINE != 0
    {
        Some(Problem::Offline)
    } else if status & PRINTER_STATUS_USER_INTERVENTION != 0 {
        Some(Problem::Attention)
    } else if status & PRINTER_STATUS_ERROR != 0 {
        Some(Problem::Error)
    } else {
        None
    }
}

/// What a job's status says (A5-2).
pub fn job_view(status: u32) -> JobView {
    let problem = if status & JOB_STATUS_PAPEROUT != 0 {
        Some(Problem::PaperOut)
    } else if status & JOB_STATUS_OFFLINE != 0 {
        Some(Problem::Offline)
    } else if status & (JOB_STATUS_USER_INTERVENTION | JOB_STATUS_BLOCKED_DEVQ) != 0 {
        Some(Problem::Attention)
    } else if status & JOB_STATUS_ERROR != 0 {
        Some(Problem::Error)
    } else {
        None
    };
    JobView {
        gone: status & (JOB_STATUS_DELETED | JOB_STATUS_DELETING) != 0,
        printed: status & (JOB_STATUS_PRINTED | JOB_STATUS_COMPLETE) != 0,
        printing: status & JOB_STATUS_PRINTING != 0,
        problem,
    }
}

/// A printer opened for reading its state, closed when dropped.
struct Opened(PRINTER_HANDLE);

impl Opened {
    fn new(printer: &str) -> Option<Self> {
        let name = HSTRING::from(printer);
        let mut handle = PRINTER_HANDLE::default();
        // SAFETY: `name` is NUL-terminated; `handle` receives the printer.
        unsafe { OpenPrinterW(PCWSTR(name.as_ptr()), &mut handle, None) }.ok()?;
        Some(Self(handle))
    }
}

impl Drop for Opened {
    fn drop(&mut self) {
        // SAFETY: the handle was opened by `new` and is closed once, here.
        let _ = unsafe { ClosePrinter(self.0) };
    }
}

/// A buffer aligned for the pointers a printer or job record holds.
struct Aligned(Vec<usize>);

impl Aligned {
    fn new(bytes: u32) -> Self {
        Self(vec![
            0usize;
            (bytes as usize).div_ceil(std::mem::size_of::<usize>())
        ])
    }

    fn bytes(&mut self) -> &mut [u8] {
        let length = self.0.len() * std::mem::size_of::<usize>();
        // SAFETY: the byte view covers exactly the vector's allocation.
        unsafe { std::slice::from_raw_parts_mut(self.0.as_mut_ptr().cast::<u8>(), length) }
    }
}

/// RAW jobs through the spooler: OpenPrinterW → StartDocPrinterW (RAW) →
/// WritePrinter → EndDocPrinter, or AbortPrinter if anything fails.
/// `output_file` fills DOC_INFO_1's pOutputFile, for a printer on the
/// FILE: port (the C0 test printer) so it never asks for a file name.
pub struct WinSpooler {
    pub output_file: Option<String>,
}

struct WinJob {
    handle: PRINTER_HANDLE,
    open: bool,
    id: u32,
}

impl Spooler for WinSpooler {
    fn problem(&self, printer: &str) -> Option<Problem> {
        let opened = Opened::new(printer)?;
        let mut needed = 0u32;
        // SAFETY: no buffer: the call only writes the size needed.
        let _ = unsafe { GetPrinterW(opened.0, 2, None, &mut needed) };
        if needed == 0 {
            return None;
        }
        let mut buffer = Aligned::new(needed);
        // SAFETY: the buffer is at least `needed` bytes, as asked.
        unsafe { GetPrinterW(opened.0, 2, Some(buffer.bytes()), &mut needed) }.ok()?;
        // SAFETY: on success the buffer starts with one PRINTER_INFO_2W,
        // aligned for its pointers; only its two numbers are read.
        let info = unsafe { &*buffer.0.as_ptr().cast::<PRINTER_INFO_2W>() };
        printer_problem(info.Status, info.Attributes)
    }

    fn job(&self, printer: &str, id: u32) -> JobView {
        let gone = JobView {
            gone: true,
            ..JobView::default()
        };
        let Some(opened) = Opened::new(printer) else {
            // The printer can't be read now; nothing says the job is stuck.
            return gone;
        };
        let mut needed = 0u32;
        // SAFETY: no buffer: the call only writes the size needed. A job no
        // longer in the queue answers with no size.
        let _ = unsafe { GetJobW(opened.0, id, 1, None, &mut needed) };
        if needed == 0 {
            return gone;
        }
        let mut buffer = Aligned::new(needed);
        // SAFETY: the buffer is at least `needed` bytes, as asked.
        if !unsafe { GetJobW(opened.0, id, 1, Some(buffer.bytes()), &mut needed) }.as_bool() {
            return gone;
        }
        // SAFETY: on success the buffer starts with one JOB_INFO_1W, aligned
        // for its pointers; only its status number is read.
        let info = unsafe { &*buffer.0.as_ptr().cast::<JOB_INFO_1W>() };
        job_view(info.Status)
    }

    fn delete(&self, printer: &str, id: u32) -> bool {
        let Some(opened) = Opened::new(printer) else {
            return false;
        };
        // SAFETY: the handle is open; deleting takes no job record. A user
        // may delete their own jobs.
        unsafe { SetJobW(opened.0, id, 0, None, JOB_CONTROL_DELETE) }.as_bool()
    }

    fn start(&self, printer: &str, document: &str) -> Result<Box<dyn Job>, String> {
        let name = HSTRING::from(printer);
        let mut doc_name = wide(document);
        let mut datatype = wide("RAW");
        let mut output = self.output_file.as_deref().map(wide);
        let mut handle = PRINTER_HANDLE::default();
        // SAFETY: `name` is NUL-terminated; `handle` receives the printer.
        unsafe { OpenPrinterW(PCWSTR(name.as_ptr()), &mut handle, None) }
            .map_err(|e| format!("OpenPrinterW: {e}"))?;

        let info = DOC_INFO_1W {
            pDocName: PWSTR(doc_name.as_mut_ptr()),
            pOutputFile: output
                .as_mut()
                .map_or(PWSTR::null(), |o| PWSTR(o.as_mut_ptr())),
            pDatatype: PWSTR(datatype.as_mut_ptr()),
        };
        // SAFETY: `handle` is open; `info`'s strings outlive the call.
        let job = unsafe { StartDocPrinterW(handle, 1, &info) };
        if job == 0 {
            let error = windows::core::Error::from_thread();
            // SAFETY: `handle` is open and closed once, here.
            let _ = unsafe { ClosePrinter(handle) };
            return Err(format!("StartDocPrinterW: {error}"));
        }
        // SAFETY: a document is started on the open handle.
        if !unsafe { StartPagePrinter(handle) }.as_bool() {
            let error = windows::core::Error::from_thread();
            let mut started = WinJob {
                handle,
                open: true,
                id: job,
            };
            started.close(false);
            return Err(format!("StartPagePrinter: {error}"));
        }
        Ok(Box::new(WinJob {
            handle,
            open: true,
            id: job,
        }))
    }
}

impl WinJob {
    fn close(&mut self, finish: bool) -> bool {
        if !self.open {
            return false;
        }
        self.open = false;
        // SAFETY: the handle is open with a started document and page; each
        // of these runs once, and ClosePrinter last.
        unsafe {
            let ended = if finish {
                EndPagePrinter(self.handle).as_bool() && EndDocPrinter(self.handle).as_bool()
            } else {
                // Abandons the job: the spooler deletes what was written.
                AbortPrinter(self.handle).as_bool()
            };
            let _ = ClosePrinter(self.handle);
            ended
        }
    }
}

impl Job for WinJob {
    fn write(&mut self, bytes: &[u8]) -> Result<usize, String> {
        let mut written = 0u32;
        let length = u32::try_from(bytes.len()).map_err(|_| "chunk too large".to_string())?;
        // SAFETY: the job is open and `bytes` is valid for `length` bytes.
        let ok = unsafe { WritePrinter(self.handle, bytes.as_ptr().cast(), length, &mut written) };
        if ok.as_bool() {
            Ok(written as usize)
        } else {
            Err(format!(
                "WritePrinter: {}",
                windows::core::Error::from_thread()
            ))
        }
    }

    fn finish(mut self: Box<Self>) -> Result<u32, String> {
        if self.close(true) {
            Ok(self.id)
        } else {
            Err(format!(
                "EndDocPrinter: {}",
                windows::core::Error::from_thread()
            ))
        }
    }

    fn abort(mut self: Box<Self>) {
        self.close(false);
    }
}

impl Drop for WinJob {
    fn drop(&mut self) {
        // A job dropped without finishing is abandoned, never left open.
        self.close(false);
    }
}

/// Whether `hwnd` is the window in front.
pub fn is_foreground(hwnd: HWND) -> bool {
    // SAFETY: GetForegroundWindow takes nothing and returns a handle value.
    let front = unsafe { GetForegroundWindow() };
    !hwnd.is_invalid() && front == hwnd
}

/// A top-level window by its handle, as Win32 sees it: focused means in
/// front, since a top-level window has the keyboard only then.
pub struct Win32Window(pub HWND);

impl WindowState for Win32Window {
    fn facts(&self) -> WindowFacts {
        let hwnd = self.0;
        // SAFETY: both only read the state of a window handle; an invalid
        // one answers false.
        let (visible, minimised) =
            unsafe { (IsWindowVisible(hwnd).as_bool(), IsIconic(hwnd).as_bool()) };
        let foreground = is_foreground(hwnd);
        WindowFacts {
            visible,
            minimised,
            focused: foreground,
            foreground,
        }
    }
}

/// 16 random bytes from the system's generator, as hex: a token's value.
pub fn random_token() -> String {
    let mut bytes = [0u8; 16];
    // SAFETY: fills `bytes`; the system-preferred generator needs no handle.
    let made = unsafe { BCryptGenRandom(None, &mut bytes, BCRYPT_USE_SYSTEM_PREFERRED_RNG) };
    // The generator doesn't fail on a working Windows; if it ever did, an
    // all-zero token is still one-use and bound to its document.
    let _ = made;
    bytes.iter().map(|b| format!("{b:02x}")).collect()
}

/// The PC's local time as the screens show it: "25 Dec 2026, 8:25 pm".
pub fn local_time() -> String {
    // SAFETY: GetLocalTime only fills and returns a SYSTEMTIME.
    let now = unsafe { GetLocalTime() };
    format_time(now.wYear, now.wMonth, now.wDay, now.wHour, now.wMinute)
}

pub fn format_time(year: u16, month: u16, day: u16, hour: u16, minute: u16) -> String {
    const MONTHS: [&str; 12] = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ];
    let name = MONTHS
        .get(usize::from(month.saturating_sub(1)))
        .copied()
        .unwrap_or("?");
    let (shown, half) = match hour {
        0 => (12, "am"),
        1..=11 => (hour, "am"),
        12 => (12, "pm"),
        _ => (hour - 12, "pm"),
    };
    format!("{day} {name} {year}, {shown}:{minute:02} {half}")
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::RefCell;
    use std::time::Duration;

    use windows::core::w;
    use windows::Win32::Foundation::{LPARAM, LRESULT, WPARAM};
    use windows::Win32::System::LibraryLoader::GetModuleHandleW;
    use windows::Win32::UI::WindowsAndMessaging::{
        CreateWindowExW, DefWindowProcW, DestroyWindow, DispatchMessageW, PeekMessageW,
        PostMessageW, RegisterClassW, ShowWindow, TranslateMessage, MSG, PM_REMOVE, SW_MINIMIZE,
        WINDOW_EX_STYLE, WM_KEYDOWN, WNDCLASSW, WS_OVERLAPPEDWINDOW,
    };

    use crate::print::gate::{Purpose, Refusal, Tokens};
    use crate::print::keeper::tests::{folder, FakeDefault};
    use crate::print::keeper::Keeper;
    use crate::print::spool::send;
    use crate::print::spool::tests::{FakeSpooler, QUICK};

    #[test]
    fn reads_what_a_printer_s_status_says() {
        assert_eq!(printer_problem(0, 0), None);
        assert_eq!(
            printer_problem(PRINTER_STATUS_PAPER_OUT, 0),
            Some(Problem::PaperOut)
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_PAPER_JAM, 0),
            Some(Problem::PaperJam)
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_DOOR_OPEN, 0),
            Some(Problem::DoorOpen)
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_OFFLINE, 0),
            Some(Problem::Offline)
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_PAUSED, 0),
            Some(Problem::Offline)
        );
        assert_eq!(
            printer_problem(0, PRINTER_ATTRIBUTE_WORK_OFFLINE),
            Some(Problem::Offline),
            "\"Use printer offline\""
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_USER_INTERVENTION, 0),
            Some(Problem::Attention)
        );
        assert_eq!(
            printer_problem(PRINTER_STATUS_ERROR, 0),
            Some(Problem::Error)
        );
    }

    #[test]
    fn reads_what_a_job_s_status_says() {
        assert_eq!(job_view(0), JobView::default(), "waiting in the queue");
        assert!(job_view(JOB_STATUS_PRINTING).printing);
        assert!(job_view(JOB_STATUS_PRINTED).printed);
        assert!(job_view(JOB_STATUS_COMPLETE).printed);
        assert!(job_view(JOB_STATUS_DELETING).gone);
        assert_eq!(
            job_view(JOB_STATUS_PAPEROUT | JOB_STATUS_ERROR).problem,
            Some(Problem::PaperOut)
        );
        assert_eq!(job_view(JOB_STATUS_OFFLINE).problem, Some(Problem::Offline));
        assert_eq!(
            job_view(JOB_STATUS_BLOCKED_DEVQ).problem,
            Some(Problem::Attention)
        );
        assert_eq!(job_view(JOB_STATUS_ERROR).problem, Some(Problem::Error));
    }

    #[test]
    fn formats_the_time_as_the_screens_do() {
        assert_eq!(format_time(2026, 12, 25, 20, 25), "25 Dec 2026, 8:25 pm");
        assert_eq!(format_time(2026, 1, 4, 0, 7), "4 Jan 2026, 12:07 am");
        assert_eq!(format_time(2026, 6, 30, 12, 0), "30 Jun 2026, 12:00 pm");
    }

    #[test]
    fn makes_tokens_that_differ() {
        let (a, b) = (random_token(), random_token());
        assert_eq!(a.len(), 32);
        assert_ne!(a, b);
    }

    thread_local! {
        /// What the test window did with each key press it was sent.
        static PRESSES: RefCell<Vec<Result<usize, Refusal>>> = const { RefCell::new(Vec::new()) };
        static SPOOLER: RefCell<Option<(FakeSpooler, Keeper)>> = const { RefCell::new(None) };
    }

    /// A key press asks to print, as the counter's Print key does: the
    /// action starts only if the window is in front, then the receipt goes
    /// to the fake printer.
    extern "system" fn window_proc(
        hwnd: HWND,
        message: u32,
        wparam: WPARAM,
        lparam: LPARAM,
    ) -> LRESULT {
        if message == WM_KEYDOWN {
            let window = Win32Window(hwnd);
            let tokens = Tokens::new(Duration::ZERO, Duration::from_secs(60));
            let printed = tokens
                .issue(&window, Purpose::Print, "bill-1", random_token)
                .and_then(|token| tokens.take(&window, &token, Purpose::Print, "bill-1"))
                .map(|()| {
                    SPOOLER.with(|spooler| {
                        let spooler = spooler.borrow();
                        let (fake, keeper) = spooler.as_ref().expect("set up");
                        send(
                            fake,
                            keeper,
                            "Receipt printer",
                            "bill-1",
                            &[0x1B, 0x40, b'x', b'\n'],
                            QUICK,
                        )
                        .unwrap_or(0)
                    })
                });
            PRESSES.with(|presses| presses.borrow_mut().push(printed));
            return LRESULT(0);
        }
        // SAFETY: every other message goes to Windows' default handling.
        unsafe { DefWindowProcW(hwnd, message, wparam, lparam) }
    }

    /// ADR 0047 §5's test: a key press sent to a minimised window must
    /// print nothing. A real window, minimised, is posted Enter; its
    /// handler asks to print through the gate, which refuses.
    #[test]
    fn prints_nothing_for_a_key_sent_to_a_minimised_window() {
        let windows = FakeDefault::new("Office laser");
        let fake = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let keeper = Keeper::with_recheck(
            windows.clone(),
            &folder("minimised"),
            Duration::from_millis(20),
        );
        SPOOLER.with(|spooler| *spooler.borrow_mut() = Some((fake.clone(), keeper)));

        // SAFETY: registers a class and creates, minimises, messages and
        // destroys one window on this thread, with a handler defined above.
        unsafe {
            let instance = GetModuleHandleW(None).expect("module handle");
            let class = w!("LocalPosCounterPrintGateTest");
            let wc = WNDCLASSW {
                lpfnWndProc: Some(window_proc),
                hInstance: instance.into(),
                lpszClassName: class,
                ..Default::default()
            };
            RegisterClassW(&wc);
            let hwnd = CreateWindowExW(
                WINDOW_EX_STYLE::default(),
                class,
                w!("Print gate test"),
                WS_OVERLAPPEDWINDOW,
                0,
                0,
                200,
                100,
                None,
                None,
                Some(instance.into()),
                None,
            )
            .expect("a test window");
            let _ = ShowWindow(hwnd, SW_MINIMIZE);
            assert!(IsIconic(hwnd).as_bool(), "the window is minimised");

            PostMessageW(Some(hwnd), WM_KEYDOWN, WPARAM(0x0D), LPARAM(0)).expect("posted Enter");
            let mut message = MSG::default();
            for _ in 0..50 {
                while PeekMessageW(&mut message, None, 0, 0, PM_REMOVE).as_bool() {
                    let _ = TranslateMessage(&message);
                    DispatchMessageW(&message);
                }
                if PRESSES.with(|presses| !presses.borrow().is_empty()) {
                    break;
                }
                std::thread::sleep(Duration::from_millis(10));
            }
            let _ = DestroyWindow(hwnd);
        }

        let presses = PRESSES.with(|presses| presses.borrow().clone());
        assert_eq!(
            presses,
            vec![Err(Refusal::NotInFront)],
            "the key arrived and was refused"
        );
        assert_eq!(fake.bytes(), 0, "nothing reached the printer");
        assert_eq!(fake.jobs(), 0, "no job was started");
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    /// ADR 0047 §5's test on real hardware: a job started on the C0 test
    /// printer ("C0 Generic Text (FILE)", on the FILE: port) and aborted
    /// partway, then the real default checked straight after and after the
    /// late check. Run by hand on the dev PC (`cargo test -- --ignored`);
    /// CI has no such printer.
    #[test]
    #[ignore = "needs the C0 test printer on this PC"]
    fn keeps_the_real_default_after_an_aborted_job_on_the_test_printer() {
        const TEST_PRINTER: &str = "C0 Generic Text (FILE)";
        assert!(
            printers().iter().any(|name| name == TEST_PRINTER),
            "the C0 test printer is installed"
        );

        let dir = folder("aborted-job");
        let output = dir.join("aborted-job.prn");
        let before = WinDefault.get();
        let keeper = Keeper::new(std::sync::Arc::new(WinDefault), &dir);
        let spooler = crate::print::spool::tests::FailingAfter {
            inner: WinSpooler {
                output_file: Some(output.to_string_lossy().into_owned()),
            },
            fail_after: 64,
        };

        let bytes = vec![b'A'; 4096];
        let sent = send(
            &spooler,
            &keeper,
            TEST_PRINTER,
            "A1b aborted-job test",
            &bytes,
            QUICK,
        );
        assert!(sent.is_err(), "the job failed partway: {sent:?}");
        assert!(spooler.started(), "a real job was started on the spooler");
        assert_eq!(
            WinDefault.get(),
            before,
            "the default straight after the aborted job"
        );

        std::thread::sleep(super::super::keeper::RECHECK_AFTER + Duration::from_millis(800));
        assert_eq!(WinDefault.get(), before, "the default after the late check");
        assert!(
            !dir.join("print-default.json").exists(),
            "the marker is cleared"
        );
        let written = std::fs::metadata(&output).map(|m| m.len()).unwrap_or(0);
        assert!(
            written < bytes.len() as u64,
            "the aborted job never printed whole ({written} bytes)"
        );
    }
}
