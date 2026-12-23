<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

it('starts a short-lived queue worker every minute without overlapping', function () {
    /** @var Event|null $worker */
    $worker = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:work'));

    expect($worker)->not->toBeNull()
        ->and($worker->expression)->toBe('* * * * *')
        ->and($worker->withoutOverlapping)->toBeTrue()
        ->and($worker->expiresAt)->toBe(2)
        ->and($worker->runInBackground)->toBeTrue()
        ->and((string) $worker->command)
        ->toContain('--stop-when-empty')
        ->toContain('--max-time=50')
        ->toContain('--timeout=40');
});

it('lets a job finish well before the queue would retry it', function () {
    expect(config('queue.connections.database.retry_after'))->toBeGreaterThan(40);
});

it('verifies and anchors the audit chains every night', function () {
    /** @var Event|null $verify */
    $verify = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'audit:verify'));

    expect($verify)->not->toBeNull()
        ->and((string) $verify->command)->toContain('--anchor')
        ->and($verify->expression)->toBe('30 2 * * *')
        ->and($verify->timezone)->toBe('Asia/Kolkata')
        ->and($verify->withoutOverlapping)->toBeTrue();
});

it('checks and repairs the runtime user\'s database privileges every minute', function () {
    /** @var Event|null $check */
    $check = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'db:privileges:check'));

    expect($check)->not->toBeNull()
        ->and((string) $check->command)->toContain('--repair')
        ->and($check->expression)->toBe('* * * * *')
        ->and($check->withoutOverlapping)->toBeTrue();
});

it('prunes expired device tokens and sign-up codes every night', function () {
    /** @var Event|null $prune */
    $prune = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'devices:prune'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('15 3 * * *')
        ->and($prune->timezone)->toBe('Asia/Kolkata')
        ->and($prune->withoutOverlapping)->toBeTrue();
});

it('prunes old notices every night', function () {
    /** @var Event|null $prune */
    $prune = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'notices:prune'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('30 3 * * *')
        ->and($prune->timezone)->toBe('Asia/Kolkata');
});

it('expires support access every minute', function () {
    /** @var Event|null $expire */
    $expire = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'support:expire'));

    expect($expire)->not->toBeNull()
        ->and($expire->expression)->toBe('* * * * *')
        ->and($expire->withoutOverlapping)->toBeTrue();
});

it('opens each new financial year just after midnight in India', function () {
    /** @var Event|null $open */
    $open = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'financial-years:open'));

    expect($open)->not->toBeNull()
        ->and($open->expression)->toBe('5 0 * * *')
        ->and($open->timezone)->toBe('Asia/Kolkata')
        ->and($open->withoutOverlapping)->toBeTrue();
});

it('checks every trial balance every night', function () {
    /** @var Event|null $check */
    $check = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'books:check'));

    expect($check)->not->toBeNull()
        ->and($check->expression)->toBe('45 2 * * *')
        ->and($check->timezone)->toBe('Asia/Kolkata')
        ->and($check->withoutOverlapping)->toBeTrue();
});

it('prunes imports every hour', function () {
    /** @var Event|null $prune */
    $prune = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'imports:prune'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('20 * * * *')
        ->and($prune->withoutOverlapping)->toBeTrue();
});

it('tells approvers about shifts open over a day, every hour', function () {
    /** @var Event|null $notify */
    $notify = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'shifts:notify-long-open'));

    expect($notify)->not->toBeNull()
        ->and($notify->expression)->toBe('10 * * * *')
        ->and($notify->withoutOverlapping)->toBeTrue();
});
