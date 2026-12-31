//! ESC/POS receipts for 58 mm and 80 mm paper (ADR 0047 §5), from C0's
//! encoder, hardened.
//!
//! Font A is 12 dots wide, so 58 mm paper (384 printable dots) takes 32
//! characters a line and 80 mm (576 dots) takes 48. Text goes out in code
//! page PC437 (ESC t 0), which every printer has. It has no rupee sign, so
//! "₹" prints as "Rs."; anything else outside ASCII becomes "?" (Devanagari
//! would need a raster image). Nothing is ever cut short: a long name wraps,
//! and an amount that doesn't fit beside its label goes on its own line.
//!
//! A reprint is never the original: it prints "COPY", then "DUPLICATE /
//! REPRINT" with the time it printed and its print number, between rules.

use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Paper {
    pub name: &'static str,
    pub columns: usize,
}

pub const MM58: Paper = Paper {
    name: "58mm",
    columns: 32,
};
pub const MM80: Paper = Paper {
    name: "80mm",
    columns: 48,
};

/// The paper a till's setting names; anything but 58 mm is 80 mm.
pub fn paper(name: &str) -> Paper {
    if name.starts_with("58") {
        MM58
    } else {
        MM80
    }
}

/// Which print of a document this is.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Copy {
    /// The first print, when the document is saved.
    Original,
    /// A later print: when it printed (local time, formatted) and which
    /// print it is (2 for the first reprint).
    Reprint { printed: String, print: u32 },
}

#[derive(Clone, Copy)]
enum Align {
    Left = 0,
    Centre = 1,
}

/// Builds the byte stream, a command at a time.
struct Escpos {
    bytes: Vec<u8>,
    columns: usize,
}

impl Escpos {
    fn new(paper: Paper) -> Self {
        let mut out = Self {
            bytes: Vec::with_capacity(4096),
            columns: paper.columns,
        };
        out.raw(&[0x1B, 0x40]); // ESC @: initialise
        out.raw(&[0x1B, 0x74, 0x00]); // ESC t 0: code page PC437
        out
    }

    fn raw(&mut self, bytes: &[u8]) -> &mut Self {
        self.bytes.extend_from_slice(bytes);
        self
    }

    fn align(&mut self, align: Align) -> &mut Self {
        self.raw(&[0x1B, 0x61, align as u8]) // ESC a n
    }

    fn bold(&mut self, on: bool) -> &mut Self {
        self.raw(&[0x1B, 0x45, u8::from(on)]) // ESC E n
    }

    /// Character size, 1 to 8 times in each direction (GS ! n).
    fn size(&mut self, width: u8, height: u8) -> &mut Self {
        let n = ((width.clamp(1, 8) - 1) << 4) | (height.clamp(1, 8) - 1);
        self.raw(&[0x1D, 0x21, n])
    }

    /// One printed line, which must already fit (callers wrap first).
    fn line(&mut self, text: &str) -> &mut Self {
        let text = printable(text);
        self.raw(text.as_bytes()).raw(b"\n")
    }

    /// Word-wrapped to the paper's width (or to `columns` at double width).
    fn wrapped_to(&mut self, text: &str, columns: usize) -> &mut Self {
        for line in wrap(&printable(text), columns) {
            self.line(&line);
        }
        self
    }

    fn wrapped(&mut self, text: &str) -> &mut Self {
        self.wrapped_to(text, self.columns)
    }

    fn rule(&mut self, mark: char) -> &mut Self {
        let rule = mark.to_string().repeat(self.columns);
        self.line(&rule)
    }

    /// Left text and right text on one line. If both don't fit, nothing is
    /// cut (an invoice number or an amount must print whole): the left
    /// wraps, and the right goes on its own line, flush right.
    fn pair(&mut self, left: &str, right: &str) -> &mut Self {
        let (left, right) = (printable(left), printable(right));
        if left.len() + 1 + right.len() <= self.columns {
            let gap = self.columns - left.len() - right.len();
            let line = format!("{left}{}{right}", " ".repeat(gap));
            return self.line(&line);
        }
        for line in wrap(&left, self.columns) {
            self.line(&line);
        }
        for line in wrap(&right, self.columns) {
            let line = format!("{line:>width$}", width = self.columns);
            self.line(&line);
        }
        self
    }

    fn feed(&mut self, lines: u8) -> &mut Self {
        self.raw(&[0x1B, 0x64, lines]) // ESC d n
    }

    /// Feed to the cutter and cut, leaving a hinge (GS V 66 0).
    fn cut(&mut self) -> &mut Self {
        self.raw(&[0x1D, 0x56, 0x42, 0x00])
    }

    /// Open the cash drawer on pin 2: 50 ms on, 500 ms off (ESC p 0 25 250).
    fn drawer(&mut self) -> &mut Self {
        self.raw(&[0x1B, 0x70, 0x00, 25, 250])
    }

    /// The marking under the document's title: Rule 48's "Original for
    /// recipient" on an original that needs it, or the reprint banner.
    fn marking(&mut self, copy: &Copy, rule_48: bool) -> &mut Self {
        match copy {
            Copy::Original => {
                if rule_48 {
                    self.line("ORIGINAL FOR RECIPIENT");
                }
            }
            Copy::Reprint { printed, print } => {
                self.line("COPY");
                self.rule('=')
                    .bold(true)
                    .line("DUPLICATE / REPRINT")
                    .bold(false)
                    .wrapped(&format!("Printed {printed}"))
                    .line(&format!("Print number {print}"))
                    .rule('=');
            }
        }
        self
    }

    fn finish(self) -> Vec<u8> {
        self.bytes
    }
}

/// PC437-safe text: "₹" as "Rs.", typographic marks as ASCII, else "?".
pub fn printable(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for c in text.chars() {
        match c {
            '₹' => out.push_str("Rs."),
            '×' => out.push('x'),
            '−' | '–' | '—' => out.push('-'),
            '‘' | '’' => out.push('\''),
            '“' | '”' => out.push('"'),
            '·' | '•' => out.push('*'),
            '\n' | '\t' => out.push(' '),
            c if c.is_ascii() && !c.is_ascii_control() => out.push(c),
            _ => out.push('?'),
        }
    }
    out
}

/// Words to lines of at most `columns`; a word longer than a line is
/// split across lines rather than cut.
pub fn wrap(text: &str, columns: usize) -> Vec<String> {
    let columns = columns.max(1);
    let mut lines = Vec::new();
    let mut line = String::new();
    for word in text.split_whitespace() {
        let mut word = word.to_string();
        while word.len() > columns {
            if !line.is_empty() {
                lines.push(std::mem::take(&mut line));
            }
            let rest = word.split_off(columns);
            lines.push(word);
            word = rest;
        }
        if line.is_empty() {
            line = word;
        } else if line.len() + 1 + word.len() <= columns {
            line.push(' ');
            line.push_str(&word);
        } else {
            lines.push(std::mem::replace(&mut line, word));
        }
    }
    if !line.is_empty() {
        lines.push(line);
    }
    lines
}

/// Paise as rupees with Indian grouping: 12345678 → "1,23,456.78".
pub fn rupees(paise: i64) -> String {
    let sign = if paise < 0 { "-" } else { "" };
    let paise = paise.unsigned_abs();
    let whole = (paise / 100).to_string();
    let fraction = paise % 100;
    let grouped = if whole.len() <= 3 {
        whole
    } else {
        let (head, last3) = whole.split_at(whole.len() - 3);
        let mut groups: Vec<String> = Vec::new();
        let mut head = head.to_string();
        while head.len() > 2 {
            let tail = head.split_off(head.len() - 2);
            groups.insert(0, tail);
        }
        if !head.is_empty() {
            groups.insert(0, head);
        }
        format!("{},{last3}", groups.join(","))
    };
    format!("{sign}{grouped}.{fraction:02}")
}

// ---------------------------------------------------------------------------
// The receipt (A5-2, ADR 0047 amendment "printing bills"): what the bill
// saved (`bills.receipt`: the bill as the screen showed it, with the
// shop's header and the counter's code), with the number, the date, the
// buyer and the payments from the bill's entry. It prints every CGST Rule
// 46 particular the web counter's receipt shows (`ReceiptPreview`), in
// English: the printer's own characters have no Hindi (#195).

/// A state by its code and name: "Madhya Pradesh (23)".
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct State {
    pub code: String,
    pub name: String,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Header {
    pub name: String,
    pub legal_name: String,
    pub gstin: Option<String>,
    pub address: String,
    pub state_code: String,
    pub state_name: String,
    pub intra_state_levy: String,
    #[serde(default)]
    pub signatory: String,
}

/// A buyer as the screen showed them (the bill's own, before the save).
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq, Default)]
pub struct BillBuyer {
    #[serde(default)]
    pub state: Option<State>,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Line {
    pub name: String,
    pub hsn: Option<String>,
    #[serde(default)]
    pub uqc: String,
    pub quantity: String,
    #[serde(default = "taxable_kind")]
    pub tax_kind: String,
    pub price_paise: i64,
    #[serde(default)]
    pub discount_paise: i64,
    #[serde(default)]
    pub taxable_paise: i64,
    pub rate: String,
    #[serde(default = "zero_rate")]
    pub cess_rate: String,
    pub total_paise: i64,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct TaxRow {
    pub rate: String,
    #[serde(default = "zero_rate")]
    pub cess_rate: String,
    #[serde(default = "taxable_kind")]
    pub tax_kind: String,
    pub taxable_paise: i64,
    pub cgst_paise: i64,
    pub sgst_paise: i64,
    pub igst_paise: i64,
    #[serde(default)]
    pub cess_paise: i64,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Totals {
    pub discount_paise: i64,
    pub taxable_paise: i64,
    #[serde(default)]
    pub exempt_paise: i64,
    #[serde(default)]
    pub nil_rated_paise: i64,
    #[serde(default)]
    pub non_gst_paise: i64,
    pub cgst_paise: i64,
    pub sgst_paise: i64,
    pub igst_paise: i64,
    #[serde(default)]
    pub cess_paise: i64,
    pub round_off_paise: i64,
    pub total_paise: i64,
}

fn taxable_kind() -> String {
    "taxable".into()
}

fn zero_rate() -> String {
    "0".into()
}

/// The bill as the screen showed it (`PreviewBill`); what else it carries
/// is left out.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Bill {
    pub document_kind: String,
    pub place_of_supply: State,
    #[serde(default)]
    pub buyer: Option<BillBuyer>,
    pub lines: Vec<Line>,
    pub tax_summary: Vec<TaxRow>,
    pub totals: Totals,
}

/// What a bill's receipt prints, saved with the bill (`bills.receipt`).
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct SavedReceipt {
    pub header: Header,
    pub counter: Option<String>,
    pub bill: Bill,
}

/// The buyer as saved in the bill's entry: their name, GSTIN and the
/// address on file or typed (Rule 46), or what was typed for Rule 46(f).
#[derive(Clone, Debug, Default, Deserialize, PartialEq, Eq)]
pub struct Buyer {
    pub name: Option<String>,
    pub gstin: Option<String>,
    pub address: Option<String>,
    pub delivery_address: Option<String>,
    pub state: Option<State>,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq)]
pub struct Payment {
    pub mode: String,
    pub amount_paise: i64,
    pub tendered_paise: Option<i64>,
}

/// One receipt to print.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq)]
pub struct Receipt {
    pub saved: SavedReceipt,
    pub number: String,
    /// "29 Dec 2026"
    pub date: String,
    #[serde(default)]
    pub buyer: Option<Buyer>,
    pub payments: Vec<Payment>,
    /// The credit note an exchange's bill was paid by (A7-2b).
    #[serde(default)]
    pub exchange_note: Option<String>,
}

pub const DOCUMENT_KINDS: [&str; 3] = [
    "tax_invoice",
    "bill_of_supply",
    "invoice_cum_bill_of_supply",
];

fn kind_title(kind: &str) -> &'static str {
    match kind {
        "bill_of_supply" => "BILL OF SUPPLY",
        "invoice_cum_bill_of_supply" => "INVOICE-CUM-BILL OF SUPPLY",
        _ => "TAX INVOICE",
    }
}

/// Rule 48(1) marks an original tax invoice for goods; a bill of supply
/// carries no such marking (ADR 0043, `originalFor` in packages/ui).
pub fn needs_rule_48(kind: &str) -> bool {
    kind != "bill_of_supply"
}

fn trim_rate(rate: &str) -> String {
    if rate.contains('.') {
        rate.trim_end_matches('0').trim_end_matches('.').to_string()
    } else {
        rate.to_string()
    }
}

/// A line's tax as printed: "@18%", "@18% + cess 12%", or its kind.
fn line_tax(line: &Line) -> String {
    match line.tax_kind.as_str() {
        "exempt" => "Exempt".into(),
        "nil_rated" => "Nil-rated".into(),
        "non_gst" => "Non-GST".into(),
        _ => {
            let cess = trim_rate(&line.cess_rate);
            if cess == "0" {
                format!("@{}%", trim_rate(&line.rate))
            } else {
                format!("@{}% + cess {cess}%", trim_rate(&line.rate))
            }
        }
    }
}

/// "2026-12-29" → "29 Dec 2026"; anything else as it is.
pub fn shown_date(day: &str) -> String {
    const MONTHS: [&str; 12] = [
        "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec",
    ];
    let parts: Vec<&str> = day.split('-').collect();
    match parts.as_slice() {
        [year, month, date] => {
            let month: usize = month.parse().unwrap_or(0);
            let date: u32 = date.parse().unwrap_or(0);
            match MONTHS.get(month.wrapping_sub(1)) {
                Some(name) if date > 0 => format!("{date} {name} {year}"),
                _ => day.to_string(),
            }
        }
        _ => day.to_string(),
    }
}

/// A payment as a bill prints it: its mode, credit as "pay later" (A8-2),
/// or for an exchange (A7-2b) the credit note it was set against.
fn payment_label(mode: &str, note: Option<&str>) -> String {
    match (mode, note) {
        ("exchange", Some(number)) => format!("CREDIT NOTE {number}"),
        ("exchange", None) => "CREDIT NOTE".into(),
        ("credit", _) => "CREDIT (PAY LATER)".into(),
        _ => mode.to_uppercase(),
    }
}

/// A bill's receipt for the paper, marked as `copy`. `drawer` adds the
/// drawer kick (never on a reprint: the caller decides).
pub fn receipt(receipt: &Receipt, paper: Paper, copy: &Copy, drawer: bool) -> Vec<u8> {
    let mut p = Escpos::new(paper);
    let saved = &receipt.saved;
    let h = &saved.header;
    let bill = &saved.bill;
    let wide = paper.columns >= 48;
    let taxed = bill.document_kind != "bill_of_supply";

    // The shop (Rule 46(a)).
    p.align(Align::Centre)
        .bold(true)
        .size(2, 2)
        .wrapped_to(&h.name, paper.columns / 2)
        .size(1, 1)
        .bold(false);
    if h.legal_name != h.name {
        p.wrapped(&h.legal_name);
    }
    p.wrapped(&h.address);
    if let Some(gstin) = &h.gstin {
        p.line(&format!("GSTIN {gstin}"));
    }
    p.wrapped(&format!("State {} ({})", h.state_name, h.state_code));
    p.feed(1)
        .bold(true)
        .line(kind_title(&bill.document_kind))
        .bold(false);
    p.marking(copy, needs_rule_48(&bill.document_kind));
    p.align(Align::Left).rule('-');

    // The number and date (Rule 46(b), (c)), the counter, and for a taxed
    // document the place of supply and reverse charge (Rule 46(n), (p)).
    let label = if taxed { "Invoice no." } else { "Bill no." };
    p.pair(&format!("{label} {}", receipt.number), &receipt.date);
    if let Some(counter) = saved.counter.as_deref().filter(|c| !c.is_empty()) {
        p.wrapped(&format!("Counter {counter}"));
    }
    if taxed {
        p.wrapped(&format!(
            "Place of supply {} ({})",
            bill.place_of_supply.name, bill.place_of_supply.code
        ));
        p.line("Reverse charge No");
    }

    // The buyer (Rule 46(d), (e), (f)): name, GSTIN, the address on file
    // or the one typed, the delivery address and the state.
    if let Some(buyer) = &receipt.buyer {
        p.rule('-');
        p.wrapped(&format!(
            "Buyer: {}",
            buyer
                .name
                .as_deref()
                .filter(|n| !n.is_empty())
                .unwrap_or("-")
        ));
        if let Some(gstin) = &buyer.gstin {
            p.line(&format!("GSTIN {gstin}"));
        }
        if let Some(address) = buyer.address.as_deref().filter(|a| !a.is_empty()) {
            p.wrapped(&format!("Address: {address}"));
        }
        if let Some(delivery) = buyer.delivery_address.as_deref().filter(|a| !a.is_empty()) {
            p.wrapped(&format!("Delivery address: {delivery}"));
        }
        if let Some(state) = &buyer.state {
            p.wrapped(&format!("State {} ({})", state.name, state.code));
        }
    }
    p.rule('-');

    // Each line (Rule 46(g) to (l)): HSN, quantity with its unit, price,
    // tax, and the discount and taxable value where discounted.
    for line in &bill.lines {
        p.wrapped(&line.name);
        let hsn = line.hsn.as_deref().filter(|h| !h.is_empty());
        let quantity = if line.uqc.is_empty() {
            line.quantity.clone()
        } else {
            format!("{} {}", line.quantity, line.uqc)
        };
        let terms = format!(
            "{quantity} x {} {}",
            rupees(line.price_paise),
            line_tax(line)
        );
        match (hsn, wide) {
            (Some(hsn), true) => {
                p.pair(&format!("  HSN {hsn}  {terms}"), &rupees(line.total_paise));
            }
            (Some(hsn), false) => {
                p.line(&format!("  HSN {hsn}"));
                p.pair(&format!("  {terms}"), &rupees(line.total_paise));
            }
            (None, _) => {
                p.pair(&format!("  {terms}"), &rupees(line.total_paise));
            }
        }
        if line.discount_paise != 0 {
            p.pair("  Discount", &rupees(-line.discount_paise));
            let value = if line.tax_kind == "taxable" {
                "  Taxable value"
            } else {
                "  Value"
            };
            p.pair(value, &rupees(line.taxable_paise));
        }
    }
    p.rule('-');

    let t = &bill.totals;
    if t.discount_paise != 0 {
        p.pair("Discount", &rupees(-t.discount_paise));
    }
    if t.taxable_paise != 0 || taxed {
        p.pair("Taxable value", &rupees(t.taxable_paise));
    }
    for (label, value) in [
        ("Exempt", t.exempt_paise),
        ("Nil-rated", t.nil_rated_paise),
        ("Non-GST", t.non_gst_paise),
    ] {
        if value != 0 {
            p.pair(label, &rupees(value));
        }
    }
    if taxed {
        if t.igst_paise != 0 {
            p.pair("IGST", &rupees(t.igst_paise));
        } else {
            p.pair("CGST", &rupees(t.cgst_paise));
            p.pair(&h.intra_state_levy, &rupees(t.sgst_paise));
        }
    }
    if t.cess_paise != 0 {
        p.pair("Cess", &rupees(t.cess_paise));
    }
    if t.round_off_paise != 0 {
        p.pair("Round off", &rupees(t.round_off_paise));
    }
    p.bold(true)
        .size(1, 2)
        .pair("TOTAL", &format!("Rs. {}", rupees(t.total_paise)))
        .size(1, 1)
        .bold(false);
    p.rule('-');

    // Tax by rate, as Rule 46 asks for each rate.
    let rows: Vec<&TaxRow> = bill
        .tax_summary
        .iter()
        .filter(|row| row.tax_kind == "taxable")
        .collect();
    if !rows.is_empty() {
        tax_table(&mut p, &rows, &h.intra_state_levy, paper);
    }

    for pay in &receipt.payments {
        p.pair(
            &payment_label(&pay.mode, receipt.exchange_note.as_deref()),
            &rupees(pay.amount_paise),
        );
        if let Some(tendered) = pay.tendered_paise {
            p.pair("  Tendered", &rupees(tendered));
            p.pair("  Change", &rupees(tendered - pay.amount_paise));
        }
    }

    // The signature (Rule 46(q)).
    p.feed(1).wrapped(&format!("For {}", h.legal_name));
    if !h.signatory.trim().is_empty() {
        p.wrapped(&h.signatory);
    }
    p.line("Authorised signatory");

    p.align(Align::Centre)
        .feed(1)
        .line("Thank you. Visit again.");
    p.feed(3).cut();
    if drawer {
        p.drawer();
    }
    p.finish()
}

/// Tax by rate, as Rule 46 (a bill) and Rule 53 (a note) ask for each
/// rate: the taxable rows only, ending with a rule.
fn tax_table(p: &mut Escpos, rows: &[&TaxRow], levy: &str, paper: Paper) {
    let wide = paper.columns >= 48;
    let row = |rate: &str, taxable: &str, c: &str, s: &str| {
        if wide {
            format!("{rate:<6}{taxable:>14}{c:>14}{s:>14}")
        } else {
            format!("{rate:<5}{taxable:>11}{c:>8}{s:>8}")
        }
    };
    let inter = rows.iter().any(|tax| tax.igst_paise != 0);
    let levy: String = levy.chars().take(if wide { 14 } else { 8 }).collect();
    if inter {
        p.line(&row("Rate", "Taxable", "IGST", ""));
    } else {
        p.line(&row("Rate", "Taxable", "CGST", &levy));
    }
    for tax in rows {
        let rate = format!("{}%", trim_rate(&tax.rate));
        let line = if inter {
            row(
                &rate,
                &rupees(tax.taxable_paise),
                &rupees(tax.igst_paise),
                "",
            )
        } else {
            row(
                &rate,
                &rupees(tax.taxable_paise),
                &rupees(tax.cgst_paise),
                &rupees(tax.sgst_paise),
            )
        };
        // A figure too long for its column still prints whole, wrapped.
        if line.trim_end().len() <= paper.columns {
            p.line(line.trim_end());
        } else {
            p.wrapped(&line);
        }
        if tax.cess_paise != 0 {
            p.pair(
                &format!("  Cess {}%", trim_rate(&tax.cess_rate)),
                &rupees(tax.cess_paise),
            );
        }
    }
    p.rule('-');
}

// ---------------------------------------------------------------------------
// The credit note (A7-1c, ADR 0047 §18): what the note saved
// (`credit_notes.receipt`: the note as the return screen showed it, as
// packages/ui's `CreditNoteReceipt` prints it, with the shop's details
// written in from the store), with the number, the date and the refunds
// from the note's entry. Every CGST Rule 53(1A) particular, in English;
// what the screen wrote in the reader's language (the notes on GST, the
// refund lines) is printed here from the note's own flags and modes.

/// The supplier as a note prints them: the shop, as saved.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Supplier {
    pub name: String,
    pub legal_name: String,
    pub address: String,
    pub gstin: Option<String>,
    pub state: State,
}

/// The recipient (Rule 53(1A)(d)): the GSTIN, address and state only for a
/// registered buyer.
#[derive(Clone, Debug, Default, Deserialize, Serialize, PartialEq, Eq)]
pub struct Recipient {
    pub name: Option<String>,
    pub address: Option<String>,
    pub gstin: Option<String>,
    pub state: Option<State>,
}

/// The bill the note is against.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Original {
    pub number: String,
    pub date: String,
    pub bill_of_supply: bool,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct NoteLine {
    pub name: String,
    pub hsn: Option<String>,
    pub quantity: String,
    #[serde(default)]
    pub uqc: String,
    pub price_paise: i64,
    #[serde(default)]
    pub discount_paise: i64,
    #[serde(default = "taxable_kind")]
    pub tax_kind: String,
    pub rate: String,
    pub taxable_paise: i64,
    #[serde(default)]
    pub tax_paise: i64,
    pub total_paise: i64,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct NoteTotals {
    pub taxable_paise: i64,
    #[serde(default)]
    pub exempt_paise: i64,
    #[serde(default)]
    pub nil_rated_paise: i64,
    #[serde(default)]
    pub non_gst_paise: i64,
    pub cgst_paise: i64,
    pub sgst_paise: i64,
    pub igst_paise: i64,
    #[serde(default)]
    pub cess_paise: i64,
    pub round_off_paise: i64,
    pub total_paise: i64,
}

/// The note as the screen showed it (`CreditNote`); what else it carries
/// is left out.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct NoteDocument {
    pub supplier: Supplier,
    #[serde(default)]
    pub recipient: Option<Recipient>,
    pub original: Original,
    pub place_of_supply: State,
    pub inter_state: bool,
    pub gst_reduced: bool,
    pub lines: Vec<NoteLine>,
    pub tax_summary: Vec<TaxRow>,
    pub totals: NoteTotals,
    #[serde(default)]
    pub signatory: String,
}

/// What a note's receipt prints, saved with the note
/// (`credit_notes.receipt`).
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct SavedNoteReceipt {
    pub note: NoteDocument,
    /// SGST, or UTGST in a union territory.
    pub levy: String,
    pub counter: Option<String>,
}

#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
pub struct Refund {
    pub mode: String,
    pub amount_paise: i64,
}

/// One credit note to print.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq)]
pub struct NoteReceipt {
    pub saved: SavedNoteReceipt,
    pub number: String,
    /// "30 Dec 2026"
    pub date: String,
    pub refunds: Vec<Refund>,
    /// The new bill an exchange's note was set against (A7-2b).
    #[serde(default)]
    pub exchange_bill: Option<String>,
}

/// A refund as a note prints it, in English.
fn refund_line(mode: &str, bill: Option<&str>) -> String {
    match (mode, bill) {
        ("exchange", Some(number)) => format!("Set against bill {number}"),
        ("exchange", None) => "Set against the new bill".into(),
        ("cash", _) => "Refunded by Cash".into(),
        ("upi", _) => "Refunded by UPI".into(),
        ("card", _) => "Refunded by Card".into(),
        ("credit", _) => "Credited to the customer's account".into(),
        (other, _) => format!("Refunded by {other}"),
    }
}

/// A note's line tax as printed: "@5%", or its kind.
fn note_line_tax(line: &NoteLine) -> String {
    match line.tax_kind.as_str() {
        "exempt" => "Exempt".into(),
        "nil_rated" => "Nil-rated".into(),
        "non_gst" => "Non-GST".into(),
        _ => format!("@{}%", trim_rate(&line.rate)),
    }
}

/// A credit note for the paper, marked as `copy` (a note carries no Rule 48
/// marking). `drawer` adds the drawer kick (the caller decides: only on
/// the original of a note that refunded cash).
pub fn credit_note(receipt: &NoteReceipt, paper: Paper, copy: &Copy, drawer: bool) -> Vec<u8> {
    let mut p = Escpos::new(paper);
    let saved = &receipt.saved;
    let note = &saved.note;
    let s = &note.supplier;
    let wide = paper.columns >= 48;
    let taxed = note.gst_reduced;

    // The supplier (Rule 53(1A)(a)).
    p.align(Align::Centre)
        .bold(true)
        .size(2, 2)
        .wrapped_to(&s.name, paper.columns / 2)
        .size(1, 1)
        .bold(false);
    if s.legal_name != s.name {
        p.wrapped(&s.legal_name);
    }
    if !s.address.trim().is_empty() {
        p.wrapped(&s.address);
    }
    if let Some(gstin) = &s.gstin {
        p.line(&format!("GSTIN {gstin}"));
    }
    p.wrapped(&format!("State {} ({})", s.state.name, s.state.code));
    p.feed(1).bold(true).line("CREDIT NOTE").bold(false);
    p.marking(copy, false);
    p.align(Align::Left).rule('-');

    // Its number and date (Rule 53(1A)(b), (c)), the counter, the bill it
    // is against (Rule 53(1A)(f)) and, where it reduces GST, the place of
    // supply.
    p.pair(
        &format!("Credit note no. {}", receipt.number),
        &receipt.date,
    );
    if let Some(counter) = saved.counter.as_deref().filter(|c| !c.is_empty()) {
        p.wrapped(&format!("Counter {counter}"));
    }
    let against = if note.original.bill_of_supply {
        "Against bill of supply"
    } else {
        "Against invoice"
    };
    p.wrapped(&format!("{against} {}", note.original.number));
    p.wrapped(&format!("Bill date {}", shown_date(&note.original.date)));
    if taxed {
        p.wrapped(&format!(
            "Place of supply {} ({})",
            note.place_of_supply.name, note.place_of_supply.code
        ));
    }

    // The recipient (Rule 53(1A)(d)).
    p.rule('-');
    let recipient = note.recipient.clone().unwrap_or_default();
    p.wrapped(&format!(
        "Recipient: {}",
        recipient
            .name
            .as_deref()
            .filter(|n| !n.trim().is_empty())
            .unwrap_or("Walk-in customer")
    ));
    if let Some(gstin) = &recipient.gstin {
        p.line(&format!("GSTIN {gstin}"));
    }
    if let Some(address) = recipient.address.as_deref().filter(|a| !a.is_empty()) {
        p.wrapped(address);
    }
    if let Some(state) = &recipient.state {
        p.wrapped(&format!("State {} ({})", state.name, state.code));
    }

    // Why it reduces no GST, as CreditNoteDocument says.
    if !taxed {
        p.rule('-').bold(true);
        if note.original.bill_of_supply {
            p.wrapped(&format!(
                "No GST: against bill of supply {}.",
                note.original.number
            ));
        } else {
            p.wrapped(
                "GST can't be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.",
            );
        }
        p.bold(false);
    }
    p.rule('-');

    // Each line: HSN, quantity with its unit, price, its share of the
    // discounts, its value and its tax.
    for line in &note.lines {
        p.wrapped(&line.name);
        let quantity = if line.uqc.is_empty() {
            line.quantity.clone()
        } else {
            format!("{} {}", line.quantity, line.uqc)
        };
        let hsn = line.hsn.as_deref().filter(|h| !h.is_empty()).unwrap_or("-");
        let terms = format!("{quantity} x {}", rupees(line.price_paise));
        if wide {
            p.wrapped(&format!("  HSN {hsn}  {terms}"));
        } else {
            p.line(&format!("  HSN {hsn}"));
            p.wrapped(&format!("  {terms}"));
        }
        if line.discount_paise > 0 {
            p.pair("  Discount", &rupees(-line.discount_paise));
        }
        let value = if line.tax_kind == "taxable" && taxed {
            format!("  Taxable value, {}", note_line_tax(line))
        } else if taxed {
            format!("  Value, {}", note_line_tax(line))
        } else {
            "  Value, no GST".to_string()
        };
        p.pair(&value, &rupees(line.taxable_paise));
        if line.tax_paise > 0 {
            p.pair("  GST", &rupees(line.tax_paise));
        }
    }
    p.rule('-');

    // The totals: the values by how they are taxed, the tax, round-off and
    // the refund.
    let t = &note.totals;
    let untaxed: Vec<(&str, i64)> = [
        ("Exempt", t.exempt_paise),
        ("Nil-rated", t.nil_rated_paise),
        ("Non-GST", t.non_gst_paise),
    ]
    .into_iter()
    .filter(|(_, paise)| *paise > 0)
    .collect();
    if t.taxable_paise > 0 || untaxed.is_empty() {
        p.pair(
            if taxed { "Taxable value" } else { "Value" },
            &rupees(t.taxable_paise),
        );
    }
    for (label, paise) in untaxed {
        p.pair(label, &rupees(paise));
    }
    if taxed && t.taxable_paise > 0 {
        if note.inter_state {
            p.pair("IGST", &rupees(t.igst_paise));
        } else {
            p.pair("CGST", &rupees(t.cgst_paise));
            p.pair(&saved.levy, &rupees(t.sgst_paise));
        }
    }
    if t.cess_paise > 0 {
        p.pair("Cess", &rupees(t.cess_paise));
    }
    if t.round_off_paise != 0 {
        p.pair("Round off", &rupees(t.round_off_paise));
    }
    p.bold(true)
        .size(1, 2)
        .pair("REFUND", &format!("Rs. {}", rupees(t.total_paise)))
        .size(1, 1)
        .bold(false);
    p.rule('-');

    // Tax by rate.
    if taxed && t.taxable_paise > 0 {
        let rows: Vec<&TaxRow> = note
            .tax_summary
            .iter()
            .filter(|row| row.tax_kind == "taxable")
            .collect();
        if !rows.is_empty() {
            tax_table(&mut p, &rows, &saved.levy, paper);
        }
    }

    for refund in &receipt.refunds {
        p.pair(
            &refund_line(&refund.mode, receipt.exchange_bill.as_deref()),
            &rupees(refund.amount_paise),
        );
    }

    // The signature (Rule 53(1A)(h)).
    p.feed(1).wrapped(&format!("For {}", s.legal_name));
    if !note.signatory.trim().is_empty() {
        p.wrapped(&note.signatory);
    }
    p.line("Authorised signatory");
    p.feed(3).cut();
    if drawer {
        p.drawer();
    }
    p.finish()
}

/// The printer settings' test receipt: the printer's name, a ruler for the
/// paper's width, the rupee sign as it prints, and the time.
pub fn test_receipt(paper: Paper, printer: &str, printed: &str, copy: &Copy) -> Vec<u8> {
    let mut p = Escpos::new(paper);
    p.align(Align::Centre)
        .bold(true)
        .line("Local POS Counter")
        .bold(false)
        .line("TEST RECEIPT");
    p.marking(copy, false);
    p.align(Align::Left).rule('-');
    p.wrapped(&format!("Printer: {printer}"));
    p.pair("Paper", paper.name);
    p.wrapped(&format!("Printed {printed}"));
    p.rule('-');
    let ruler: String = (1..=paper.columns)
        .map(|n| char::from(b'0' + (n % 10) as u8))
        .collect();
    p.line(&ruler);
    p.pair("Sample amount", "₹1,23,456.78");
    p.wrapped("A long item name wraps onto the next line instead of being cut short.");
    p.rule('-');
    p.align(Align::Centre)
        .wrapped("Every character above should show.");
    p.feed(3).cut();
    p.finish()
}

#[cfg(test)]
mod tests {
    use super::*;

    const SAMPLE: &str = include_str!("../../fixtures/receipt.json");

    /// Drops the commands this encoder emits, leaving the printed text.
    pub(crate) fn text_of(bytes: &[u8]) -> String {
        let mut out = Vec::new();
        let mut i = 0;
        while i < bytes.len() {
            match bytes[i] {
                0x1B => {
                    i += match bytes.get(i + 1) {
                        Some(0x40) => 2,
                        Some(0x70) => 5,
                        _ => 3,
                    }
                }
                0x1D => match bytes.get(i + 1) {
                    Some(0x56) => i += 4,
                    _ => i += 3,
                },
                b => {
                    out.push(b);
                    i += 1;
                }
            }
        }
        String::from_utf8(out).expect("PC437-safe text is ASCII")
    }

    fn sample() -> Receipt {
        serde_json::from_str(SAMPLE).expect("the sample receipt parses")
    }

    #[test]
    fn groups_rupees_the_indian_way() {
        assert_eq!(rupees(0), "0.00");
        assert_eq!(rupees(86_500), "865.00");
        assert_eq!(rupees(12_345_678), "1,23,456.78");
        assert_eq!(rupees(1_234_567_890), "1,23,45,678.90");
        assert_eq!(rupees(-13_500), "-135.00");
    }

    #[test]
    fn prints_the_rupee_sign_as_rs_and_never_utf8() {
        assert_eq!(printable("₹1,000 × 2 − ok"), "Rs.1,000 x 2 - ok");
        assert_eq!(printable("चावल"), "????");
        let bytes = receipt(&sample(), MM80, &Copy::Original, false);
        assert!(bytes.iter().all(|b| *b < 0x80), "only PC437-safe ASCII");
        assert!(text_of(&bytes).contains("TOTAL"));
        assert!(text_of(&bytes).contains("Rs. "));
    }

    #[test]
    fn fits_every_line_and_cuts_nothing() {
        let mut long = sample();
        long.saved.bill.lines[0].name = "Extra-long product name ".repeat(6);
        long.number = "WEB2/2627/000000042-LONG".into();
        for paper in [MM58, MM80] {
            let text = text_of(&receipt(&long, paper, &Copy::Original, false));
            for line in text.lines() {
                // The shop's name is at double width: half the columns.
                assert!(line.len() <= paper.columns, "{}: {line:?}", paper.name);
            }
            let joined = text.split_whitespace().collect::<Vec<_>>().join(" ");
            assert!(
                joined.contains("WEB2/2627/000000042-LONG"),
                "{}: the number prints whole",
                paper.name
            );
            assert!(
                joined.contains(&"Extra-long product name ".repeat(6).trim().to_string()),
                "{}: the long name wraps, whole",
                paper.name
            );
        }
    }

    #[test]
    fn marks_an_original_by_rule_48_and_a_reprint_as_a_duplicate() {
        let original = text_of(&receipt(&sample(), MM80, &Copy::Original, true));
        assert!(original.contains("ORIGINAL FOR RECIPIENT"));
        assert!(!original.contains("DUPLICATE"));

        let mut supply = sample();
        supply.saved.bill.document_kind = "bill_of_supply".into();
        let supply = text_of(&receipt(&supply, MM80, &Copy::Original, false));
        assert!(supply.contains("BILL OF SUPPLY"));
        assert!(!supply.contains("ORIGINAL FOR RECIPIENT"));

        let copy = Copy::Reprint {
            printed: "25 Dec 2026, 8:25 pm".into(),
            print: 2,
        };
        for paper in [MM58, MM80] {
            let reprint = text_of(&receipt(&sample(), paper, &copy, false));
            assert!(reprint.contains("COPY"));
            assert!(reprint.contains("DUPLICATE / REPRINT"));
            assert!(reprint.contains("Printed 25 Dec 2026, 8:25 pm"));
            assert!(reprint.contains("Print number 2"));
            assert!(!reprint.contains("ORIGINAL FOR RECIPIENT"));
        }
    }

    /// Every Rule 46 particular the web receipt shows, for a registered
    /// buyer with an address, on both papers.
    #[test]
    fn prints_every_rule_46_particular_for_a_registered_buyer() {
        for paper in [MM58, MM80] {
            let text = text_of(&receipt(&sample(), paper, &Copy::Original, false));
            let joined = text.split_whitespace().collect::<Vec<_>>().join(" ");
            for expected in [
                "Asha Stores Private Limited",
                "12 MG Road, Pune 411001",
                "GSTIN 27AAACA1234A1Z5",
                "State Maharashtra (27)",
                "TAX INVOICE",
                "ORIGINAL FOR RECIPIENT",
                "Invoice no. W1/2627/00042",
                "25 Dec 2026",
                "Counter W1",
                "Place of supply Maharashtra (27)",
                "Reverse charge No",
                "Buyer: Patel Traders",
                "GSTIN 27AAPFP1234A1Z5",
                "Address: Shop 4, Laxmi Road, Pune 411030",
                "HSN 33051090",
                "2 PCS x 100.00 @18%",
                "1 BAG x 545.00 @5%",
                "Discount -26.00",
                "Taxable value 494.29",
                "3 KGS x 40.00 Nil-rated",
                "Nil-rated 120.00",
                "CGST 27.61",
                "SGST 27.60",
                "TOTAL Rs. 839.00",
                "Tendered 1,000.00",
                "Change 161.00",
                "For Asha Stores Private Limited",
                "Asha Kulkarni",
                "Authorised signatory",
            ] {
                assert!(
                    joined.contains(expected),
                    "{}: {expected:?} in {joined}",
                    paper.name
                );
            }
            for line in text.lines() {
                assert!(line.len() <= paper.columns, "{}: {line:?}", paper.name);
            }
        }
    }

    #[test]
    fn prints_a_typed_address_and_delivery_address_and_an_inter_state_bill_s_igst() {
        let mut bill = sample();
        bill.buyer = Some(Buyer {
            name: Some("QA No Address Customer".into()),
            gstin: Some("23ZZZQA0001Z1Z4".into()),
            address: Some("Typed at the counter, Gwalior".into()),
            delivery_address: Some("Godown 2, Morar".into()),
            state: Some(State {
                code: "23".into(),
                name: "Madhya Pradesh".into(),
            }),
        });
        bill.saved.bill.place_of_supply = State {
            code: "23".into(),
            name: "Madhya Pradesh".into(),
        };
        for row in &mut bill.saved.bill.tax_summary {
            row.igst_paise = row.cgst_paise + row.sgst_paise;
            row.cgst_paise = 0;
            row.sgst_paise = 0;
        }
        bill.saved.bill.totals.igst_paise = 5521;
        bill.saved.bill.totals.cgst_paise = 0;
        bill.saved.bill.totals.sgst_paise = 0;
        let text = text_of(&receipt(&bill, MM80, &Copy::Original, false));
        let joined = text.split_whitespace().collect::<Vec<_>>().join(" ");
        for expected in [
            "Buyer: QA No Address Customer",
            "GSTIN 23ZZZQA0001Z1Z4",
            "Address: Typed at the counter, Gwalior",
            "Delivery address: Godown 2, Morar",
            "State Madhya Pradesh (23)",
            "Place of supply Madhya Pradesh (23)",
            "IGST 55.21",
        ] {
            assert!(joined.contains(expected), "{expected:?} in {joined}");
        }
        assert!(!joined.contains("CGST 0.00"));
    }

    #[test]
    fn a_bill_of_supply_prints_no_tax_place_of_supply_or_reverse_charge() {
        let mut supply = sample();
        supply.buyer = None;
        supply.saved.bill.document_kind = "bill_of_supply".into();
        supply.saved.bill.lines.clear();
        supply.saved.bill.lines.push(Line {
            name: "QA Loose Rice".into(),
            hsn: None,
            uqc: "KGS".into(),
            quantity: "1".into(),
            tax_kind: "exempt".into(),
            price_paise: 5200,
            discount_paise: 0,
            taxable_paise: 5200,
            rate: "0".into(),
            cess_rate: "0".into(),
            total_paise: 5200,
        });
        supply.saved.bill.tax_summary.clear();
        supply.saved.bill.totals = Totals {
            discount_paise: 0,
            taxable_paise: 0,
            exempt_paise: 5200,
            nil_rated_paise: 0,
            non_gst_paise: 0,
            cgst_paise: 0,
            sgst_paise: 0,
            igst_paise: 0,
            cess_paise: 0,
            round_off_paise: 0,
            total_paise: 5200,
        };
        let text = text_of(&receipt(&supply, MM58, &Copy::Original, false));
        let joined = text.split_whitespace().collect::<Vec<_>>().join(" ");
        assert!(joined.contains("BILL OF SUPPLY"));
        assert!(joined.contains("Bill no. W1/2627/00042"));
        assert!(joined.contains("1 KGS x 52.00 Exempt"));
        assert!(joined.contains("Exempt 52.00"));
        for absent in [
            "ORIGINAL FOR RECIPIENT",
            "Place of supply",
            "Reverse charge",
            "CGST",
            "Taxable value",
            "Buyer:",
        ] {
            assert!(!joined.contains(absent), "{absent:?} in {joined}");
        }
    }

    #[test]
    fn prints_cess_by_line_by_rate_and_in_the_totals() {
        let mut bill = sample();
        bill.saved.bill.lines[0].cess_rate = "12.000".into();
        bill.saved.bill.tax_summary[1].cess_rate = "12.000".into();
        bill.saved.bill.tax_summary[1].cess_paise = 2034;
        bill.saved.bill.totals.cess_paise = 2034;
        let joined = text_of(&receipt(&bill, MM80, &Copy::Original, false))
            .split_whitespace()
            .collect::<Vec<_>>()
            .join(" ");
        assert!(joined.contains("@18% + cess 12%"));
        assert!(joined.contains("Cess 12% 20.34"));
        assert!(joined.contains("Cess 20.34"));
    }

    #[test]
    fn shows_dates_as_the_screens_do() {
        assert_eq!(shown_date("2026-12-29"), "29 Dec 2026");
        assert_eq!(shown_date("2027-04-01"), "1 Apr 2027");
        assert_eq!(shown_date("someday"), "someday");
    }

    #[test]
    fn kicks_the_drawer_only_when_asked() {
        let kick = [0x1B, 0x70, 0x00, 25, 250];
        let with = receipt(&sample(), MM80, &Copy::Original, true);
        let without = receipt(&sample(), MM80, &Copy::Original, false);
        assert!(with.windows(kick.len()).any(|w| w == kick));
        assert!(!without.windows(kick.len()).any(|w| w == kick));
    }

    // -----------------------------------------------------------------------
    // Credit notes (A7-1c).

    const NOTE: &str = include_str!("../../fixtures/credit-note.json");

    fn note() -> NoteReceipt {
        serde_json::from_str(NOTE).expect("the sample note parses")
    }

    fn joined(text: &str) -> String {
        text.split_whitespace().collect::<Vec<_>>().join(" ")
    }

    /// Every Rule 53(1A) particular `CreditNoteReceipt` shows, on both
    /// papers, every line within the paper.
    #[test]
    fn a_credit_note_prints_every_rule_53_particular_and_fits_the_paper() {
        for paper in [MM58, MM80] {
            let text = text_of(&credit_note(&note(), paper, &Copy::Original, false));
            for line in text.lines() {
                assert!(line.len() <= paper.columns, "{}: {line:?}", paper.name);
            }
            let all = joined(&text);
            for expected in [
                "Gwalior POS",
                "Gwalior POS Private Limited",
                "QA test address, Gwalior, Madhya Pradesh 474001",
                "GSTIN 23ZZZCQ9999Z1Z0",
                "State Madhya Pradesh (23)",
                "CREDIT NOTE",
                "Credit note no. DEV1/R2627/0015",
                "30 Dec 2026",
                "Counter DEV1",
                "Against invoice DEV1/2627/00023",
                "Bill date 29 Dec 2026",
                "Place of supply Madhya Pradesh (23)",
                "Recipient: Asha Stores Private Limited",
                "GSTIN 23AAACA1234A1Z5",
                "12 MG Road, Gwalior 474001",
                "QA NRV Shampoo",
                "HSN 3305",
                "1 PCS x 80.00",
                "Taxable value, @5%",
                "76.20",
                "2 PCS x 118.00",
                "Discount -23.60",
                "Taxable value, @18%",
                "GST 32.40",
                "Taxable value 256.20",
                "CGST 18.10",
                "SGST 18.10",
                "Round off -0.40",
                "REFUND Rs. 292.00",
                "Refunded by Cash 200.00",
                "Refunded by UPI 92.00",
                "For Gwalior POS Private Limited",
                "QA Test Signatory",
                "Authorised signatory",
            ] {
                assert!(
                    all.contains(expected),
                    "{}: {expected:?} in {all}",
                    paper.name
                );
            }
            // The tax by rate, both rates.
            assert!(text
                .lines()
                .any(|l| l.starts_with("5%") && l.contains("76.20")));
            assert!(text
                .lines()
                .any(|l| l.starts_with("18%") && l.contains("180.00")));
            // A note carries no Rule 48 marking, and no bill's words.
            assert!(!all.contains("ORIGINAL FOR RECIPIENT"));
            assert!(!all.contains("TAX INVOICE"));
            assert!(!all.contains("Thank you"));
        }
    }

    #[test]
    fn a_walk_in_note_names_the_recipient_as_a_walk_in_customer() {
        let mut walk_in = note();
        walk_in.saved.note.recipient = None;
        let all = joined(&text_of(&credit_note(
            &walk_in,
            MM80,
            &Copy::Original,
            false,
        )));
        assert!(all.contains("Recipient: Walk-in customer"));
        assert!(!all.contains("23AAACA1234A1Z5"));
    }

    #[test]
    fn an_inter_state_note_prints_igst() {
        let mut igst = note();
        igst.saved.note.inter_state = true;
        igst.saved.note.totals.igst_paise = 3620;
        igst.saved.note.totals.cgst_paise = 0;
        igst.saved.note.totals.sgst_paise = 0;
        for row in &mut igst.saved.note.tax_summary {
            row.igst_paise = row.cgst_paise * 2;
            row.cgst_paise = 0;
            row.sgst_paise = 0;
        }
        let text = text_of(&credit_note(&igst, MM80, &Copy::Original, false));
        let all = joined(&text);
        assert!(all.contains("IGST 36.20"));
        assert!(!all.contains("CGST"));
        assert!(text
            .lines()
            .any(|l| l.starts_with("Rate") && l.contains("IGST")));
    }

    #[test]
    fn a_note_that_reduces_no_gst_says_why_and_prints_no_tax() {
        let mut late = note();
        late.saved.note.gst_reduced = false;
        let all = joined(&text_of(&credit_note(&late, MM80, &Copy::Original, false)));
        assert!(all.contains(
            "GST can't be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act."
        ));
        assert!(all.contains("Value, no GST"));
        assert!(all.contains("Value 256.20"));
        assert!(!all.contains("CGST 18.10"));
        assert!(!all.contains("Place of supply"));

        let mut supply = note();
        supply.saved.note.gst_reduced = false;
        supply.saved.note.original.bill_of_supply = true;
        let all = joined(&text_of(&credit_note(
            &supply,
            MM58,
            &Copy::Original,
            false,
        )));
        assert!(all.contains("Against bill of supply DEV1/2627/00023"));
        assert!(all.contains("No GST: against bill of supply DEV1/2627/00023."));
        assert!(!all.contains("section 34(2)"));
    }

    #[test]
    fn a_reprinted_note_is_marked_a_duplicate_and_the_drawer_only_when_asked() {
        let copy = Copy::Reprint {
            printed: "30 Dec 2026, 6:05 pm".into(),
            print: 2,
        };
        for paper in [MM58, MM80] {
            let all = joined(&text_of(&credit_note(&note(), paper, &copy, false)));
            assert!(all.contains("COPY"));
            assert!(all.contains("DUPLICATE / REPRINT"));
            assert!(all.contains("Printed 30 Dec 2026, 6:05 pm"));
            assert!(all.contains("Print number 2"));
        }
        let kick = [0x1B, 0x70, 0x00, 25, 250];
        let with = credit_note(&note(), MM80, &Copy::Original, true);
        let without = credit_note(&note(), MM80, &Copy::Original, false);
        assert!(with.windows(kick.len()).any(|w| w == kick));
        assert!(!without.windows(kick.len()).any(|w| w == kick));
    }

    #[test]
    fn prints_a_test_receipt_that_fits_the_paper() {
        for paper in [MM58, MM80] {
            let text = text_of(&test_receipt(
                paper,
                "EPSON TM-T82 Receipt",
                "25 Dec 2026, 8:25 pm",
                &Copy::Original,
            ));
            assert!(text.contains("TEST RECEIPT"));
            assert!(text.contains("Rs.1,23,456.78"));
            for line in text.lines() {
                assert!(line.len() <= paper.columns, "{}: {line:?}", paper.name);
            }
        }
    }
}
