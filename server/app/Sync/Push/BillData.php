<?php

declare(strict_types=1);

namespace App\Sync\Push;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What the server reads of a pushed bill or credit note on receipt (ADR
 * 0039): its UUID, the number it printed (prefix and running number) and
 * its date. A credit note also names the bill it returns, and an
 * exchange's note carries the new bill it settles, with that bill's own
 * number, as one entry (ADR 0044 amendment). The rest is kept as
 * received for the poster.
 */
final readonly class BillData
{
    /** What an exchange's new bill may be. */
    public const EXCHANGE_TYPES = ['sales_invoice', 'bill_of_supply'];

    private function __construct(
        public string $id,
        public string $number,
        public string $prefix,
        public int $runningNumber,
        public CarbonImmutable $date,
        /** A credit note's bill: a web bill's ID or a device's. */
        public ?string $invoiceId = null,
        /** An exchange's new bill, dated with its note. */
        public ?self $exchange = null,
        /** The new bill's document type: sales_invoice or bill_of_supply. */
        public ?string $exchangeType = null,
        /** The shift it was printed in, as the device sent it (S7b-3a); a malformed one is left out, never refused. */
        public ?string $shiftId = null,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function from(array $data): self
    {
        $id = $data['id'] ?? null;
        $number = $data['number'] ?? null;
        $prefix = $data['prefix'] ?? null;
        $running = $data['running_number'] ?? null;
        $date = $data['date'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)) {
            throw new InvalidArgumentException((string) __('The bill needs a UUID as its ID.'));
        }

        if (! is_string($number) || $number === '' || strlen($number) > 16 || ! is_string($prefix) || $prefix === '' || ! is_int($running) || $running < 1) {
            throw new InvalidArgumentException((string) __('The bill needs its number, the number’s prefix and its running number.'));
        }

        $parsed = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $date) : null;

        if (! $parsed instanceof CarbonImmutable || $parsed->toDateString() !== $date) {
            throw new InvalidArgumentException((string) __('The bill needs its date, as YYYY-MM-DD.'));
        }

        $invoiceId = $data['invoice_id'] ?? null;

        if ($invoiceId !== null && (! is_string($invoiceId) || ! Str::isUuid($invoiceId))) {
            throw new InvalidArgumentException((string) __('The credit note names its bill by the bill’s UUID.'));
        }

        $exchange = null;
        $exchangeType = null;

        if (array_key_exists('exchange', $data) && $data['exchange'] !== null) {
            $new = $data['exchange'];
            $exchangeType = is_array($new) ? ($new['doc_type'] ?? null) : null;

            if (! is_array($new) || ! is_string($exchangeType) || ! in_array($exchangeType, self::EXCHANGE_TYPES, true)) {
                throw new InvalidArgumentException((string) __('An exchange’s new bill needs its document type: a tax invoice or a bill of supply.'));
            }

            $exchange = self::from($new);

            if ($exchange->date->toDateString() !== $date || $exchange->id === strtolower($id) || $exchange->exchange !== null) {
                throw new InvalidArgumentException((string) __('An exchange’s new bill has its own UUID and the credit note’s date.'));
            }
        }

        $shiftId = $data['shift_id'] ?? null;

        return new self(
            strtolower($id), $number, $prefix, $running, $parsed, $invoiceId === null ? null : strtolower($invoiceId), $exchange, $exchangeType,
            is_string($shiftId) && Str::isUuid($shiftId) ? strtolower($shiftId) : null,
        );
    }
}
