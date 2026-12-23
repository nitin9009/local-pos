<?php

declare(strict_types=1);

namespace App\Sales;

use App\Support\FieldErrors;

/**
 * Cash of ₹2,00,000 or more is never taken from one person for one bill
 * at the web counter (ADR 0042 amendment, S5-2): Income-tax Act 1961
 * s.269ST, whose penalty (s.271DA) equals the amount taken. The matching
 * section of the Income-tax Act, 2025 is a question for the CA.
 *
 * Checked on a bill's cash payment, the cash part of a split, and the
 * cash an exchange's customer pays. Not yet across a customer's bills in
 * one day, nor on what a counter's device printed (never refused, ADR
 * 0039). The counter's screens run the same rule (CASH_RECEIPT_LIMIT_PAISE
 * in packages/ui).
 */
final class CashReceiptLimit
{
    /** ₹2,00,000. */
    public const LIMIT_PAISE = 20_000_000;

    /**
     * @param  list<Payment>  $payments
     *
     * @throws FieldErrors under payments
     */
    public static function check(array $payments): void
    {
        $cash = 0;

        foreach ($payments as $payment) {
            if ($payment->mode === 'cash') {
                $cash += $payment->amountPaise;
            }
        }

        if ($cash >= self::LIMIT_PAISE) {
            throw FieldErrors::of('payments', self::reason());
        }
    }

    public static function reason(): string
    {
        return (string) __('Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.');
    }
}
