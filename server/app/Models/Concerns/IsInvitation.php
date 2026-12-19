<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What every invitation shares (ADR 0012, ADR 0020): a token kept only as a
 * SHA-256 hash, an expiry, single use, and one invited email address.
 *
 * @property string $email
 * @property string|null $token_hash
 * @property CarbonImmutable|null $expires_at
 * @property string $invited_by
 * @property int $send_count
 * @property CarbonImmutable|null $last_sent_at
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $accepted_user_id
 * @property CarbonImmutable|null $revoked_at
 */
trait IsInvitation
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REVOKED = 'revoked';

    public const STATUS_EXPIRED = 'expired';

    /**
     * Saved, but its email not sent yet: the token and expiry are issued by
     * the queued SendInvitation job, where the email is sent (ADR 0020). One
     * that stays here was never sent, and can be sent again.
     */
    public const STATUS_SENDING = 'sending';

    /**
     * Issues a new token, valid for $hours, and returns the plaintext. Any
     * earlier link stops working: only one hash is kept.
     */
    public function issueToken(int $hours): string
    {
        $token = Str::random(48);

        $this->token_hash = hash('sha256', $token);
        $this->expires_at = CarbonImmutable::now()->addHours($hours);
        $this->send_count = $this->send_count + 1;
        $this->last_sent_at = CarbonImmutable::now();

        return $token;
    }

    public function matchesToken(string $token): bool
    {
        return $this->token_hash !== null && hash_equals($this->token_hash, hash('sha256', $token));
    }

    public function isFor(string $email): bool
    {
        return Str::lower(trim($email)) === Str::lower($this->email);
    }

    public function status(): string
    {
        return match (true) {
            $this->accepted_at !== null => self::STATUS_ACCEPTED,
            $this->revoked_at !== null => self::STATUS_REVOKED,
            $this->expires_at === null => self::STATUS_SENDING,
            $this->expires_at->isPast() => self::STATUS_EXPIRED,
            default => self::STATUS_PENDING,
        };
    }

    public function isPending(): bool
    {
        return $this->status() === self::STATUS_PENDING;
    }

    /**
     * Statuses a Super Admin or Admin can still act on: resend or revoke.
     */
    public function isOpen(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null;
    }

    /**
     * @return array<string, string>
     */
    protected function invitationCasts(): array
    {
        return [
            'send_count' => 'integer',
            'expires_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
