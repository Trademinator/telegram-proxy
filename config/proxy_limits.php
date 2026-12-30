<?php

declare(strict_types=1);

// [default, minimum, maximum]. Retention maxima are policy ceilings.
// Transport adapters must consume these settings when introduced.
return [
    'registration_attempts_per_minute' => [60, 1, 60000],
    'socket_connections' => [128, 2, 512],
    'handshake_seconds' => [10, 1, 60],
    'heartbeat_seconds' => [30, 1, 3600],
    'missed_heartbeats' => [3, 1, 100],
    'connection_probe_seconds' => [5, 5, 5],
    'reconnect_min_seconds' => [1, 1, 60],
    'reconnect_max_seconds' => [60, 1, 3600],
    'pairing_code_seconds' => [600, 600, 600],
    'session_idle_seconds' => [2592000, 2592000, 2592000],
    'completed_retention_days' => [30, 1, 30],
    'security_retention_days' => [90, 1, 90],
    'diagnostic_retention_days' => [7, 1, 7],
    'cleanup_batch_size' => [1000, 1, 10000],
    'upload_max_bytes' => [20971520, 1, PHP_INT_MAX],
    'upload_abandon_seconds' => [3600, 60, 86400],
    'envelope_max_bytes' => [1048576, 1024, 67108864],
    'webhook_max_bytes' => [262144, 1024, 1048576],
    'control_max_bytes' => [4096, 1024, 1048576],
    'file_metadata_max_bytes' => [16384, 1024, 1048576],
    'delivery_timeout_seconds' => [30, 1, 300],
    'telegram_max_age_seconds' => [60, 1, 3600],
    'telegram_clock_skew_seconds' => [5, 0, 60],
    'delivery_reference_seconds' => [300, 1, 3600],
    'delivery_reference_limit' => [256, 1, 4096],
];
