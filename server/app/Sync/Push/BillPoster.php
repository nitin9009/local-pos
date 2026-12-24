<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\DeviceBill;

/**
 * Posts a bill a counter printed, once it is stored and numbered (ADR
 * 0039). Called inside the transaction that stored the bill, in a
 * savepoint, and again by `sync:post-waiting` for bills that waited.
 *
 * It never refuses: a bill it can't post is held for review, with a
 * notice to the Admins (S3). Posting the same bill again returns the
 * first result. S7a left every bill waiting; DeviceBillPoster posts them (ADR 0044).
 */
interface BillPoster
{
    public function post(DeviceBill $bill): BillPosting;
}
