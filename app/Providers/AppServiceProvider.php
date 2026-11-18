<?php

namespace App\Providers;

use App\Support\Sync\SyncOutbox;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Sync source: every Eloquent create/update/delete becomes an outbox
        // line (SyncOutbox checks the role, so SYNC_ROLE=off records nothing).
        Event::listen('eloquent.created: *', fn (string $event, array $data) => SyncOutbox::recordRows($data[0]->getTable(), [$data[0]->getKey()]));
        Event::listen('eloquent.updated: *', fn (string $event, array $data) => SyncOutbox::recordRows($data[0]->getTable(), [$data[0]->getKey()]));
        Event::listen('eloquent.deleted: *', fn (string $event, array $data) => SyncOutbox::recordDelete($data[0]->getTable(), (int) $data[0]->getKey()));
    }
}
