<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\WebCounters;
use App\Models\Counter;
use App\Models\User;
use App\Sales\Buyer;
use App\Sales\Discount;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Tax\TaxRates;

/**
 * A bill as the web counter sends it: the lines, the discounts and the
 * buyer typed for Rule 46(f). The sale's preview and save, and the new bill
 * of an exchange (W2b-2, under "sale."), all read it here.
 */
final readonly class SaleInput
{
    public function __construct(private WebCounters $webCounters) {}

    /**
     * The rules for a bill's lines, discounts, customer and buyer, each
     * under $prefix ("sale." in an exchange).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [
            'lines' => ['present', 'array', 'max:'.InvoiceBuilder::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'max:20'],
            'lines.*.pack_id' => ['nullable', 'uuid'],
            'lines.*.discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'bill_discount_basis_points' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'bill_discount_paise' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'party_id' => ['nullable', 'uuid'],
            'buyer' => ['nullable', 'array'],
            'buyer.name' => ['nullable', 'string', 'max:200'],
            'buyer.address' => ['nullable', 'string', 'max:500'],
            'buyer.delivery_address' => ['nullable', 'string', 'max:500'],
            'buyer.state_code' => ['nullable', 'string', 'size:2'],
        ];

        return $prefix === '' ? $rules : array_combine(array_map(fn (string $key): string => $prefix.$key, array_keys($rules)), array_values($rules));
    }

    /**
     * The bill as asked for, dated today in India, with the user's discount
     * limit at the counter.
     *
     * @param  array<string, mixed>  $input  validated by rules()
     */
    public function request(string $id, User $user, Counter $counter, array $input, ?string $partyId): InvoiceRequest
    {
        /** @var list<array<string, mixed>> $asked */
        $asked = array_values((array) $input['lines']);

        return new InvoiceRequest(
            id: $id,
            counter: $counter,
            documentDate: TaxRates::today()->toDateString(),
            lines: array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(
                variantId: strtolower((string) $line['variant_id']),
                quantity: (string) $line['quantity'],
                packId: isset($line['pack_id']) ? strtolower((string) $line['pack_id']) : null,
                discount: self::discount($line['discount_basis_points'] ?? null, $line['discount_paise'] ?? null),
            ), $asked),
            maxDiscountBasisPoints: $this->webCounters->maxDiscount($user, $counter),
            partyId: $partyId,
            billDiscount: self::discount($input['bill_discount_basis_points'] ?? null, $input['bill_discount_paise'] ?? null),
            buyer: self::buyer($input['buyer'] ?? null),
        );
    }

    /** What was typed of the buyer, or null with nothing typed. */
    private static function buyer(mixed $typed): ?Buyer
    {
        if (! is_array($typed)) {
            return null;
        }

        $text = fn (string $key): ?string => isset($typed[$key]) && is_string($typed[$key]) ? $typed[$key] : null;
        $buyer = new Buyer($text('name'), $text('address'), $text('delivery_address'), $text('state_code'));

        return $buyer->isEmpty() ? null : $buyer;
    }

    private static function discount(mixed $basisPoints, mixed $paise): ?Discount
    {
        return match (true) {
            is_numeric($basisPoints) && (int) $basisPoints > 0 => Discount::percent((int) $basisPoints),
            is_numeric($paise) && (int) $paise > 0 => Discount::amount((int) $paise),
            default => null,
        };
    }
}
