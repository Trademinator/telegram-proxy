<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\InfrastructureProbe;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class FoundationTest extends TestCase
{
    public function test_public_routes_boot_without_credentials_or_persistent_sessions(): void
    {
        config(['session.driver' => 'redis', 'database.redis.default.port' => 1]);
        $this->get('/')->assertOk()->assertSee('Trademinator Telegram Proxy')
            ->assertCookieMissing(config('session.cookie'));
        $this->get('/up')->assertOk();
        $this->post('/webhook/')->assertNotFound();
        $this->get('/api/v1/')->assertNotFound();
    }

    public function test_default_checks_never_open_infrastructure_connections(): void
    {
        $probe = $this->mock(InfrastructureProbe::class);
        $probe->shouldNotReceive('database');
        $probe->shouldNotReceive('redis');
        $this->artisan('proxy:check')
            ->expectsOutput('protocol: ok')
            ->expectsOutput('connections: not checked (use --connections)')
            ->assertSuccessful();
    }

    public function test_connection_probe_success(): void
    {
        $probe = $this->mock(InfrastructureProbe::class);
        $probe->shouldReceive('database')->once();
        $probe->shouldReceive('redis')->once();
        $this->artisan('proxy:check --connections')
            ->expectsOutput('mariadb: ok')->expectsOutput('redis: ok')->assertSuccessful();
    }

    public function test_connection_failure_is_nonzero_and_does_not_echo_secrets(): void
    {
        $probe = $this->mock(InfrastructureProbe::class);
        $probe->shouldReceive('database')->once()->andThrow(new RuntimeException('password=synthetic-private-value'));
        $probe->shouldReceive('redis')->once()->andThrow(new RuntimeException('redis://synthetic-private-value'));
        $this->artisan('proxy:check --connections')
            ->expectsOutput('mariadb: failed')->expectsOutput('redis: failed')
            ->doesntExpectOutputToContain('synthetic-private-value')->assertFailed();
    }

    public function test_unsafe_queue_configuration_fails_the_check(): void
    {
        config(['queue.default' => 'database']);
        $this->artisan('proxy:check')->expectsOutput('configuration: failed')->assertFailed();
    }

    public function test_migrations_are_reversible_without_creating_message_storage(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('users'));
        foreach (['jobs', 'failed_jobs', 'job_batches', 'sessions', 'cache', 'messages'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->artisan('migrate:rollback')->assertSuccessful();
        $this->assertFalse(Schema::hasTable('users'));
        $this->artisan('migrate')->assertSuccessful();
    }
}
