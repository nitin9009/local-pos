<?php

declare(strict_types=1);

namespace App\Stock;

/**
 * Why stock is adjusted (ADR 0032). Every reason but "found" takes stock
 * out, against the built-in Stock written off account; "found" brings it
 * in, against Stock found.
 *
 * itc: whether input tax credit on the goods may need reversing. CGST Act
 * s.17(5)(h) blocks credit on goods lost, stolen, destroyed, written off,
 * or given away as gifts or free samples, so every reason out says so.
 * Nothing is worked out yet: there are no purchase records to work it
 * from. The voucher says to check with a CA; the amount comes with the
 * GST module.
 *
 * A key is stored with each adjustment: never rename or remove one.
 */
final class AdjustmentReasons
{
    /** key => [label, direction, itc] */
    public const REASONS = [
        'damage' => ['Damaged', 'out', true],
        'expiry' => ['Past its expiry date', 'out', true],
        'shortage' => ['Short in a count', 'out', true],
        'theft' => ['Stolen', 'out', true],
        'gift_sample' => ['Given as a gift or free sample', 'out', true],
        'other' => ['Other (say why)', 'out', true],
        'found' => ['Found extra in a count', 'in', false],
    ];

    /** The reason that needs a note. */
    public const NEEDS_NOTE = 'other';

    public static function exists(string $reason): bool
    {
        return isset(self::REASONS[$reason]);
    }

    public static function isOut(string $reason): bool
    {
        return (self::REASONS[$reason][1] ?? 'out') === 'out';
    }

    public static function itc(string $reason): bool
    {
        return self::REASONS[$reason][2] ?? true;
    }

    /** In the reader's language. */
    public static function label(string $reason): string
    {
        return isset(self::REASONS[$reason]) ? (string) __(self::REASONS[$reason][0]) : $reason;
    }

    /**
     * For a page: each reason with its label, direction and ITC flag.
     *
     * @return list<array{key: string, label: string, out: bool, itc: bool}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::REASONS as $key => [, $direction, $itc]) {
            $options[] = ['key' => $key, 'label' => self::label($key), 'out' => $direction === 'out', 'itc' => $itc];
        }

        return $options;
    }
}
