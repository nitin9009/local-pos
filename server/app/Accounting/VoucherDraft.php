<?php

declare(strict_types=1);

namespace App\Accounting;

/**
 * A voucher about to be posted by PostingService.
 *
 * sourceType and sourceId name the document it posts: an invoice, or for a
 * journal typed in the back office, the entry's own ID, made by the page
 * that sent it. With the company and the action they are the idempotency
 * key: sending the same document twice posts it once (ADR 0031 §5).
 *
 * postOnFirstOpenDay: when the document's day is locked, post it on the
 * first open day instead, marked as reported late, rather than refuse it.
 */
final readonly class VoucherDraft
{
    /**
     * @param  list<DraftLine>  $lines
     */
    public function __construct(
        public string $kind,
        public string $sourceType,
        public string $sourceId,
        public string $documentDate,
        public array $lines,
        public ?string $narration = null,
        public bool $postOnFirstOpenDay = false,
    ) {}

    /** A SHA-256 of everything that was sent, in a fixed order. */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'kind' => $this->kind,
            'document_date' => $this->documentDate,
            'narration' => $this->narration,
            'first_open_day' => $this->postOnFirstOpenDay,
            'lines' => array_map(fn (DraftLine $line): array => $line->canonical(), $this->lines),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
