<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Factory Local Server only: send changes to the online server every minute.
// Windows Task Scheduler runs `php artisan schedule:run` every minute.
if (config('sync.role') === 'source') {
    \Illuminate\Support\Facades\Schedule::command('sync:push')->everyMinute()->withoutOverlapping();
}
