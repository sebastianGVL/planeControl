<?php

return [
    'latency' => [
        'fire_and_forget_ms' => env('MOCK_GATEWAY_FIRE_AND_FORGET_MS', 0),
        'await_ack_min_ms'   => env('MOCK_GATEWAY_AWAIT_ACK_MIN_MS', 30),
        'await_ack_max_ms'   => env('MOCK_GATEWAY_AWAIT_ACK_MAX_MS', 250),
    ],
];
