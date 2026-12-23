<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Models\CounterShift;
use Illuminate\Database\DatabaseManager;

/**
 * Works out a shift's totals from its posted documents only (ADR 0042
 * §3): an invoice or credit note counts once its voucher is in the books.
 * A web counter's documents are posted as they are saved; a device's
 * (S7b) may wait. Four queries, each by `=` on the shift (ADR 0014).
 */
final readonly class ShiftFigures
{
    public function __construct(private DatabaseManager $db) {}

    public function of(CounterShift $shift): ShiftTotals
    {
        $connection = $this->db->connection();

        $paid = [];

        foreach ($connection->select(<<<'SQL'
            SELECT p.mode, sum(p.amount_paise) AS amount
            FROM public.sales_invoice_payments p
            JOIN public.sales_invoices i ON i.tenant_id = p.tenant_id AND i.id = p.invoice_id
            WHERE i.shift_id = ?
              AND EXISTS (
                  SELECT 1 FROM public.vouchers v
                  WHERE v.company_id = i.company_id AND v.source_type = 'sales_invoice' AND v.source_id = i.id AND v.action = 'post'
              )
            GROUP BY p.mode
            SQL, [$shift->id]) as $row) {
            $paid[(string) $row->mode] = (int) $row->amount;
        }

        $refunded = [];

        foreach ($connection->select(<<<'SQL'
            SELECT r.mode, sum(r.amount_paise) AS amount
            FROM public.sales_credit_note_refunds r
            JOIN public.sales_credit_notes n ON n.tenant_id = r.tenant_id AND n.id = r.credit_note_id
            WHERE n.shift_id = ?
              AND EXISTS (
                  SELECT 1 FROM public.vouchers v
                  WHERE v.company_id = n.company_id AND v.source_type = 'sales_credit_note' AND v.source_id = n.id AND v.action = 'post'
              )
            GROUP BY r.mode
            SQL, [$shift->id]) as $row) {
            $refunded[(string) $row->mode] = (int) $row->amount;
        }

        $documents = $connection->selectOne(<<<'SQL'
            SELECT
                (SELECT count(*) FROM public.sales_invoices i WHERE i.shift_id = :bills
                    AND EXISTS (SELECT 1 FROM public.vouchers v WHERE v.company_id = i.company_id AND v.source_type = 'sales_invoice' AND v.source_id = i.id AND v.action = 'post')) AS bill_count,
                (SELECT coalesce(sum(i.total_paise), 0) FROM public.sales_invoices i WHERE i.shift_id = :billed
                    AND EXISTS (SELECT 1 FROM public.vouchers v WHERE v.company_id = i.company_id AND v.source_type = 'sales_invoice' AND v.source_id = i.id AND v.action = 'post')) AS bills_paise,
                (SELECT count(*) FROM public.sales_credit_notes n WHERE n.shift_id = :notes
                    AND EXISTS (SELECT 1 FROM public.vouchers v WHERE v.company_id = n.company_id AND v.source_type = 'sales_credit_note' AND v.source_id = n.id AND v.action = 'post')) AS note_count,
                (SELECT coalesce(sum(n.total_paise), 0) FROM public.sales_credit_notes n WHERE n.shift_id = :noted
                    AND EXISTS (SELECT 1 FROM public.vouchers v WHERE v.company_id = n.company_id AND v.source_type = 'sales_credit_note' AND v.source_id = n.id AND v.action = 'post')) AS notes_paise,
                (SELECT count(DISTINCT r.credit_note_id) FROM public.sales_credit_note_refunds r
                    JOIN public.sales_credit_notes n ON n.tenant_id = r.tenant_id AND n.id = r.credit_note_id
                    WHERE n.shift_id = :exchanged AND r.mode = 'exchange') AS exchange_count
            SQL, ['bills' => $shift->id, 'billed' => $shift->id, 'notes' => $shift->id, 'noted' => $shift->id, 'exchanged' => $shift->id]);

        $moves = $connection->selectOne(<<<'SQL'
            SELECT coalesce(sum(amount_paise) FILTER (WHERE direction = 'in'), 0) AS cash_in,
                   coalesce(sum(amount_paise) FILTER (WHERE direction = 'out'), 0) AS cash_out
            FROM public.shift_cash_moves
            WHERE shift_id = ?
            SQL, [$shift->id]);

        return new ShiftTotals(
            $shift->float_paise,
            $paid,
            $refunded,
            (int) ($moves->cash_in ?? 0),
            (int) ($moves->cash_out ?? 0),
            (int) ($documents->bill_count ?? 0),
            (int) ($documents->bills_paise ?? 0),
            (int) ($documents->note_count ?? 0),
            (int) ($documents->notes_paise ?? 0),
            (int) ($documents->exchange_count ?? 0),
        );
    }
}
