<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Storage\OperationalSettings;
use App\Storage\TransientLeases;
use App\Support\ProtocolGateway;
use App\Transport\Bridge;
use App\Transport\Hub;
use App\Transport\Peer;
use Illuminate\Console\Command;
use React\EventLoop\Loop;
use React\Socket\LimitingServer;
use React\Socket\SecureServer;
use React\Socket\TcpServer;
use React\Socket\UnixServer;
use Throwable;

final class ProxySocket extends Command
{
    protected $signature = 'proxy:socket {directory} {--tcp}';

    protected $description = 'Run the loopback WSS simulation in a private testing directory';

    public function handle(OperationalSettings $settings, TransientLeases $leases, ProtocolGateway $protocol): int
    {
        if (! app()->environment('testing') || ! extension_loaded('pcntl')) {
            $this->error('Requires testing environment and pcntl.');

            return self::FAILURE;
        }
        $dir = realpath($this->argument('directory'));
        $path = $dir.'/bridge.sock';
        $created = false;
        try {
            if (! $dir || ! is_dir($dir) || (fileperms($dir) & 077) !== 0 || fileowner($dir) !== posix_geteuid()) {
                throw new \RuntimeException;
            }
            $limits = $settings->all();
            $bridge = new Bridge;
            $clientKey = file_get_contents($dir.'/clients.key');
            $ipcKey = file_get_contents($dir.'/bridge.key');
            if (! preg_match('/^[0-9a-f]{64}$/D', $clientKey) || ! preg_match('/^[0-9a-f]{64}$/D', $ipcKey) || $clientKey === $ipcKey) {
                throw new \RuntimeException;
            }
            $hub = new Hub($leases, $protocol, $bridge, $limits, $clientKey);
            $tcp = new LimitingServer(new TcpServer('127.0.0.1:0'), $limits['socket_connections']);
            $tcp->on('connection', function ($socket) use ($limits) {
                $timer = Loop::addTimer($limits['handshake_seconds'], fn () => $socket->close());
                $socket->on('close', fn () => Loop::cancelTimer($timer));
                $socket->once('data', fn () => Loop::cancelTimer($timer));
            });
            $wss = new SecureServer($tcp, null, ['local_cert' => $dir.'/server.pem', 'local_pk' => $dir.'/server.key']);
            $ipc = new LimitingServer($this->option('tcp') ? new TcpServer('127.0.0.1:0') : new UnixServer($path), 4);
            $created = ! $this->option('tcp');
            $ipc->on('connection', fn ($socket) => $bridge->accept($socket, $hub, $limits, $ipcKey));
            $wss->on('connection', function ($socket) use ($hub, $limits) {
                $peer = new Peer($socket, $hub, max($limits['control_max_bytes'], $limits['envelope_max_bytes']));
                $timer = Loop::addTimer($limits['handshake_seconds'] + $limits['connection_probe_seconds'], function () use ($peer) {
                    if (! $peer->version) {
                        $peer->close();
                    }
                });
                $socket->on('close', fn () => Loop::cancelTimer($timer));
            });
            $stop = function () use ($wss, $tcp, $ipc, $hub) {
                $wss->close();
                $ipc->close();
                $hub->stop();
                Loop::addTimer(0.2, function () use ($tcp, $ipc) {
                    foreach ([$tcp, $ipc] as $server) {
                        foreach ($server->getConnections() as $socket) {
                            $socket->close();
                        }
                    }
                    Loop::stop();
                });
            };
            Loop::addSignal(SIGTERM, $stop);
            Loop::addSignal(SIGINT, $stop);
            $this->line($tcp->getAddress().' '.$ipc->getAddress());
            Loop::run();

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Socket service failed.');

            return self::FAILURE;
        } finally {
            if ($created && file_exists($path)) {
                unlink($path);
            }
        }
    }
}
