<?php

declare(strict_types=1);

namespace App\Telegram;

use GuzzleHttp\Client;
use SensitiveParameter;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;

final readonly class Bot
{
    public const URL = 'https://telegram.proxy.trademinator.com/api/v1/webhook';

    private function __construct(public string $id, #[SensitiveParameter] private string $token, #[SensitiveParameter] private string $secret) {}

    public static function configured(): ?self
    {
        $token = config('proxy.telegram.token');
        $secret = config('proxy.telegram.webhook_secret');
        if (config('proxy.telegram.enabled') !== true || config('app.debug') || config('proxy.telegram.paid_broadcasts') !== false
            || ! is_string($token) || ! preg_match('/\A([1-9][0-9]{0,17}):[a-zA-Z0-9_-]{20,}\z/', $token, $parts)
            || ! is_string($secret) || ! preg_match('/\A[a-zA-Z0-9_-]{32,256}\z/', $secret)) {
            return null;
        }

        return new self($parts[1], $token, $secret);
    }

    public function accepts(#[SensitiveParameter] array $headers): bool
    {
        return count($headers) === 1 && hash_equals($this->secret, $headers[0]);
    }

    public function api(): Api
    {
        $http = new GuzzleHttpClient(new Client(['allow_redirects' => false]));

        return new Api($this->token, false, $http);
    }

    public function install(Api $api): bool
    {
        return $api->setWebhook(['url' => self::URL, 'secret_token' => $this->secret,
            'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => true]);
    }
}
