<?php

declare(strict_types=1);

namespace App\Notices;

use App\Models\Membership;
use App\Models\Notice;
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

    public const KINDS = [self::CASHIER_LOCKOUTS];

    /**
     * Notifies every active Admin of the business.
     *
     * @param  array<string, string|int|bool|null>  $data  names and counts, never a secret
     * @return int how many were notified
     */
    public function toAdmins(string $kind, array $data): int
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown notice kind [{$kind}].");
        }

        $admins = Membership::query()
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereHas('user', fn (Builder $query) => $query->whereNull('deactivated_at'))
            ->whereHas('assignments.role', fn (Builder $query) => $query->where('system_key', 'admin')->whereNull('archived_at'))
            ->pluck('id');

        foreach ($admins as $membershipId) {
            $notice = new Notice;
            $notice->forceFill([
                'membership_id' => $membershipId,
                'kind' => $kind,
                'data' => $data,
                'created_at' => now(),
            ])->save();
        }

        return $admins->count();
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
}
