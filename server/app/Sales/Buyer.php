<?php

declare(strict_types=1);

namespace App\Sales;

/**
 * The buyer's details as typed on a bill (ADR 0035 §13, CGST Rule 46(f)):
 * kept on the invoice only, never as a customer. With a customer chosen,
 * the name is the customer's, and a typed address replaces theirs on this
 * bill only. Blank parts are null.
 */
final readonly class Buyer
{
    public ?string $name;

    public ?string $address;

    public ?string $deliveryAddress;

    public ?string $stateCode;

    public function __construct(?string $name, ?string $address, ?string $deliveryAddress, ?string $stateCode)
    {
        $this->name = self::blank($name);
        $this->address = self::blank($address);
        $this->deliveryAddress = self::blank($deliveryAddress);
        $this->stateCode = self::blank($stateCode);
    }

    public function isEmpty(): bool
    {
        return $this->name === null && $this->address === null && $this->deliveryAddress === null && $this->stateCode === null;
    }

    private static function blank(?string $text): ?string
    {
        $text = $text === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : $text;
    }
}
