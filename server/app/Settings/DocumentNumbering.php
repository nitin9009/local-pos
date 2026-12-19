<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Company;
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

    /**
     * Company-wide series, numbered by the books' date: "JV/26-27/00001"
     * (ADR 0031 §5). Each prefix is 3 characters or fewer, so a number is
     * at most 14 (Rule 46: 16).
     */
    public const COMPANY_TYPES = [
        'journal_voucher' => 'JV',
        'opening_voucher' => 'OB',
        'reversal_voucher' => 'RV',
        'stock_adjustment_voucher' => 'SA',
    ];

    private const COMPANY_WIDTH = 5;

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

        return $this->next($counter->tenant_id, $counter->branch->company_id, $docType, $year, $prefix, $width, $counter->id, (string) __('This invoice series has run out of numbers for the year. Widen {SEQ} in the format.'));
    }

    /**
     * The next number of a company-wide series, for the financial year
     * $date falls in. Call inside the transaction that saves the document.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function issueForCompany(Company $company, string $docType, CarbonImmutable $date): string
    {
        $code = self::COMPANY_TYPES[$docType] ?? throw new LogicException("Unknown company document type [{$docType}].");

        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('Issue a document number inside the transaction that saves the document.');
        }

        $year = SeriesFormat::yearOf($date);
        $prefix = sprintf('%s/%02d-%02d/', $code, $year % 100, ($year + 1) % 100);

        return $this->next($company->tenant_id, $company->id, $docType, $year, $prefix, self::COMPANY_WIDTH, null, (string) __('This series has run out of numbers for the year.'));
    }

    /**
     * Locks the series row for the year, creating it on first use, and
     * records the next number in document_numbers.
     *
     * @throws InvalidArgumentException with $exhausted
     */
    private function next(string $tenantId, string $companyId, string $docType, int $year, string $prefix, int $width, ?string $counterId, string $exhausted): string
    {
        $connection = $this->db->connection();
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
            throw new InvalidArgumentException($exhausted);
        }

        $number = $prefix.str_pad((string) $next, $width, '0', STR_PAD_LEFT);

        $connection->update('UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?', [$next, $now, $row['id']]);
        $connection->insert(
            'INSERT INTO public.document_numbers (id, tenant_id, company_id, doc_type, financial_year, number, counter_id, issued_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(string) Str::uuid7(), $tenantId, $companyId, $docType, $year, $number, $counterId, $now, $now, $now],
        );

        return $number;
    }
}
