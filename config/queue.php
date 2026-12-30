<?php

declare(strict_types=1);

// No asynchronous or durable queue is configured. Proxy transport never dispatches jobs.
return [
    'default' => 'sync',
    'connections' => ['sync' => ['driver' => 'sync']],
    'failed' => ['driver' => 'null'],
];
