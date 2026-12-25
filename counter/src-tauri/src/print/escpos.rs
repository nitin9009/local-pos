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

use serde::Deserialize;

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
// The receipt: a subset of the billing screen's saved invoice and the till's
// receipt header (packages/ui/src/counter/types.ts). A5 fills it from the
// bill the app saved; until then the printer settings print a test receipt.

#[derive(Debug, Deserialize)]
pub struct Receipt {
    pub header: Header,
    pub number: String,
    pub date: String,
    pub document_kind: String,
    #[serde(default)]
    pub buyer_gstin: Option<String>,
    pub lines: Vec<Line>,
    pub tax_summary: Vec<TaxRow>,
    pub totals: Totals,
    pub payments: Vec<Payment>,
}

#[derive(Debug, Deserialize)]
pub struct Header {
    pub name: String,
    pub legal_name: String,
    pub gstin: Option<String>,
    pub address: String,
    pub state_code: String,
    pub state_name: String,
    pub intra_state_levy: String,
}

#[derive(Debug, Deserialize)]
pub struct Line {
    pub name: String,
    pub hsn: Option<String>,
    pub quantity: String,
    pub price_paise: i64,
    pub total_paise: i64,
    pub rate: String,
}

#[derive(Debug, Deserialize)]
pub struct TaxRow {
    pub rate: String,
    pub taxable_paise: i64,
    pub cgst_paise: i64,
    pub sgst_paise: i64,
    pub igst_paise: i64,
}

#[derive(Debug, Deserialize)]
pub struct Totals {
    pub discount_paise: i64,
    pub taxable_paise: i64,
    pub cgst_paise: i64,
    pub sgst_paise: i64,
    pub igst_paise: i64,
    pub round_off_paise: i64,
    pub total_paise: i64,
}

#[derive(Debug, Deserialize)]
pub struct Payment {
    pub mode: String,
    pub amount_paise: i64,
    pub tendered_paise: Option<i64>,
}

fn kind_title(kind: &str) -> &'static str {
    match kind {
        "bill_of_supply" => "BILL OF SUPPLY",
        "invoice_cum_bill_of_supply" => "INVOICE-CUM-BILL OF SUPPLY",
        _ => "TAX INVOICE",
    }
}

/// Rule 48(1) marks an original tax invoice for goods; a bill of supply
/// carries no such marking (ADR 0043, `originalFor` in packages/ui).
fn needs_rule_48(kind: &str) -> bool {
    kind != "bill_of_supply"
}

fn trim_rate(rate: &str) -> String {
    if rate.contains('.') {
        rate.trim_end_matches('0').trim_end_matches('.').to_string()
    } else {
        rate.to_string()
    }
}

/// A bill's receipt for the paper, marked as `copy`. `drawer` adds the
/// drawer kick (never on a reprint: the caller decides).
pub fn receipt(receipt: &Receipt, paper: Paper, copy: &Copy, drawer: bool) -> Vec<u8> {
    let mut p = Escpos::new(paper);
    let h = &receipt.header;
    let wide = paper.columns >= 48;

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
        .line(kind_title(&receipt.document_kind))
        .bold(false);
    p.marking(copy, needs_rule_48(&receipt.document_kind));
    p.align(Align::Left).rule('-');
    p.pair(&format!("No. {}", receipt.number), &receipt.date);
    if let Some(gstin) = &receipt.buyer_gstin {
        p.line(&format!("Buyer GSTIN {gstin}"));
    }
    p.rule('-');

    for line in &receipt.lines {
        p.wrapped(&line.name);
        // HSN fits on 80 mm only; 58 mm keeps quantity, price and tax rate.
        let hsn = match (&line.hsn, wide) {
            (Some(h), true) => format!("HSN {h}  "),
            _ => String::new(),
        };
        p.pair(
            &format!(
                "  {hsn}{} x {} @{}%",
                line.quantity,
                rupees(line.price_paise),
                trim_rate(&line.rate)
            ),
            &rupees(line.total_paise),
        );
    }
    p.rule('-');

    let t = &receipt.totals;
    if t.discount_paise != 0 {
        p.pair("Discount", &rupees(-t.discount_paise));
    }
    p.pair("Taxable value", &rupees(t.taxable_paise));
    if t.igst_paise != 0 {
        p.pair("IGST", &rupees(t.igst_paise));
    } else {
        p.pair("CGST", &rupees(t.cgst_paise));
        p.pair(&h.intra_state_levy, &rupees(t.sgst_paise));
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
    let row = |rate: &str, taxable: &str, c: &str, s: &str| {
        if wide {
            format!("{rate:<6}{taxable:>14}{c:>14}{s:>14}")
        } else {
            format!("{rate:<5}{taxable:>11}{c:>8}{s:>8}")
        }
    };
    let levy: String = h
        .intra_state_levy
        .chars()
        .take(if wide { 14 } else { 8 })
        .collect();
    p.line(&row("Rate", "Taxable", "CGST", &levy));
    for tax in &receipt.tax_summary {
        let rate = format!("{}%", trim_rate(&tax.rate));
        let (c, s) = if tax.igst_paise != 0 {
            (tax.igst_paise, 0)
        } else {
            (tax.cgst_paise, tax.sgst_paise)
        };
        let line = row(&rate, &rupees(tax.taxable_paise), &rupees(c), &rupees(s));
        // A figure too long for its column still prints whole, wrapped.
        if line.len() <= paper.columns {
            p.line(&line);
        } else {
            p.wrapped(&line);
        }
    }
    p.rule('-');

    for pay in &receipt.payments {
        p.pair(&pay.mode.to_uppercase(), &rupees(pay.amount_paise));
        if let Some(tendered) = pay.tendered_paise {
            p.pair("  Tendered", &rupees(tendered));
            p.pair("  Change", &rupees(tendered - pay.amount_paise));
        }
    }

    p.align(Align::Centre)
        .feed(1)
        .line("Thank you. Visit again.");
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
        long.lines[0].name = "Extra-long product name ".repeat(6);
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
        supply.document_kind = "bill_of_supply".into();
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

    #[test]
    fn kicks_the_drawer_only_when_asked() {
        let kick = [0x1B, 0x70, 0x00, 25, 250];
        let with = receipt(&sample(), MM80, &Copy::Original, true);
        let without = receipt(&sample(), MM80, &Copy::Original, false);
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
