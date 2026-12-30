<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Storage\MetadataRetention;
use App\Storage\OperationalSettings;
use Illuminate\Console\Command;
use Throwable;

final class ProxyPrune extends Command
{
    protected $signature = 'proxy:prune';

    protected $description = 'Delete one bounded batch of expired metadata per table';

    public function handle(MetadataRetention $retention, OperationalSettings $settings): int
    {
        try {
            foreach ($retention->prune($settings) as $table => $count) {
                $this->line($table.': '.$count);
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Metadata cleanup failed.');

            return self::FAILURE;
        }
    }
}
