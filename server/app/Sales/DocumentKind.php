<?php

declare(strict_types=1);

namespace App\Sales;

use InvalidArgumentException;

/**
 * Which document a sale is, by its lines' tax kinds (CGST Rules 46, 46A
 * and 49), for a registered supplier and a buyer who isn't registered:
 *
 *  - every line taxable → a tax invoice (Rule 46);
 *  - every line exempt, nil-rated or non-GST → a bill of supply (Rule 49);
 *  - both → an invoice-cum-bill of supply (Rule 46A).
 *
 * Pure: the counter app (A4) works it out the same way, from
 * tests/Fixtures/document-kind.json. A registered buyer with mixed lines
 * is W2's to decide (ADR 0035 §9): Rule 46A is for unregistered buyers.
 */
final class DocumentKind
{
    public const TAX_INVOICE = 'tax_invoice';

    public const BILL_OF_SUPPLY = 'bill_of_supply';

    public const INVOICE_CUM_BILL_OF_SUPPLY = 'invoice_cum_bill_of_supply';

    /** The tax rate kinds that charge no GST: exempt supplies, s.2(47). */
    public const NOT_TAXED = ['exempt', 'nil_rated', 'non_gst'];

    /**
     * @param  list<string>  $taxKinds  each line's TaxRate kind
     */
    public static function of(array $taxKinds): string
    {
        if ($taxKinds === []) {
            throw new InvalidArgumentException('A bill has at least one line.');
        }

        $taxed = false;
        $notTaxed = false;

        foreach ($taxKinds as $kind) {
            if ($kind === 'taxable') {
                $taxed = true;
            } elseif (in_array($kind, self::NOT_TAXED, true)) {
                $notTaxed = true;
            } else {
                throw new InvalidArgumentException("Unknown tax kind: {$kind}");
            }
        }

        return match (true) {
            $taxed && $notTaxed => self::INVOICE_CUM_BILL_OF_SUPPLY,
            $taxed => self::TAX_INVOICE,
            default => self::BILL_OF_SUPPLY,
        };
    }
}
