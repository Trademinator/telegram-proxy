<?php

declare(strict_types=1);

namespace App\Storage;

use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;
use Trademinator\TelegramProtocol\DeliveryMessage;

final class TransientLeases
{
    // Only ownership tokens; deliberately no arbitrary value, context or payload setter.
    public function acquire(string $instance, #[SensitiveParameter] string $owner, int $ttl): bool
    {
        $this->validate($instance, $owner, $ttl);

        return (bool) $this->execute(fn ($redis) => $redis->set($this->key($instance), $owner, 'EX', $ttl, 'NX'));
    }

    public function refresh(string $instance, #[SensitiveParameter] string $owner, int $ttl): bool
    {
        $this->validate($instance, $owner, $ttl);

        return (bool) $this->execute(fn ($redis) => $redis->eval(
            "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('expire', KEYS[1], ARGV[2]) else return 0 end",
            1, $this->key($instance), $owner, $ttl,
        ));
    }

    public function release(string $instance, #[SensitiveParameter] string $owner): bool
    {
        $this->validate($instance, $owner, 1);

        return (bool) $this->execute(fn ($redis) => $redis->eval(
            "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end",
            1, $this->key($instance), $owner,
        ));
    }

    /** Reserve once per destination, even across reconnections. Never retain any command text. */
    public function claimUpdate(#[SensitiveParameter] DeliveryMessage $request): bool
    {
        $request->assertRequestMetadata();
        $fields = $request->telegram->jsonSerialize();
        $key = 'proxy:updates:'.hash('sha256', implode("\0", [$request->instanceId, $fields['bot_id'], $fields['update_id']]));

        return (bool) $this->execute(fn ($redis) => $redis->set($key, '1', 'EX', 86400, 'NX'));
    }

    private function key(string $instance): string
    {
        return 'proxy:leases:'.hash('sha256', $instance);
    }

    private function validate(string $instance, string $owner, int $ttl): void
    {
        foreach ([$instance, $owner] as $token) {
            if (preg_match('/\\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\\z/D', $token) !== 1) {
                throw new InvalidArgumentException('Invalid lease token.');
            }
        }
        if ($ttl < 1 || $ttl > 86400) {
            throw new InvalidArgumentException('Invalid lease lifetime.');
        }
    }

    private function execute(callable $operation): mixed
    {
        try {
            return $operation(Redis::connection('proxy_state'));
        } catch (Throwable) {
            throw new StorageUnavailable;
        }
    }
}
