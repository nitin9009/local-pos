<?php

declare(strict_types=1);

namespace App\Http\Controllers\Devices;

use App\Devices\CounterHandovers;
use App\Devices\CounterService;
use App\Devices\DeviceAuthorization;
use App\Devices\DeviceEnrolments;
use App\Devices\DeviceService;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\CounterHandover;
use App\Models\Device;
use App\Models\User;
use App\Settings\DocumentNumbering;
use App\Settings\SeriesFormat;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Counters and devices (ADR 0022): add counters, create sign-up codes, and
 * approve, reject or revoke devices. The route needs devices.manage
 * somewhere; the page lists only branches where the user holds it, and
 * every change is checked again against the branch concerned.
 */
final class DevicesController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly DeviceAuthorization $authorization,
        private readonly CounterService $counters,
        private readonly DeviceEnrolments $enrolments,
        private readonly DeviceService $devices,
        private readonly CounterHandovers $handovers,
        private readonly DocumentNumbering $numbering,
    ) {}

    /**
     * A fixed number of queries, however many counters and devices.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $branches = $this->authorization->manageableBranches($user);
        $branchIds = array_map(fn (Branch $branch): string => $branch->id, $branches);

        $counters = Counter::query()
            ->whereIn('branch_id', $branchIds)
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'branch_id', 'name', 'code']);

        $devices = Device::query()
            ->whereIn('branch_id', $branchIds)
            ->with(['counter:id,tenant_id,branch_id,name,code', 'branch:id,tenant_id,company_id,name,code', 'approver:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Replaced counter PCs whose last numbers an Admin hasn't recorded
        // yet (ADR 0037): their counter can't approve a new device until then.
        $replaced = $devices->filter(fn (Device $device): bool => $device->kind === Device::KIND_COUNTER && $device->status === Device::STATUS_REVOKED && $device->approved_at !== null);
        $handedOver = $replaced->isEmpty() ? [] : CounterHandover::query()->whereIn('device_id', $replaced->modelKeys())->distinct()->pluck('device_id')->all();
        $awaiting = $replaced->reject(fn (Device $device): bool => in_array($device->id, $handedOver, true))->keyBy('id');

        return Inertia::render('devices/index', [
            'branches' => array_map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name], $branches),
            'counters' => $counters->map(fn (Counter $counter): array => [
                'id' => $counter->id,
                'branch_id' => $counter->branch_id,
                'name' => $counter->name,
                'code' => $counter->code,
                'devices_in_use' => $devices->where('counter_id', $counter->id)
                    ->whereIn('status', [Device::STATUS_ACTIVE, Device::STATUS_PENDING])
                    ->count(),
            ])->values()->all(),
            'devices' => $devices->map(fn (Device $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'status' => $device->status,
                'branch' => $device->branch->name,
                'counter' => $device->counter?->name,
                // Not for a pending device: the approver must read it off the PC itself.
                'fingerprint' => $device->isPending() ? null : $device->formattedFingerprint(),
                'app_version' => $device->app_version,
                'key_protection' => $device->key_protection,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'signed_up_at' => $device->created_at?->toIso8601String(),
                'approved_by' => $device->approver?->name,
                'reason' => $device->revocation_reason ?? $device->rejection_reason,
                'awaits_handover' => $awaiting->has($device->id),
                'handover' => $awaiting->has($device->id) ? $this->handoverForm($user, $device) : null,
            ])->values()->all(),
            'confirmLength' => DeviceService::CONFIRM_LENGTH,
        ]);
    }

    public function storeCounter(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'branch_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:100'],
            // Optional: C1, C2, … across the company otherwise (ADR 0025).
            'code' => ['nullable', 'string', 'max:5'],
        ]);

        $branch = Branch::query()->findOrFail((string) $input['branch_id']);

        return $this->attempt(fn () => $this->counters->create($user, $branch, (string) $input['name'], isset($input['code']) ? (string) $input['code'] : null), __('Counter added.'));
    }

    /**
     * The name, and the code that appears in invoice numbers (ADR 0025).
     */
    public function renameCounter(Request $request, #[CurrentUser] User $user, string $counter): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:5'],
        ]);
        $found = $this->counter($counter);

        return $this->attempt(fn () => DB::transaction(function () use ($user, $found, $input): void {
            $this->counters->rename($user, $found, (string) $input['name']);

            if (isset($input['code']) && $input['code'] !== '') {
                $this->counters->changeCode($user, $found, (string) $input['code']);
            }
        }), __('Counter saved.'));
    }

    public function archiveCounter(#[CurrentUser] User $user, string $counter): RedirectResponse
    {
        return $this->attempt(fn () => $this->counters->archive($user, $this->counter($counter)), __('Counter archived.'));
    }

    /**
     * The code is shown once, on the page this redirects to, and never
     * stored in plain text.
     */
    public function createCode(#[CurrentUser] User $user, string $counter): RedirectResponse
    {
        $found = $this->counter($counter);

        try {
            $issued = $this->enrolments->createCode($user, $found);
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['devices' => $e->getMessage()]);
        }

        Inertia::flash('enrolment', [
            'counter_id' => $found->id,
            'counter' => $found->name,
            'code' => $issued['code'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ]);

        return back();
    }

    public function approve(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $typed = (string) $request->validate(['fingerprint_start' => ['required', 'string', 'max:20']])['fingerprint_start'];

        return $this->attempt(fn () => $this->devices->approve($user, $this->device($device), $typed), __('Device approved. It can now sign in.'));
    }

    public function reject(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->devices->reject($user, $this->device($device), $reason), __('Device rejected. The change is in the audit log.'));
    }

    public function revoke(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        return $this->attempt(fn () => $this->devices->revoke($user, $this->device($device), $reason), __('Device revoked. It is signed out now.'));
    }

    /**
     * The last numbers a replaced counter PC printed, from its receipts, or
     * "nothing is missing" (ADR 0037). Only an Admin may record them.
     */
    public function handover(Request $request, #[CurrentUser] User $user, string $device): RedirectResponse
    {
        $input = $request->validate([
            'last_invoice' => ['nullable', 'string', 'max:16'],
            'last_credit_note' => ['nullable', 'string', 'max:16'],
            'nothing_missing' => ['boolean'],
        ]);

        return $this->attemptChange(fn () => $this->handovers->record($user, $this->device($device), [
            'sales_invoice' => isset($input['last_invoice']) ? (string) $input['last_invoice'] : null,
            'credit_note' => isset($input['last_credit_note']) ? (string) $input['last_credit_note'] : null,
        ], (bool) ($input['nothing_missing'] ?? false)), __('Last numbers recorded. The counter can approve its new device now.'), 'devices');
    }

    /**
     * What the handover form needs: the first number of each series, as an
     * example of the format. Null for someone who may not record it.
     *
     * @return array{invoice_example: string, credit_note_example: string}|null
     */
    private function handoverForm(User $user, Device $device): ?array
    {
        $counter = $device->counter;

        if ($counter === null || ! $this->handovers->canRecord($user, $device->branch)) {
            return null;
        }

        $counter->setRelation('branch', $device->branch);
        $year = SeriesFormat::yearOf(TaxRates::today());
        $example = function (string $docType) use ($counter, $year): string {
            [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);

            return $prefix.str_pad('1', $width, '0', STR_PAD_LEFT);
        };

        return ['invoice_example' => $example('sales_invoice'), 'credit_note_example' => $example('credit_note')];
    }

    /** Row-level security keeps these to the current business. */
    private function counter(string $id): Counter
    {
        return Counter::query()->with('branch')->findOrFail($id);
    }

    private function device(string $id): Device
    {
        return Device::query()->with(['branch', 'counter'])->findOrFail($id);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        try {
            $change();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            // The services give translated reasons (ADR 0019).
            return back()->withErrors(['devices' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
