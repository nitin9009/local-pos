<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Branch;
use App\Models\Company;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Settings\Settings;

/**
 * The shop's details a bill or credit note prints (CGST Rules 46(a) and
 * 53(1A)(a)): the trade name, the legal name, the branch's address and the
 * signatory (ADR 0043, S8). Today's come from the company and the
 * settings; a document saved since S8 keeps those it was issued with, so
 * a copy printed later shows them as issued. An older document has none
 * kept and prints today's, marked `as_of_today`.
 */
final readonly class ShopDetails
{
    public function __construct(private Settings $settings) {}

    /**
     * Today's details at $branch.
     *
     * @return array{name: string, legal_name: string, address: string, signatory: string}
     */
    public function current(Company $company, Branch $branch): array
    {
        $shown = trim((string) $this->settings->get('business.display_name', $company));

        return [
            'name' => $shown !== '' ? $shown : $company->name,
            'legal_name' => $company->legal_name ?? $company->name,
            'address' => trim((string) $this->settings->get('business.address', $branch)),
            'signatory' => trim((string) $this->settings->get('business.signatory_name', $branch)),
        ];
    }

    /**
     * The columns a document saves them in.
     *
     * @return array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}
     */
    public function columns(Company $company, Branch $branch): array
    {
        $details = $this->current($company, $branch);

        return [
            'shop_name' => $details['name'],
            'shop_legal_name' => $details['legal_name'],
            'shop_address' => $details['address'],
            'signatory_name' => $details['signatory'],
        ];
    }

    /**
     * The details $document was issued with; today's, marked, if it kept
     * none (saved before S8). $company and $branch are the document's.
     *
     * @return array{name: string, legal_name: string, address: string, signatory: string, as_of_today: bool}
     */
    public function of(SalesInvoice|SalesCreditNote $document, Company $company, Branch $branch): array
    {
        if ($document->shop_name === null) {
            return [...$this->current($company, $branch), 'as_of_today' => true];
        }

        return [
            'name' => $document->shop_name,
            'legal_name' => $document->shop_legal_name ?? $document->shop_name,
            'address' => $document->shop_address ?? '',
            'signatory' => $document->signatory_name ?? '',
            'as_of_today' => false,
        ];
    }
}
