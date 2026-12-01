<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Factory Local Server: send changes to the online server every 15 seconds.
// Windows Task Scheduler runs `php artisan schedule:run` every minute; Laravel
// keeps that run alive for the rest of the minute to repeat the 15-second tasks.
if (in_array(config('sync.role'), ['source', 'factory'], true)) {
    \Illuminate\Support\Facades\Schedule::command('sync:push')->everyFifteenSeconds()->withoutOverlapping();
}

// Factory Local Server (two-way sync): fetch web changes, keep number packets in hand.
if (config('sync.role') === 'factory') {
    \Illuminate\Support\Facades\Schedule::command('sync:pull')->everyFifteenSeconds()->withoutOverlapping();
    \Illuminate\Support\Facades\Schedule::command('numbering:refill')->everyMinute()->withoutOverlapping();
}
