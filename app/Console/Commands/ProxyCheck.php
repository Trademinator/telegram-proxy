<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\InfrastructureProbe;
use App\Support\ProtocolGateway;
use Illuminate\Console\Command;
use OKayInc\StatelessSession;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Socket\SocketServer;
use Telegram\Bot\Api;
use Throwable;
use Trademinator\TelegramProtocol\ProtocolVersion;

final class ProxyCheck extends Command
{
    protected $signature = 'proxy:check {--connections : Probe configured MariaDB and Redis; no Telegram calls}';

    protected $description = 'Check the Proxy foundation without contacting Telegram or Clients';

    public function handle(ProtocolGateway $protocol, InfrastructureProbe $probe): int
    {
        $checks = [
            'php' => fn (): bool => PHP_VERSION_ID >= 80500,
            'dependencies' => fn (): bool => class_exists(Api::class)
                && class_exists(StatelessSession::class)
                && class_exists(Loop::class)
                && class_exists(HttpServer::class)
                && class_exists(SocketServer::class)
                && class_exists(Frame::class),
            'protocol' => fn (): bool => $protocol->negotiate('{"protocol_versions":["1"]}') === ProtocolVersion::V1,
            'configuration' => fn (): bool => config('proxy.protocol_versions') === ['1']
                && config('proxy.telegram.paid_broadcasts') === false
                && config('proxy.telegram_sessions.ttl') > 0
                && is_string(config('proxy.telegram_sessions.prefix'))
                && config('proxy.telegram_sessions.prefix') !== ''
                && config('proxy.telegram_sessions.locking') === true
                && config('queue.default') === 'sync'
                && array_keys(config('queue.connections')) === ['sync'],
        ];
        if ($this->option('connections')) {
            $checks['mariadb'] = function () use ($probe): bool {
                $probe->database();

                return true;
            };
            $checks['redis'] = function () use ($probe): bool {
                $probe->redis();

                return true;
            };
        }

        $ok = true;
        foreach ($checks as $name => $check) {
            try {
                $passed = $check();
            } catch (Throwable) {
                // Connection exceptions can contain DSNs/passwords. Never report them.
                $passed = false;
            }
            $this->line($name.': '.($passed ? 'ok' : 'failed'));
            $ok = $ok && $passed;
        }

        if (! $this->option('connections')) {
            $this->line('connections: not checked (use --connections)');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
