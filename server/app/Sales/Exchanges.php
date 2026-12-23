<?php

declare(strict_types=1);

namespace App\Sales;

use Illuminate\Database\DatabaseManager;

/**
 * Exchanges whose two halves don't meet (ADR 0041 §7), for books:check:
 * Exchange adjustments must net to nil per exchange, across the credit
 * note's voucher and its new bill's; and each company's account to nil
 * overall. The database makes the two documents' amounts equal at commit,
 * so anything found here reached the books another way. Read only, in the
 * current business; parties are never named.
 */
final readonly class Exchanges
{
    public function __construct(private DatabaseManager $db) {}

    /**
     * @return list<array{company_id: string, credit_note_id: string|null, net_paise: int, vouchers: int}> one per exchange that doesn't net to nil or lacks a voucher, then one per company whose account doesn't (credit_note_id null)
     */
    public function unsettled(): array
    {
        $sources = <<<'SQL'
            v.company_id = x.company_id AND v.action = 'post' AND (
                (v.source_type = 'sales_credit_note' AND v.source_id = x.credit_note_id)
                OR (v.source_type = 'sales_invoice' AND v.source_id IN (
                    SELECT p.invoice_id FROM public.sales_invoice_payments p
                    WHERE p.tenant_id = x.tenant_id AND p.credit_note_id = x.credit_note_id
                ))
            )
            SQL;

        $exchanges = $this->db->connection()->select(<<<SQL
            SELECT x.company_id, x.credit_note_id,
                (SELECT coalesce(sum(l.debit_paise - l.credit_paise), 0)
                 FROM public.voucher_lines l
                 JOIN public.vouchers v ON v.tenant_id = l.tenant_id AND v.id = l.voucher_id
                 JOIN public.accounts a ON a.tenant_id = l.tenant_id AND a.id = l.account_id
                 WHERE a.system_key = 'exchange_clearing' AND {$sources}) AS net_paise,
                (SELECT count(*) FROM public.vouchers v WHERE {$sources}) AS vouchers
            FROM (
                SELECT DISTINCT n.tenant_id, n.company_id, n.id AS credit_note_id
                FROM public.sales_credit_notes n
                JOIN public.sales_credit_note_refunds r ON r.tenant_id = n.tenant_id AND r.credit_note_id = n.id
                WHERE r.mode = 'exchange'
            ) x
            ORDER BY x.company_id, x.credit_note_id
            SQL);

        $companies = $this->db->connection()->select(<<<'SQL'
            SELECT a.company_id, coalesce(sum(l.debit_paise - l.credit_paise), 0) AS net_paise
            FROM public.accounts a
            JOIN public.voucher_lines l ON l.tenant_id = a.tenant_id AND l.account_id = a.id
            WHERE a.system_key = 'exchange_clearing'
            GROUP BY a.company_id
            HAVING coalesce(sum(l.debit_paise - l.credit_paise), 0) <> 0
            ORDER BY a.company_id
            SQL);

        $found = [];

        foreach ($exchanges as $row) {
            $row = (array) $row;

            if ((int) $row['net_paise'] !== 0 || (int) $row['vouchers'] !== 2) {
                $found[] = ['company_id' => (string) $row['company_id'], 'credit_note_id' => (string) $row['credit_note_id'], 'net_paise' => (int) $row['net_paise'], 'vouchers' => (int) $row['vouchers']];
            }
        }

        foreach ($companies as $row) {
            $row = (array) $row;
            $found[] = ['company_id' => (string) $row['company_id'], 'credit_note_id' => null, 'net_paise' => (int) $row['net_paise'], 'vouchers' => 0];
        }

        return $found;
    }
}
