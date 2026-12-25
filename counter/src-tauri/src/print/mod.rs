//! The print service (A1b-2, ADR 0047 §5).
//!
//! Receipts are ESC/POS bytes built here (`escpos`) and written RAW to the
//! spooler (`spool`, `win`). Around every job the shop's default printer is
//! kept (`keeper`). Nothing prints unless the window is in front and the
//! user started the action, proven by a one-use token (`gate`). A reprint
//! is confirmed first, waits a moment, and prints "DUPLICATE / REPRINT"
//! with the time and its print number.
//!
//! The screens reach it through five commands: `printers`, `save_printer`,
//! `begin_print`, `print_test` and `print_receipt`. Until A5 the counts of
//! prints live in memory and in the log; A5 keeps them in the database
//! and A6 pushes reprints to the server.

pub mod escpos;
pub mod gate;
pub mod keeper;
pub mod spool;
#[cfg(windows)]
pub mod win;

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, MutexGuard};

use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use tauri::{AppHandle, Manager, State};

use crate::log;
use escpos::{Copy, Paper, Receipt};
use gate::{Purpose, Refusal, Tokens, WindowFacts, WindowState};
use keeper::{DefaultPrinter, Keeper};
use spool::Spooler;

/// The papers a receipt printer takes.
pub const PAPERS: [&str; 2] = ["58mm", "80mm"];

/// The document name of the printer settings' test receipt.
pub const TEST_DOCUMENT: &str = "test-receipt";

/// Which printer and paper this counter prints receipts on, kept in the
/// app's data folder. Never the Windows default: the app prints to the
/// printer named here and leaves the default alone.
#[derive(Clone, Debug, Default, Deserialize, Serialize, PartialEq, Eq)]
pub struct PrinterSettings {
    pub printer: Option<String>,
    pub paper: Option<String>,
}

/// Why a print or a setting was refused, by a key the screens translate.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
pub struct PrintError {
    pub refused: &'static str,
}

impl From<Refusal> for PrintError {
    fn from(refusal: Refusal) -> Self {
        Self {
            refused: refusal.key(),
        }
    }
}

impl PrintError {
    const NO_PRINTER: Self = Self {
        refused: "no_printer",
    };
    const UNKNOWN_PRINTER: Self = Self {
        refused: "unknown_printer",
    };
    const UNKNOWN_PAPER: Self = Self {
        refused: "unknown_paper",
    };
    const PRINTER_FAILED: Self = Self {
        refused: "printer_failed",
    };
    const NOT_SAVED: Self = Self {
        refused: "not_saved",
    };
}

/// A print that went to the printer.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
pub struct Printed {
    /// How many times the document has printed now: 1 for the original.
    pub prints: u32,
    /// When, as printed on a reprint.
    pub printed: String,
}

type Lister = Box<dyn Fn() -> Vec<String> + Send + Sync>;

pub struct PrintService {
    keeper: Keeper,
    tokens: Tokens,
    spooler: Box<dyn Spooler + Send + Sync>,
    list: Lister,
    settings_file: PathBuf,
    counts: Mutex<HashMap<String, u32>>,
    /// One job at a time: the keeper's saved default and the counts follow.
    one_at_a_time: Mutex<()>,
}

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner())
}

fn note(level: log::Level, message: &str, fields: &[(&str, Value)]) {
    let mut map = Map::new();
    for (name, value) in fields {
        map.insert((*name).into(), value.clone());
    }
    log::write(level, "print", message, &map);
}

impl PrintService {
    pub fn new(
        data: &Path,
        spooler: Box<dyn Spooler + Send + Sync>,
        printers: Arc<dyn DefaultPrinter>,
        list: Lister,
        tokens: Tokens,
    ) -> Self {
        Self {
            keeper: Keeper::new(printers, data),
            tokens,
            spooler,
            list,
            settings_file: data.join("printer.json"),
            counts: Mutex::new(HashMap::new()),
            one_at_a_time: Mutex::new(()),
        }
    }

    /// At start: puts the default back if the app stopped mid-job.
    pub fn restore_after_restart(&self) {
        self.keeper.restore_after_restart();
    }

    pub fn settings(&self) -> PrinterSettings {
        std::fs::read_to_string(&self.settings_file)
            .ok()
            .and_then(|text| serde_json::from_str(&text).ok())
            .unwrap_or_default()
    }

    pub fn printers(&self) -> Vec<String> {
        (self.list)()
    }

    /// Saves the counter's receipt printer and paper: only a printer this
    /// user has, and a paper the receipts know.
    pub fn save(&self, printer: &str, paper: &str) -> Result<PrinterSettings, PrintError> {
        if !self.printers().iter().any(|name| name == printer) {
            return Err(PrintError::UNKNOWN_PRINTER);
        }
        if !PAPERS.contains(&paper) {
            return Err(PrintError::UNKNOWN_PAPER);
        }
        let settings = PrinterSettings {
            printer: Some(printer.into()),
            paper: Some(paper.into()),
        };
        let body = serde_json::to_string(&settings).map_err(|_| PrintError::NOT_SAVED)?;
        std::fs::write(&self.settings_file, body).map_err(|_| PrintError::NOT_SAVED)?;
        note(
            log::Level::Info,
            "The receipt printer was chosen",
            &[
                ("printer", Value::String(printer.into())),
                ("paper", Value::String(paper.into())),
            ],
        );
        Ok(settings)
    }

    pub fn begin(
        &self,
        window: &dyn WindowState,
        purpose: Purpose,
        document: &str,
        fresh: impl FnOnce() -> String,
    ) -> Result<String, PrintError> {
        self.tokens
            .issue(window, purpose, document, fresh)
            .map_err(|refusal| {
                note(
                    log::Level::Warn,
                    "A print was refused before it started",
                    &[
                        ("refused", Value::String(refusal.key().into())),
                        ("document", Value::String(document.into())),
                    ],
                );
                PrintError::from(refusal)
            })
    }

    /// Prints `document` once its token is taken: `build` makes the bytes
    /// for the marking, paper and printer. The count goes up only when the
    /// printer took the job.
    pub fn print(
        &self,
        window: &dyn WindowState,
        token: &str,
        purpose: Purpose,
        document: &str,
        now: &str,
        build: impl FnOnce(&Copy, Paper, &str) -> Vec<u8>,
    ) -> Result<Printed, PrintError> {
        let _one = lock(&self.one_at_a_time);
        if let Err(refusal) = self.tokens.take(window, token, purpose, document) {
            if refusal != Refusal::TooSoon {
                note(
                    log::Level::Warn,
                    "A print was refused",
                    &[
                        ("refused", Value::String(refusal.key().into())),
                        ("document", Value::String(document.into())),
                    ],
                );
            }
            return Err(refusal.into());
        }
        let settings = self.settings();
        let Some(printer) = settings.printer.filter(|name| !name.is_empty()) else {
            return Err(PrintError::NO_PRINTER);
        };
        let paper = escpos::paper(settings.paper.as_deref().unwrap_or("80mm"));

        let before = lock(&self.counts).get(document).copied().unwrap_or(0);
        let (copy, prints) = match purpose {
            Purpose::Print => (Copy::Original, before.max(1)),
            Purpose::Reprint => {
                let print = before.max(1) + 1;
                (
                    Copy::Reprint {
                        printed: now.to_string(),
                        print,
                    },
                    print,
                )
            }
        };
        let bytes = build(&copy, paper, &printer);

        match spool::send(
            self.spooler.as_ref(),
            &self.keeper,
            &printer,
            document,
            &bytes,
        ) {
            Ok(sent) => {
                lock(&self.counts).insert(document.to_string(), prints);
                note(
                    log::Level::Info,
                    if purpose == Purpose::Reprint {
                        "A reprint was printed"
                    } else {
                        "A receipt was printed"
                    },
                    &[
                        ("document", Value::String(document.into())),
                        ("print_number", Value::from(prints)),
                        ("printer", Value::String(printer.clone())),
                        ("bytes", Value::from(sent)),
                    ],
                );
                Ok(Printed {
                    prints,
                    printed: now.to_string(),
                })
            }
            Err(error) => {
                note(
                    log::Level::Error,
                    "A print failed",
                    &[
                        ("document", Value::String(document.into())),
                        ("printer", Value::String(printer)),
                        ("detail", Value::String(error)),
                    ],
                );
                Err(PrintError::PRINTER_FAILED)
            }
        }
    }
}

// ---------------------------------------------------------------------------
// The app's window and the commands.

/// The counter's window: Tauri's view of it, and Windows' foreground.
pub(crate) struct AppWindow(pub(crate) tauri::WebviewWindow);

impl WindowState for AppWindow {
    fn facts(&self) -> WindowFacts {
        let window = &self.0;
        #[cfg(windows)]
        let foreground = window.hwnd().map(win::is_foreground).unwrap_or(false);
        #[cfg(not(windows))]
        let foreground = false;
        WindowFacts {
            visible: window.is_visible().unwrap_or(false),
            minimised: window.is_minimized().unwrap_or(true),
            focused: window.is_focused().unwrap_or(false),
            foreground,
        }
    }
}

fn main_window(app: &AppHandle) -> Result<AppWindow, PrintError> {
    app.get_webview_window(crate::MAIN_WINDOW)
        .map(AppWindow)
        .ok_or(PrintError::from(Refusal::NotInFront))
}

#[cfg(windows)]
fn fresh_token() -> String {
    win::random_token()
}

#[cfg(windows)]
fn local_time() -> String {
    win::local_time()
}

// The counter app runs on Windows only; these keep other builds compiling.
#[cfg(not(windows))]
fn fresh_token() -> String {
    String::new()
}

#[cfg(not(windows))]
fn local_time() -> String {
    String::new()
}

/// The service for the app, on Windows' spooler and default printer.
#[cfg(windows)]
pub fn service(data: &Path) -> PrintService {
    PrintService::new(
        data,
        Box::new(win::WinSpooler { output_file: None }),
        Arc::new(win::WinDefault),
        Box::new(win::printers),
        Tokens::default(),
    )
}

#[derive(Serialize)]
pub struct PrinterList {
    printers: Vec<String>,
    chosen: Option<String>,
    paper: String,
}

fn listed(service: &PrintService) -> PrinterList {
    let settings = service.settings();
    PrinterList {
        printers: service.printers(),
        chosen: settings.printer,
        paper: settings.paper.unwrap_or_else(|| "80mm".into()),
    }
}

/// The printers this user has, and the counter's choice. The Windows
/// default isn't sent: the app never uses or changes it.
#[tauri::command]
pub fn printers(service: State<'_, PrintService>) -> PrinterList {
    listed(&service)
}

#[tauri::command]
pub fn save_printer(
    service: State<'_, PrintService>,
    printer: String,
    paper: String,
) -> Result<PrinterList, PrintError> {
    service.save(&printer, &paper)?;
    Ok(listed(&service))
}

/// Starts a print action: called from the screens' click or key handler,
/// or as the reprint confirmation opens.
#[tauri::command]
pub fn begin_print(
    app: AppHandle,
    service: State<'_, PrintService>,
    purpose: Purpose,
    document: String,
) -> Result<String, PrintError> {
    let window = main_window(&app)?;
    service.begin(&window, purpose, &document, fresh_token)
}

#[tauri::command]
pub fn print_test(
    app: AppHandle,
    service: State<'_, PrintService>,
    token: String,
    purpose: Purpose,
) -> Result<Printed, PrintError> {
    let window = main_window(&app)?;
    let now = local_time();
    service.print(
        &window,
        &token,
        purpose,
        TEST_DOCUMENT,
        &now,
        |copy, paper, printer| escpos::test_receipt(paper, printer, &now, copy),
    )
}

/// A saved bill's receipt, by its number. The drawer opens only on the
/// original, never on a reprint.
#[tauri::command]
pub fn print_receipt(
    app: AppHandle,
    service: State<'_, PrintService>,
    token: String,
    purpose: Purpose,
    receipt: Receipt,
    drawer: bool,
) -> Result<Printed, PrintError> {
    let window = main_window(&app)?;
    let now = local_time();
    let number = receipt.number.clone();
    service.print(
        &window,
        &token,
        purpose,
        &number,
        &now,
        |copy, paper, _printer| {
            escpos::receipt(&receipt, paper, copy, drawer && *copy == Copy::Original)
        },
    )
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::Cell;
    use std::time::Duration;

    use gate::tests::{Fake, FRONT};
    use keeper::tests::{folder, FakeDefault};
    use spool::tests::FakeSpooler;

    fn service_on(dir: &Path, spooler: FakeSpooler, windows: Arc<FakeDefault>) -> PrintService {
        PrintService::new(
            dir,
            Box::new(spooler),
            windows,
            Box::new(|| vec!["Office laser".into(), "Receipt printer".into()]),
            Tokens::new(Duration::ZERO, Duration::from_secs(60)),
        )
    }

    fn token(service: &PrintService, window: &Fake, purpose: Purpose, document: &str) -> String {
        let mut n = 0u32;
        service
            .begin(window, purpose, document, || {
                n += 1;
                format!("t{n}-{document}-{purpose:?}")
            })
            .unwrap()
    }

    #[test]
    fn saves_only_a_printer_this_user_has_and_a_known_paper() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("service-save");
        let service = service_on(
            &dir,
            FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer"),
            windows,
        );

        assert_eq!(
            service.save("Someone else's printer", "80mm"),
            Err(PrintError::UNKNOWN_PRINTER)
        );
        assert_eq!(
            service.save("Receipt printer", "A4"),
            Err(PrintError::UNKNOWN_PAPER)
        );
        service.save("Receipt printer", "58mm").unwrap();
        assert_eq!(
            service.settings(),
            PrinterSettings {
                printer: Some("Receipt printer".into()),
                paper: Some("58mm".into())
            }
        );
    }

    #[test]
    fn numbers_reprints_marks_them_and_counts_only_what_printed() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("service-print");
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let service = service_on(&dir, printer.clone(), windows.clone());
        let window = Fake(Cell::new(FRONT));
        let now = "25 Dec 2026, 8:25 pm";

        let first = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print(
                &window,
                &first,
                Purpose::Print,
                "bill-1",
                now,
                |_, _, _| vec![b'x']
            ),
            Err(PrintError::NO_PRINTER),
            "no printer chosen yet"
        );
        service.save("Receipt printer", "80mm").unwrap();

        let mut marks = Vec::new();
        let original = token(&service, &window, Purpose::Print, "bill-1");
        let printed = service
            .print(
                &window,
                &original,
                Purpose::Print,
                "bill-1",
                now,
                |copy, _, _| {
                    marks.push(copy.clone());
                    vec![b'x']
                },
            )
            .unwrap();
        assert_eq!(printed.prints, 1);

        for expected in [2, 3] {
            let again = token(&service, &window, Purpose::Reprint, "bill-1");
            let printed = service
                .print(
                    &window,
                    &again,
                    Purpose::Reprint,
                    "bill-1",
                    now,
                    |copy, _, _| {
                        marks.push(copy.clone());
                        vec![b'x']
                    },
                )
                .unwrap();
            assert_eq!(printed.prints, expected);
        }
        assert_eq!(
            marks,
            vec![
                Copy::Original,
                Copy::Reprint {
                    printed: now.into(),
                    print: 2
                },
                Copy::Reprint {
                    printed: now.into(),
                    print: 3
                },
            ]
        );
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    #[test]
    fn counts_nothing_when_the_printer_fails() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("service-fails");
        let service = service_on(
            &dir,
            FakeSpooler::new(10, windows.clone(), "Receipt printer"),
            windows.clone(),
        );
        service.save("Receipt printer", "80mm").unwrap();
        let window = Fake(Cell::new(FRONT));

        let reprint = token(&service, &window, Purpose::Reprint, "bill-9");
        assert_eq!(
            service.print(
                &window,
                &reprint,
                Purpose::Reprint,
                "bill-9",
                "now",
                |_, _, _| vec![b'x'; 100]
            ),
            Err(PrintError::PRINTER_FAILED)
        );
        assert_eq!(lock(&service.counts).get("bill-9"), None);
        assert_eq!(windows.current().as_deref(), Some("Office laser"));
    }

    #[test]
    fn refuses_to_print_from_a_minimised_window_even_with_a_token() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("service-minimised");
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let service = service_on(&dir, printer.clone(), windows);
        service.save("Receipt printer", "80mm").unwrap();
        let window = Fake(Cell::new(FRONT));

        let issued = token(&service, &window, Purpose::Print, "bill-1");
        window.0.set(WindowFacts {
            minimised: true,
            ..FRONT
        });
        assert_eq!(
            service.print(
                &window,
                &issued,
                Purpose::Print,
                "bill-1",
                "now",
                |_, _, _| vec![b'x']
            ),
            Err(PrintError::from(Refusal::NotInFront))
        );
        assert_eq!(printer.jobs(), 0);
    }
}
