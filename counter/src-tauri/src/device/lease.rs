//! The offline lease (ADR 0022 §7, ADR 0023 §6).
//!
//! Each token, and each `GET /device`, moves `offline_until` 7 days past
//! the server's own time. Once it passes without contact the counter stops
//! starting new bills (A4) and wipes offline PIN checks (A2-2).
//!
//! The PC's clock can be moved, so the lease fails closed: the latest time
//! this device has seen (its own clock, or the server's as implied by the
//! lease) only moves forward, and a clock more than 5 minutes behind it
//! counts as expired until the server is reached again.

use serde::Serialize;

pub const LEASE_DAYS: i64 = 7;
pub const DAY_MS: i64 = 86_400_000;
/// How far behind the latest time seen the clock may be: small corrections.
pub const CLOCK_SLACK_MS: i64 = 5 * 60 * 1000;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Lease {
    /// No lease yet: the device has never had a token.
    None,
    Valid,
    Expired,
    /// The PC's clock is behind a time it has already seen.
    ClockBehind,
}

/// The lease at `now`, all in milliseconds since 1970.
pub fn state(now: i64, offline_until: Option<i64>, latest_seen: i64) -> Lease {
    let Some(until) = offline_until else {
        return Lease::None;
    };
    if now + CLOCK_SLACK_MS < latest_seen {
        return Lease::ClockBehind;
    }
    if now >= until {
        return Lease::Expired;
    }
    Lease::Valid
}

/// The latest time seen after `now` and a lease from the server: the
/// server's time then was `offline_until` less 7 days.
pub fn latest_seen(previous: i64, now: i64, offline_until: Option<i64>) -> i64 {
    let server_then = offline_until.map_or(i64::MIN, |until| until - LEASE_DAYS * DAY_MS);
    previous.max(now).max(server_then)
}

/// `2027-01-03T10:15:00+00:00`, `…Z`, with or without fractions of a
/// second, as milliseconds since 1970. `None` for anything else.
pub fn parse_iso(text: &str) -> Option<i64> {
    let b = text.as_bytes();
    if b.len() < 20
        || b[4] != b'-'
        || b[7] != b'-'
        || b[10] != b'T'
        || b[13] != b':'
        || b[16] != b':'
    {
        return None;
    }
    let num = |from: usize, to: usize| -> Option<i64> {
        let part = text.get(from..to)?;
        part.bytes()
            .all(|c| c.is_ascii_digit())
            .then(|| part.parse().ok())?
    };
    let (year, month, day) = (num(0, 4)?, num(5, 7)?, num(8, 10)?);
    let (hour, minute, second) = (num(11, 13)?, num(14, 16)?, num(17, 19)?);
    if !(1..=12).contains(&month)
        || !(1..=31).contains(&day)
        || hour > 23
        || minute > 59
        || second > 60
    {
        return None;
    }
    let mut rest = &text[19..];
    let mut millis = 0;
    if let Some(fraction) = rest.strip_prefix('.') {
        let digits = fraction.bytes().take_while(u8::is_ascii_digit).count();
        if digits == 0 {
            return None;
        }
        let padded = format!("{:0<3}", &fraction[..digits.min(3)]);
        millis = padded.parse::<i64>().ok()?;
        rest = &fraction[digits..];
    }
    let offset_minutes = match rest {
        "Z" => 0,
        _ if rest.len() == 6 && rest.as_bytes()[3] == b':' => {
            let sign = match rest.as_bytes()[0] {
                b'+' => 1,
                b'-' => -1,
                _ => return None,
            };
            let hours: i64 = rest.get(1..3)?.parse().ok()?;
            let minutes: i64 = rest.get(4..6)?.parse().ok()?;
            sign * (hours * 60 + minutes)
        }
        _ => return None,
    };
    let days = days_from_civil(year, month, day);
    Some(((days * 24 + hour) * 60 + minute - offset_minutes) * 60_000 + second * 1000 + millis)
}

/// Days since 1970-01-01 (Howard Hinnant's algorithm).
fn days_from_civil(year: i64, month: i64, day: i64) -> i64 {
    let y = if month <= 2 { year - 1 } else { year };
    let era = y.div_euclid(400);
    let yoe = y - era * 400;
    let mp = (month + 9) % 12;
    let doy = (153 * mp + 2) / 5 + day - 1;
    let doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
    era * 146_097 + doe - 719_468
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn reads_the_servers_times() {
        assert_eq!(parse_iso("1970-01-01T00:00:00Z"), Some(0));
        assert_eq!(parse_iso("1970-01-01T00:00:00+00:00"), Some(0));
        assert_eq!(parse_iso("1970-01-01T05:30:00+05:30"), Some(0));
        assert_eq!(
            parse_iso("2027-01-03T10:15:00.250Z"),
            Some(1_798_971_300_250)
        );
        assert_eq!(parse_iso("2024-02-29T00:00:00Z"), Some(1_709_164_800_000));
        for bad in [
            "",
            "2027-01-03",
            "2027-13-03T10:15:00Z",
            "2027-01-03T10:15:00",
            "2027-01-03T10:15:00+0530",
            "2027-01-03T10:15:00.Z",
        ] {
            assert_eq!(parse_iso(bad), None, "{bad}");
        }
    }

    #[test]
    fn a_lease_runs_until_offline_until() {
        let until = 10 * DAY_MS;
        assert_eq!(state(0, None, 0), Lease::None);
        assert_eq!(state(until - 1, Some(until), 0), Lease::Valid);
        assert_eq!(state(until, Some(until), 0), Lease::Expired);
    }

    #[test]
    fn a_clock_moved_back_fails_closed() {
        let until = 10 * DAY_MS;
        let seen = 5 * DAY_MS;
        assert_eq!(
            state(seen - CLOCK_SLACK_MS, Some(until), seen),
            Lease::Valid
        );
        assert_eq!(
            state(seen - CLOCK_SLACK_MS - 1, Some(until), seen),
            Lease::ClockBehind
        );
    }

    #[test]
    fn the_latest_time_seen_only_moves_forward_and_counts_the_servers_time() {
        assert_eq!(latest_seen(100, 50, None), 100);
        assert_eq!(latest_seen(100, 150, None), 150);
        // The server's time was 8 days in: a PC clock at day 1 is behind it.
        let until = 15 * DAY_MS;
        assert_eq!(latest_seen(0, DAY_MS, Some(until)), 8 * DAY_MS);
        assert_eq!(state(DAY_MS, Some(until), 8 * DAY_MS), Lease::ClockBehind);
    }
}
