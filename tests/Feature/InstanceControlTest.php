<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Storage\OperationalSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Trademinator\TelegramProtocol\ControlMessage;

final class InstanceControlTest extends TestCase
{
    private const URL = 'https://localhost/api/v1/control';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
    }

    private function exchange(string $operation, array $fields, int $status, ?string $bearer = null, string $id = 'Test'): ?string
    {
        $request = ControlMessage::fromArray(['protocol_version' => '1', 'kind' => 'request',
            'operation' => $operation, 'id' => 'req', 'instance_id' => $id] + $fields);
        $response = $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $bearer ? 'Bearer '.$bearer : ''], $request->toJson());
        $response->assertStatus($status)->assertCookieMissing(config('session.cookie'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $reply = ControlMessage::fromJson($response->getContent());
        $reply->assertReplyTo($request);
        $this->assertSame($status === 200 ? 'success' : 'failure', $reply->kind->value);

        return $reply->jsonSerialize()['error'] ?? null;
    }

    public function test_registration_rotation_and_revocation(): void
    {
        $old = bin2hex(random_bytes(32));
        $new = bin2hex(random_bytes(32));
        $this->exchange('register', ['secret' => $old], 200);
        $this->assertTrue(Hash::check($old, DB::table('proxy_instances')->value('credential_hash')));
        $this->assertSame('registration_conflict', $this->exchange('register', ['secret' => $new], 409));
        $this->exchange('authenticate', ['secret' => $old], 200);
        $this->assertSame('unauthenticated', $this->exchange('authenticate', ['secret' => $new], 401));
        $this->assertSame('unauthenticated', $this->exchange('authenticate', ['secret' => $old], 401, null, 'Unknown'));
        DB::table('proxy_pairings')->insert(['id' => 'pair', 'instance_id' => 'Test',
            'bot_id' => '1', 'user_id' => '2', 'approved_at' => now()]);
        $this->exchange('rotate_credentials', ['new_secret' => $new], 401);
        $this->exchange('rotate_credentials', ['new_secret' => $old], 422, $old);
        $this->exchange('rotate_credentials', ['new_secret' => $new], 200, $old);
        $this->assertNull(DB::table('proxy_pairings')->value('revoked_at'));
        $this->exchange('authenticate', ['secret' => $old], 401);
        $this->exchange('revoke_instance', [], 401, $old);
        $this->exchange('authenticate', ['secret' => $new], 200);
        $this->exchange('revoke_instance', [], 200, $new);
        $this->assertNotNull(DB::table('proxy_pairings')->value('revoked_at'));
        $this->assertSame('unauthenticated', $this->exchange('authenticate', ['secret' => $new], 401));
        $this->exchange('register', ['secret' => $old], 409);
        $this->assertSame(3, DB::table('proxy_instances')->value('credential_version'));
    }

    public function test_registration_budget_counts_conflicts_and_renews_after_sixty_seconds(): void
    {
        $this->freezeTime();
        (new OperationalSettings)->set('registration_attempts_per_minute', 2);
        $secret = bin2hex(random_bytes(32));
        $this->exchange('register', ['secret' => $secret], 200);
        $this->exchange('register', ['secret' => $secret], 409);
        $this->travel(59)->seconds();
        $this->assertSame('rate_limited', $this->exchange('register', ['secret' => $secret], 429, id: 'Other'));
        $this->assertDatabaseCount('proxy_instances', 1);
        $this->travel(1)->seconds();
        $this->exchange('register', ['secret' => $secret], 200, id: 'Other');
        $this->assertSame(1, DB::table('proxy_registration_budget')->sole()->attempts);
        $this->travelBack();
    }

    public function test_exhaustion_skips_hashing_and_does_not_block_existing_credentials(): void
    {
        $this->freezeTime();
        (new OperationalSettings)->set('registration_attempts_per_minute', 1);
        $old = bin2hex(random_bytes(32));
        $new = bin2hex(random_bytes(32));
        $this->exchange('register', ['secret' => $old], 200);
        $this->exchange('authenticate', ['secret' => $old], 200);
        $this->exchange('rotate_credentials', ['new_secret' => $new], 200, $old);
        $this->exchange('revoke_instance', [], 200, $new);
        Hash::shouldReceive('make')->never();
        $this->assertSame('rate_limited', $this->exchange('register', ['secret' => $new], 429, id: 'Another'));
        $this->travelBack();
    }

    public function test_missing_registration_budget_fails_closed_before_hashing(): void
    {
        DB::table('proxy_registration_budget')->delete();
        Hash::shouldReceive('make')->never();
        $this->assertSame('internal_error', $this->exchange('register', ['secret' => bin2hex(random_bytes(32))], 503));
        $this->assertDatabaseCount('proxy_instances', 0);
    }

    public function test_no_cleartext_query_or_invalid_controls(): void
    {
        $this->postJson('http://localhost/api/v1/control', [])->assertStatus(400);
        $this->postJson(self::URL.'?test=1', [])->assertStatus(400);
        $this->postJson(self::URL, ['secret' => 'invalid'])->assertStatus(400)->assertContent('');
        $this->postJson(self::URL, ['body' => str_repeat('x', 4096)])->assertStatus(413);
        $this->assertSame(0, DB::table('proxy_registration_budget')->sole()->attempts);
        $this->assertDatabaseCount('proxy_instances', 0);
    }
}
