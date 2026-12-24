<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Sales\ReturnMath;
use App\Support\Rupees;

/**
 * Whether a counter app's printed credit note adds up among itself (ADR
 * 0044 amendment), as DeviceBillFigureCheck does for a bill. Pure: no
 * queries. A note that doesn't add up is held as figures_inconsistent; an
 * Admin may accept it, and it posts as printed with the gap to Round-off,
 * unless an amount is one the books can't hold (blocking()).
 */
final class DeviceNoteFigureCheck
{
    /**
     * Every way the printed figures fail to add up; empty when they do.
     *
     * @param  bool  $interState  the bill's
     * @return list<string> translated
     */
    public static function problems(DeviceNoteData $note, bool $interState): array
    {
        $problems = self::blocking($note, $interState);
        $sum = 0;

        foreach ($note->lines as $line) {
            $sum += $line->totalPaise;

            if ($line->totalPaise !== $line->taxablePaise + $line->taxPaise()) {
                $problems[] = (string) __('Line :line: its total isn’t its taxable value and tax.', ['line' => $line->lineNo]);
            }
        }

        if ($sum + $note->roundOffPaise !== $note->totalPaise) {
            $problems[] = (string) __('The lines and round-off come to ₹:sum, but the credit note’s total is ₹:total.', [
                'sum' => Rupees::fromPaise($sum + $note->roundOffPaise),
                'total' => Rupees::fromPaise($note->totalPaise),
            ]);
        }

        if (abs($note->roundOffPaise) > ReturnMath::MAX_ROUND_OFF) {
            $problems[] = (string) __('The round-off of ₹:amount is more than its rounding allows.', ['amount' => Rupees::fromPaise(abs($note->roundOffPaise))]);
        }

        if ($note->refundedPaise() !== $note->totalPaise) {
            $problems[] = self::refundsProblem($note);
        }

        return $problems;
    }

    /**
     * What stops even an accepted posting: tax on a note that printed GST
     * as not reduced, tax not split as the bill's place of supply needs,
     * or discounts above a line's value.
     *
     * @return list<string> translated
     */
    public static function blocking(DeviceNoteData $note, bool $interState): array
    {
        $problems = [];

        if (! $note->gstReduced && $note->taxPaise() !== 0) {
            $problems[] = (string) __('The credit note carries tax, but printed GST as not reduced.');
        }

        foreach ($note->lines as $line) {
            if ($line->cgstPaise !== $line->sgstPaise || ($interState ? $line->cgstPaise !== 0 : $line->igstPaise !== 0)) {
                $problems[] = (string) __('Line :line: its tax isn’t split as the place of supply needs.', ['line' => $line->lineNo]);
            }

            if ($line->lineDiscountPaise + $line->billDiscountPaise > $line->grossPaise) {
                $problems[] = (string) __('Line :line: its discounts are more than its value.', ['line' => $line->lineNo]);
            }
        }

        return $problems;
    }

    /** The refunds don't come to the note's total. */
    public static function refundsProblem(DeviceNoteData $note): string
    {
        return (string) __('The refunds come to ₹:paid, but the credit note’s total is ₹:total.', [
            'paid' => Rupees::fromPaise($note->refundedPaise()),
            'total' => Rupees::fromPaise($note->totalPaise),
        ]);
    }
}
