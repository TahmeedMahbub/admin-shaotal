<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Product Image Library health checks (needs the scheduler: `php artisan schedule:run` every minute via cron / Task Scheduler).
Schedule::command('product-images:check --limit=100')->hourly()->withoutOverlapping();
