<?php

declare(strict_types=1);

namespace Tests\Feature;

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

    public function test_no_cleartext_query_or_invalid_controls(): void
    {
        $this->postJson('http://localhost/api/v1/control', [])->assertStatus(400);
        $this->postJson(self::URL.'?test=1', [])->assertStatus(400);
        $this->postJson(self::URL, ['secret' => 'invalid'])->assertStatus(400)->assertContent('');
        $this->postJson(self::URL, ['body' => str_repeat('x', 4096)])->assertStatus(413);
        $this->assertDatabaseCount('proxy_instances', 0);
    }
}
