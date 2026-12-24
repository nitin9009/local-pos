<?php

declare(strict_types=1);

namespace App\Notices;

use App\Authorization\PermissionHolders;
use App\Models\Branch;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * In-app notices for members of the current business (ADR 0023
 * amendment). Email for the same events comes later, through a channel
 * that calls this too.
 */
final class Notices
{
    /** A cashier was locked out of their PIN 3 times in 24 hours. */
    public const CASHIER_LOCKOUTS = 'cashier.pin_lockouts';

    /** Support access (ADR 0024): told to the business's owner. */
    public const SUPPORT_REQUESTED = 'support.requested';

    public const SUPPORT_ENTERED = 'support.entered';

    public const SUPPORT_ELEVATION_REQUESTED = 'support.elevation_requested';

    public const SUPPORT_ELEVATION_APPROVED = 'support.elevation_approved';

    public const SUPPORT_ELEVATION_USED = 'support.elevation_used';

    public const SUPPORT_ENDED = 'support.ended';

    /** The books were unlocked (ADR 0031): told to the owner. */
    public const BOOKS_UNLOCKED = 'books.unlocked';

    /** Device-issued numbers (ADR 0037): a printed bill's number was quarantined. */
    public const NUMBERS_QUARANTINED = 'numbers.quarantined';

    /** A device's number jumped more than 1,000 past its series' last. */
    public const NUMBERS_JUMPED = 'numbers.jumped';

    /** A counter's series reached 90% of its highest number. */
    public const NUMBERS_NEARLY_FULL = 'numbers.nearly_full';

    /** Counter sync (ADR 0039): a batch reused sequence numbers with other content. */
    public const SYNC_SEQUENCE_CONFLICT = 'sync.sequence_conflict';

    /** A device's sequence jumped: entries in between never arrived. */
    public const SYNC_SEQUENCE_JUMPED = 'sync.sequence_jumped';

    /** Entries a counter pushed went to the quarantine. */
    public const SYNC_HELD = 'sync.held';

    /**
     * A counter's bill was stored and numbered but couldn't be posted (ADR
     * 0044): held for an Admin, with its number and the reason's key.
     */
    public const SYNC_BILL_HELD = 'sync.bill_held';

    /** A counter added a customer whose phone another party has. */
    public const PARTIES_POSSIBLE_DUPLICATE = 'parties.possible_duplicate';

    /**
     * A sale dated in a locked period posted on the first open day (ADR
     * 0040 §2): told to the owner and the Accountants, with the bill's
     * number and tax period, for the return.
     */
    public const SALES_REPORTED_LATE = 'sales.reported_late';

    /**
     * A credit note dated in a locked period was posted on the first open
     * day (ADR 0041): the owner and Accountants report it in the return for
     * the month of its own date.
     */
    public const SALES_RETURN_REPORTED_LATE = 'sales.return_reported_late';

    /**
     * A sale took its customer over their credit limit (ADR 0040 §3, flagged
     * over_credit_limit): told to those who approve sales at the bill's
     * branch, with its number and the customer's ID. The name is looked up
     * when the notice is shown, so it is never stored here.
     */
    public const SALES_OVER_CREDIT_LIMIT = 'sales.over_credit_limit';

    /**
     * A shift closed with cash short or over beyond the tolerance (ADR
     * 0042): told to those who approve shift closes at its branch, with the
     * counter, who closed it and the difference.
     */
    public const SHIFT_AWAITS_APPROVAL = 'shifts.awaiting_approval';

    /**
     * A shift has been open more than a day (ADR 0042): told once to those
     * who approve shift closes at its branch.
     */
    public const SHIFT_OPEN_LONG = 'shifts.open_long';

    /**
     * A shift's cash difference, dated in a locked period, was posted on the
     * first open day: told to the owner and the Accountants.
     */
    public const SHIFT_DIFFERENCE_REPORTED_LATE = 'shifts.difference_reported_late';

    /**
     * A pay-out or pay-in from a drawer (S5-2), recorded on a locked day,
     * was posted on the first open day: told to the owner and Accountants.
     */
    public const SHIFT_PAY_REPORTED_LATE = 'shifts.pay_reported_late';

    /** A counter app's pay-out couldn't post: it waits for an Admin (S7b-3b). */
    public const SHIFT_PAY_HELD = 'shifts.pay_held';

    public const KINDS = [
        self::CASHIER_LOCKOUTS,
        self::SUPPORT_REQUESTED,
        self::SUPPORT_ENTERED,
        self::SUPPORT_ELEVATION_REQUESTED,
        self::SUPPORT_ELEVATION_APPROVED,
        self::SUPPORT_ELEVATION_USED,
        self::SUPPORT_ENDED,
        self::BOOKS_UNLOCKED,
        self::NUMBERS_QUARANTINED,
        self::NUMBERS_JUMPED,
        self::NUMBERS_NEARLY_FULL,
        self::SYNC_SEQUENCE_CONFLICT,
        self::SYNC_SEQUENCE_JUMPED,
        self::SYNC_HELD,
        self::SYNC_BILL_HELD,
        self::PARTIES_POSSIBLE_DUPLICATE,
        self::SALES_REPORTED_LATE,
        self::SALES_RETURN_REPORTED_LATE,
        self::SALES_OVER_CREDIT_LIMIT,
        self::SHIFT_AWAITS_APPROVAL,
        self::SHIFT_OPEN_LONG,
        self::SHIFT_DIFFERENCE_REPORTED_LATE,
        self::SHIFT_PAY_REPORTED_LATE,
        self::SHIFT_PAY_HELD,
    ];

    /**
     * Notifies every active Admin of the business.
     *
     * @param  array<string, string|int|bool|null>  $data  names and counts, never a secret
     * @return int how many were notified
     */
    public function toAdmins(string $kind, array $data): int
    {
        $this->assertKind($kind);

        $admins = Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereHas('user', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->whereHas('assignments.role', fn (Builder $query) => $query->where('system_key', 'admin')->whereNull('archived_at'))
            ->pluck('id');

        foreach ($admins as $membershipId) {
            $this->create((string) $membershipId, $kind, $data);
        }

        return $admins->count();
    }

    /**
     * Notifies the business's owner, if active.
     *
     * @param  array<string, string|int|bool|null>  $data  names and counts, never a secret
     */
    public function toOwner(string $kind, array $data): bool
    {
        $this->assertKind($kind);

        $owner = Membership::query()
            ->where('is_owner', true)
            ->where('status', Membership::STATUS_ACTIVE)
            ->value('id');

        if (! is_string($owner)) {
            return false;
        }

        $this->create($owner, $kind, $data);

        return true;
    }

    /**
     * Notifies the business's owner and every active Accountant, once each.
     *
     * @param  array<string, string|int|bool|null>  $data  names and counts, never a secret
     * @return int how many were notified
     */
    public function toOwnerAndAccountants(string $kind, array $data): int
    {
        $this->assertKind($kind);

        $members = Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereHas('user', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->where(fn (Builder $query) => $query
                ->where('is_owner', true)
                ->orWhereHas('assignments.role', fn (Builder $query) => $query->where('system_key', Role::ACCOUNTANT)->whereNull('archived_at')))
            ->pluck('id');

        foreach ($members as $membershipId) {
            $this->create((string) $membershipId, $kind, $data);
        }

        return $members->count();
    }

    /**
     * Notifies every active member holding $permission through a role whose
     * scope covers $branch: the whole business, its company, or the branch
     * itself (not a single counter), once each.
     *
     * @param  array<string, string|int|bool|null>  $data  names, IDs and counts, never a secret
     * @return int how many were notified
     */
    public function toHoldersAt(string $kind, string $permission, Branch $branch, array $data): int
    {
        $this->assertKind($kind);

        $members = PermissionHolders::at($permission, $branch)->pluck('id');

        foreach ($members as $membershipId) {
            $this->create((string) $membershipId, $kind, $data);
        }

        return $members->count();
    }

    public function unreadCount(Membership $membership): int
    {
        return Notice::query()->where('membership_id', $membership->id)->whereNull('read_at')->count();
    }

    /**
     * The member's newest notices.
     *
     * @return list<Notice>
     */
    public function latest(Membership $membership, int $limit = 50): array
    {
        return array_values(Notice::query()
            ->where('membership_id', $membership->id)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->all());
    }

    /** Marks one of the member's notices, or all of them, read. */
    public function markRead(Membership $membership, ?string $noticeId = null): int
    {
        return Notice::query()
            ->where('membership_id', $membership->id)
            ->whereNull('read_at')
            ->when($noticeId !== null, fn (Builder $query) => $query->whereKey($noticeId))
            ->update(['read_at' => now()]);
    }

    /**
     * @param  array<string, string|int|bool|null>  $data
     */
    private function create(string $membershipId, string $kind, array $data): void
    {
        $notice = new Notice;
        $notice->forceFill([
            'membership_id' => $membershipId,
            'kind' => $kind,
            'data' => $data,
            'created_at' => now(),
        ])->save();
    }

    private function assertKind(string $kind): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown notice kind [{$kind}].");
        }
    }
}
