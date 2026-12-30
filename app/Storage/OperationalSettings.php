<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final class OperationalSettings
{
    /** Read fresh on every operation; a long-running worker must not retain stale overrides. */
    public function all(): array
    {
        try {
            $stored = DB::table('proxy_settings')->pluck('value', 'name')->all();
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
        $values = [];
        foreach (config('proxy_limits') as $name => [$default]) {
            $values[$name] = array_key_exists($name, $stored) ? (int) $stored[$name] : $default;
            $this->validate($name, $values[$name]);
        }
        if (array_diff_key($stored, $values) !== []) {
            throw new InvalidArgumentException('Unknown operational setting.');
        }
        $this->validateRelationships($values);

        return $values;
    }

    public function get(string $name): int
    {
        $this->definition($name);

        return $this->all()[$name];
    }

    /** Called only by a trusted local operator until authenticated administration exists. */
    public function set(string $name, int $value): void
    {
        $this->validate($name, $value);
        try {
            DB::transaction(function () use ($name, $value): void {
                // Materialize defaults, then lock in fixed name order to serialize writers.
                foreach (config('proxy_limits') as $key => [$default]) {
                    DB::table('proxy_settings')->insertOrIgnore([
                        'name' => $key, 'value' => $default, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('proxy_settings')->orderBy('name')->lockForUpdate()->get();
                $values = $this->all();
                $values[$name] = $value;
                $this->validateRelationships($values);
                DB::table('proxy_settings')->where('name', $name)->update(['value' => $value, 'updated_at' => now()]);
            });
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }

    private function definition(string $name): array
    {
        $definition = config('proxy_limits')[$name] ?? null;
        if (! is_array($definition) || count($definition) !== 3) {
            throw new InvalidArgumentException('Unknown operational setting.');
        }

        return $definition;
    }

    private function validate(string $name, int $value): void
    {
        [, $minimum, $maximum] = $this->definition($name);
        if ($value < $minimum || $value > $maximum) {
            throw new InvalidArgumentException('Operational setting outside permitted range.');
        }
    }

    private function validateRelationships(array $values): void
    {
        if ($values['delivery_reference_seconds'] < $values['delivery_timeout_seconds']) {
            throw new InvalidArgumentException('Delivery references must cover the response deadline.');
        }
        if ($values['reconnect_min_seconds'] > $values['reconnect_max_seconds']) {
            throw new InvalidArgumentException('Invalid reconnect interval range.');
        }
    }
}
