//! ESC/POS receipt encoder for 58 mm and 80 mm paper (C0 spike).
//!
//! Font A is 12 dots wide, so 58 mm paper (384 printable dots) takes 32
//! characters a line and 80 mm (576 dots) takes 48. Text is sent in code
//! page PC437 (ESC t 0): every printer has it. It has no rupee sign, so "₹"
//! goes out as "Rs"; anything else outside ASCII becomes "?". Devanagari
//! would need a raster image, which this spike does not try.

use serde::Deserialize;

#[derive(Clone, Copy, Debug)]
pub struct Paper {
    pub name: &'static str,
    pub columns: usize,
    pub dots: u16,
}

pub const MM58: Paper = Paper { name: "58mm", columns: 32, dots: 384 };
pub const MM80: Paper = Paper { name: "80mm", columns: 48, dots: 576 };

pub fn paper(name: &str) -> Paper {
    if name.starts_with("58") {
        MM58
    } else {
        MM80
    }
}

#[derive(Clone, Copy)]
pub enum Align {
    Left = 0,
    Centre = 1,
    Right = 2,
}

/// Builds the byte stream, a command at a time.
pub struct Escpos {
    bytes: Vec<u8>,
    columns: usize,
}

impl Escpos {
    pub fn new(paper: Paper) -> Self {
        let mut out = Self { bytes: Vec::with_capacity(4096), columns: paper.columns };
        out.raw(&[0x1B, 0x40]); // ESC @: initialise
        out.raw(&[0x1B, 0x74, 0x00]); // ESC t 0: code page PC437
        out
    }

    pub fn raw(&mut self, bytes: &[u8]) -> &mut Self {
        self.bytes.extend_from_slice(bytes);
        self
    }

    pub fn align(&mut self, align: Align) -> &mut Self {
        self.raw(&[0x1B, 0x61, align as u8]) // ESC a n
    }

    pub fn bold(&mut self, on: bool) -> &mut Self {
        self.raw(&[0x1B, 0x45, u8::from(on)]) // ESC E n
    }

    /// Character size, 1 to 8 times in each direction (GS ! n).
    pub fn size(&mut self, width: u8, height: u8) -> &mut Self {
        let n = ((width.clamp(1, 8) - 1) << 4) | (height.clamp(1, 8) - 1);
        self.raw(&[0x1D, 0x21, n])
    }

    pub fn text(&mut self, text: &str) -> &mut Self {
        let printable = printable(text);
        self.raw(printable.as_bytes())
    }

    pub fn line(&mut self, text: &str) -> &mut Self {
        self.text(text).raw(b"\n")
    }

    /// Word-wrapped to the paper's width.
    pub fn wrapped(&mut self, text: &str) -> &mut Self {
        for line in wrap(&printable(text), self.columns) {
            self.line(&line);
        }
        self
    }

    pub fn rule(&mut self) -> &mut Self {
        let rule = "-".repeat(self.columns);
        self.line(&rule)
    }

    /// Left text and right text on one line. If both don't fit, nothing is
    /// cut (an invoice number must print whole): the left wraps, and the
    /// right goes on its own line, flush right.
    pub fn pair(&mut self, left: &str, right: &str) -> &mut Self {
        let (left, right) = (printable(left), printable(right));
        if left.len() + 1 + right.len() <= self.columns {
            let line = pair(&left, &right, self.columns);
            return self.line(&line);
        }
        for line in wrap(&left, self.columns) {
            self.line(&line);
        }
        let line = format!("{right:>width$}", width = self.columns);
        self.line(&line)
    }

    /// A QR code, model 2, error correction M (GS ( k).
    pub fn qr(&mut self, data: &str, module: u8) -> &mut Self {
        let data = data.as_bytes();
        let len = data.len() + 3;
        let (pl, ph) = ((len & 0xFF) as u8, (len >> 8) as u8);
        self.raw(&[0x1D, 0x28, 0x6B, 4, 0, 0x31, 0x41, 0x32, 0x00]) // model 2
            .raw(&[0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x43, module.clamp(1, 16)]) // module size
            .raw(&[0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x45, 0x31]) // ECC M
            .raw(&[0x1D, 0x28, 0x6B, pl, ph, 0x31, 0x50, 0x30]) // store
            .raw(data)
            .raw(&[0x1D, 0x28, 0x6B, 3, 0, 0x31, 0x51, 0x30]) // print
    }

    pub fn feed(&mut self, lines: u8) -> &mut Self {
        self.raw(&[0x1B, 0x64, lines]) // ESC d n
    }

    /// Feed to the cutter and cut, leaving a hinge (GS V 66 0).
    pub fn cut(&mut self) -> &mut Self {
        self.raw(&[0x1D, 0x56, 0x42, 0x00])
    }

    /// Open the cash drawer on pin 2: 50 ms on, 500 ms off (ESC p 0 25 250).
    pub fn drawer(&mut self) -> &mut Self {
        self.raw(&[0x1B, 0x70, 0x00, 25, 250])
    }

    pub fn finish(self) -> Vec<u8> {
        self.bytes
    }
}

/// PC437-safe text: "₹" as "Rs", typographic marks as ASCII, else "?".
pub fn printable(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for c in text.chars() {
        match c {
            '₹' => out.push_str("Rs"),
            '×' => out.push('x'),
            '−' | '–' | '—' => out.push('-'),
            '‘' | '’' => out.push('\''),
            '“' | '”' => out.push('"'),
            '·' | '•' => out.push('*'),
            '\n' => out.push(' '),
            c if c.is_ascii() && !c.is_ascii_control() => out.push(c),
            _ => out.push('?'),
        }
    }
    out
}

pub fn wrap(text: &str, columns: usize) -> Vec<String> {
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

pub fn pair(left: &str, right: &str, columns: usize) -> String {
    let room = columns.saturating_sub(right.len() + 1);
    let left: String = left.chars().take(room).collect();
    let gap = columns.saturating_sub(left.len() + right.len());
    format!("{left}{}{right}", " ".repeat(gap))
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
// The receipt: a subset of the billing screen's SavedInvoice and the till's
// ReceiptHeader (packages/ui/src/counter/types.ts), so the app can print the
// bill it just saved and the probe can print a fixed sample.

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
    #[serde(default)]
    pub upi_uri: Option<String>,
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
    pub per_unit: String,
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

fn trim_rate(rate: &str) -> String {
    if rate.contains('.') {
        rate.trim_end_matches('0').trim_end_matches('.').to_string()
    } else {
        rate.to_string()
    }
}

/// The receipt's bytes for the paper. `drawer` adds the drawer kick.
pub fn receipt(receipt: &Receipt, paper: Paper, drawer: bool) -> Vec<u8> {
    let mut p = Escpos::new(paper);
    let h = &receipt.header;

    p.align(Align::Centre).bold(true).size(2, 2).wrapped(&h.name).size(1, 1).bold(false);
    if h.legal_name != h.name {
        p.wrapped(&h.legal_name);
    }
    p.wrapped(&h.address);
    if let Some(gstin) = &h.gstin {
        p.line(&format!("GSTIN {gstin}"));
    }
    p.line(&format!("State {} ({})", h.state_name, h.state_code));
    p.feed(1).bold(true).line(kind_title(&receipt.document_kind)).bold(false);
    p.line("Original for recipient");
    p.align(Align::Left).rule();
    p.pair(&format!("No. {}", receipt.number), &receipt.date);
    if let Some(gstin) = &receipt.buyer_gstin {
        p.line(&format!("Buyer GSTIN {gstin}"));
    }
    p.rule();

    for line in &receipt.lines {
        p.wrapped(&line.name);
        // HSN fits on 80 mm only; 58 mm keeps quantity, rate and tax rate.
        let hsn = match (&line.hsn, paper.columns >= 48) {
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
    p.rule();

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
    p.bold(true).size(1, 2).pair("TOTAL Rs", &rupees(t.total_paise)).size(1, 1).bold(false);
    p.rule();

    // Tax summary by rate, as Rule 46 asks for each rate.
    if paper.columns >= 48 {
        p.line(&format!("{:<6}{:>14}{:>14}{:>14}", "Rate", "Taxable", "CGST", h.intra_state_levy));
    } else {
        p.line(&format!("{:<5}{:>11}{:>8}{:>8}", "Rate", "Taxable", "CGST", h.intra_state_levy));
    }
    for row in &receipt.tax_summary {
        let rate = format!("{}%", trim_rate(&row.rate));
        let (c, s) = if row.igst_paise != 0 { (row.igst_paise, 0) } else { (row.cgst_paise, row.sgst_paise) };
        if paper.columns >= 48 {
            p.line(&format!(
                "{:<6}{:>14}{:>14}{:>14}",
                rate,
                rupees(row.taxable_paise),
                rupees(c),
                rupees(s)
            ));
        } else {
            p.line(&format!("{:<5}{:>11}{:>8}{:>8}", rate, rupees(row.taxable_paise), rupees(c), rupees(s)));
        }
    }
    p.rule();

    for pay in &receipt.payments {
        p.pair(&pay.mode.to_uppercase(), &rupees(pay.amount_paise));
        if let Some(tendered) = pay.tendered_paise {
            p.pair("  Tendered", &rupees(tendered));
            p.pair("  Change", &rupees(tendered - pay.amount_paise));
        }
    }

    if let Some(uri) = &receipt.upi_uri {
        p.feed(1).align(Align::Centre).line("Scan to pay by UPI").qr(uri, if paper.columns >= 48 { 6 } else { 4 });
    }

    p.align(Align::Centre).feed(1).line("Thank you. Visit again.");
    p.feed(3).cut();
    if drawer {
        p.drawer();
    }
    p.finish()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn groups_rupees_the_indian_way() {
        assert_eq!(rupees(0), "0.00");
        assert_eq!(rupees(86_500), "865.00");
        assert_eq!(rupees(12_345_678), "1,23,456.78");
        assert_eq!(rupees(1_234_567_890), "1,23,45,678.90");
        assert_eq!(rupees(-13_500), "-135.00");
    }

    #[test]
    fn fits_every_line_to_the_paper() {
        let receipt: Receipt = serde_json::from_str(SAMPLE).unwrap();
        for paper in [MM58, MM80] {
            let bytes = super::receipt(&receipt, paper, false);
            // Text lines between LFs never exceed the columns (commands aside).
            let text: Vec<u8> = strip_commands(&bytes);
            for line in text.split(|b| *b == b'\n') {
                assert!(line.len() <= paper.columns, "{}: {:?}", paper.name, String::from_utf8_lossy(line));
            }
            assert!(bytes.iter().all(|b| *b != 0xE2), "no UTF-8 rupee sign leaks");
            let shown = String::from_utf8_lossy(&text);
            assert!(shown.contains("W1/26-27/00042"), "{}: the invoice number prints whole", paper.name);
        }
    }

    #[test]
    fn swaps_the_rupee_sign() {
        assert_eq!(printable("₹1,000 × 2 − ok"), "Rs1,000 x 2 - ok");
        assert_eq!(printable("चावल"), "????");
    }

    /// Drops the commands this encoder emits, leaving the printed text.
    fn strip_commands(bytes: &[u8]) -> Vec<u8> {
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
                    Some(0x28) => {
                        let len = bytes[i + 3] as usize | (bytes[i + 4] as usize) << 8;
                        i += 5 + len;
                    }
                    Some(0x56) => i += 4,
                    _ => i += 3,
                },
                b => {
                    out.push(b);
                    i += 1;
                }
            }
        }
        out
    }

    pub const SAMPLE: &str = include_str!("../../fixtures/receipt.json");
}
