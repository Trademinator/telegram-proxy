<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Support\Facades\DB;
use Throwable;

final class RegistrationBudget
{
    /** All HTTP workers share a single window. Commit the debit before hashing. */
    public function admit(int $limit): bool
    {
        try {
            return DB::transaction(function () use ($limit): bool {
                $budget = DB::table('proxy_registration_budget')->where('id', 1);
                $row = $budget->lockForUpdate()->sole();
                $now = now()->getTimestamp();
                $expired = $now >= $row->window_end;
                $attempts = $expired ? 0 : (int) $row->attempts;
                if ($attempts >= $limit) {
                    return false;
                }

                if ($budget->update([
                    'window_end' => $expired ? $now + 60 : $row->window_end,
                    'attempts' => $attempts + 1,
                ]) !== 1) {
                    throw new StorageUnavailable;
                }

                return true;
            });
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }
}
