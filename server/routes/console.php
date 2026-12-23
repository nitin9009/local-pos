<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Queue worker (interim host, ADR 0003)
|--------------------------------------------------------------------------
|
| The cPanel host allows no long-running processes, so one cron entry runs
| `schedule:run` every minute and this starts a short-lived worker. It stops
| when the queue is empty or after 50 seconds, whichever comes first. A job
| may run for at most 40 seconds, below the queue's 90-second retry_after.
| The overlap lock expires after 2 minutes, so a killed worker can't block
| the queue for long. runInBackground() keeps other scheduled tasks on time.
|
*/

Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --timeout=40')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| Audit chains (ADR 0015)
|--------------------------------------------------------------------------
|
| Every night, verify every audit chain and anchor each intact tenant chain's
| head in the platform chain, so later removal of the newest entries is
| detected too. A broken chain is logged as an error.
|
*/

Schedule::command('audit:verify --anchor')
    ->dailyAt('02:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->onFailure(fn () => Log::error('audit:verify found a broken audit chain. Run `php artisan audit:verify` for details.'));

/*
|--------------------------------------------------------------------------
| Database privileges (ADR 0016)
|--------------------------------------------------------------------------
|
| cPanel can re-grant ALL on the tables to its per-database group role at any
| time, and through it the runtime user would gain TRUNCATE, which ignores
| row-level security. Every minute, check the runtime user's effective rights;
| on drift the command writes a platform audit entry, revokes the group role's
| grants and checks again. A known recurrence logs a WARNING; anything new,
| or a drift it can't repair, logs CRITICAL (ADR 0021 amendment of 19 Dec).
|
*/

Schedule::command('db:privileges:check --repair')
    // Every minute (ADR 0021, amendment of 19 Dec 2026): cPanel re-grants
    // twice a day, so the window between a re-grant and its repair stays
    // under a minute. A few catalog queries when nothing has changed; the
    // table-owner guard triggers hold in between.
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onFailure(fn () => Log::critical('db:privileges:check --repair could not restore the runtime user\'s privileges. Run `php artisan db:privileges:check` now.'));

/*
|--------------------------------------------------------------------------
| Device tokens and sign-up codes (ADR 0022)
|--------------------------------------------------------------------------
|
| Tokens last an hour. Once a day, delete those that expired more than a day
| ago. Sign-up codes are kept for the record (ADR 0022 amendment).
|
*/

Schedule::command('devices:prune')
    ->dailyAt('03:15')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30)
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| In-app notices (ADR 0023 amendment)
|--------------------------------------------------------------------------
|
| Notices older than 90 days are deleted every night, business by business.
|
*/

Schedule::command('notices:prune')
    ->dailyAt('03:30')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30)
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| Support access (ADR 0024)
|--------------------------------------------------------------------------
|
| Every minute, mark support requests, sessions and write access whose time
| is up, and tell the owner. Each request in support mode is checked anyway;
| this keeps the record and the owner's notices on time.
|
*/

Schedule::command('support:expire')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| Financial years (ADR 0031)
|--------------------------------------------------------------------------
|
| Just after midnight in India, open the financial year that has begun, in
| every company that lacks it. On most nights there is nothing to do.
|
*/

Schedule::command('financial-years:open')
    ->dailyAt('00:05')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->onFailure(fn () => Log::error('financial-years:open failed for at least one business. Its bills can\'t be posted on 1 April without a year.'));

/*
|--------------------------------------------------------------------------
| Shifts (ADR 0042)
|--------------------------------------------------------------------------
|
| Every hour, tell those who approve shift closes at a branch, once per
| shift, about a shift open there for more than a day.
|
*/

Schedule::command('shifts:notify-long-open')
    ->hourlyAt(10)
    ->withoutOverlapping(30)
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| The books (ADR 0031)
|--------------------------------------------------------------------------
|
| Every night, check that each company's trial balance balances. The
| database already makes every voucher balance, so a difference means
| something reached the books another way. Logged by ID only.
|
*/

Schedule::command('books:check')
    ->dailyAt('02:45')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->onFailure(fn () => Log::error('books:check found a company whose trial balance does not balance, or could not check one. Run `php artisan books:check` for details.'));

/*
|--------------------------------------------------------------------------
| Imports (ADR 0033)
|--------------------------------------------------------------------------
|
| Every hour, expire checks of files never confirmed within a day, and
| clear the details a parties file carried a week after it finished.
|
*/

Schedule::command('imports:prune')
    ->hourlyAt(20)
    ->withoutOverlapping(30)
    ->runInBackground();
