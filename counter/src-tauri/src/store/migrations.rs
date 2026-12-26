//! The local database's schema, written by hand (A3-1): each migration is
//! SQL run once, in order, inside its own transaction, and
//! `PRAGMA user_version` records how many have run. A migration is never
//! edited once released; a change is a new one at the end.

use rusqlite::{Connection, TransactionBehavior};

/// Migration `n` (from 1) is `MIGRATIONS[n - 1]`.
pub const MIGRATIONS: &[&str] = &[
    // 1 (A3-1): what the store keeps about itself, and the escrow blobs
    // waiting to reach the server (A2 sends them).
    "CREATE TABLE meta (
         key TEXT PRIMARY KEY NOT NULL,
         value TEXT NOT NULL
     ) WITHOUT ROWID;
     CREATE TABLE escrow_blobs (
         escrow_key_id TEXT NOT NULL,
         db_key_id TEXT NOT NULL,
         device_id TEXT NOT NULL,
         label TEXT NOT NULL,
         blob TEXT NOT NULL,
         blob_sha256 TEXT NOT NULL,
         made_at TEXT NOT NULL,
         sent_at TEXT,
         PRIMARY KEY (escrow_key_id, db_key_id, device_id)
     ) WITHOUT ROWID;",
];

#[derive(Debug, PartialEq, Eq)]
pub enum MigrationError {
    /// The file is from a newer app than this one: it is left untouched.
    Newer {
        found: u32,
        known: u32,
    },
    Failed {
        version: u32,
        detail: String,
    },
}

/// The schema version this app writes.
pub fn latest() -> u32 {
    MIGRATIONS.len() as u32
}

/// Runs whatever hasn't run. Returns the version before and after.
pub fn migrate(conn: &mut Connection) -> Result<(u32, u32), MigrationError> {
    let read = |conn: &Connection| -> Result<u32, MigrationError> {
        conn.pragma_query_value(None, "user_version", |row| row.get::<_, u32>(0))
            .map_err(|e| MigrationError::Failed {
                version: 0,
                detail: e.to_string(),
            })
    };
    let before = read(conn)?;
    if before > latest() {
        return Err(MigrationError::Newer {
            found: before,
            known: latest(),
        });
    }
    for version in before + 1..=latest() {
        let failed = |e: rusqlite::Error| MigrationError::Failed {
            version,
            detail: e.to_string(),
        };
        let tx = conn
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(failed)?;
        tx.execute_batch(MIGRATIONS[version as usize - 1])
            .map_err(failed)?;
        tx.pragma_update(None, "user_version", version)
            .map_err(failed)?;
        tx.commit().map_err(failed)?;
    }
    Ok((before, latest()))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn runs_each_migration_once_in_order() {
        let mut conn = Connection::open_in_memory().unwrap();
        assert_eq!(migrate(&mut conn), Ok((0, latest())));
        assert_eq!(migrate(&mut conn), Ok((latest(), latest())));
        let tables: Vec<String> = conn
            .prepare("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")
            .unwrap()
            .query_map([], |row| row.get(0))
            .unwrap()
            .collect::<Result<_, _>>()
            .unwrap();
        assert_eq!(tables, ["escrow_blobs", "meta"]);
    }

    #[test]
    fn leaves_a_newer_file_alone() {
        let mut conn = Connection::open_in_memory().unwrap();
        conn.pragma_update(None, "user_version", latest() + 1)
            .unwrap();
        assert_eq!(
            migrate(&mut conn),
            Err(MigrationError::Newer {
                found: latest() + 1,
                known: latest()
            })
        );
    }

    #[test]
    fn a_failed_migration_changes_nothing() {
        let mut conn = Connection::open_in_memory().unwrap();
        // A table already there makes migration 1 fail partway.
        conn.execute_batch("CREATE TABLE escrow_blobs (x)").unwrap();
        let error = migrate(&mut conn).unwrap_err();
        assert!(matches!(error, MigrationError::Failed { version: 1, .. }));
        let version: u32 = conn
            .pragma_query_value(None, "user_version", |row| row.get(0))
            .unwrap();
        assert_eq!(version, 0);
        let meta: i64 = conn
            .query_row(
                "SELECT count(*) FROM sqlite_master WHERE name = 'meta'",
                [],
                |row| row.get(0),
            )
            .unwrap();
        assert_eq!(meta, 0, "migration 1's first table was rolled back");
    }
}
