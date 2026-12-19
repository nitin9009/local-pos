<?php

declare(strict_types=1);

use App\Jobs\QueueProbe;
use App\Jobs\RunImport;
use App\Jobs\SendInvitation;
use App\Logging\PersonalDataProcessor;
use App\Logging\RedactPersonalData;
use App\Models\Company;
use App\Models\User;
use App\Parties\PartyService;
use App\Settings\Gstin;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Finder\SplFileInfo;

/*
 * People's contact details stay out of logs, exception reports and queue
 * payloads (ADR 0029 §5): every log channel redacts phone numbers, email
 * addresses and postal addresses; a database error never carries the
 * values bound to its query.
 */

it('taps every log channel with the redaction', function () {
    foreach (config('logging.channels') as $name => $channel) {
        if (in_array($name, ['null', 'emergency'], true)) {
            continue;
        }

        expect(in_array(RedactPersonalData::class, $channel['tap'] ?? [], true))->toBeTrue("The {$name} channel doesn't redact personal data.");
    }

    $monolog = Log::channel('single')->getLogger();
    expect($monolog)->toBeInstanceOf(Logger::class);
    assert($monolog instanceof Logger);
    expect(collect($monolog->getProcessors())->contains(fn ($processor) => $processor instanceof PersonalDataProcessor))->toBeTrue();
});

it('redacts personal keys, phone numbers and email addresses, and keeps the rest', function () {
    $handler = new TestHandler;
    $logger = new Logger('test', [$handler], [new PersonalDataProcessor]);

    $logger->warning('Called +91 98123 45621 and wrote to ravi@example.com about order 1733745600', [
        'party' => ['name' => 'Sharma Traders', 'phone' => '+919812345621', 'billing_address' => '12 MG Road', 'pin_code' => '411001'],
        'note' => 'landline 011 2345 6789',
        'id' => '019a3b4c-1234-7abc-9def-981234562112',
    ]);

    $record = $handler->getRecords()[0];
    expect($record->message)->toBe('Called [redacted] and wrote to [redacted] about order 1733745600')
        ->and($record->context['party'])->toBe(['name' => 'Sharma Traders', 'phone' => '[redacted]', 'billing_address' => '[redacted]', 'pin_code' => '[redacted]'])
        ->and($record->context['note'])->toBe('landline [redacted]')
        ->and($record->context['id'])->toBe('019a3b4c-1234-7abc-9def-981234562112')
        ->and($record->level)->toBe(Level::Warning);
});

it('reports a database error without the values bound to it or repeated in its detail', function () {
    $tenant = tenantWithRoles('Logging shop');
    $admin = User::factory()->withTwoFactor()->create();
    $context = app(TenantContext::class);

    $error = $context->run($tenant, function () use ($admin): QueryException {
        Company::factory()->create(['state_code' => '27']);
        giveRole($admin, 'admin', owner: true);
        $party = app(PartyService::class)->create($admin, [
            'name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'regular',
            'gstin' => '27AAPFU0939F1Z'.Gstin::checkCharacter('27AAPFU0939F1Z'), 'phone' => '9812345621',
        ]);

        try {
            DB::transaction(fn () => DB::table('parties')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $party->tenant_id, 'name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false,
                'registration_type' => 'regular', 'gstin' => $party->gstin, 'state_code' => '27', 'phone' => '+919812345621',
                'email' => 'ravi@example.com', 'created_at' => now(), 'updated_at' => now(),
            ]));
        } catch (QueryException $e) {
            return $e;
        }

        throw new LogicException('The duplicate GSTIN was accepted.');
    });

    // Laravel leaves the bindings out of the message itself.
    expect($error->getMessage())->not->toContain('9812345621')->not->toContain('ravi@example.com');

    $handler = new TestHandler;
    (new Logger('test', [$handler], [new PersonalDataProcessor]))->error($error->getMessage(), ['exception' => $error]);
    $record = $handler->getRecords()[0];
    $logged = json_encode([$record->message, $record->context], JSON_THROW_ON_ERROR);

    expect($logged)->not->toContain('9812345621')
        ->and($logged)->not->toContain('ravi@example.com')
        ->and($logged)->not->toContain('27AAPFU0939F1Z')
        // A duplicate key is Laravel's UniqueConstraintViolationException, a QueryException.
        ->and(is_a($record->context['exception']['class'], QueryException::class, true))->toBeTrue()
        ->and($record->context['exception']['message'])->toContain('insert into "parties"');
});

it('queues no job that carries a party or its contact details', function () {
    // The only queued jobs; a new one is checked here before it is added.
    $jobs = [QueueProbe::class, RunImport::class, SendInvitation::class];

    foreach ($jobs as $job) {
        expect(is_subclass_of($job, ShouldQueue::class))->toBeTrue();
        $constructor = (new ReflectionClass($job))->getConstructor();

        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            expect($parameter->getName())->not->toBeIn(['party', 'phone', 'email', 'address'])
                ->and((string) $parameter->getType())->not->toContain('Party');
        }
    }

    $queued = collect(File::allFiles(app_path()))
        ->filter(fn (SplFileInfo $file) => str_contains((string) file_get_contents($file->getPathname()), 'implements ShouldQueue'))
        ->map(fn (SplFileInfo $file) => 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
        ->values()
        ->all();
    expect($queued)->toEqualCanonicalizing($jobs);
});
