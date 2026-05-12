<?php

return [
    'single_pod' => env('CONTROL_PLANE_SINGLE_POD', false),
    'pod_id'     => env('CONTROL_PLANE_POD_ID', gethostname() ?: 'unknown'),

    // Power of 2; routing uses abs(hashtext(group_id::text)) % shard_count.
    'shard_count' => 256,

    'outbox' => [
        'idle_poll_ms' => 50,
        'batch_size'   => 100,
    ],
    'scheduler' => [
        'idle_poll_ms' => 1000,
        'batch_size'   => 100,
    ],
    'reconciler' => [
        'idle_poll_ms' => 20,
        'concurrency'  => 50,
    ],
    'shards' => [
        'lease_ttl_seconds'       => 30,
        'renew_interval_seconds'  => 10,
    ],
    'audit' => [
        'buffer_size'     => 10_000,
        'flush_interval_ms' => 500,
        'batch_size'      => 1_000,
    ],
    'backoff' => [
        'start_ms' => 250,
        'cap_ms'   => 30_000,
    ],
    'gateway' => [
        'base_url'   => env('OCPP_GATEWAY_URL', 'http://mock-ocpp-gateway:8080'),
        'timeout_ms' => 5_000,
    ],
];
