<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The invitation email (ADR 0020). Built and sent inside the send job,
 * never queued itself, so the link (which carries the plaintext token)
 * is never written to the jobs table.
 */
final class InvitationMail extends Mailable
{
    public function __construct(
        public readonly string $url,
        public readonly string $businessName,
        public readonly string $inviterName,
        public readonly ?string $roleName,
        public readonly int $validHours,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('You are invited to :business', ['business' => $this->businessName]),
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.invitation');
    }
}
