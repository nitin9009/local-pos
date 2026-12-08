<?php

declare(strict_types=1);

namespace App\SupportAccess;

use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\User;

/**
 * The support session this request runs under, if any (ADR 0024 §3).
 * Bound as a scoped instance: set by InitializeTenantFromSession for one
 * request and never shared with the next (ADR 0002).
 *
 * The Gate asks it, before anything else, what a Super Admin in support
 * mode may do: read permissions, plus the permissions of an approved
 * elevation that is current now. Nothing else.
 */
final class SupportContext
{
    private ?SupportSession $session = null;

    /** @var list<SupportElevation> */
    private array $elevations = [];

    /** @var list<string> permissions the Gate refused in this request, in order */
    private array $refused = [];

    /**
     * @param  list<SupportElevation>  $elevations  approved and current
     */
    public function start(SupportSession $session, array $elevations): void
    {
        $this->session = $session;
        $this->elevations = $elevations;
    }

    public function clear(): void
    {
        $this->session = null;
        $this->elevations = [];
        $this->refused = [];
    }

    public function active(): bool
    {
        return $this->session !== null;
    }

    public function session(): ?SupportSession
    {
        return $this->session;
    }

    /**
     * @return list<SupportElevation>
     */
    public function elevations(): array
    {
        return $this->elevations;
    }

    /** Whether $user is the Super Admin this session belongs to. */
    public function isFor(User $user): bool
    {
        return $this->session !== null && $this->session->requested_by === $user->id;
    }

    /** Read-only: no approved elevation is current. */
    public function isReadOnly(): bool
    {
        return $this->elevations === [];
    }

    /**
     * @return list<string>
     */
    public function writePermissions(): array
    {
        $keys = [];
        foreach ($this->elevations as $elevation) {
            $keys = [...$keys, ...$elevation->permissions];
        }

        return array_values(array_unique($keys));
    }

    /**
     * The Gate's answer for a tenant permission in support mode: readable,
     * or granted by a current elevation and still on the allowlist.
     *
     * @param  list<string>  $readable
     * @param  list<string>  $writable  the allowlist, already safe
     */
    public function allows(string $permission, array $readable, array $writable): bool
    {
        if (in_array($permission, $readable, true)) {
            return true;
        }

        if (in_array($permission, $writable, true) && in_array($permission, $this->writePermissions(), true)) {
            return true;
        }

        $this->refused[] = $permission;

        return false;
    }

    /**
     * Permissions refused in this request, first first. Most are only
     * checks that hide a button; SupportModeGuard records them only when
     * the request itself was refused (403).
     *
     * @return list<string>
     */
    public function refused(): array
    {
        return $this->refused;
    }
}
