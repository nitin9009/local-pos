<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\ReceiptBill;
use App\Counter\ReturnBills;
use App\Counter\WebCounterReturns;
use App\Counter\WebCounters;
use App\Http\Controllers\Controller;
use App\Models\Counter;
use App\Models\GstState;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Sales\CreditNoteDocument;
use App\Sales\InvoiceBuilder;
use App\Sales\Payment;
use App\Sales\Refund;
use App\Sales\ReturnRequest;
use App\Sales\ReturnRequestLine;
use App\Sales\SalesReturns;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Returns at the web counter (W2b-1, ADR 0041), as JSON for the return
 * screen:
 *
 *  - bill(): the bill by its number, within the counter's company, with
 *    what is left of each line and what each mode may still refund.
 *  - preview(): the credit note as it would be saved now, read only
 *    (SalesReturns::preview: no lock, nothing written). Each answer echoes
 *    the request's sequence, so the screen ignores one that arrives late.
 *  - save(): saves, numbers and posts the note (WebCounterReturns), keyed by
 *    the UUID the browser made when the return started, refusing whatever
 *    the preview refuses; answers with the note as it prints.
 *
 *  - customer() and exchange() (W2b-2): the returned bill's customer, as
 *    the new bill of an exchange names them; and the exchange saved, the
 *    credit note and the new bill in one transaction, keyed by the note's
 *    UUID. An exchange makes a sale, so both need sales.bill at the counter
 *    as well as sales.return.
 *
 * Behind `can:sales.bill` and `can:sales.return` (held somewhere); each
 * action checks the counter: a web counter in use, covered by the user's
 * sales.return (and sales.bill for an exchange).
 */
final class WebCounterReturnsController extends Controller
{
    public function __construct(
        private readonly WebCounterReturns $returns,
        private readonly WebCounters $webCounters,
    ) {}

    public function bill(Request $request, #[CurrentUser] User $user, ReturnBills $bills): JsonResponse
    {
        $input = $request->validate([
            'counter' => ['required', 'uuid'],
            'number' => ['required', 'string', 'max:40'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter']);

        try {
            return response()->json(['bill' => $bills->find($counter, (string) $input['number'])]);
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }
    }

    public function preview(Request $request, #[CurrentUser] User $user, CreditNoteDocument $documents): JsonResponse
    {
        $input = $request->validate([
            ...self::returnRules(),
            'seq' => ['required', 'integer', 'min:0'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);
        $seq = (int) $input['seq'];

        if ($input['lines'] === []) {
            return response()->json(['seq' => $seq, 'note' => null]);
        }

        try {
            // Never saved, so any UUID will do.
            $draft = $this->returns->preview($user, self::returnRequest((string) Str::uuid7(), $counter, $input));
        } catch (FieldErrors $refused) {
            return response()->json(['seq' => $seq, 'errors' => $refused->errors], 422);
        }

        return response()->json(['seq' => $seq, 'note' => $documents->ofDraft($draft), 'refundable' => $draft->refundable]);
    }

    public function save(Request $request, #[CurrentUser] User $user, CreditNoteDocument $documents): JsonResponse
    {
        $input = $request->validate([
            ...self::returnRules(),
            'id' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'refunds' => ['present', 'array', 'max:'.SalesReturns::MAX_REFUNDS],
            'refunds.*.mode' => ['required', 'string', 'in:cash,upi,card,credit'],
            'refunds.*.amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter_id']);
        /** @var list<array{mode: string, amount_paise: int}> $asked */
        $asked = array_values($input['refunds']);
        $refunds = array_map(fn (array $refund): Refund => new Refund((string) $refund['mode'], (int) $refund['amount_paise']), $asked);

        try {
            $note = $this->returns->return($user, self::returnRequest(strtolower((string) $input['id']), $counter, $input), $refunds);
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json(['note' => ['id' => $note->id, ...$documents->of($note)]]);
    }

    /**
     * What the preview and the save both take: the counter, the bill and
     * what comes back of each line.
     *
     * @return array<string, list<mixed>>
     */
    private static function returnRules(): array
    {
        return [
            'counter_id' => ['required', 'uuid'],
            'invoice_id' => ['required', 'uuid'],
            'lines' => ['present', 'array', 'max:1000'],
            'lines.*.invoice_line_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'max:20'],
        ];
    }

    /**
     * The return as asked for, dated today in India.
     *
     * @param  array<string, mixed>  $input  validated by returnRules()
     */
    private static function returnRequest(string $id, Counter $counter, array $input): ReturnRequest
    {
        /** @var list<array<string, mixed>> $asked */
        $asked = array_values((array) $input['lines']);

        return new ReturnRequest(
            id: $id,
            counter: $counter,
            invoiceId: strtolower((string) $input['invoice_id']),
            documentDate: TaxRates::today()->toDateString(),
            lines: array_map(fn (array $line): ReturnRequestLine => new ReturnRequestLine(
                strtolower((string) $line['invoice_line_id']),
                (string) $line['quantity'],
            ), $asked),
        );
    }

    /**
     * The returned bill's customer, as the new bill of an exchange will name
     * them: their ID, name, GSTIN and state, which both documents print;
     * never their phone. Null for a walk-in's bill.
     */
    public function customer(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $input = $request->validate([
            'counter' => ['required', 'uuid'],
            'invoice' => ['required', 'uuid'],
        ]);
        $counter = $this->counterFor($user, (string) $input['counter'], exchange: true);
        $invoice = SalesInvoice::query()->where('company_id', $counter->branch->company_id)->find(strtolower((string) $input['invoice']), ['id', 'party_id']);
        abort_if($invoice === null, 404);
        $party = $invoice->party_id === null ? null : Party::query()->find($invoice->party_id, ['id', 'name', 'gstin', 'state_code']);

        return response()->json(['customer' => $party === null ? null : [
            'id' => $party->id,
            'name' => $party->name,
            'gstin' => $party->gstin,
            'phone' => null,
            'state' => ['code' => $party->state_code, 'name' => (string) (GstState::query()->whereKey($party->state_code)->value('name') ?? $party->state_code)],
        ]]);
    }

    /**
     * An exchange (W2b-2, ADR 0041 §9): the return and the new bill, the
     * balance refunded ($refunds) or paid ($payments) once, or neither when
     * they are even. `id` is the note's UUID, the exchange's one key, and
     * `bill_id` the new bill's, made with it. The new bill's customer is
     * the returned bill's, whatever is sent. Refusals come in one shape
     * (`exchangeErrors`), whether the form's rules or the save refused.
     */
    public function exchange(Request $request, #[CurrentUser] User $user, CreditNoteDocument $documents, SaleInput $sales): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            ...self::returnRules(),
            'id' => ['required', 'uuid'],
            'bill_id' => ['required', 'uuid', 'different:id'],
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'sale' => ['required', 'array'],
            ...SaleInput::rules('sale.'),
            'sale.lines' => ['required', 'array', 'min:1', 'max:'.InvoiceBuilder::MAX_LINES],
            'refunds' => ['present', 'array', 'max:'.SalesReturns::MAX_REFUNDS],
            'refunds.*.mode' => ['required', 'string', 'in:cash,upi,card,credit'],
            'refunds.*.amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payments' => ['present', 'array', 'max:20'],
            'payments.*.mode' => ['required', 'string', 'in:cash,upi,card,credit'],
            'payments.*.amount_paise' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payments.*.tendered_paise' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);

        if ($validator->fails()) {
            /** @var array<string, list<string>> $messages */
            $messages = $validator->errors()->messages();

            return response()->json(['errors' => self::exchangeErrors($messages)], 422);
        }

        $input = $validator->validated();
        $counter = $this->counterFor($user, (string) $input['counter_id'], exchange: true);

        if (trim((string) $counter->branch->company?->gstin) === '') {
            return response()->json(['errors' => ['counter_id' => (string) __('This business has no GSTIN, so it can\'t charge GST or issue a tax invoice. An Admin adds the GSTIN under Settings, in Business profile.')]], 422);
        }

        $invoiceId = strtolower((string) $input['invoice_id']);
        $partyId = SalesInvoice::query()->where('company_id', $counter->branch->company_id)->whereKey($invoiceId)->value('party_id');
        /** @var array<string, mixed> $sale */
        $sale = $input['sale'];
        /** @var list<array{mode: string, amount_paise: int}> $refunded */
        $refunded = array_values($input['refunds']);
        /** @var list<array{mode: string, amount_paise: int, tendered_paise?: int|null}> $paid */
        $paid = array_values($input['payments']);

        try {
            [$note, $invoice] = $this->returns->exchange(
                $user,
                self::returnRequest(strtolower((string) $input['id']), $counter, $input),
                $sales->request(strtolower((string) $input['bill_id']), $user, $counter, $sale, is_string($partyId) ? $partyId : null),
                array_map(fn (array $refund): Refund => new Refund((string) $refund['mode'], (int) $refund['amount_paise']), $refunded),
                array_map(fn (array $payment): Payment => new Payment(
                    (string) $payment['mode'],
                    (int) $payment['amount_paise'],
                    isset($payment['tendered_paise']) ? (int) $payment['tendered_paise'] : null,
                ), $paid),
            );
        } catch (FieldErrors $refused) {
            return response()->json(['errors' => $refused->errors], 422);
        }

        return response()->json([
            'note' => ['id' => $note->id, ...$documents->of($note)],
            'invoice' => ReceiptBill::saved($invoice),
        ]);
    }

    /**
     * An exchange's refusals by the form's rules, keyed as the save's are:
     * the new bill's by its own keys ("lines.0.quantity"), the return's
     * under "return.", the refunds and the payments as a whole.
     *
     * @param  array<string, list<string>>  $messages
     * @return array<string, string>
     */
    private static function exchangeErrors(array $messages): array
    {
        $errors = [];

        foreach ($messages as $field => $reasons) {
            $key = match (true) {
                $field === 'sale' => 'lines',
                str_starts_with($field, 'sale.') => substr($field, strlen('sale.')),
                str_starts_with($field, 'refunds') => 'refunds',
                str_starts_with($field, 'payments') => 'payments',
                $field === 'bill_id' => 'id',
                in_array($field, ['id', 'counter_id'], true) => $field,
                default => 'return.'.$field,
            };
            $errors[$key] ??= $reasons[0] ?? '';
        }

        return $errors;
    }

    private function counterFor(User $user, string $id, bool $exchange = false): Counter
    {
        $counter = Counter::query()->with('branch.company')->find($id);

        abort_if($counter === null || ! $this->returns->mayReturn($user, $counter), 403);
        // An exchange makes a sale: billing at this counter too.
        abort_if($exchange && ! $this->webCounters->mayBill($user, $counter), 403);

        return $counter;
    }
}
