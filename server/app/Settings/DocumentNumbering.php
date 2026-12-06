<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Counter;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Issues document numbers (ADR 0025 amendment, CGST Rule 46 (1)(b)).
 *
 * The counter's format (billing.series_format) is expanded for the
 * document's date: the financial year (April to March) and the branch and
 * counter codes give the prefix; the running number comes from the
 * document_series row for that company, document type, year and prefix,
 * locked for the rest of the caller's transaction. A new financial year is
 * a new row, so numbering starts again at 1 on 1 April.
 *
 * The database checks the result too: unique per company, year and type,
 * at most 16 characters, and only A–Z, a–z, 0–9, "-" and "/". Call inside
 * the transaction that saves the document, so a rolled-back document gives
 * its number back.
 */
final readonly class DocumentNumbering
{
    public const TYPES = ['sales_invoice'];

    public function __construct(
        private Settings $settings,
        private DatabaseManager $db,
    ) {}

    /**
     * @throws InvalidArgumentException with a translated reason
     */
    public function issue(Counter $counter, string $docType, CarbonImmutable $date): string
    {
        if (! in_array($docType, self::TYPES, true)) {
            throw new LogicException("Unknown document type [{$docType}].");
        }

        $connection = $this->db->connection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Issue a document number inside the transaction that saves the document.');
        }

        $counter->loadMissing('branch');
        $year = SeriesFormat::yearOf($date);
        $format = (string) $this->settings->get('billing.series_format', $counter);
        [$prefix, $width] = SeriesFormat::prefix($format, $year, $counter->branch->code, (string) $counter->code);

        if (strlen($prefix) + $width > SeriesFormat::MAX_LENGTH) {
            throw new InvalidArgumentException((string) __('Invoice numbers at :counter, :branch would be :length characters; the GST limit is 16.', [
                'counter' => $counter->name,
                'branch' => $counter->branch->name,
                'length' => strlen($prefix) + $width,
            ]));
        }

        $companyId = $counter->branch->company_id;
        $tenantId = $counter->tenant_id;
        $now = CarbonImmutable::now();

        // The series row for this year: created on first use, then locked.
        $connection->insert(
            'INSERT INTO public.document_series (id, tenant_id, company_id, doc_type, financial_year, prefix, last_number, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)
             ON CONFLICT (tenant_id, company_id, doc_type, financial_year, prefix) DO NOTHING',
            [(string) Str::uuid7(), $tenantId, $companyId, $docType, $year, $prefix, $now, $now],
        );

        $series = $connection->selectOne(
            'SELECT id, last_number FROM public.document_series
             WHERE company_id = ? AND doc_type = ? AND financial_year = ? AND prefix = ?
             FOR UPDATE',
            [$companyId, $docType, $year, $prefix],
        );
        $row = is_object($series) ? (array) $series : throw new LogicException('Document series row missing.');

        $next = (int) $row['last_number'] + 1;

        if (strlen((string) $next) > $width) {
            throw new InvalidArgumentException((string) __('This invoice series has run out of numbers for the year. Widen {SEQ} in the format.'));
        }

        $number = $prefix.str_pad((string) $next, $width, '0', STR_PAD_LEFT);

        $connection->update('UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?', [$next, $now, $row['id']]);
        $connection->insert(
            'INSERT INTO public.document_numbers (id, tenant_id, company_id, doc_type, financial_year, number, counter_id, issued_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(string) Str::uuid7(), $tenantId, $companyId, $docType, $year, $number, $counter->id, $now, $now, $now],
        );

        return $number;
    }
}
