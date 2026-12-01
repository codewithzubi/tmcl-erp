<?php

namespace App\Providers;

use App\Support\Sync\HubGuard;
use App\Support\Sync\SyncIds;
use App\Support\Sync\SyncOutbox;
use App\Support\Sync\SyncRole;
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
        // Outermost in the api group (outside WrapWritesInTransaction), so a write
        // is announced to other open screens only after it was committed.
        $this->app['router']->prependMiddlewareToGroup('api', \App\Http\Middleware\BumpDataVersion::class);

        // Two-way sync keeps the sides' ids apart: the factory gives new rows ids
        // from its own range; a row in the wrong range is refused (checked before
        // the outbox line is written; a refusal rolls the request back).
        Event::listen('eloquent.creating: *', fn (string $event, array $data) => SyncIds::creating($data[0]));
        Event::listen('eloquent.created: *', fn (string $event, array $data) => SyncIds::created($data[0]));
        // Sync source / factory / hub: every Eloquent create/update/delete becomes
        // an outbox line (SyncOutbox checks the role, so SYNC_ROLE=off records nothing).
        Event::listen('eloquent.created: *', fn (string $event, array $data) => SyncOutbox::recordRows($data[0]->getTable(), [$data[0]->getKey()]));
        Event::listen('eloquent.updated: *', fn (string $event, array $data) => SyncOutbox::recordModelUpdate($data[0]));
        // Mirror safety net: a model save/delete on a synced table is cancelled
        // (rows there only arrive through /sync/receive, with local ids).
        $blockOnMirror = fn (string $event, array $data) => SyncRole::isMirror() && SyncOutbox::isSynced($data[0]->getTable()) ? false : null;
        Event::listen('eloquent.saving: *', $blockOnMirror);
        Event::listen('eloquent.deleting: *', $blockOnMirror);
        // Two-way hub: weighing and camera photos stay on the factory desktop app.
        Event::listen('eloquent.saving: *', fn (string $event, array $data) => HubGuard::saving($data[0]));
        Event::listen('eloquent.deleting: *', fn (string $event, array $data) => HubGuard::deleting($data[0]));
        Event::listen('eloquent.deleted: *', fn (string $event, array $data) => SyncOutbox::recordDelete($data[0]->getTable(), (int) $data[0]->getKey()));
    }
}
