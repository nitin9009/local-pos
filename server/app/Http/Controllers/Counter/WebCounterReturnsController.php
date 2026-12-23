<?php

declare(strict_types=1);

namespace App\Http\Controllers\Counter;

use App\Counter\ReturnBills;
use App\Counter\WebCounterReturns;
use App\Http\Controllers\Controller;
use App\Models\Counter;
use App\Models\User;
use App\Sales\CreditNoteDocument;
use App\Sales\Refund;
use App\Sales\ReturnRequest;
use App\Sales\ReturnRequestLine;
use App\Sales\SalesReturns;
use App\Support\FieldErrors;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
 * Behind `can:sales.return` (held somewhere); each action checks the
 * counter: a web counter in use, covered by the user's sales.return.
 */
final class WebCounterReturnsController extends Controller
{
    public function __construct(private readonly WebCounterReturns $returns) {}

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

    private function counterFor(User $user, string $id): Counter
    {
        $counter = Counter::query()->with('branch.company')->find($id);

        abort_if($counter === null || ! $this->returns->mayReturn($user, $counter), 403);

        return $counter;
    }
}
