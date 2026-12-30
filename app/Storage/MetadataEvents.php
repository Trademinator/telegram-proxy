<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final class MetadataEvents
{
    public function security(string $event): void
    {
        $this->record('proxy_security_events', $event, [
            'registration_created', 'credentials_rotated', 'instance_revoked',
            'authentication_failed', 'pairing_approved', 'pairing_denied', 'pairing_revoked',
        ]);
    }

    public function delivery(string $event): void
    {
        $this->record('proxy_delivery_diagnostics', $event, [
            'delivered', 'client_unavailable', 'delivery_failed', 'delivery_timeout', 'rate_limited',
        ]);
    }

    private function record(string $table, string $event, array $allowed): void
    {
        if (! in_array($event, $allowed, true)) {
            throw new InvalidArgumentException('Unknown metadata event.');
        }
        try {
            DB::table($table)->insert(['event' => $event, 'created_at' => now()]);
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }
}
