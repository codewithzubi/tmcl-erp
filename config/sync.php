<?php

return [
    // off = today's behaviour, source = factory Local Server, mirror = online (view-only)
    'role' => env('SYNC_ROLE', 'off'),
    'target_url' => env('SYNC_TARGET_URL'),
    'key' => env('SYNC_KEY'),
    'batch_lines' => 200,
    'batch_bytes' => 5 * 1024 * 1024,
    'retention_days' => 30,
    'never_synced' => [
        'personal_access_tokens', 'sessions', 'cache', 'cache_locks', 'jobs',
        'job_batches', 'failed_jobs', 'password_reset_tokens', 'migrations', 'sync_outbox', 'sync_applied_lines',
    ],
];
