<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// JobRadar. Both need `php artisan schedule:run` on a once-a-minute cron.
// Fetching is hourly; each source still decides whether it is due, so a
// publisher with a stricter limit (Remotive: a few reads a day) is respected.
Schedule::command('jobs:fetch')->hourly()->withoutOverlapping(30);

// Digests go out in the morning. Weekly monitors sit out six of these.
Schedule::command('jobs:digest')->dailyAt('07:00')->timezone('Asia/Manila')->withoutOverlapping(30);

// "New posts on the wall" for the Android app. Checks every minute and sends
// at most one push per mobile.push.wall_digest_minutes; silent until
// FCM_CREDENTIALS is set.
Schedule::command('push:wall-digest')->everyMinute()->withoutOverlapping(5);
