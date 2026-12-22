<?php

declare(strict_types=1);

namespace App\Devices;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Counter;
use App\Models\Device;
use App\Models\DeviceEnrolment;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use LogicException;

/**
 * Signs devices up (ADR 0022).
 *
 * An Admin creates a one-time code for a counter; the device sends it with
 * its public key and becomes a pending device, which an Admin then
 * approves. Codes are stored only as SHA-256 hashes, last 15 minutes and
 * work once.
 */
final readonly class DeviceEnrolments
{
    /** No 0/O, 1/I/L: the code is read off one screen and typed on another. */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const CODE_LENGTH = 8;

    public const CODE_MINUTES = 15;

    public function __construct(
        private DeviceAuthorization $authorization,
        private TenantContext $tenants,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /**
     * A new sign-up code for $counter, returned once as ABCD-EFGH.
     *
     * @return array{code: string, expires_at: CarbonImmutable}
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function createCode(User $actor, Counter $counter): array
    {
        $this->authorization->assertCanManage($actor, $counter->branch);

        if ($counter->isArchived()) {
            throw new InvalidArgumentException((string) __('This counter is archived.'));
        }

        if ($counter->isWeb()) {
            throw new InvalidArgumentException((string) __('This is a web counter: it bills in the browser at /counter, without a PC to sign up. For the counter app, create a counter of that kind.'));
        }

        $tenantId = $this->tenants->id() ?? throw new LogicException('Sign-up codes need a tenant context.');
        $code = self::generateCode();
        $expiresAt = CarbonImmutable::now()->addMinutes(self::CODE_MINUTES);

        $this->db->connection()->transaction(function () use ($actor, $counter, $tenantId, $code, $expiresAt): void {
            $enrolment = new DeviceEnrolment;
            $enrolment->forceFill([
                'code_hash' => self::hash($code),
                'enrolment_tenant_id' => $tenantId,
                'counter_id' => $counter->id,
                'created_by' => $actor->id,
                'expires_at' => $expiresAt,
            ])->save();

            // Never the code: only that one exists, for which counter, until when.
            $this->audit->record('device.enrolment_created', $counter, null, [
                'enrolment_id' => $enrolment->id,
                'expires_at' => $expiresAt->toIso8601String(),
            ], RequestContext::fromRequest(request()), Actor::user($actor->id));
        });

        return ['code' => self::format($code), 'expires_at' => $expiresAt];
    }

    /**
     * Signs a device up as pending. Every failure that depends on the code
     * is the same DeviceRefused::enrolment(), so the answer reveals nothing.
     *
     * @throws DeviceRefused
     */
    public function enrol(string $code, DeviceKey $key, string $deviceId, string $name, ?string $appVersion, ?string $keyProtection = null): Device
    {
        $code = self::normalize($code);

        if (strlen($code) !== self::CODE_LENGTH) {
            throw DeviceRefused::enrolment();
        }

        // Only through the owner's function: the runtime user can't list codes (ADR 0022 amendment).
        $found = $this->db->connection()->selectOne(
            'SELECT enrolment_id, tenant_id, counter_id FROM public.platform_device_enrolment(?)',
            [self::hash($code)],
        );
        $row = is_object($found) ? (array) $found : [];
        $tenant = isset($row['tenant_id']) ? Tenant::query()->find((string) $row['tenant_id']) : null;

        if (! $tenant instanceof Tenant || $tenant->status !== Tenant::STATUS_ACTIVE) {
            throw DeviceRefused::enrolment();
        }

        $enrolmentId = (string) $row['enrolment_id'];
        $counterId = (string) $row['counter_id'];

        try {
            return $this->tenants->run($tenant, fn (): Device => $this->db->connection()->transaction(
                fn (): Device => $this->createPending($enrolmentId, $counterId, $key, $deviceId, $name, $appVersion, $keyProtection),
            ));
        } catch (QueryException $e) {
            // The device ID or key is already registered (23505): refuse like any other bad attempt.
            if ((string) $e->getCode() === '23505') {
                throw DeviceRefused::enrolment();
            }

            throw $e;
        }
    }

    /** Upper case, without spaces or dashes: "abcd efgh" and "ABCD-EFGH" are the same code. */
    public static function normalize(string $code): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    }

    /**
     * HMAC-SHA256 under the application key: a copy of the database alone
     * isn't enough to try all 31^8 codes offline.
     */
    public static function hash(string $normalizedCode): string
    {
        return hash_hmac('sha256', $normalizedCode, 'device-enrolment|'.config()->string('app.key'));
    }

    private function createPending(string $enrolmentId, string $counterId, DeviceKey $key, string $deviceId, string $name, ?string $appVersion, ?string $keyProtection): Device
    {
        $counter = Counter::query()->with('branch')->find($counterId);

        if ($counter === null || $counter->isArchived() || $counter->branch->archived_at !== null) {
            throw DeviceRefused::enrolment();
        }

        $device = new Device;
        $device->forceFill([
            'id' => $deviceId,
            'branch_id' => $counter->branch_id,
            'counter_id' => $counter->id,
            'kind' => Device::KIND_COUNTER,
            'name' => $name,
            'app_version' => $appVersion,
            'key_protection' => $keyProtection,
            'public_key' => $key->base64(),
            'key_fingerprint' => $key->fingerprint(),
            'status' => Device::STATUS_PENDING,
        ])->save();

        // Used up atomically, in this transaction: of two devices sending the
        // same code at once, one wins and the other's device row rolls back.
        $claimed = $this->db->connection()->selectOne(
            'SELECT public.platform_claim_device_enrolment(?, ?) AS claimed',
            [$enrolmentId, $device->id],
        );

        if (! is_object($claimed) || ((array) $claimed)['claimed'] !== true) {
            throw DeviceRefused::enrolment();
        }

        $this->audit->record('device.enrolled', $device, null, [
            'name' => $name,
            'counter_id' => $counter->id,
            'branch_id' => $counter->branch_id,
            'key_fingerprint' => $device->key_fingerprint,
            'app_version' => $appVersion,
            'key_protection' => $keyProtection,
            'enrolment_id' => $enrolmentId,
        ], RequestContext::fromRequest(request()), Actor::device($device->id));

        return $device;
    }

    private static function generateCode(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }

    private static function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }
}
