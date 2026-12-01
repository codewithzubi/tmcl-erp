<?php

return [
    // off = today's behaviour, source = factory Local Server, mirror = online (view-only).
    // Two-way sync (in progress): factory = factory Local Server, hub = online.
    'role' => env('SYNC_ROLE', 'off'),
    'target_url' => env('SYNC_TARGET_URL'),
    'key' => env('SYNC_KEY'),
    'batch_lines' => 200,
    'batch_bytes' => 5 * 1024 * 1024,
    'retention_days' => 30,
    'never_synced' => [
        'personal_access_tokens', 'sessions', 'cache', 'cache_locks', 'jobs',
        'job_batches', 'failed_jobs', 'password_reset_tokens', 'migrations', 'sync_outbox', 'sync_applied_lines',
        'number_series', 'number_reserve', 'number_block_grants', 'sync_state',
        'sync_row_times', 'sync_tombstones', 'sync_conflicts',
    ],

    // Counter fields: moved by +/- (kg), so both sides' changes always add up.
    // They travel as "delta" lines, never as "the later save wins".
    'counters' => [
        'storage_units' => ['occupied_kg'],
    ],

    // Fields whose values never go into an Event Log entry.
    'secret_columns' => ['password', 'remember_token'],

    // Warn when the two servers' clocks differ by more than this (seconds).
    'max_clock_skew' => 60,

    // Two-way sync: rows created online get ids from here up, so they never
    // meet the factory's ids (which count up from 1).
    'id_offset' => 1_000_000_000,

    // Numbers inside one parent (animals of one Lot): the side that created
    // the parent numbers 1 … split - 1, the other side split and up.
    'scoped_split' => 5001,

    // Factory: keep this many packets of every series in hand, so it can
    // work offline for days (packet size is per series, see
    // App\Support\NumberSeries). Topped up every minute.
    'reserve_packets' => (int) env('SYNC_RESERVE_PACKETS', 3),
];
