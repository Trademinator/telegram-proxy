<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Telegram\Bot;
use App\Telegram\InboundUpdate;
use App\Telegram\UpdateReceipts;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Tests\TestCase;

final class TelegramWebhookTest extends TestCase
{
    private const URL = 'https://telegram.proxy.trademinator.com/api/v1/webhook';

    private string $body;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate')->assertSuccessful();
        $this->body = '{"update_id":12,"message":{"date":'.time().',"from":{"id":4503599627370495},"chat":{"id":-100123},"message_thread_id":27,"message_id":2,"text":"  synthetic  "}}';
        $this->secret = bin2hex(random_bytes(24));
        config(['app.debug' => false, 'app.url' => 'https://telegram.proxy.trademinator.com',
            'proxy.telegram.enabled' => true, 'proxy.telegram.token' => '123:'.bin2hex(random_bytes(20)),
            'proxy.telegram.webhook_secret' => $this->secret]);
    }

    private function hook(?string $body = null, ?string $secret = null, string $url = self::URL, string $type = 'application/json'): TestResponse
    {
        $response = $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => $type,
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret ?? $this->secret], $body ?? $this->body);
        $response->assertCookieMissing(config('session.cookie'))->assertDontSee('synthetic')->assertDontSee($this->secret);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        return $response;
    }

    public function test_disabled_and_unauthorized_requests_never_claim_updates(): void
    {
        $this->mock(UpdateReceipts::class)->shouldNotReceive('first');
        $this->hook(secret: '')->assertForbidden();
        $this->hook('{', 'wrong')->assertForbidden();
        $this->hook(url: str_replace('https:', 'http:', self::URL))->assertStatus(400);
        $this->hook(url: self::URL.'?x=y')->assertStatus(400);
        $this->hook(type: 'text/plain')->assertStatus(415);
        $this->hook(str_repeat(' ', 262145))->assertStatus(413);
        config(['app.debug' => true]);
        $this->hook()->assertNotFound();
        config(['app.debug' => false, 'proxy.telegram.enabled' => false]);
        $this->hook()->assertNotFound();
        $this->artisan('proxy:webhook')->assertFailed();
    }

    public function test_invalid_or_unhandled_updates_are_never_dispatched(): void
    {
        $this->mock(UpdateReceipts::class)->shouldNotReceive('first');
        $this->hook('{')->assertStatus(400);
        $this->hook('[]')->assertStatus(400);
        $this->hook('{"update_id":2,"message":{}}')->assertStatus(400);
        $this->hook(str_replace('12,', '12.1,', $this->body))->assertStatus(400);
        $this->hook(str_replace('12,', '12,"update_id":3,', $this->body))->assertStatus(400);
        $this->hook(str_replace('-100123', '0', $this->body))->assertStatus(400);
        $this->hook('{"update_id":2,"edited_message":{}}')->assertNoContent();
        $data = json_decode($this->body, true);
        foreach ([time() - 120, time() + 120] as $date) {
            $data['message']['date'] = $date;
            $this->hook(json_encode($data))->assertNoContent();
        }
    }

    public function test_native_scope_opaque_text_duplicate_and_unavailability(): void
    {
        $update = InboundUpdate::parse('123', $this->body, 1024);
        $this->assertSame('  synthetic  ', $update->update->message->text);
        $this->assertSame(['bot_id' => '123', 'update_id' => '12', 'user_id' => '4503599627370495', 'chat_id' => '-100123', 'message_id' => '2', 'message_thread_id' => '27'], $update->context->jsonSerialize());
        $this->mock(UpdateReceipts::class)->shouldReceive('first')->twice()->andReturn(true, false);
        $this->hook()->assertExactJson(['method' => 'sendMessage', 'chat_id' => '-100123', 'message_thread_id' => '27', 'text' => 'Trademinator Client unavailable. Nothing was forwarded.']);
        $this->hook()->assertNoContent();
    }

    public function test_callback_uses_clicker_and_preserves_inline_identifiers(): void
    {
        $body = '{"update_id":15,"callback_query":{"from":{"id":19},"id":"abc","inline_message_id":"xyz","data":"synthetic"}}';
        $this->assertSame(['bot_id' => '123', 'update_id' => '15', 'callback_query_id' => 'abc', 'inline_message_id' => 'xyz', 'user_id' => '19'], InboundUpdate::parse('123', $body, 1024)->context->jsonSerialize());
        $this->mock(UpdateReceipts::class)->shouldReceive('first')->once()->andReturn(true);
        $this->hook($body)->assertOk()->assertJsonPath('method', 'answerCallbackQuery')->assertJsonPath('callback_query_id', 'abc');
    }

    public function test_receipt_failure_is_sanitized(): void
    {
        $this->mock(UpdateReceipts::class)->shouldReceive('first')->once()->andThrow(new RuntimeException($this->secret));
        $this->hook()->assertStatus(503)->assertContent('');
    }

    public function test_offline_check_and_sdk_registration_with_mock_transport(): void
    {
        $this->artisan('proxy:webhook')->assertSuccessful();
        $this->artisan('proxy:webhook install')->assertExitCode(2);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"ok":true,"result":true}')]));
        $stack->push(Middleware::history($history));
        $api = new Api(config('proxy.telegram.token'), false, new GuzzleHttpClient(new Client(['handler' => $stack])));
        $this->assertTrue(Bot::configured()->install($api));
        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('api.telegram.org', $request->getUri()->getHost());
        parse_str((string) $request->getBody(), $fields);
        $this->assertSame(self::URL, $fields['url']);
        $this->assertTrue(hash_equals($this->secret, $fields['secret_token']));
        $this->assertSame('["message","callback_query"]', $fields['allowed_updates']);
        $this->assertSame('1', $fields['drop_pending_updates']);
    }
}
