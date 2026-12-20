<?php

declare(strict_types=1);

namespace App\Imports;

/**
 * An import kind whose records are vouchers (ADR 0033, amendment of 20 Dec
 * 2026): each record is one voucher, posted whole or not at all. When one
 * is refused, the import stops there, with the reason, rather than going on
 * without it; the record stays to be saved, and Carry on posts it, and the
 * rest, once the cause is put right. Its entry ID is fixed at the check,
 * so a record is never posted twice.
 */
interface StopsOnFailure extends ImportKind {}
