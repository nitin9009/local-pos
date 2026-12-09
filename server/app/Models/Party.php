<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A customer, a supplier or both (ADR 0029), shared by every company of
 * the business. Change it only through App\Parties\PartyService.
 *
 * Phone, email and address are personal data: audited by name only, kept
 * out of logs, and blanked when the party is anonymised. So is the name of
 * a party without a GSTIN, usually a person.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property bool $is_customer
 * @property bool $is_supplier
 * @property string $registration_type one of REGISTRATION_TYPES
 * @property string|null $gstin
 * @property string $state_code place of supply: from the GSTIN, the address, or 96
 * @property string|null $customer_group_id
 * @property string|null $phone E.164: +91 and 10 digits
 * @property string|null $email
 * @property string|null $address
 * @property string|null $city
 * @property string|null $pin_code
 * @property int|null $credit_limit_paise
 * @property int|null $credit_days
 * @property CarbonImmutable|null $anonymised_at
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read CustomerGroup|null $customerGroup
 * @property-read GstState $state
 */
class Party extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    public const NAME_MAX = 120;

    /** In the order the form offers them. */
    public const REGISTRATION_TYPES = ['regular', 'composition', 'unregistered', 'consumer', 'sez_unit', 'sez_developer', 'overseas'];

    /** Registered under GST: a GSTIN is required, and gives the state. */
    public const REGISTERED = ['regular', 'composition', 'sez_unit', 'sez_developer'];

    /** The state of a party outside India (ADR 0026 §1). */
    public const FOREIGN_STATE = '96';

    /**
     * Personal fields (ADR 0029 §5): audited by name only, never by value,
     * and blanked by anonymising.
     */
    public const PERSONAL = ['phone', 'email', 'address', 'city', 'pin_code'];

    /** Business fields, audited with their values. */
    public const BUSINESS = [
        'is_customer', 'is_supplier', 'registration_type', 'gstin', 'state_code',
        'customer_group_id', 'credit_limit_paise', 'credit_days', 'archived_at', 'anonymised_at',
    ];

    protected $fillable = [
        'name', 'is_customer', 'is_supplier', 'registration_type', 'gstin', 'state_code', 'customer_group_id',
        'phone', 'email', 'address', 'city', 'pin_code',
    ];

    /** Phone, email and address never go into an array or JSON by accident. */
    protected $hidden = ['phone', 'email', 'address', 'city', 'pin_code'];

    protected function casts(): array
    {
        return [
            'is_customer' => 'boolean',
            'is_supplier' => 'boolean',
            'credit_limit_paise' => 'integer',
            'credit_days' => 'integer',
            'anonymised_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function isRegistered(): bool
    {
        return in_array($this->registration_type, self::REGISTERED, true);
    }

    public function isAnonymised(): bool
    {
        return $this->anonymised_at !== null;
    }

    /**
     * Whether the name is likely a person's: a party without a GSTIN. Its
     * name is then audited by name only, like the other personal fields.
     */
    public function nameIsPersonal(): bool
    {
        return $this->gstin === null;
    }

    /** @return BelongsTo<CustomerGroup, $this> */
    public function customerGroup(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }

    /** @return BelongsTo<GstState, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(GstState::class, 'state_code');
    }
}
