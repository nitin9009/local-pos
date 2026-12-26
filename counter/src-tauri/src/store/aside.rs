//! Moving the database aside when its key can't be unwrapped (A3-1).
//!
//! Nothing is ever deleted or overwritten. `counter.db`, its `-wal` and
//! `-shm` files and `db-key.json` are renamed together, with the same
//! suffix (`.unopened-20261226-101500`, in UTC), so they stay a matching
//! set for A9's recovery and can be put back by renaming if the cause was
//! passing. A suffix already taken gets `-2`, `-3`, … for every file alike.

use std::fs;
use std::path::Path;

/// The files that belong together, in the order they are moved.
pub const SET: [&str; 4] = [
    "counter.db",
    "counter.db-wal",
    "counter.db-shm",
    "db-key.json",
];

/// What was moved, and the suffix they now share.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct MovedAside {
    pub suffix: String,
    pub files: Vec<String>,
}

/// `2026-12-26T10:15:00.123Z` → `unopened-20261226-101500`.
pub fn suffix_for(stamp: &str) -> String {
    let digits: String = stamp
        .chars()
        .filter(char::is_ascii_digit)
        .take(14)
        .collect();
    let (date, time) = digits.split_at(digits.len().min(8));
    format!("unopened-{date}-{time}")
}

/// Renames every file of the set that exists in `dir`. A rename that fails
/// stops there and is reported, with what was already moved: whatever is
/// left stays where it was.
pub fn move_aside(dir: &Path, stamp: &str) -> Result<MovedAside, (String, MovedAside)> {
    let present: Vec<&str> = SET
        .iter()
        .copied()
        .filter(|name| dir.join(name).exists())
        .collect();
    let base = suffix_for(stamp);
    let mut suffix = base.clone();
    let mut attempt = 1;
    while present
        .iter()
        .any(|name| dir.join(format!("{name}.{suffix}")).exists())
    {
        attempt += 1;
        suffix = format!("{base}-{attempt}");
    }

    let mut moved = MovedAside {
        suffix: suffix.clone(),
        files: Vec::new(),
    };
    for name in present {
        let target = format!("{name}.{suffix}");
        if let Err(error) = fs::rename(dir.join(name), dir.join(&target)) {
            return Err((format!("{name}: {error}"), moved));
        }
        moved.files.push(target);
    }
    Ok(moved)
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    fn scratch(name: &str) -> PathBuf {
        let dir = std::env::temp_dir().join(format!("aside-{name}-{}", std::process::id()));
        let _ = fs::remove_dir_all(&dir);
        fs::create_dir_all(&dir).unwrap();
        dir
    }

    #[test]
    fn suffixes_are_utc_digits() {
        assert_eq!(
            suffix_for("2026-12-26T10:15:00.123Z"),
            "unopened-20261226-101500"
        );
    }

    #[test]
    fn moves_the_whole_set_together_and_deletes_nothing() {
        let dir = scratch("set");
        for name in SET {
            fs::write(dir.join(name), name).unwrap();
        }
        fs::write(dir.join("logs.txt"), "unrelated").unwrap();

        let moved = move_aside(&dir, "2026-12-26T10:15:00.000Z").unwrap();
        assert_eq!(moved.suffix, "unopened-20261226-101500");
        assert_eq!(moved.files.len(), 4);
        for name in SET {
            assert!(!dir.join(name).exists());
            let kept = dir.join(format!("{name}.unopened-20261226-101500"));
            assert_eq!(fs::read_to_string(kept).unwrap(), name, "contents kept");
        }
        assert!(dir.join("logs.txt").exists());
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn never_overwrites_an_earlier_set() {
        let dir = scratch("twice");
        fs::write(dir.join("counter.db"), "first").unwrap();
        fs::write(dir.join("db-key.json"), "first key").unwrap();
        move_aside(&dir, "2026-12-26T10:15:00.000Z").unwrap();

        fs::write(dir.join("counter.db"), "second").unwrap();
        let moved = move_aside(&dir, "2026-12-26T10:15:00.900Z").unwrap();
        assert_eq!(moved.suffix, "unopened-20261226-101500-2");
        assert_eq!(moved.files, vec!["counter.db.unopened-20261226-101500-2"]);
        assert_eq!(
            fs::read_to_string(dir.join("counter.db.unopened-20261226-101500")).unwrap(),
            "first"
        );
        assert_eq!(
            fs::read_to_string(dir.join("db-key.json.unopened-20261226-101500")).unwrap(),
            "first key"
        );
        fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn a_suffix_taken_by_any_file_moves_them_all_on() {
        let dir = scratch("taken");
        fs::write(dir.join("counter.db"), "db").unwrap();
        fs::write(dir.join("counter.db-wal"), "wal").unwrap();
        fs::write(
            dir.join("counter.db-wal.unopened-20261226-101500"),
            "old wal",
        )
        .unwrap();
        let moved = move_aside(&dir, "2026-12-26T10:15:00.000Z").unwrap();
        assert_eq!(moved.suffix, "unopened-20261226-101500-2");
        assert!(dir.join("counter.db.unopened-20261226-101500-2").exists());
        assert!(dir
            .join("counter.db-wal.unopened-20261226-101500-2")
            .exists());
        assert_eq!(
            fs::read_to_string(dir.join("counter.db-wal.unopened-20261226-101500")).unwrap(),
            "old wal"
        );
        fs::remove_dir_all(&dir).unwrap();
    }
}
