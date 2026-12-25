<?php

declare(strict_types=1);

namespace App\Settings;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Company;
use App\Models\Counter;
use App\Models\CounterHandover;
use App\Models\Device;
use App\Models\DocumentNumberConflict;
use App\Models\DocumentNumberGap;
use App\Notices\Notices;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Document numbers (ADR 0025 amendment, ADR 0037; CGST Rules 46 (1)(b)
 * and 53).
 *
 * A counter's series is numbered one of two ways, never both:
 *  - issue(): the server takes the next number, for server documents and
 *    web counters. The counter's format (billing.series_format,
 *    billing.bill_of_supply_series_format or
 *    billing.credit_note_series_format) is expanded for the document's
 *    date: the financial year (April to March) and the branch and counter
 *    codes give the prefix; the running number comes from the
 *    document_series row for that company, document type, year and
 *    prefix, locked for the rest of the caller's transaction.
 *  - record(): the counter's own device numbered the bill offline, and the
 *    server records the number it printed, the next or a later one (a gap),
 *    or an earlier missing one (a late arrival). A number that can't be
 *    recorded goes to the quarantine; the bill was handed over.
 *
 * A new financial year is a new row, so numbering starts again at 1 on
 * 1 April. The database checks the result too: unique per company, year
 * and type, at most 16 characters, only A–Z, a–z, 0–9, "-" and "/", and a
 * series that only moves forward. Call inside the transaction that saves
 * the document, so a rolled-back document gives its number back.
 */
final readonly class DocumentNumbering
{
    /** Counter-numbered types, and the setting that formats each. */
    public const TYPES = ['sales_invoice', 'bill_of_supply', 'credit_note'];

    public const FORMAT_KEYS = [
        'sales_invoice' => 'billing.series_format',
        'bill_of_supply' => 'billing.bill_of_supply_series_format',
        'credit_note' => 'billing.credit_note_series_format',
    ];

    /**
     * Company-wide series, numbered by the books' date: "JV/26-27/00001"
     * (ADR 0031 §5). Each prefix is 3 characters or fewer, so a number is
     * at most 14 (Rule 46: 16).
     */
    public const COMPANY_TYPES = [
        'journal_voucher' => 'JV',
        'opening_voucher' => 'OB',
        'reversal_voucher' => 'RV',
        'adjustment_voucher' => 'SA',
        // A shift's cash short or over (ADR 0042).
        'cash_diff_voucher' => 'CD',
        // Pay-outs and pay-ins from a shift's drawer (ADR 0042, S5-2).
        'cash_pay_voucher' => 'CP',
        'cash_rcpt_voucher' => 'CR',
        // Stock written down to net realisable value, and back (ADR 0032, #121).
        'writedown_voucher' => 'WD',
        'writeback_voucher' => 'WB',
    ];

    /** A device's number more than this far past the series' last is flagged (and recorded). */
    public const MAX_JUMP = 1000;

    /** Admins are told when a series reaches this share of its highest number, in tenths. */
    private const NEARLY_FULL_TENTHS = 9;

    private const COMPANY_WIDTH = 5;

    public function __construct(
        private Settings $settings,
        private DatabaseManager $db,
        private Notices $notices,
        private AuditLogger $audit,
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
        [$prefix, $width] = $this->prefixFor($counter, $docType, $year);

        if (strlen($prefix) + $width > SeriesFormat::MAX_LENGTH) {
            $where = ['counter' => $counter->name, 'branch' => $counter->branch->name, 'length' => strlen($prefix) + $width];

            throw new InvalidArgumentException(match ($docType) {
                'credit_note' => (string) __('Credit note numbers at :counter, :branch would be :length characters; the GST limit is 16.', $where),
                'bill_of_supply' => (string) __('Bill of supply numbers at :counter, :branch would be :length characters; the GST limit is 16.', $where),
                default => (string) __('Invoice numbers at :counter, :branch would be :length characters; the GST limit is 16.', $where),
            });
        }

        $series = $this->lockSeries($counter->tenant_id, $counter->branch->company_id, $docType, $year, $prefix, 'server', $counter->id, $width);

        if ($series['mode'] !== 'server') {
            throw new InvalidArgumentException((string) __('Counter :counter numbers its own bills on its device, so the server can’t number them too.', ['counter' => $counter->name]));
        }

        $number = $this->next($series, $counter->tenant_id, $counter->branch->company_id, $docType, $year, $prefix, $width, $counter->id, (string) __('This invoice series has run out of numbers for the year. Widen {SEQ} in the format.'));
        $this->tellIfNearlyFull($counter, $docType, $prefix, $width, $series['last_number'], $series['last_number'] + 1);

        return $number;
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
        $series = $this->lockSeries($company->tenant_id, $company->id, $docType, $year, $prefix, 'server', null, self::COMPANY_WIDTH);

        return $this->next($series, $company->tenant_id, $company->id, $docType, $year, $prefix, self::COMPANY_WIDTH, null, (string) __('This series has run out of numbers for the year.'));
    }

    /**
     * Records a number $device printed on a bill ($documentId) dated
     * $documentDate: $prefix followed by $seq, padded to the number's
     * length. Call inside the transaction that saves the bill.
     *
     * Refused (the device is wrong, not the bill): a number that isn't its
     * prefix and running number, one for another financial year than the
     * bill's date, or one outside the counter's own series. Everything else
     * a printed bill carries is kept: the next or a later number (a gap; a
     * jump of more than 1,000 is flagged), an earlier missing one (a late
     * arrival), and the same bill again returns the first record. A number
     * recorded for another bill, or one a replaced device issued after its
     * handover, goes to the quarantine, with a notice to the Admins and an
     * audit entry.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function record(Device $device, string $docType, string $documentId, CarbonImmutable $documentDate, string $number, string $prefix, int $seq): RecordedNumber
    {
        if (! in_array($docType, self::TYPES, true)) {
            throw new LogicException("Unknown document type [{$docType}].");
        }

        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('Record a document number inside the transaction that saves the document.');
        }

        $counter = $device->counter ?? throw new LogicException('Only a counter device numbers bills.');
        $counter->loadMissing('branch');
        $width = self::widthOf($number, $prefix, $seq);
        $year = SeriesFormat::yearOf($documentDate);
        $companyId = $counter->branch->company_id;
        $series = $this->deviceSeries($counter, $docType, $year, $prefix, $width);

        $earlier = $this->earlierRecord($companyId, $docType, $documentId, $number);

        if ($earlier !== null) {
            return $earlier;
        }

        $handover = CounterHandover::query()
            ->where('device_id', $device->id)
            ->where('doc_type', $docType)
            ->where('series_id', $series['id'])
            ->first();

        if ($handover !== null && $seq > $handover->cutoff) {
            return $this->quarantine($device, $counter, $docType, $year, $series['id'], $seq, $number, $documentId, $documentDate, DocumentNumberConflict::AFTER_HANDOVER, null);
        }

        $taken = $this->db->connection()->selectOne(
            'SELECT id FROM public.document_numbers WHERE company_id = ? AND financial_year = ? AND doc_type = ? AND number = ?',
            [$companyId, $year, $docType, $number],
        );

        if (is_object($taken)) {
            return $this->quarantine($device, $counter, $docType, $year, $series['id'], $seq, $number, $documentId, $documentDate, DocumentNumberConflict::NUMBER_TAKEN, (string) ((array) $taken)['id']);
        }

        $last = $series['last_number'];
        $jumpedFrom = $seq - $last > self::MAX_JUMP ? $last : null;
        $id = $this->insertDeviceNumber($device, $counter, $docType, $year, $series, $seq, $number, $documentId, $jumpedFrom);

        if ($seq > $last) {
            $this->tellIfNearlyFull($counter, $docType, $prefix, $width, $last, $seq);
        }

        if ($jumpedFrom !== null) {
            $this->audit->record('document_number.jumped', $counter, null, [
                'doc_type' => $docType,
                'number' => $number,
                'from_seq' => $jumpedFrom,
                'seq' => $seq,
                'device_id' => $device->id,
            ], null, Actor::device($device->id));
            $this->notices->toAdmins(Notices::NUMBERS_JUMPED, [
                'counter' => $counter->name,
                'device' => $device->name,
                'doc_type' => $docType,
                'number' => $number,
                'skipped' => $seq - $jumpedFrom - 1,
            ]);
        }

        return new RecordedNumber(RecordedNumber::RECORDED, $id, $number, fillsGap: $seq < $last, jumpedFrom: $jumpedFrom);
    }

    /**
     * Records $number for a bill ($documentId) of $device that an Admin
     * accepts from the quarantine (ADR 0039): the number it printed, or a
     * corrected one. Call inside the transaction that saves the bill.
     *
     * The number must be in the counter's own series for the financial
     * year of the bill's date, and not recorded for another bill. Where
     * someone else may still issue the numbers after it, it must fill a
     * gap: up to the handover's cutoff for a replaced device, and up to
     * the series' last number for a device still approved. A revoked
     * device not yet handed over may move its series forward.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function recordCorrected(Device $device, string $docType, string $documentId, CarbonImmutable $documentDate, string $number): RecordedNumber
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('Record a document number inside the transaction that saves the document.');
        }

        $counter = $device->counter ?? throw new LogicException('Only a counter device numbers bills.');
        $counter->loadMissing('branch');
        $year = SeriesFormat::yearOf($documentDate);
        [$series, $seq] = $this->locate($device, $counter, $docType, $year, $number);
        $companyId = $counter->branch->company_id;

        $earlier = $this->db->connection()->selectOne(
            'SELECT number FROM public.document_numbers WHERE company_id = ? AND doc_type = ? AND document_id = ?',
            [$companyId, $docType, $documentId],
        );

        if (is_object($earlier)) {
            throw new InvalidArgumentException((string) __('This bill was already recorded as :number.', ['number' => (string) ((array) $earlier)['number']]));
        }

        $taken = $this->db->connection()->selectOne(
            'SELECT 1 AS found FROM public.document_numbers WHERE company_id = ? AND financial_year = ? AND doc_type = ? AND number = ?',
            [$companyId, $year, $docType, $number],
        );

        if ($taken !== null) {
            throw new InvalidArgumentException((string) __('The number :number is already recorded for another bill. Choose a missing number.', ['number' => $number]));
        }

        $id = $this->insertDeviceNumber($device, $counter, $docType, $year, $series, $seq, $number, $documentId, null);

        return new RecordedNumber(RecordedNumber::RECORDED, $id, $number, fillsGap: $seq < $series['last_number']);
    }

    /**
     * Marks $number, printed on a bill of $device that an Admin rejected,
     * as cancelled (ADR 0039; GSTR-1 Table 13): a gap with that reason.
     * Only a number in the counter's series that no other bill holds and
     * that is $device's to give (as recordCorrected() decides); otherwise
     * nothing is written. Returns whether it was.
     */
    public function cancel(Device $device, string $docType, CarbonImmutable $documentDate, string $number, string $cancelledBy): bool
    {
        $counter = $device->counter;

        if ($counter === null) {
            return false;
        }

        $counter->loadMissing('branch');
        $year = SeriesFormat::yearOf($documentDate);

        try {
            [$series, $seq] = $this->locate($device, $counter, $docType, $year, $number);
        } catch (InvalidArgumentException) {
            return false;
        }

        $taken = $this->db->connection()->selectOne(
            'SELECT 1 AS found FROM public.document_numbers WHERE company_id = ? AND financial_year = ? AND doc_type = ? AND number = ?',
            [$counter->branch->company_id, $year, $docType, $number],
        );

        if ($taken !== null) {
            return false;
        }

        $gap = new DocumentNumberGap;
        $gap->forceFill([
            'series_id' => $series['id'],
            'from_seq' => $seq,
            'to_seq' => $seq,
            'reason' => DocumentNumberGap::CANCELLED,
            'device_id' => $device->id,
            'created_by' => $cancelledBy,
        ])->save();

        if ($seq > $series['last_number']) {
            $this->db->connection()->update('UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?', [$seq, CarbonImmutable::now(), $series['id']]);
        }

        return true;
    }

    /**
     * The prefix and running-number width of $counter's series for $docType
     * in the financial year starting $year, from its format now.
     *
     * @return array{0: string, 1: int}
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function prefixFor(Counter $counter, string $docType, int $year): array
    {
        $key = self::FORMAT_KEYS[$docType] ?? throw new LogicException("Unknown document type [{$docType}].");
        $counter->loadMissing('branch');

        return SeriesFormat::prefix((string) $this->settings->get($key, $counter), $year, $counter->branch->code, (string) $counter->code);
    }

    /**
     * $counter's device series for $docType and the year with $prefix,
     * locked, created on first use; refused if the prefix isn't the
     * counter's, or isn't for that year.
     *
     * @return array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function deviceSeries(Counter $counter, string $docType, int $year, string $prefix, int $width): array
    {
        $companyId = $counter->branch->company_id;
        $series = $this->findSeries($companyId, $docType, $year, $prefix);

        if ($series === null) {
            [$expected, $expectedWidth] = $this->prefixFor($counter, $docType, $year);

            if ($prefix !== $expected || $width !== $expectedWidth) {
                throw new InvalidArgumentException($this->isAnotherYears($counter, $docType, $year, $prefix)
                    ? (string) __('The number :prefix… is for another financial year than the bill’s date.', ['prefix' => $prefix])
                    : (string) __('The number :prefix… isn’t in counter :counter’s series.', ['prefix' => $prefix, 'counter' => $counter->name]));
            }
        }

        $series = $this->lockSeries($counter->tenant_id, $companyId, $docType, $year, $prefix, 'device', $counter->id, $width);

        if ($series['mode'] !== 'device') {
            throw new InvalidArgumentException((string) __('The server numbers counter :counter’s bills, so it can’t take numbers from a device.', ['counter' => $counter->name]));
        }

        if ($series['counter_id'] !== $counter->id) {
            throw new InvalidArgumentException((string) __('The number :prefix… isn’t in counter :counter’s series.', ['prefix' => $prefix, 'counter' => $counter->name]));
        }

        if ($series['width'] !== $width) {
            throw new InvalidArgumentException((string) __('Running numbers in this series have :width digits.', ['width' => (int) $series['width']]));
        }

        return $series;
    }

    /**
     * The running number's width, if $number is $prefix followed by $seq
     * padded with zeros; refused otherwise.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function widthOf(string $number, string $prefix, int $seq): int
    {
        $width = strlen($number) - strlen($prefix);
        $tail = substr($number, strlen($prefix));

        if ($prefix === '' || ! str_starts_with($number, $prefix) || $width < 1 || $width > 10 || $seq < 1
            || preg_match('/^[0-9]+$/', $tail) !== 1 || $tail !== str_pad((string) $seq, $width, '0', STR_PAD_LEFT)
            || strlen($number) > SeriesFormat::MAX_LENGTH || preg_match('/^[A-Za-z0-9\/-]+$/', $number) !== 1) {
            throw new InvalidArgumentException((string) __('The number :number doesn’t match its prefix and running number.', ['number' => $number]));
        }

        return $width;
    }

    /** The highest running number $width digits hold: 99999 for 5. */
    public static function highest(int $width): int
    {
        return (int) str_repeat('9', $width);
    }

    /**
     * @return array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}|null
     */
    private function findSeries(string $companyId, string $docType, int $year, string $prefix): ?array
    {
        $row = $this->db->connection()->selectOne(
            'SELECT id, last_number, mode, counter_id, width FROM public.document_series
             WHERE company_id = ? AND doc_type = ? AND financial_year = ? AND prefix = ?',
            [$companyId, $docType, $year, $prefix],
        );

        return is_object($row) ? self::seriesRow((array) $row) : null;
    }

    /**
     * The series row for the year: created on first use (as $mode, owned by
     * $counterId), then locked for the rest of the transaction.
     *
     * @return array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}
     */
    private function lockSeries(string $tenantId, string $companyId, string $docType, int $year, string $prefix, string $mode, ?string $counterId, int $width): array
    {
        $connection = $this->db->connection();
        $now = CarbonImmutable::now();

        $connection->insert(
            'INSERT INTO public.document_series (id, tenant_id, company_id, doc_type, financial_year, prefix, last_number, mode, counter_id, width, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?)
             ON CONFLICT (tenant_id, company_id, doc_type, financial_year, prefix) DO NOTHING',
            [(string) Str::uuid7(), $tenantId, $companyId, $docType, $year, $prefix, $mode, $counterId, $width, $now, $now],
        );

        $row = $connection->selectOne(
            'SELECT id, last_number, mode, counter_id, width FROM public.document_series
             WHERE company_id = ? AND doc_type = ? AND financial_year = ? AND prefix = ?
             FOR UPDATE',
            [$companyId, $docType, $year, $prefix],
        );

        return is_object($row) ? self::seriesRow((array) $row) : throw new LogicException('Document series row missing.');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}
     */
    private static function seriesRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'last_number' => (int) $row['last_number'],
            'mode' => (string) $row['mode'],
            'counter_id' => $row['counter_id'] === null ? null : (string) $row['counter_id'],
            'width' => $row['width'] === null ? null : (int) $row['width'],
        ];
    }

    /**
     * Takes the next number of a locked server series and records it in
     * document_numbers.
     *
     * @param  array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}  $series
     *
     * @throws InvalidArgumentException with $exhausted
     */
    private function next(array $series, string $tenantId, string $companyId, string $docType, int $year, string $prefix, int $width, ?string $counterId, string $exhausted): string
    {
        $connection = $this->db->connection();
        $now = CarbonImmutable::now();
        $next = $series['last_number'] + 1;

        if (strlen((string) $next) > $width) {
            throw new InvalidArgumentException($exhausted);
        }

        $number = $prefix.str_pad((string) $next, $width, '0', STR_PAD_LEFT);

        $connection->update('UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?', [$next, $now, $series['id']]);
        $connection->insert(
            'INSERT INTO public.document_numbers (id, tenant_id, company_id, doc_type, financial_year, number, counter_id, issued_at, series_id, seq, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [(string) Str::uuid7(), $tenantId, $companyId, $docType, $year, $number, $counterId, $now, $series['id'], $next, $now, $now],
        );

        return $number;
    }

    /**
     * The first record of the same bill, recorded or quarantined; refused
     * if it carried another number.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function earlierRecord(string $companyId, string $docType, string $documentId, string $number): ?RecordedNumber
    {
        $connection = $this->db->connection();

        foreach ([
            RecordedNumber::ALREADY_RECORDED => 'SELECT id, number, NULL AS reason FROM public.document_numbers WHERE company_id = ? AND doc_type = ? AND document_id = ?',
            RecordedNumber::QUARANTINED => 'SELECT id, number, reason FROM public.document_number_conflicts WHERE company_id = ? AND doc_type = ? AND document_id = ?',
        ] as $status => $sql) {
            $row = $connection->selectOne($sql, [$companyId, $docType, $documentId]);

            if (! is_object($row)) {
                continue;
            }

            $found = (array) $row;

            if ($found['number'] !== $number) {
                throw new InvalidArgumentException((string) __('This bill was already recorded as :number.', ['number' => (string) $found['number']]));
            }

            return new RecordedNumber($status, (string) $found['id'], $number, $found['reason'] === null ? null : (string) $found['reason']);
        }

        return null;
    }

    private function quarantine(Device $device, Counter $counter, string $docType, int $year, string $seriesId, int $seq, string $number, string $documentId, CarbonImmutable $documentDate, string $reason, ?string $existingNumberId): RecordedNumber
    {
        $conflict = new DocumentNumberConflict;
        $conflict->forceFill([
            'company_id' => $counter->branch->company_id,
            'counter_id' => $counter->id,
            'device_id' => $device->id,
            'doc_type' => $docType,
            'financial_year' => $year,
            'series_id' => $seriesId,
            'seq' => $seq,
            'number' => $number,
            'document_id' => $documentId,
            'document_date' => $documentDate->toDateString(),
            'reason' => $reason,
            'existing_number_id' => $existingNumberId,
        ])->save();

        $this->audit->record('document_number.quarantined', $counter, null, [
            'doc_type' => $docType,
            'number' => $number,
            'reason' => $reason,
            'document_id' => $documentId,
            'device_id' => $device->id,
            'existing_number_id' => $existingNumberId,
        ], null, Actor::device($device->id));

        $this->notices->toAdmins(Notices::NUMBERS_QUARANTINED, [
            'counter' => $counter->name,
            'device' => $device->name,
            'doc_type' => $docType,
            'number' => $number,
            'reason' => $reason,
        ]);

        return new RecordedNumber(RecordedNumber::QUARANTINED, $conflict->id, $number, $reason);
    }

    /**
     * Inserts a number $device printed, and moves its series forward to it.
     *
     * @param  array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}  $series  locked
     */
    private function insertDeviceNumber(Device $device, Counter $counter, string $docType, int $year, array $series, int $seq, string $number, string $documentId, ?int $jumpedFrom): string
    {
        $id = (string) Str::uuid7();
        $now = CarbonImmutable::now();

        $this->db->connection()->insert(
            'INSERT INTO public.document_numbers (id, tenant_id, company_id, doc_type, financial_year, number, counter_id, issued_at, series_id, seq, document_id, device_id, jumped_from_seq, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $counter->tenant_id, $counter->branch->company_id, $docType, $year, $number, $counter->id, $now, $series['id'], $seq, $documentId, $device->id, $jumpedFrom, $now, $now],
        );

        if ($seq > $series['last_number']) {
            $this->db->connection()->update('UPDATE public.document_series SET last_number = ?, updated_at = ? WHERE id = ?', [$seq, $now, $series['id']]);
        }

        return $id;
    }

    /**
     * The counter's device series (locked) that $number belongs to in the
     * financial year starting $year, and its running number; refused if
     * it isn't one, or if the number isn't $device's to give (see
     * recordCorrected()).
     *
     * @return array{0: array{id: string, last_number: int, mode: string, counter_id: string|null, width: int|null}, 1: int}
     *
     * @throws InvalidArgumentException with a translated reason
     */
    private function locate(Device $device, Counter $counter, string $docType, int $year, string $number): array
    {
        $prefixes = $this->db->connection()->table('document_series')
            ->where('company_id', $counter->branch->company_id)
            ->where('doc_type', $docType)
            ->where('financial_year', $year)
            ->where('counter_id', $counter->id)
            ->where('mode', 'device')
            ->pluck('prefix')
            ->map(fn (mixed $prefix): string => (string) $prefix)
            ->all();
        $prefixes[] = $this->prefixFor($counter, $docType, $year)[0];
        $series = null;
        $seq = 0;

        foreach (array_unique($prefixes) as $prefix) {
            $tail = str_starts_with($number, $prefix) ? substr($number, strlen($prefix)) : '';

            if ($tail === '' || preg_match('/^[0-9]{1,10}$/', $tail) !== 1 || (int) $tail < 1) {
                continue;
            }

            $seq = (int) $tail;
            $series = $this->deviceSeries($counter, $docType, $year, $prefix, self::widthOf($number, $prefix, $seq));

            break;
        }

        if ($series === null) {
            throw new InvalidArgumentException((string) __('The number :number isn’t in counter :counter’s series for the bill’s financial year.', ['number' => $number, 'counter' => $counter->name]));
        }

        $handover = CounterHandover::query()
            ->where('device_id', $device->id)
            ->where('doc_type', $docType)
            ->where('series_id', $series['id'])
            ->first();

        if ($handover !== null && $seq > $handover->cutoff) {
            throw new InvalidArgumentException((string) __('Numbers after the last one recorded at the handover belong to the counter’s new device. Choose a missing number up to that one.'));
        }

        if ($handover === null && $device->isActive() && $seq > $series['last_number']) {
            throw new InvalidArgumentException((string) __('The counter’s device will still print numbers after the last one recorded. Choose a missing number.'));
        }

        return [$series, $seq];
    }

    /** Tells the Admins once, when a counter series passes 90% of its highest number. */
    private function tellIfNearlyFull(Counter $counter, string $docType, string $prefix, int $width, int $before, int $after): void
    {
        $highest = self::highest($width);
        // The first running number at or above 90%: 90000 for 99999.
        $threshold = intdiv(self::NEARLY_FULL_TENTHS * $highest + 9, 10);

        if ($before >= $threshold || $after < $threshold) {
            return;
        }

        $this->notices->toAdmins(Notices::NUMBERS_NEARLY_FULL, [
            'counter' => $counter->name,
            'doc_type' => $docType,
            'number' => $prefix.str_pad((string) $after, $width, '0', STR_PAD_LEFT),
            'highest' => $prefix.$highest,
        ]);
    }

    /** Whether $prefix is $counter's for another financial year. */
    private function isAnotherYears(Counter $counter, string $docType, int $year, string $prefix): bool
    {
        foreach ([$year - 1, $year + 1] as $other) {
            if ($this->prefixFor($counter, $docType, $other)[0] === $prefix) {
                return true;
            }
        }

        return $this->db->connection()->selectOne(
            'SELECT 1 AS found FROM public.document_series WHERE company_id = ? AND doc_type = ? AND counter_id = ? AND prefix = ? AND financial_year <> ?',
            [$counter->branch->company_id, $docType, $counter->id, $prefix, $year],
        ) !== null;
    }
}
