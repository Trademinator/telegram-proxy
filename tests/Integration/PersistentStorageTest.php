<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Storage\MetadataRetention;
use App\Storage\OperationalSettings;
use App\Storage\StorageUnavailable;
use App\Storage\TransientLeases;
use App\Telegram\UpdateReceipts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;
use Trademinator\TelegramProtocol\TelegramContext;

final class PersistentStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PROXY_DISPOSABLE_INTEGRATION') !== '1'
            || config('database.connections.mariadb.database') !== 'telegram_proxy_integration'
            || ! str_starts_with((string) config('database.connections.mariadb.unix_socket'), '/tmp/tp-integration.')) {
            $this->markTestSkipped('Run through tools/integration.sh against disposable services only.');
        }
    }

    public function test_redis_update_receipts_are_scoped_and_expiring(): void
    {
        $redis = Redis::connection('proxy_state');
        $receipts = new UpdateReceipts;
        try {
            foreach (['123', '124'] as $bot) {
                $context = TelegramContext::fromArray(['bot_id' => $bot, 'update_id' => '11']);
                $this->assertTrue($receipts->first($context));
                $this->assertFalse($receipts->first($context));
                $key = 'proxy:webhook:'.$bot.':11';
                $this->assertSame('1', $redis->get($key));
                $this->assertGreaterThan(0, $redis->ttl($key));
                $this->assertLessThanOrEqual(86400, $redis->ttl($key));
            }
        } finally {
            $redis->del('proxy:webhook:123:11', 'proxy:webhook:124:11');
        }
    }

    public function test_real_mariadb_scope_constraints_case_and_decimal_strings(): void
    {
        $this->assertSame('mariadb', DB::connection()->getDriverName());
        foreach (['Case-A', 'case-a'] as $instance) {
            DB::table('proxy_instances')->insert(['id' => $instance, 'credential_hash' => 'synthetic-hash']);
        }
        $this->assertSame(2, DB::table('proxy_instances')->count());
        foreach (['1', '2'] as $bot) {
            DB::table('proxy_message_references')->insert([
                'instance_id' => 'Case-A', 'bot_id' => $bot, 'user_id' => '9223372036854775807',
                'chat_id' => '-9223372036854775808', 'message_id' => '1',
                'created_at' => now(), 'expires_at' => now()->addDay(),
            ]);
        }
        $this->assertSame('-9223372036854775808', DB::table('proxy_message_references')->first()->chat_id);
        try {
            DB::table('proxy_instances')->insert(['id' => 'Case-A', 'credential_hash' => 'replacement']);
            $this->fail('Duplicate registration accepted.');
        } catch (QueryException) {
            $this->assertSame('synthetic-hash', DB::table('proxy_instances')->where('id', 'Case-A')->value('credential_hash'));
        }
        DB::table('proxy_pairings')->insert([
            'id' => 'pair', 'instance_id' => 'Case-A', 'bot_id' => '1', 'user_id' => '2', 'approved_at' => now(),
        ]);
        try {
            DB::table('proxy_pairings')->insert([
                'id' => 'pair-other', 'instance_id' => 'Case-A', 'bot_id' => '1', 'user_id' => '2', 'approved_at' => now(),
            ]);
            $this->fail('Duplicate pairing scope accepted.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('proxy_pairings')->count());
        }
        DB::table('proxy_instances')->where('id', 'Case-A')->delete();
        $this->assertSame(0, DB::table('proxy_message_references')->count());
        $this->assertSame(0, DB::table('proxy_pairings')->count());
        DB::table('proxy_instances')->delete();
    }

    public function test_settings_and_bounded_cleanup_on_mariadb(): void
    {
        $settings = new OperationalSettings;
        $settings->set('heartbeat_seconds', 45);
        $this->assertSame(45, (new OperationalSettings)->get('heartbeat_seconds'));
        DB::table('proxy_delivery_diagnostics')->insert(['event' => 'delivery_failed', 'created_at' => now()->subDays(8)]);
        $this->assertSame(1, (new MetadataRetention)->prune($settings)['proxy_delivery_diagnostics']);
    }

    public function test_redis_expiry_isolation_and_stale_owner_cannot_change_replacement(): void
    {
        $leases = new TransientLeases;
        $this->assertTrue($leases->acquire('instance-a', 'owner-a', 10));
        $this->assertFalse($leases->acquire('instance-a', 'owner-b', 10));
        $this->assertTrue($leases->acquire('instance-b', 'owner-b', 10));
        $this->assertSame(0, Redis::connection('default')->dbsize());
        $this->assertFalse($leases->release('instance-a', 'owner-b'));
        $this->assertFalse($leases->refresh('instance-a', 'owner-b', 20));
        $this->assertTrue($leases->refresh('instance-a', 'owner-a', 20));
        $redis = Redis::connection('proxy_state');
        $key = 'proxy:leases:'.hash('sha256', 'instance-a');
        $this->assertGreaterThan(0, $redis->ttl($key));
        $this->assertLessThanOrEqual(20, $redis->ttl($key));
        // Force server-side expiry without a timing-sensitive sleep.
        $redis->expire($key, 0);
        $this->assertTrue($leases->acquire('instance-a', 'owner-new', 10));
        $this->assertFalse($leases->release('instance-a', 'owner-a'));
        $this->assertFalse($leases->refresh('instance-a', 'owner-a', 20));
        $this->assertTrue($leases->release('instance-a', 'owner-new'));
        $this->assertTrue($leases->release('instance-b', 'owner-b'));
        $this->assertSame(0, $redis->dbsize());
    }

    public function test_unavailable_redis_has_no_fallback_or_leaked_connection_details(): void
    {
        $original = config('database.redis.proxy_state');
        Redis::purge('proxy_state');
        config(['database.redis.proxy_state.host' => '/tmp/tp-synthetic-missing-redis.sock']);
        Redis::clearResolvedInstance('redis');
        $this->app->forgetInstance('redis');
        try {
            (new TransientLeases)->acquire('instance-a', 'synthetic-owner', 10);
            $this->fail('Unavailable Redis accepted.');
        } catch (StorageUnavailable $e) {
            $this->assertSame('Proxy storage unavailable.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        } finally {
            Redis::purge('proxy_state');
            config(['database.redis.proxy_state' => $original]);
            Redis::clearResolvedInstance('redis');
            $this->app->forgetInstance('redis');
        }
    }
}
