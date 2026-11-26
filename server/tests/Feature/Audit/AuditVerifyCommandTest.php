<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\PlatformAuditLogger;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * `php artisan audit:verify` (ADR 0015).
 */

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->tenant->run(function () {
        app(AuditLogger::class)->record('one');
        app(AuditLogger::class)->record('two');
    });
});

it('passes when every chain is intact', function () {
    $this->artisan('audit:verify')
        ->expectsOutputToContain('All audit chains are intact')
        ->assertSuccessful();
});

it('anchors each intact tenant chain in the platform chain', function () {
    $this->artisan('audit:verify --anchor')->assertSuccessful();

    $anchor = DB::selectOne("SELECT subject_id, new_values FROM public.platform_audit_log WHERE action = 'audit.anchored' AND subject_id = ?", [$this->tenant->id]);
    $head = $this->tenant->run(fn () => DB::selectOne('SELECT seq, hash FROM public.audit_log ORDER BY seq DESC LIMIT 1'));

    expect($anchor->subject_id)->toBe($this->tenant->id)
        ->and(json_decode($anchor->new_values, true))->toEqual(['hash' => $head->hash, 'seq' => 2]);

    // The chain has grown since the anchor: still intact.
    $this->tenant->run(fn () => app(AuditLogger::class)->record('three'));
    $this->artisan('audit:verify')->assertSuccessful();
});

it('fails when a tenant chain no longer reaches its anchor', function () {
    // As if entries 3-5 had existed, been anchored, and then been removed.
    app(PlatformAuditLogger::class)->record('audit.anchored', Actor::system(), 'tenant', $this->tenant->id, null, [
        'seq' => 5,
        'hash' => str_repeat('a', 64),
    ]);

    $this->artisan('audit:verify')
        ->expectsOutputToContain('entries up to anchored seq 5 are gone')
        ->assertFailed();
});

it('fails when an anchored entry no longer matches', function () {
    app(PlatformAuditLogger::class)->record('audit.anchored', Actor::system(), 'tenant', $this->tenant->id, null, [
        'seq' => 2,
        'hash' => str_repeat('b', 64),
    ]);

    $this->artisan('audit:verify')
        ->expectsOutputToContain('no longer matches its anchor')
        ->assertFailed();
});

it('fails on a forged entry', function () {
    // The runtime role may append, so it could append a row with a made-up hash.
    $this->tenant->run(function () {
        $last = DB::selectOne('SELECT hash FROM public.audit_log ORDER BY seq DESC LIMIT 1');
        DB::insert(
            "INSERT INTO public.audit_log (id, tenant_id, seq, occurred_at, actor_type, action, prev_hash, hash)
             VALUES (?, ?, 3, now(), 'system', 'forged', ?, ?)",
            [(string) Str::uuid7(), $this->tenant->id, $last->hash, str_repeat('c', 64)],
        );
    });

    $this->artisan('audit:verify')
        ->expectsOutputToContain('BROKEN at seq 3')
        ->assertFailed();
});
