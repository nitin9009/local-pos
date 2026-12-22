<?php

declare(strict_types=1);

namespace App\Sync\Push;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What the server reads of a pushed bill or credit note before S3 (ADR
 * 0039): its UUID, the number it printed (prefix and running number) and
 * its date. The rest is kept as received for the poster.
 */
final readonly class BillData
{
    private function __construct(
        public string $id,
        public string $number,
        public string $prefix,
        public int $runningNumber,
        public CarbonImmutable $date,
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

        return new self(strtolower($id), $number, $prefix, $running, $parsed);
    }
}
