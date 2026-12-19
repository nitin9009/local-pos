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
 *
 * stockLines: the stock it moves (ADR 0032), worth exactly what its lines
 * move the Stock account by.
 *
 * meta: anything else the document says that belongs in its content hash
 * and audit entry, such as a stock adjustment's reason.
 */
final readonly class VoucherDraft
{
    /**
     * @param  list<DraftLine>  $lines
     * @param  list<StockDraftLine>  $stockLines
     * @param  array<string, string|null>  $meta
     */
    public function __construct(
        public string $kind,
        public string $sourceType,
        public string $sourceId,
        public string $documentDate,
        public array $lines,
        public ?string $narration = null,
        public bool $postOnFirstOpenDay = false,
        public array $stockLines = [],
        public array $meta = [],
    ) {}

    /**
     * A SHA-256 of everything that was sent, in a fixed order. Stock and
     * meta are included only when there are some, so a voucher without
     * them hashes as it did before.
     */
    public function hash(): string
    {
        return hash('sha256', (string) json_encode([
            'kind' => $this->kind,
            'document_date' => $this->documentDate,
            'narration' => $this->narration,
            'first_open_day' => $this->postOnFirstOpenDay,
            'lines' => array_map(fn (DraftLine $line): array => $line->canonical(), $this->lines),
            ...($this->stockLines === [] ? [] : [
                'stock' => array_map(fn (StockDraftLine $line): array => $line->canonical(), $this->stockLines),
            ]),
            ...($this->meta === [] ? [] : ['meta' => $this->meta]),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
