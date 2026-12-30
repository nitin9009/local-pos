//! The print service (A1b-2 and A5-2; ADR 0047 §5 and its amendment
//! "printing bills").
//!
//! Receipts are ESC/POS bytes built here (`escpos`) and written RAW to the
//! spooler (`spool`, `win`). Around every job the shop's default printer is
//! kept (`keeper`). Nothing prints unless the window is in front and the
//! user started the action, proven by a one-use token (`gate`). A reprint
//! is confirmed first, waits a moment, and prints "DUPLICATE / REPRINT"
//! with the time and its print number.
//!
//! A bill is saved first and printed after: printing runs off the screen's
//! thread, one job at a time (a second gets `busy`), checks the printer
//! before sending, and watches the job until it leaves the queue, deleting
//! one that reports a problem or stays stuck. Only a job that left the
//! queue counts, recorded in `bill_prints` with the bill's count
//! (`store::prints`). The drawer opens in the same job, after the cut, only
//! on the original of a bill that took cash. An A4 or A5 copy prints from
//! the page through Windows' dialog, recorded as the dialog opens.
//!
//! A credit note prints the same way (A7-1c, ADR 0047 §18): saved first,
//! printed on the receipt printer off the screen's thread, counted once the
//! job left the queue (`credit_note_prints`), the original once and every
//! later print a numbered reprint. The drawer opens only on the original
//! of a note that refunded cash.
//!
//! An exchange (A7-2b) prints its two documents in one job: the note, cut,
//! then the new bill, cut (`print_exchange`). Both are originals or both
//! reprints, and both prints are recorded in one transaction. The drawer
//! opens after the bill, on the originals, whenever cash moved either way:
//! a cash refund on the note or cash taken on the bill. Each document also
//! reprints on its own, as any bill or note does.
//!
//! The log names a bill or note by its ID, type, year and running number,
//! never its number's text or anything on it.

pub mod escpos;
pub mod gate;
pub mod keeper;
pub mod spool;
#[cfg(windows)]
pub mod win;

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, MutexGuard, TryLockError};

use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use tauri::{AppHandle, Manager, State};

use crate::cashiers::Cashiers;
use crate::log;
use crate::store::prints::{self, Document, Format, LastBill, Print, Printable};
use crate::store::Local;
use escpos::{Copy, Paper};
use gate::{Purpose, Refusal, Tokens, WindowFacts, WindowState};
use keeper::{DefaultPrinter, Keeper};
use spool::{Failure, Spooler, Watch};

/// The papers a receipt printer takes.
pub const PAPERS: [&str; 2] = ["58mm", "80mm"];

/// The document name of the printer settings' test receipt.
pub const TEST_DOCUMENT: &str = "test-receipt";

/// The document name a bill's receipt has in Windows' print queue: never
/// its number, which the queue would show and keep.
pub const BILL_DOCUMENT: &str = "receipt";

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

impl From<&Failure> for PrintError {
    fn from(failure: &Failure) -> Self {
        Self {
            refused: failure.problem.key(),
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
    /// Another job is printing: one at a time.
    const BUSY: Self = Self { refused: "busy" };
    const UNKNOWN_BILL: Self = Self {
        refused: "unknown_bill",
    };
    /// Saved before printing came (A5-1): the back office reprints it.
    const NO_RECEIPT: Self = Self {
        refused: "no_receipt",
    };
    const ALREADY_PRINTED: Self = Self {
        refused: "already_printed",
    };
    const NOT_PRINTED_YET: Self = Self {
        refused: "not_printed_yet",
    };
    const UNKNOWN_FORMAT: Self = Self {
        refused: "unknown_format",
    };
    const READ_FAILED: Self = Self {
        refused: "read_failed",
    };
    const DATABASE_NOT_READY: Self = Self {
        refused: "database_not_ready",
    };
}

/// A print that went to the printer, or a copy whose dialog opens.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
pub struct Printed {
    /// How many times the document has printed now: 1 for the original.
    pub prints: u32,
    /// When, as printed on a reprint.
    pub printed: String,
    /// Whether the job opened the cash drawer.
    pub drawer: bool,
}

/// Where a bill's or note's prints are read and recorded: the counter's
/// database.
pub trait BillBook {
    fn printable(&self, document: Document, id: &str) -> Result<Option<Printable>, PrintError>;
    fn record(&self, print: &Print<'_>) -> Result<(), PrintError>;
    /// The prints of one job, in one transaction: all or none.
    fn record_all(&self, prints: &[&Print<'_>]) -> Result<(), PrintError>;
}

/// An exchange's two documents (A7-2b), printed in one job.
pub struct ExchangeJob<'a> {
    pub token: &'a str,
    pub purpose: Purpose,
    /// The exchange's credit note: its new bill is found from it.
    pub note_id: &'a str,
    pub format: Format,
    pub nothing_came_out: bool,
    pub now: &'a str,
    pub stamp: &'a str,
    pub now_ms: i64,
    pub membership_id: &'a str,
    pub cashier_name: &'a str,
}

/// What an exchange's job printed: each document's count.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
pub struct ExchangePrinted {
    pub note: Printed,
    pub bill: Printed,
}

/// One bill or credit note to print, or to open in the print dialog.
pub struct BillJob<'a> {
    pub token: &'a str,
    pub purpose: Purpose,
    pub document: Document,
    pub bill_id: &'a str,
    pub format: Format,
    /// On a reprint: the cashier said nothing came out of the last print.
    pub nothing_came_out: bool,
    /// The local time a reprint shows.
    pub now: &'a str,
    /// When, as recorded.
    pub stamp: &'a str,
    /// Milliseconds since the epoch, for the time from save to printer.
    pub now_ms: i64,
    pub membership_id: &'a str,
    pub cashier_name: &'a str,
}

type Lister = Box<dyn Fn() -> Vec<String> + Send + Sync>;

pub struct PrintService {
    keeper: Keeper,
    tokens: Tokens,
    spooler: Box<dyn Spooler + Send + Sync>,
    list: Lister,
    settings_file: PathBuf,
    watch: Watch,
    /// The test receipt's prints: it is no bill, so they stay in memory.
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

/// How the log names an exchange: the note as a note is named, and the
/// bill with `bill_` before each field.
fn exchange_fields(note: &Printable, bill: &Printable) -> Vec<(&'static str, Value)> {
    let mut fields = bill_fields(note);
    fields.extend([
        ("bill_id", Value::String(bill.id.clone())),
        ("bill_doc_type", Value::String(bill.doc_type.clone())),
        ("bill_financial_year", Value::from(bill.financial_year)),
        ("bill_running_number", Value::from(bill.running_number)),
    ]);
    fields
}

/// A saved document's receipt bytes, or why it has none to print.
fn receipt_bytes(
    document: &Printable,
    paper: Paper,
    copy: &Copy,
    drawer: bool,
) -> Result<Vec<u8>, PrintError> {
    Ok(match document.document {
        Document::Bill => {
            let receipt = prints::receipt_of(document).ok_or(PrintError::NO_RECEIPT)?;
            escpos::receipt(&receipt, paper, copy, drawer)
        }
        Document::CreditNote => {
            let receipt = prints::note_receipt_of(document).ok_or(PrintError::NO_RECEIPT)?;
            escpos::credit_note(&receipt, paper, copy, drawer)
        }
    })
}

/// The copy a document prints as: the original, or its numbered reprint.
fn copy_of(reprint: bool, now: &str, prints: u32) -> Copy {
    if reprint {
        Copy::Reprint {
            printed: now.to_string(),
            print: prints,
        }
    } else {
        Copy::Original
    }
}

/// How the log names a bill or note: never by its number's text.
fn bill_fields(bill: &Printable) -> Vec<(&'static str, Value)> {
    vec![
        (bill.document.id_name(), Value::String(bill.id.clone())),
        ("doc_type", Value::String(bill.doc_type.clone())),
        ("financial_year", Value::from(bill.financial_year)),
        ("running_number", Value::from(bill.running_number)),
    ]
}

impl PrintService {
    pub fn new(
        data: &Path,
        spooler: Box<dyn Spooler + Send + Sync>,
        printers: Arc<dyn DefaultPrinter>,
        list: Lister,
        tokens: Tokens,
        watch: Watch,
    ) -> Self {
        Self {
            keeper: Keeper::new(printers, data),
            tokens,
            spooler,
            list,
            settings_file: data.join("printer.json"),
            watch,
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

    /// The one job at a time: a second one is refused as busy, never queued
    /// behind a printer that may be off.
    fn exclusive(&self) -> Result<MutexGuard<'_, ()>, PrintError> {
        match self.one_at_a_time.try_lock() {
            Ok(guard) => Ok(guard),
            Err(TryLockError::Poisoned(poisoned)) => Ok(poisoned.into_inner()),
            Err(TryLockError::WouldBlock) => Err(PrintError::BUSY),
        }
    }

    /// Takes the action's token.
    fn take(
        &self,
        window: &dyn WindowState,
        token: &str,
        purpose: Purpose,
        document: &str,
    ) -> Result<(), PrintError> {
        self.tokens
            .take(window, token, purpose, document)
            .map_err(|refusal| {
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
                refusal.into()
            })
    }

    /// The chosen receipt printer and its paper.
    fn chosen(&self) -> Result<(String, Paper), PrintError> {
        let settings = self.settings();
        let Some(printer) = settings.printer.filter(|name| !name.is_empty()) else {
            return Err(PrintError::NO_PRINTER);
        };
        Ok((
            printer,
            escpos::paper(settings.paper.as_deref().unwrap_or("80mm")),
        ))
    }

    fn send(&self, printer: &str, document: &str, bytes: &[u8]) -> Result<usize, Failure> {
        spool::send(
            self.spooler.as_ref(),
            &self.keeper,
            printer,
            document,
            bytes,
            self.watch,
        )
    }

    /// Prints the printer settings' test receipt once its token is taken:
    /// `build` makes the bytes for the marking, paper and printer. The
    /// count goes up only when the job left the queue.
    pub fn print(
        &self,
        window: &dyn WindowState,
        token: &str,
        purpose: Purpose,
        document: &str,
        now: &str,
        build: impl FnOnce(&Copy, Paper, &str) -> Vec<u8>,
    ) -> Result<Printed, PrintError> {
        let _one = self.exclusive()?;
        self.take(window, token, purpose, document)?;
        let (printer, paper) = self.chosen()?;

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

        match self.send(&printer, document, &bytes) {
            Ok(sent) => {
                lock(&self.counts).insert(document.to_string(), prints);
                note(
                    log::Level::Info,
                    "A test receipt was printed",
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
                    drawer: false,
                })
            }
            Err(failure) => {
                note(
                    log::Level::Error,
                    "A print failed",
                    &[
                        ("document", Value::String(document.into())),
                        ("printer", Value::String(printer)),
                        ("problem", Value::String(failure.problem.key().into())),
                        ("detail", Value::String(failure.detail.clone())),
                    ],
                );
                Err(PrintError::from(&failure))
            }
        }
    }

    /// Prints a saved bill's or note's receipt, or records its A4 or A5 copy
    /// as the dialog opens. The original prints once (until then, a reprint is
    /// refused); every later print is a reprint, marked with its number and
    /// time, even after "nothing came out", since a reprint is never the
    /// original (ADR 0047 §5).
    pub fn print_bill(
        &self,
        window: &dyn WindowState,
        book: &dyn BillBook,
        job: &BillJob<'_>,
    ) -> Result<Printed, PrintError> {
        let _one = self.exclusive()?;
        self.take(window, job.token, job.purpose, job.bill_id)?;

        let bill = book
            .printable(job.document, job.bill_id)?
            .ok_or(PrintError::UNKNOWN_BILL)?;
        let reprint = job.purpose == Purpose::Reprint;
        match (reprint, bill.print_count) {
            (false, count) if count > 0 => return Err(PrintError::ALREADY_PRINTED),
            (true, 0) => return Err(PrintError::NOT_PRINTED_YET),
            _ => {}
        }
        let prints = u32::try_from(bill.print_count + 1).map_err(|_| PrintError::READ_FAILED)?;
        let copy = if reprint {
            Copy::Reprint {
                printed: job.now.to_string(),
                print: prints,
            }
        } else {
            Copy::Original
        };
        let mut fields = bill_fields(&bill);
        fields.push(("print_number", Value::from(prints)));
        fields.push(("format", Value::String(job.format.name().into())));

        let (printer, drawer) = match job.format {
            Format::Receipt => {
                let (bytes, drawer, printer) = match job.document {
                    Document::Bill => {
                        let receipt = prints::receipt_of(&bill).ok_or(PrintError::NO_RECEIPT)?;
                        let (printer, paper) = self.chosen()?;
                        let drawer = !reprint && prints::took_cash(&bill.entry);
                        (
                            escpos::receipt(&receipt, paper, &copy, drawer),
                            drawer,
                            printer,
                        )
                    }
                    Document::CreditNote => {
                        let receipt =
                            prints::note_receipt_of(&bill).ok_or(PrintError::NO_RECEIPT)?;
                        let (printer, paper) = self.chosen()?;
                        let drawer = !reprint && prints::refunded_cash(&bill.entry);
                        (
                            escpos::credit_note(&receipt, paper, &copy, drawer),
                            drawer,
                            printer,
                        )
                    }
                };
                fields.push(("printer", Value::String(printer.clone())));
                fields.push(("drawer", Value::Bool(drawer)));
                if let Err(failure) = self.send(&printer, BILL_DOCUMENT, &bytes) {
                    fields.push(("problem", Value::String(failure.problem.key().into())));
                    fields.push(("detail", Value::String(failure.detail.clone())));
                    note(
                        log::Level::Error,
                        match job.document {
                            Document::Bill => "A bill's receipt didn't print",
                            Document::CreditNote => "A credit note's receipt didn't print",
                        },
                        &fields,
                    );
                    return Err(PrintError::from(&failure));
                }
                (Some(printer), drawer)
            }
            Format::A4 | Format::A5 => (None, false),
        };

        if !reprint {
            if let Some(saved) = crate::device::lease::parse_iso(&bill.issued_at) {
                fields.push(("ms_since_save", Value::from(job.now_ms - saved)));
            }
        }
        let recorded = book.record(&Print {
            document: job.document,
            id: &bill.id,
            format: job.format,
            reprint,
            print_number: i64::from(prints),
            nothing_came_out: reprint && job.nothing_came_out,
            printer: printer.as_deref(),
            membership_id: job.membership_id,
            cashier_name: job.cashier_name,
            printed_at: job.stamp,
        });
        if recorded.is_err() {
            // It printed: the screen says so. The count stays where it was.
            note(
                log::Level::Error,
                match job.document {
                    Document::Bill => "A bill printed but its print wasn't recorded",
                    Document::CreditNote => "A credit note printed but its print wasn't recorded",
                },
                &fields,
            );
        } else {
            note(
                log::Level::Info,
                match (job.document, job.format, reprint) {
                    (Document::Bill, Format::Receipt, false) => "A bill's receipt was printed",
                    (Document::Bill, Format::Receipt, true) => "A bill's receipt was reprinted",
                    (Document::Bill, _, false) => "A bill's page copy was opened to print",
                    (Document::Bill, _, true) => "A bill's page reprint was opened to print",
                    (Document::CreditNote, Format::Receipt, false) => {
                        "A credit note's receipt was printed"
                    }
                    (Document::CreditNote, Format::Receipt, true) => {
                        "A credit note's receipt was reprinted"
                    }
                    (Document::CreditNote, _, false) => {
                        "A credit note's page copy was opened to print"
                    }
                    (Document::CreditNote, _, true) => {
                        "A credit note's page reprint was opened to print"
                    }
                },
                &fields,
            );
        }
        Ok(Printed {
            prints,
            printed: job.now.to_string(),
            drawer,
        })
    }

    /// Prints an exchange's credit note and new bill in one job (A7-2b):
    /// the note, cut, then the bill, cut, and the drawer after it on the
    /// originals when cash moved either way. An A4 or A5 copy of both is
    /// recorded as its dialog opens. Both print as originals or both as
    /// reprints, each with its own print number, recorded together.
    pub fn print_exchange(
        &self,
        window: &dyn WindowState,
        book: &dyn BillBook,
        job: &ExchangeJob<'_>,
    ) -> Result<ExchangePrinted, PrintError> {
        let _one = self.exclusive()?;
        self.take(window, job.token, job.purpose, job.note_id)?;

        let credit = book
            .printable(Document::CreditNote, job.note_id)?
            .ok_or(PrintError::UNKNOWN_BILL)?;
        let partner = credit.exchange.clone().ok_or(PrintError::UNKNOWN_BILL)?;
        let bill = book
            .printable(Document::Bill, &partner.id)?
            .ok_or(PrintError::UNKNOWN_BILL)?;
        let reprint = job.purpose == Purpose::Reprint;
        if !reprint && (credit.print_count > 0 || bill.print_count > 0) {
            return Err(PrintError::ALREADY_PRINTED);
        }
        if reprint && (credit.print_count == 0 || bill.print_count == 0) {
            return Err(PrintError::NOT_PRINTED_YET);
        }
        let next = |count: i64| u32::try_from(count + 1).map_err(|_| PrintError::READ_FAILED);
        let (note_prints, bill_prints) = (next(credit.print_count)?, next(bill.print_count)?);
        let mut fields = exchange_fields(&credit, &bill);
        fields.push(("print_number", Value::from(note_prints)));
        fields.push(("bill_print_number", Value::from(bill_prints)));
        fields.push(("format", Value::String(job.format.name().into())));

        let (printer, drawer) = match job.format {
            Format::Receipt => {
                let (printer, paper) = self.chosen()?;
                let drawer = !reprint
                    && (prints::refunded_cash(&credit.entry) || prints::took_cash(&bill.entry));
                let mut bytes = receipt_bytes(
                    &credit,
                    paper,
                    &copy_of(reprint, job.now, note_prints),
                    false,
                )?;
                bytes.extend(receipt_bytes(
                    &bill,
                    paper,
                    &copy_of(reprint, job.now, bill_prints),
                    drawer,
                )?);
                fields.push(("printer", Value::String(printer.clone())));
                fields.push(("drawer", Value::Bool(drawer)));
                if let Err(failure) = self.send(&printer, BILL_DOCUMENT, &bytes) {
                    fields.push(("problem", Value::String(failure.problem.key().into())));
                    fields.push(("detail", Value::String(failure.detail.clone())));
                    note(
                        log::Level::Error,
                        "An exchange's receipts didn't print",
                        &fields,
                    );
                    return Err(PrintError::from(&failure));
                }
                (Some(printer), drawer)
            }
            Format::A4 | Format::A5 => (None, false),
        };

        if !reprint {
            if let Some(saved) = crate::device::lease::parse_iso(&credit.issued_at) {
                fields.push(("ms_since_save", Value::from(job.now_ms - saved)));
            }
        }
        let note_print = Print {
            document: Document::CreditNote,
            id: &credit.id,
            format: job.format,
            reprint,
            print_number: i64::from(note_prints),
            nothing_came_out: reprint && job.nothing_came_out,
            printer: printer.as_deref(),
            membership_id: job.membership_id,
            cashier_name: job.cashier_name,
            printed_at: job.stamp,
        };
        let bill_print = Print {
            document: Document::Bill,
            id: &bill.id,
            print_number: i64::from(bill_prints),
            ..note_print
        };
        let recorded = book.record_all(&[&note_print, &bill_print]);
        if recorded.is_err() {
            // It printed: the screen says so. The counts stay where they were.
            note(
                log::Level::Error,
                "An exchange printed but its prints weren't recorded",
                &fields,
            );
        } else {
            note(
                log::Level::Info,
                match (job.format, reprint) {
                    (Format::Receipt, false) => "An exchange's receipts were printed",
                    (Format::Receipt, true) => "An exchange's receipts were reprinted",
                    (_, false) => "An exchange's page copies were opened to print",
                    (_, true) => "An exchange's page reprints were opened to print",
                },
                &fields,
            );
        }
        let printed = |prints: u32, drawer: bool| Printed {
            prints,
            printed: job.now.to_string(),
            drawer,
        };
        Ok(ExchangePrinted {
            note: printed(note_prints, false),
            bill: printed(bill_prints, drawer),
        })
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
        Watch::STANDARD,
    )
}

/// The counter's database as the print service reads and records it.
struct LocalBook<'a>(&'a Local);

impl BillBook for LocalBook<'_> {
    fn printable(&self, document: Document, id: &str) -> Result<Option<Printable>, PrintError> {
        self.0
            .with_store(|store| prints::printable(store.connection(), document, id))
            .ok_or(PrintError::DATABASE_NOT_READY)?
            .map_err(|_| PrintError::READ_FAILED)
    }

    fn record(&self, print: &Print<'_>) -> Result<(), PrintError> {
        self.0
            .with_store(|store| prints::record(store.connection_mut(), print))
            .ok_or(PrintError::DATABASE_NOT_READY)?
            .map_err(|_| PrintError::NOT_SAVED)
    }

    fn record_all(&self, all: &[&Print<'_>]) -> Result<(), PrintError> {
        self.0
            .with_store(|store| prints::record_all(store.connection_mut(), all))
            .ok_or(PrintError::DATABASE_NOT_READY)?
            .map_err(|_| PrintError::NOT_SAVED)
    }
}

/// Runs a print off the screen's thread: a printer that is off or out of
/// paper never freezes the app.
async fn off_screen<T: Send + 'static>(
    app: AppHandle,
    work: impl FnOnce(&AppHandle) -> Result<T, PrintError> + Send + 'static,
) -> Result<T, PrintError> {
    tauri::async_runtime::spawn_blocking(move || work(&app))
        .await
        .map_err(|_| PrintError::PRINTER_FAILED)?
}

/// The cashier who may print: signed in, not made to change their PIN.
async fn printing_cashier(cashiers: &Cashiers) -> Result<(String, String), PrintError> {
    match crate::billing::billing_session(cashiers).await {
        Ok(session) => Ok((session.membership_id, session.name)),
        Err(key) => Err(PrintError {
            refused: if key == "must_change" {
                "must_change"
            } else {
                "signed_out"
            },
        }),
    }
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
pub async fn print_test(
    app: AppHandle,
    token: String,
    purpose: Purpose,
) -> Result<Printed, PrintError> {
    off_screen(app, move |app| {
        let window = main_window(app)?;
        let now = local_time();
        app.state::<PrintService>().print(
            &window,
            &token,
            purpose,
            TEST_DOCUMENT,
            &now,
            |copy, paper, printer| escpos::test_receipt(paper, printer, &now, copy),
        )
    })
    .await
}

/// A saved bill: its receipt printed, or its A4 or A5 copy recorded as the
/// page's print dialog opens.
#[tauri::command]
pub async fn bill_print(
    app: AppHandle,
    cashiers: State<'_, Arc<Cashiers>>,
    token: String,
    purpose: Purpose,
    id: String,
    format: String,
    nothing_came_out: bool,
) -> Result<Printed, PrintError> {
    print_saved(
        app,
        &cashiers,
        Document::Bill,
        token,
        purpose,
        id,
        format,
        nothing_came_out,
    )
    .await
}

/// A saved credit note (A7-1c): its receipt printed, or its A4 or A5 copy
/// recorded as the page's print dialog opens.
#[tauri::command]
pub async fn note_print(
    app: AppHandle,
    cashiers: State<'_, Arc<Cashiers>>,
    token: String,
    purpose: Purpose,
    id: String,
    format: String,
    nothing_came_out: bool,
) -> Result<Printed, PrintError> {
    print_saved(
        app,
        &cashiers,
        Document::CreditNote,
        token,
        purpose,
        id,
        format,
        nothing_came_out,
    )
    .await
}

/// An exchange's credit note and new bill (A7-2b), in one job: printed on
/// the receipt printer, or their A4 or A5 copies recorded as the page's
/// print dialog opens. `id` is the note's; its token was begun for it.
#[tauri::command]
pub async fn exchange_print(
    app: AppHandle,
    cashiers: State<'_, Arc<Cashiers>>,
    token: String,
    purpose: Purpose,
    id: String,
    format: String,
    nothing_came_out: bool,
) -> Result<ExchangePrinted, PrintError> {
    let (membership_id, cashier_name) = printing_cashier(&cashiers).await?;
    let format = Format::parse(&format).ok_or(PrintError::UNKNOWN_FORMAT)?;
    off_screen(app, move |app| {
        let window = main_window(app)?;
        let local = app.state::<Arc<Local>>();
        let now = local_time();
        let stamp = crate::store::now_stamp();
        app.state::<PrintService>().print_exchange(
            &window,
            &LocalBook(&local),
            &ExchangeJob {
                token: &token,
                purpose,
                note_id: &id,
                format,
                nothing_came_out,
                now: &now,
                stamp: &stamp,
                now_ms: crate::now_millis(),
                membership_id: &membership_id,
                cashier_name: &cashier_name,
            },
        )
    })
    .await
}

#[allow(clippy::too_many_arguments)]
async fn print_saved(
    app: AppHandle,
    cashiers: &Cashiers,
    document: Document,
    token: String,
    purpose: Purpose,
    id: String,
    format: String,
    nothing_came_out: bool,
) -> Result<Printed, PrintError> {
    let (membership_id, cashier_name) = printing_cashier(cashiers).await?;
    let format = Format::parse(&format).ok_or(PrintError::UNKNOWN_FORMAT)?;
    off_screen(app, move |app| {
        let window = main_window(app)?;
        let local = app.state::<Arc<Local>>();
        let now = local_time();
        let stamp = crate::store::now_stamp();
        app.state::<PrintService>().print_bill(
            &window,
            &LocalBook(&local),
            &BillJob {
                token: &token,
                purpose,
                document,
                bill_id: &id,
                format,
                nothing_came_out,
                now: &now,
                stamp: &stamp,
                now_ms: crate::now_millis(),
                membership_id: &membership_id,
                cashier_name: &cashier_name,
            },
        )
    })
    .await
}

/// The last bill saved on this PC, for a reprint after a restart. Older
/// bills are reprinted from the back office once they reach it (A6).
#[tauri::command]
pub async fn last_bill(
    cashiers: State<'_, Arc<Cashiers>>,
    local: State<'_, Arc<Local>>,
) -> Result<Option<LastBill>, PrintError> {
    printing_cashier(&cashiers).await?;
    local
        .with_store(|store| prints::last(store.connection()))
        .ok_or(PrintError::DATABASE_NOT_READY)?
        .map_err(|_| PrintError::READ_FAILED)
}

/// How many saved entries wait to reach the server: an update warns first.
#[tauri::command]
pub async fn bills_waiting(local: State<'_, Arc<Local>>) -> Result<i64, PrintError> {
    local
        .with_store(|store| prints::waiting(store.connection()))
        .ok_or(PrintError::DATABASE_NOT_READY)?
        .map_err(|_| PrintError::READ_FAILED)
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
            spool::tests::QUICK,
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

    // -----------------------------------------------------------------------
    // Saved bills.

    use std::cell::RefCell;

    use serde_json::json;
    use spool::tests::{reporting, waiting};
    use spool::Problem;

    const SAMPLE: &str = include_str!("../../fixtures/receipt.json");

    /// A print as recorded: format, number, reprint, nothing came out,
    /// printer.
    type Recorded = (&'static str, i64, bool, bool, Option<String>);

    /// The counter's database as far as printing goes: one bill.
    struct FakeBook {
        bill: RefCell<Option<Printable>>,
        prints: RefCell<Vec<Recorded>>,
    }

    fn book(payments: Value) -> FakeBook {
        let sample: Value = serde_json::from_str(SAMPLE).unwrap();
        FakeBook {
            bill: RefCell::new(Some(Printable {
                document: Document::Bill,
                id: "bill-1".into(),
                doc_type: "sales_invoice".into(),
                financial_year: 2026,
                running_number: 7,
                number: "P1/2627/00007".into(),
                document_date: "2026-12-29".into(),
                issued_at: "2026-12-29T04:30:00.000Z".into(),
                receipt: Some(sample["saved"].to_string()),
                entry: json!({ "payments": payments, "buyer": null, "buyer_gstin": null }),
                print_count: 0,
                exchange: None,
            })),
            prints: RefCell::new(Vec::new()),
        }
    }

    fn cash_and_upi() -> Value {
        json!([
            { "mode": "upi", "amount_paise": 50_000, "tendered_paise": null },
            { "mode": "cash", "amount_paise": 33_900, "tendered_paise": 50_000 },
        ])
    }

    impl BillBook for FakeBook {
        fn printable(&self, document: Document, id: &str) -> Result<Option<Printable>, PrintError> {
            Ok(self
                .bill
                .borrow()
                .clone()
                .filter(|bill| bill.id == id && bill.document == document))
        }

        fn record(&self, print: &Print<'_>) -> Result<(), PrintError> {
            let mut bill = self.bill.borrow_mut();
            let bill = bill.as_mut().unwrap();
            assert_eq!(bill.print_count, print.print_number - 1);
            bill.print_count = print.print_number;
            self.prints.borrow_mut().push((
                print.format.name(),
                print.print_number,
                print.reprint,
                print.nothing_came_out,
                print.printer.map(str::to_string),
            ));
            Ok(())
        }

        fn record_all(&self, all: &[&Print<'_>]) -> Result<(), PrintError> {
            all.iter().try_for_each(|print| self.record(print))
        }
    }

    fn job<'a>(token: &'a str, purpose: Purpose, format: Format) -> BillJob<'a> {
        BillJob {
            token,
            purpose,
            document: Document::Bill,
            bill_id: "bill-1",
            format,
            nothing_came_out: false,
            now: "29 Dec 2026, 10:01 am",
            stamp: "2026-12-29T04:31:00.000Z",
            now_ms: 0,
            membership_id: "0194f3a0-0000-7000-8000-000000000101",
            cashier_name: "Priya",
        }
    }

    fn ready(name: &str) -> (PrintService, FakeSpooler, Fake) {
        let windows = FakeDefault::new("Office laser");
        let dir = folder(name);
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let service = service_on(&dir, printer.clone(), windows);
        service.save("Receipt printer", "80mm").unwrap();
        (service, printer, Fake(Cell::new(FRONT)))
    }

    #[test]
    fn prints_a_bill_s_original_once_and_opens_the_drawer_for_cash() {
        let (service, printer, window) = ready("bill-original");
        let book = book(cash_and_upi());

        let issued = token(&service, &window, Purpose::Print, "bill-1");
        let printed = service
            .print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert_eq!((printed.prints, printed.drawer), (1, true));
        assert_eq!(printer.jobs(), 1);
        assert_eq!(
            *book.prints.borrow(),
            vec![("receipt", 1, false, false, Some("Receipt printer".into()))]
        );

        let again = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&again, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::ALREADY_PRINTED)
        );
        assert_eq!(printer.jobs(), 1);
    }

    #[test]
    fn the_drawer_stays_shut_without_cash() {
        let (service, _printer, window) = ready("bill-no-cash");
        let book = book(json!([
            { "mode": "upi", "amount_paise": 83_900, "tendered_paise": null },
        ]));
        let issued = token(&service, &window, Purpose::Print, "bill-1");
        let printed = service
            .print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert!(!printed.drawer);
    }

    #[test]
    fn a_reprint_is_numbered_never_opens_the_drawer_and_records_nothing_came_out() {
        let (service, _printer, window) = ready("bill-reprint");
        let book = book(cash_and_upi());

        let early = token(&service, &window, Purpose::Reprint, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&early, Purpose::Reprint, Format::Receipt)
            ),
            Err(PrintError::NOT_PRINTED_YET)
        );

        let first = token(&service, &window, Purpose::Print, "bill-1");
        service
            .print_bill(
                &window,
                &book,
                &job(&first, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        let again = token(&service, &window, Purpose::Reprint, "bill-1");
        let printed = service
            .print_bill(
                &window,
                &book,
                &BillJob {
                    nothing_came_out: true,
                    ..job(&again, Purpose::Reprint, Format::Receipt)
                },
            )
            .unwrap();
        assert_eq!(
            printed,
            Printed {
                prints: 2,
                printed: "29 Dec 2026, 10:01 am".into(),
                drawer: false,
            }
        );
        assert_eq!(
            book.prints.borrow()[1],
            ("receipt", 2, true, true, Some("Receipt printer".into()))
        );
    }

    #[test]
    fn a_failed_print_counts_nothing_and_says_why() {
        let (service, printer, window) = ready("bill-fails");
        let book = book(cash_and_upi());

        printer.reports(Some(Problem::PaperOut));
        let issued = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError {
                refused: "paper_out"
            })
        );

        printer.reports(None);
        printer.job_reports(vec![waiting()]);
        let stuck = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&stuck, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError {
                refused: "printer_stuck"
            })
        );
        printer.job_reports(vec![reporting(Problem::Offline)]);
        let offline = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&offline, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError {
                refused: "printer_offline"
            })
        );
        assert_eq!(printer.deletes(), 2);
        assert!(book.prints.borrow().is_empty());
        assert_eq!(book.bill.borrow().as_ref().unwrap().print_count, 0);

        // Once it's fixed, the original prints.
        printer.job_reports(vec![]);
        let fixed = token(&service, &window, Purpose::Print, "bill-1");
        let printed = service
            .print_bill(
                &window,
                &book,
                &job(&fixed, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert_eq!((printed.prints, printed.drawer), (1, true));
    }

    #[test]
    fn a_second_job_while_one_prints_is_busy() {
        let (service, printer, window) = ready("bill-busy");
        let book = book(cash_and_upi());
        let issued = token(&service, &window, Purpose::Print, "bill-1");

        let printing = service.one_at_a_time.lock().unwrap();
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::BUSY)
        );
        drop(printing);
        assert_eq!(printer.jobs(), 0);
        // The token wasn't taken: the same click can try again.
        service
            .print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
    }

    #[test]
    fn a_bill_saved_before_printing_came_isn_t_printed_here() {
        let (service, printer, window) = ready("bill-no-receipt");
        let book = book(cash_and_upi());
        book.bill.borrow_mut().as_mut().unwrap().receipt = None;

        let issued = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&issued, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::NO_RECEIPT)
        );
        let other = token(&service, &window, Purpose::Print, "bill-2");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &BillJob {
                    bill_id: "bill-2",
                    ..job(&other, Purpose::Print, Format::Receipt)
                }
            ),
            Err(PrintError::UNKNOWN_BILL)
        );
        assert_eq!(printer.jobs(), 0);
    }

    // -----------------------------------------------------------------------
    // Credit notes (A7-1c).

    const NOTE: &str = include_str!("../../fixtures/credit-note.json");

    /// The counter's database with one saved note, refunded as given.
    fn note_book(refunds: Value) -> FakeBook {
        let sample: Value = serde_json::from_str(NOTE).unwrap();
        FakeBook {
            bill: RefCell::new(Some(Printable {
                document: Document::CreditNote,
                id: "note-1".into(),
                doc_type: "credit_note".into(),
                financial_year: 2026,
                running_number: 15,
                number: "DEV1/R2627/0015".into(),
                document_date: "2026-12-30".into(),
                issued_at: "2026-12-30T12:30:00.000Z".into(),
                receipt: Some(sample["saved"].to_string()),
                entry: json!({ "refunds": refunds }),
                print_count: 0,
                exchange: None,
            })),
            prints: RefCell::new(Vec::new()),
        }
    }

    fn note_job<'a>(token: &'a str, purpose: Purpose) -> BillJob<'a> {
        BillJob {
            document: Document::CreditNote,
            bill_id: "note-1",
            ..job(token, purpose, Format::Receipt)
        }
    }

    #[test]
    fn prints_a_note_s_original_once_and_opens_the_drawer_for_a_cash_refund() {
        let (service, printer, window) = ready("note-original");
        let book = note_book(json!([
            { "mode": "cash", "amount_paise": 20_000 },
            { "mode": "upi", "amount_paise": 9_200 },
        ]));

        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_bill(&window, &book, &note_job(&issued, Purpose::Print))
            .unwrap();
        assert_eq!((printed.prints, printed.drawer), (1, true));
        assert_eq!(printer.jobs(), 1);
        assert_eq!(
            *book.prints.borrow(),
            vec![("receipt", 1, false, false, Some("Receipt printer".into()))]
        );

        let again = token(&service, &window, Purpose::Print, "note-1");
        assert_eq!(
            service.print_bill(&window, &book, &note_job(&again, Purpose::Print)),
            Err(PrintError::ALREADY_PRINTED)
        );

        let reprint = token(&service, &window, Purpose::Reprint, "note-1");
        let printed = service
            .print_bill(
                &window,
                &book,
                &BillJob {
                    nothing_came_out: true,
                    ..note_job(&reprint, Purpose::Reprint)
                },
            )
            .unwrap();
        assert_eq!((printed.prints, printed.drawer), (2, false));
        assert_eq!(
            book.prints.borrow()[1],
            ("receipt", 2, true, true, Some("Receipt printer".into()))
        );
        assert_eq!(printer.jobs(), 2);
    }

    #[test]
    fn a_note_refunded_without_cash_keeps_the_drawer_shut() {
        let (service, _printer, window) = ready("note-upi");
        let book = note_book(json!([{ "mode": "card", "amount_paise": 29_200 }]));
        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_bill(&window, &book, &note_job(&issued, Purpose::Print))
            .unwrap();
        assert!(!printed.drawer);
    }

    #[test]
    fn a_note_saved_before_printing_came_or_asked_for_as_a_bill_isn_t_printed() {
        let (service, printer, window) = ready("note-no-receipt");
        let book = note_book(json!([{ "mode": "cash", "amount_paise": 29_200 }]));

        // A note's ID asked for as a bill finds no bill.
        let as_bill = token(&service, &window, Purpose::Print, "note-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &BillJob {
                    document: Document::Bill,
                    ..note_job(&as_bill, Purpose::Print)
                }
            ),
            Err(PrintError::UNKNOWN_BILL)
        );

        book.bill.borrow_mut().as_mut().unwrap().receipt = None;
        let issued = token(&service, &window, Purpose::Print, "note-1");
        assert_eq!(
            service.print_bill(&window, &book, &note_job(&issued, Purpose::Print)),
            Err(PrintError::NO_RECEIPT)
        );
        assert_eq!(printer.jobs(), 0);
        assert!(book.prints.borrow().is_empty());
    }

    #[test]
    fn a_page_copy_is_recorded_as_its_dialog_opens_without_the_receipt_printer() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("bill-page");
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let service = service_on(&dir, printer.clone(), windows);
        let window = Fake(Cell::new(FRONT));
        let book = book(cash_and_upi());

        let issued = token(&service, &window, Purpose::Print, "bill-1");
        let printed = service
            .print_bill(&window, &book, &job(&issued, Purpose::Print, Format::A5))
            .unwrap();
        assert_eq!((printed.prints, printed.drawer), (1, false));
        let again = token(&service, &window, Purpose::Reprint, "bill-1");
        service
            .print_bill(&window, &book, &job(&again, Purpose::Reprint, Format::A4))
            .unwrap();
        assert_eq!(printer.jobs(), 0);
        assert_eq!(
            *book.prints.borrow(),
            vec![("A5", 1, false, false, None), ("A4", 2, true, false, None)]
        );
    }

    // -----------------------------------------------------------------------
    // Exchanges (A7-2b).

    /// The counter's database with one exchange: its note and new bill,
    /// each naming the other.
    struct ExchangeBook {
        note: RefCell<Printable>,
        bill: RefCell<Printable>,
        /// Each print: which document, its format, number and reprint.
        prints: RefCell<Vec<(Document, &'static str, i64, bool)>>,
        /// The record fails, as a full disk would.
        record_fails: bool,
    }

    fn exchange_book(refunds: Value, payments: Value) -> ExchangeBook {
        let note: Value = serde_json::from_str(NOTE).unwrap();
        let bill: Value = serde_json::from_str(SAMPLE).unwrap();
        let partner = |id: &str, number: &str| {
            Some(prints::Partner {
                id: id.into(),
                number: number.into(),
            })
        };
        ExchangeBook {
            note: RefCell::new(Printable {
                document: Document::CreditNote,
                id: "note-1".into(),
                doc_type: "credit_note".into(),
                financial_year: 2026,
                running_number: 17,
                number: "DEV1/R2627/0017".into(),
                document_date: "2026-12-30".into(),
                issued_at: "2026-12-30T12:30:00.000Z".into(),
                receipt: Some(note["saved"].to_string()),
                entry: json!({ "refunds": refunds }),
                print_count: 0,
                exchange: partner("bill-1", "DEV1/2627/00027"),
            }),
            bill: RefCell::new(Printable {
                document: Document::Bill,
                id: "bill-1".into(),
                doc_type: "sales_invoice".into(),
                financial_year: 2026,
                running_number: 27,
                number: "DEV1/2627/00027".into(),
                document_date: "2026-12-30".into(),
                issued_at: "2026-12-30T12:30:00.000Z".into(),
                receipt: Some(bill["saved"].to_string()),
                entry: json!({ "payments": payments, "buyer": null, "buyer_gstin": null }),
                print_count: 0,
                exchange: partner("note-1", "DEV1/R2627/0017"),
            }),
            prints: RefCell::new(Vec::new()),
            record_fails: false,
        }
    }

    impl BillBook for ExchangeBook {
        fn printable(&self, document: Document, id: &str) -> Result<Option<Printable>, PrintError> {
            let found = match document {
                Document::CreditNote => self.note.borrow().clone(),
                Document::Bill => self.bill.borrow().clone(),
            };
            Ok(Some(found).filter(|doc| doc.id == id))
        }

        fn record(&self, print: &Print<'_>) -> Result<(), PrintError> {
            self.record_all(&[print])
        }

        fn record_all(&self, all: &[&Print<'_>]) -> Result<(), PrintError> {
            if self.record_fails {
                return Err(PrintError::NOT_SAVED);
            }
            for print in all {
                let doc = match print.document {
                    Document::CreditNote => &self.note,
                    Document::Bill => &self.bill,
                };
                let mut doc = doc.borrow_mut();
                assert_eq!(doc.print_count, print.print_number - 1);
                doc.print_count = print.print_number;
                self.prints.borrow_mut().push((
                    print.document,
                    print.format.name(),
                    print.print_number,
                    print.reprint,
                ));
            }
            Ok(())
        }
    }

    fn exchange_job<'a>(token: &'a str, purpose: Purpose, format: Format) -> ExchangeJob<'a> {
        ExchangeJob {
            token,
            purpose,
            note_id: "note-1",
            format,
            nothing_came_out: false,
            now: "30 Dec 2026, 6:01 pm",
            stamp: "2026-12-30T12:31:00.000Z",
            now_ms: 0,
            membership_id: "0194f3a0-0000-7000-8000-000000000101",
            cashier_name: "Priya",
        }
    }

    fn even() -> (Value, Value) {
        (
            json!([{ "mode": "exchange", "amount_paise": 8_000 }]),
            json!([{ "mode": "exchange", "amount_paise": 8_000, "tendered_paise": null }]),
        )
    }

    /// Where `needle` starts in what the printer took.
    fn at(written: &[u8], needle: &[u8]) -> usize {
        written
            .windows(needle.len())
            .position(|window| window == needle)
            .unwrap_or_else(|| panic!("{:?} wasn't printed", String::from_utf8_lossy(needle)))
    }

    const CUT: [u8; 4] = [0x1D, 0x56, 0x42, 0x00];
    const KICK: [u8; 2] = [0x1B, 0x70];

    fn count(written: &[u8], needle: &[u8]) -> usize {
        written
            .windows(needle.len())
            .filter(|window| *window == needle)
            .count()
    }

    #[test]
    fn an_exchange_prints_the_note_then_the_bill_in_one_job_each_naming_the_other() {
        let (service, printer, window) = ready("exchange-original");
        let (refunds, payments) = even();
        let book = exchange_book(refunds, payments);

        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert_eq!((printed.note.prints, printed.bill.prints), (1, 1));
        // Nothing moved in cash: the drawer stays shut.
        assert!(!printed.bill.drawer);
        assert_eq!(printer.jobs(), 1);
        assert_eq!(
            *book.prints.borrow(),
            vec![
                (Document::CreditNote, "receipt", 1, false),
                (Document::Bill, "receipt", 1, false),
            ]
        );

        let written = printer.written();
        let note = at(&written, b"CREDIT NOTE");
        let set = at(&written, b"Set against bill DEV1/2627/00027");
        let cut = at(&written, &CUT);
        let paid = at(&written, b"CREDIT NOTE DEV1/R2627/0017");
        assert!(note < set && set < cut && cut < paid);
        assert_eq!(count(&written, &CUT), 2);
        assert_eq!(count(&written, &KICK), 0);

        // The originals print once: then each is a reprint.
        let again = token(&service, &window, Purpose::Print, "note-1");
        assert_eq!(
            service.print_exchange(
                &window,
                &book,
                &exchange_job(&again, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::ALREADY_PRINTED)
        );
        let bill_alone = token(&service, &window, Purpose::Print, "bill-1");
        assert_eq!(
            service.print_bill(
                &window,
                &book,
                &job(&bill_alone, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::ALREADY_PRINTED)
        );
        assert_eq!(printer.jobs(), 1);
    }

    #[test]
    fn the_drawer_opens_after_the_bill_whenever_cash_moves_either_way() {
        for (name, refunds, payments) in [
            (
                "exchange-cash-paid",
                json!([{ "mode": "exchange", "amount_paise": 8_000 }]),
                json!([
                    { "mode": "exchange", "amount_paise": 8_000, "tendered_paise": null },
                    { "mode": "cash", "amount_paise": 8_000, "tendered_paise": 10_000 },
                ]),
            ),
            (
                "exchange-cash-refund",
                json!([
                    { "mode": "exchange", "amount_paise": 8_000 },
                    { "mode": "cash", "amount_paise": 8_000 },
                ]),
                json!([{ "mode": "exchange", "amount_paise": 8_000, "tendered_paise": null }]),
            ),
        ] {
            let (service, printer, window) = ready(name);
            let book = exchange_book(refunds, payments);
            let issued = token(&service, &window, Purpose::Print, "note-1");
            let printed = service
                .print_exchange(
                    &window,
                    &book,
                    &exchange_job(&issued, Purpose::Print, Format::Receipt),
                )
                .unwrap();
            assert!(printed.bill.drawer, "{name}");
            let written = printer.written();
            assert_eq!(count(&written, &KICK), 1, "{name}");
            // After the bill's cut: the note and the bill come out first.
            let kick = at(&written, &KICK);
            let last_cut = written
                .windows(CUT.len())
                .rposition(|window| window == CUT)
                .unwrap();
            assert!(kick > last_cut, "{name}");
        }

        // A UPI refund moves no cash.
        let (service, printer, window) = ready("exchange-upi-refund");
        let book = exchange_book(
            json!([
                { "mode": "exchange", "amount_paise": 8_000 },
                { "mode": "upi", "amount_paise": 8_000 },
            ]),
            json!([{ "mode": "exchange", "amount_paise": 8_000, "tendered_paise": null }]),
        );
        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert!(!printed.bill.drawer);
        assert_eq!(count(&printer.written(), &KICK), 0);
    }

    #[test]
    fn an_exchange_reprints_both_marked_with_each_one_s_own_number_and_no_drawer() {
        let (service, printer, window) = ready("exchange-reprint");
        let book = exchange_book(
            json!([
                { "mode": "exchange", "amount_paise": 8_000 },
                { "mode": "cash", "amount_paise": 8_000 },
            ]),
            json!([{ "mode": "exchange", "amount_paise": 8_000, "tendered_paise": null }]),
        );

        // Not printed yet: no reprint.
        let early = token(&service, &window, Purpose::Reprint, "note-1");
        assert_eq!(
            service.print_exchange(
                &window,
                &book,
                &exchange_job(&early, Purpose::Reprint, Format::Receipt)
            ),
            Err(PrintError::NOT_PRINTED_YET)
        );

        let issued = token(&service, &window, Purpose::Print, "note-1");
        service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        // The bill once more on its own.
        let bill_again = token(&service, &window, Purpose::Reprint, "bill-1");
        service
            .print_bill(
                &window,
                &book,
                &job(&bill_again, Purpose::Reprint, Format::Receipt),
            )
            .unwrap();

        let reprint = token(&service, &window, Purpose::Reprint, "note-1");
        let printed = service
            .print_exchange(
                &window,
                &book,
                &ExchangeJob {
                    nothing_came_out: true,
                    ..exchange_job(&reprint, Purpose::Reprint, Format::Receipt)
                },
            )
            .unwrap();
        assert_eq!((printed.note.prints, printed.bill.prints), (2, 3));
        assert!(!printed.bill.drawer);
        let written = printer.written();
        assert_eq!(count(&written, &KICK), 1, "only the originals' job");
        assert_eq!(
            book.prints.borrow()[3..],
            [
                (Document::CreditNote, "receipt", 2, true),
                (Document::Bill, "receipt", 3, true),
            ]
        );
        assert!(at(&written, b"DUPLICATE") > 0);
    }

    #[test]
    fn an_exchange_s_page_copies_are_recorded_without_the_receipt_printer() {
        let windows = FakeDefault::new("Office laser");
        let dir = folder("exchange-page");
        let printer = FakeSpooler::new(usize::MAX, windows.clone(), "Receipt printer");
        let service = service_on(&dir, printer.clone(), windows);
        let window = Fake(Cell::new(FRONT));
        let (refunds, payments) = even();
        let book = exchange_book(refunds, payments);

        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::A5),
            )
            .unwrap();
        assert_eq!((printed.note.prints, printed.bill.prints), (1, 1));
        assert_eq!(printer.jobs(), 0);
        assert_eq!(
            *book.prints.borrow(),
            vec![
                (Document::CreditNote, "A5", 1, false),
                (Document::Bill, "A5", 1, false),
            ]
        );
    }

    #[test]
    fn a_note_outside_an_exchange_or_a_token_for_the_bill_prints_nothing() {
        let (service, printer, window) = ready("exchange-refused");
        let (refunds, payments) = even();
        let book = exchange_book(refunds, payments);

        // The token was begun for the bill, not the note.
        let for_bill = token(&service, &window, Purpose::Print, "bill-1");
        assert!(service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&for_bill, Purpose::Print, Format::Receipt)
            )
            .is_err());

        book.note.borrow_mut().exchange = None;
        let issued = token(&service, &window, Purpose::Print, "note-1");
        assert_eq!(
            service.print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::Receipt)
            ),
            Err(PrintError::UNKNOWN_BILL)
        );
        assert_eq!(printer.jobs(), 0);
        assert!(book.prints.borrow().is_empty());
    }

    #[test]
    fn an_exchange_that_printed_but_wasn_t_recorded_says_it_printed() {
        let (service, printer, window) = ready("exchange-unrecorded");
        let (refunds, payments) = even();
        let mut book = exchange_book(refunds, payments);
        book.record_fails = true;
        let issued = token(&service, &window, Purpose::Print, "note-1");
        let printed = service
            .print_exchange(
                &window,
                &book,
                &exchange_job(&issued, Purpose::Print, Format::Receipt),
            )
            .unwrap();
        assert_eq!((printed.note.prints, printed.bill.prints), (1, 1));
        assert_eq!(printer.jobs(), 1);
        assert_eq!(book.note.borrow().print_count, 0);
    }
}
