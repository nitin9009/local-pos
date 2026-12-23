<?php

declare(strict_types=1);

namespace App\Sales;

use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Support\FieldErrors;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Copies of a bill or credit note printed after the sale (ADR 0043, S8).
 * Each is recorded in the audit log, against the document, with its
 * marking and paper and the time the server took it; the page prints that
 * time on the copy's band. A copy is recorded once the user confirms Print
 * in the page, just before the browser's print dialog opens: a dialog
 * cancelled after that can't be detected, so it still counts.
 *
 * Which copies (CGST Rule 48(1), goods): a tax invoice or an
 * invoice-cum-bill of supply prints a duplicate for the transporter (A4
 * or A5, the pages that travel with goods), a triplicate for the supplier
 * or a plain copy. A bill of supply or a credit note prints a copy only.
 * Never an original: that is printed only at the counter, when saved.
 */
final readonly class BillCopies
{
    public const PAPERS = ['80mm', '58mm', 'a4', 'a5'];

    public const PAGES = ['a4', 'a5'];

    public const INVOICE_COPIES = ['duplicate_transporter', 'triplicate_supplier', 'copy'];

    public function __construct(private AuditLogger $audit) {}

    /**
     * The copies $kind (a document kind, or "credit_note") may print.
     *
     * @return list<string>
     */
    public static function allowed(string $kind): array
    {
        return in_array($kind, [DocumentKind::TAX_INVOICE, DocumentKind::INVOICE_CUM_BILL_OF_SUPPLY], true) ? self::INVOICE_COPIES : ['copy'];
    }

    /**
     * Records a copy of $document and returns when it was recorded.
     *
     * @throws FieldErrors when the copy or the paper doesn't fit the document
     */
    public function record(User $user, SalesInvoice|SalesCreditNote $document, string $kind, string $copy, string $paper): CarbonImmutable
    {
        if (! in_array($copy, self::allowed($kind), true)) {
            throw FieldErrors::of('copy', (string) __('Choose which copy to print.'));
        }

        if (! in_array($paper, self::PAPERS, true)) {
            throw FieldErrors::of('paper', (string) __('Choose the paper to print on.'));
        }

        if ($copy === 'duplicate_transporter' && ! in_array($paper, self::PAGES, true)) {
            throw FieldErrors::of('paper', (string) __('Print the duplicate for the transporter on A4 or A5.'));
        }

        $prefix = $document instanceof SalesInvoice ? 'sales_invoice' : 'sales_credit_note';

        return DB::transaction(function () use ($user, $document, $prefix, $copy, $paper): CarbonImmutable {
            $now = CarbonImmutable::now();

            // The number names the document in the log; never its buyer.
            $this->audit->record("{$prefix}.copy_printed", $document, null, [
                'number' => $document->number,
                'copy' => $copy,
                'paper' => $paper,
            ], RequestContext::fromRequest(request()), RequestContext::actor($user));

            return $now;
        });
    }

    /**
     * How many copies of $document were printed, and the last one's time.
     * One query, by the audit log's subject index.
     *
     * @return array{count: int, last: string|null}
     */
    public function printed(SalesInvoice|SalesCreditNote $document): array
    {
        $action = $document instanceof SalesInvoice ? 'sales_invoice.copy_printed' : 'sales_credit_note.copy_printed';
        $found = DB::table('audit_log')->where('subject_id', $document->id)->where('action', $action)
            ->selectRaw('count(*) AS copies, max(occurred_at) AS last')->first();
        $last = $found?->last;

        return [
            'count' => (int) ($found->copies ?? 0),
            'last' => $last === null ? null : CarbonImmutable::parse((string) $last)->toIso8601String(),
        ];
    }
}
