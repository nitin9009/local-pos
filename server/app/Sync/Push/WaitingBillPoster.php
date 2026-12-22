<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\DeviceBill;

/**
 * Until S3 posts sales (ADR 0039): a received bill is stored and numbered
 * and waits. `sync:post-waiting` posts the bills that waited once S3's
 * poster is bound.
 */
final class WaitingBillPoster implements BillPoster
{
    public function post(DeviceBill $bill): BillPosting
    {
        return new BillPosting(BillPosting::WAITING);
    }
}
