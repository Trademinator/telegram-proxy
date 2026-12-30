<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Storage\OperationalSettings;
use Illuminate\Console\Command;
use Throwable;

final class ProxySettings extends Command
{
    protected $signature = 'proxy:settings {name?} {value?}';

    protected $description = 'Read or set allowlisted numeric operational settings (trusted local operator only)';

    public function handle(OperationalSettings $settings): int
    {
        try {
            $name = $this->argument('name');
            $value = $this->argument('value');
            if ($value !== null) {
                if (preg_match('/\\A(?:0|[1-9][0-9]*)\\z/D', $value) !== 1
                    || filter_var($value, FILTER_VALIDATE_INT) === false) {
                    throw new \InvalidArgumentException;
                }
                $settings->set($name, (int) $value);
            }
            $values = $name === null ? $settings->all() : [$name => $settings->get($name)];
            foreach ($values as $key => $number) {
                $this->line($key.'='.$number);
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Operational settings failed.');

            return self::FAILURE;
        }
    }
}
