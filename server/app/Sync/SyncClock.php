<?php

declare(strict_types=1);

namespace App\Sync;

use Illuminate\Database\DatabaseManager;

/**
 * The database's view of which transactions have finished, at the start of
 * a pull: txid_current_snapshot() as text, "xmin:xmax:xip,…" (64-bit,
 * epoch-safe IDs). A row whose sync_xid isn't visible in it was written
 * by a transaction still open then, or begun since, so the next pull sends
 * it again (ADR 0038 §2).
 */
class SyncClock
{
    public function __construct(private readonly DatabaseManager $db) {}

    public function snapshot(): string
    {
        $row = (array) $this->db->connection()->selectOne('SELECT pg_catalog.txid_current_snapshot()::text AS snapshot');

        return (string) $row['snapshot'];
    }
}
