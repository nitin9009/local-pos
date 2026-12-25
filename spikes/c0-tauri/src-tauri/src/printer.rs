//! Sends bytes to a Windows printer as RAW, through the spooler (C0 spike).
//!
//! OpenPrinterW → StartDocPrinterW (DOC_INFO_1, datatype "RAW") →
//! WritePrinter → EndDocPrinter. `output_file` fills DOC_INFO_1's
//! pOutputFile, so a printer on the FILE: port writes there without asking
//! for a name. Nothing here changes the default printer; `default_printer`
//! reads it so each print can report whether it moved.

use std::time::Instant;

use serde::Serialize;
use windows::core::{HSTRING, PCWSTR, PWSTR};
use windows::Win32::Graphics::Printing::{
    ClosePrinter, EndDocPrinter, EndPagePrinter, GetDefaultPrinterW, OpenPrinterW,
    StartDocPrinterW, StartPagePrinter, WritePrinter, DOC_INFO_1W, PRINTER_HANDLE,
};

#[derive(Debug, Serialize)]
pub struct Printed {
    pub printer: String,
    pub job_id: u32,
    pub bytes_sent: usize,
    pub bytes_written: u32,
    pub millis: f64,
    pub default_before: Option<String>,
    pub default_after: Option<String>,
}

fn wide(text: &str) -> Vec<u16> {
    text.encode_utf16().chain(std::iter::once(0)).collect()
}

pub fn default_printer() -> Option<String> {
    unsafe {
        let mut needed = 0u32;
        let _ = GetDefaultPrinterW(None, &mut needed);
        if needed == 0 {
            return None;
        }
        let mut buffer = vec![0u16; needed as usize];
        if GetDefaultPrinterW(Some(PWSTR(buffer.as_mut_ptr())), &mut needed).as_bool() {
            let end = buffer.iter().position(|c| *c == 0).unwrap_or(buffer.len());
            Some(String::from_utf16_lossy(&buffer[..end]))
        } else {
            None
        }
    }
}

pub fn print_raw(printer: &str, document: &str, output_file: Option<&str>, bytes: &[u8]) -> Result<Printed, String> {
    let default_before = default_printer();
    let started = Instant::now();
    let name = HSTRING::from(printer);
    let mut doc_name = wide(document);
    let mut datatype = wide("RAW");
    let mut output = output_file.map(wide);

    unsafe {
        let mut handle = PRINTER_HANDLE::default();
        OpenPrinterW(PCWSTR(name.as_ptr()), &mut handle, None)
            .map_err(|e| format!("OpenPrinterW: {e}"))?;

        let info = DOC_INFO_1W {
            pDocName: PWSTR(doc_name.as_mut_ptr()),
            pOutputFile: output.as_mut().map_or(PWSTR::null(), |o| PWSTR(o.as_mut_ptr())),
            pDatatype: PWSTR(datatype.as_mut_ptr()),
        };

        let job_id = StartDocPrinterW(handle, 1, &info);
        if job_id == 0 {
            let error = windows::core::Error::from_win32();
            let _ = ClosePrinter(handle);
            return Err(format!("StartDocPrinterW: {error}"));
        }

        let mut written = 0u32;
        let result = (|| {
            if !StartPagePrinter(handle).as_bool() {
                return Err(format!("StartPagePrinter: {}", windows::core::Error::from_win32()));
            }
            if !WritePrinter(handle, bytes.as_ptr().cast(), bytes.len() as u32, &mut written).as_bool() {
                return Err(format!("WritePrinter: {}", windows::core::Error::from_win32()));
            }
            if !EndPagePrinter(handle).as_bool() {
                return Err(format!("EndPagePrinter: {}", windows::core::Error::from_win32()));
            }
            Ok(())
        })();

        let ended = EndDocPrinter(handle).as_bool();
        let _ = ClosePrinter(handle);
        result?;
        if !ended {
            return Err("EndDocPrinter failed".into());
        }

        Ok(Printed {
            printer: printer.to_string(),
            job_id,
            bytes_sent: bytes.len(),
            bytes_written: written,
            millis: started.elapsed().as_secs_f64() * 1000.0,
            default_before,
            default_after: default_printer(),
        })
    }
}
