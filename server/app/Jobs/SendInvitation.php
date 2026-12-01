<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Invitations\MemberInvitations;
use App\Invitations\OwnerInvitations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;

/**
 * Issues a fresh token and emails the invitation (ADR 0020). The payload
 * holds only the invitation's ID: the token is created here and goes
 * straight into the email, so it is never stored in plaintext, not even in
 * the jobs table. A member invitation is dispatched inside its tenant, and
 * the queue tenancy bootstrapper restores that tenant here.
 */
final class SendInvitation implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const OWNER = 'owner';

    public const MEMBER = 'member';

    public int $tries = 3;

    public function __construct(
        public readonly string $kind,
        public readonly string $invitationId,
        public readonly string $locale,
    ) {
        if (! in_array($kind, [self::OWNER, self::MEMBER], true)) {
            throw new InvalidArgumentException("Unknown invitation kind [{$kind}].");
        }
    }

    public function handle(OwnerInvitations $owners, MemberInvitations $members): void
    {
        if ($this->kind === self::OWNER) {
            $owners->deliver($this->invitationId, $this->locale);

            return;
        }

        $members->deliver($this->invitationId, $this->locale);
    }
}
