<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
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
