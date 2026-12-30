<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Storage\MetadataEvents;
use App\Storage\MetadataRetention;
use App\Storage\OperationalSettings;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

final class StorageTest extends TestCase
{
    use DatabaseMigrations;

    public function test_settings_persist_and_are_read_fresh(): void
    {
        $settings = new OperationalSettings;
        $this->assertSame(30, $settings->get('heartbeat_seconds'));
        $settings->set('heartbeat_seconds', 45);
        $this->assertSame(45, (new OperationalSettings)->get('heartbeat_seconds'));
        $settings->set('upload_max_bytes', 100 * 1024 * 1024);
        $this->assertSame(100 * 1024 * 1024, $settings->get('upload_max_bytes'));
        $this->artisan('proxy:settings heartbeat_seconds')->expectsOutput('heartbeat_seconds=45')->assertSuccessful();
        $this->artisan('proxy:settings heartbeat_seconds 50')->assertSuccessful();
        $this->assertSame(50, $settings->get('heartbeat_seconds'));
    }

    public function test_invalid_settings_and_retention_extensions_are_rejected_without_changes(): void
    {
        $settings = new OperationalSettings;
        foreach ([
            ['registration_attempts_per_minute', 0], ['registration_attempts_per_minute', 60001],
            ['payload', 1], ['paid_broadcasts', 1], ['security_retention_days', 91],
            ['diagnostic_retention_days', 8], ['completed_retention_days', 31],
            ['heartbeat_seconds', 0], ['session_idle_seconds', 1], ['pairing_code_seconds', 601],
        ] as [$name, $value]) {
            try {
                $settings->set($name, $value);
                $this->fail('Invalid setting accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table('proxy_settings')->count());
            }
        }
        $settings->set('reconnect_min_seconds', 10);
        try {
            $settings->set('reconnect_max_seconds', 5);
            $this->fail('Invalid reconnect range accepted.');
        } catch (InvalidArgumentException) {
            $this->assertSame(60, $settings->get('reconnect_max_seconds'));
        }
        $this->artisan('proxy:settings heartbeat_seconds secret-synthetic')
            ->doesntExpectOutputToContain('secret-synthetic')->assertFailed();
    }

    public function test_expiry_boundary_batch_limit_and_indefinite_registrations(): void
    {
        $this->freezeTime();
        $settings = new OperationalSettings;
        $settings->set('cleanup_batch_size', 1);
        DB::table('proxy_instances')->insert([
            'id' => 'synthetic-instance', 'credential_hash' => 'synthetic-hash',
            'created_at' => now()->subYears(2), 'updated_at' => now(),
        ]);
        DB::table('proxy_pairings')->insert([
            'id' => 'synthetic-pairing', 'instance_id' => 'synthetic-instance',
            'bot_id' => '1', 'user_id' => '2', 'approved_at' => now()->subYears(2),
            'created_at' => now()->subYears(2), 'updated_at' => now(),
        ]);
        foreach (['1', '2', '3'] as $id) {
            DB::table('proxy_message_references')->insert([
                'instance_id' => 'synthetic-instance', 'bot_id' => '1', 'user_id' => '2',
                'chat_id' => '-9223372036854775808', 'message_id' => $id,
                'created_at' => now(), 'expires_at' => $id === '3' ? now()->addSecond() : now(),
            ]);
        }
        foreach (['proxy_security_events' => 90, 'proxy_delivery_diagnostics' => 7] as $table => $days) {
            DB::table($table)->insert([
                ['event' => 'synthetic', 'created_at' => now()->subDays($days)],
                ['event' => 'synthetic', 'created_at' => now()->subDays($days)->addSecond()],
            ]);
        }
        $retention = new MetadataRetention;
        $first = $retention->prune($settings);
        $this->assertSame(1, $first['proxy_message_references']);
        $this->assertSame(1, $first['proxy_security_events']);
        $this->assertSame(1, $first['proxy_delivery_diagnostics']);
        $this->assertSame(1, $retention->prune($settings)['proxy_message_references']);
        $this->assertSame('3', DB::table('proxy_message_references')->sole()->message_id);
        $this->assertSame(1, DB::table('proxy_instances')->count());
        $this->assertSame(1, DB::table('proxy_pairings')->count());
        $this->travelBack();
    }

    public function test_completed_retention_overrides_later_reference_expiry(): void
    {
        $this->freezeTime();
        DB::table('proxy_instances')->insert(['id' => 'instance', 'credential_hash' => 'synthetic-hash']);
        $reference = [
            'instance_id' => 'instance', 'bot_id' => '1', 'user_id' => '2', 'chat_id' => '-3',
            'authorization_scope' => 'synthetic-scope', 'authorization_version' => 'v1',
            'etag' => 'synthetic-etag', 'format' => 'pdf', 'content_type' => 'application/pdf',
            'content_length' => '9223372036854775807', 'file_id' => 'synthetic-file',
            'created_at' => now()->subDays(30), 'expires_at' => now()->addDay(),
        ];
        DB::table('proxy_file_references')->insert($reference);
        $reference['created_at'] = now();
        $reference['expires_at'] = now();
        DB::table('proxy_file_references')->insert($reference);
        $reference['expires_at'] = now()->addSecond();
        DB::table('proxy_file_references')->insert($reference);
        $result = (new MetadataRetention)->prune(new OperationalSettings);
        $this->assertSame(2, $result['proxy_file_references']);
        $this->assertSame(1, DB::table('proxy_file_references')->count());
        $this->travelBack();
    }

    public function test_metadata_writer_accepts_only_fixed_events_and_schema_has_no_payload_slots(): void
    {
        $events = new MetadataEvents;
        $events->security('authentication_failed');
        $events->delivery('client_unavailable');
        $this->assertSame('authentication_failed', DB::table('proxy_security_events')->sole()->event);
        foreach (['proxy_registration_budget', 'proxy_instances', 'proxy_pairings', 'proxy_file_references',
            'proxy_message_references', 'proxy_security_events', 'proxy_delivery_diagnostics'] as $table) {
            $this->assertSame([], array_intersect(
                ['payload', 'body', 'text', 'secret', 'pairing_code', 'totp', 'context', 'permissions', 'data'],
                Schema::getColumnListing($table),
            ));
        }
        $this->expectException(InvalidArgumentException::class);
        $events->security('synthetic-secret-or-body');
    }

    public function test_storage_failures_are_sanitized_and_do_not_fall_back_to_defaults(): void
    {
        Schema::drop('proxy_settings');
        $this->artisan('proxy:settings')->expectsOutput('Operational settings failed.')->assertFailed();
        $this->artisan('proxy:prune')->expectsOutput('Metadata cleanup failed.')->assertFailed();
    }
}
