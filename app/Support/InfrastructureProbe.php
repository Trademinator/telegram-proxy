<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class InfrastructureProbe
{
    public function database(): void
    {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            throw new RuntimeException('MariaDB connection required.');
        }

        DB::select('SELECT 1');
    }

    public function redis(): void
    {
        $redis = Redis::connection();
        $key = 'startup:'.bin2hex(random_bytes(16));
        try {
            $redis->setex($key, 10, 't0');
            if ($redis->get($key) !== 't0') {
                throw new RuntimeException('Redis round trip failed.');
            }
        } finally {
            // Only this probe's random, short-lived key is ever removed.
            $redis->del($key);
        }
    }
}
