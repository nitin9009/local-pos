<?php

declare(strict_types=1);

use App\Jobs\QueueProbe;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

it('queues one probe job and tells the operator how to find it', function () {
    Queue::fake();

    $this->artisan('ops:queue-probe')
        ->expectsOutputToContain('Queued probe')
        ->expectsOutputToContain('storage/logs/laravel.log')
        ->assertSuccessful();

    Queue::assertPushed(QueueProbe::class, 1);
    Queue::assertPushed(QueueProbe::class, function (QueueProbe $job): bool {
        return preg_match('/^[0-9a-f-]{36}$/', $job->probeId) === 1
            && $job->queuedAt !== '';
    });
});

it('survives serialisation, as it must on the database queue', function () {
    // The old tinker closure probe failed exactly here on the host.
    $original = new QueueProbe('0196b2a4-0000-7000-8000-000000000001', '2026-11-24T13:55:26+00:00');

    $restored = unserialize(serialize($original));

    expect($restored)->toBeInstanceOf(QueueProbe::class)
        ->and($restored->probeId)->toBe($original->probeId)
        ->and($restored->queuedAt)->toBe($original->queuedAt);
});

it('logs the processed message with the probe id and how long it waited', function () {
    $this->travelTo('2026-11-24 13:56:04');
    Log::spy();

    (new QueueProbe('0196b2a4-0000-7000-8000-000000000001', '2026-11-24T13:55:26+00:00'))->handle();

    Log::shouldHaveReceived('info')->once()->withArgs(
        fn (string $message, array $context): bool => $message === 'H7 queue probe processed'
            && $context['probe'] === '0196b2a4-0000-7000-8000-000000000001'
            && $context['waited_seconds'] === 38,
    );
});

it('runs through the real queue pipeline', function () {
    // QUEUE_CONNECTION is sync in tests, so dispatching runs the job
    // through the same serialise, unserialise and handle path a worker uses.
    Log::spy();

    $this->artisan('ops:queue-probe')->assertSuccessful();

    Log::shouldHaveReceived('info')->once()->withArgs(
        fn (string $message): bool => $message === 'H7 queue probe processed',
    );
});
