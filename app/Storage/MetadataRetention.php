<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Support\Facades\DB;
use Throwable;

final class MetadataRetention
{
    public function prune(OperationalSettings $settings): array
    {
        $limits = $settings->all();
        $now = now();
        $counts = [];
        try {
            foreach ([
                'proxy_message_references' => $limits['completed_retention_days'],
                'proxy_file_references' => $limits['completed_retention_days'],
                'proxy_security_events' => $limits['security_retention_days'],
                'proxy_delivery_diagnostics' => $limits['diagnostic_retention_days'],
            ] as $table => $days) {
                $query = DB::table($table)->where(function ($query) use ($table, $days, $now): void {
                    $query->where('created_at', '<=', $now->copy()->subDays($days));
                    if (in_array($table, ['proxy_message_references', 'proxy_file_references'], true)) {
                        $query->orWhere('expires_at', '<=', $now);
                    }
                });
                $ids = (clone $query)->orderBy('id')->limit($limits['cleanup_batch_size'])->pluck('id');
                // Recheck expiry to avoid deleting a concurrently replaced reference.
                $counts[$table] = $query->whereIn('id', $ids)->delete();
            }
        } catch (Throwable) {
            throw new StorageUnavailable;
        }

        return $counts;
    }
}
