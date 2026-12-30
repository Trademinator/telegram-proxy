<?php

declare(strict_types=1);

namespace App\Transport;

use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use Throwable;

final class Bridge
{
    private ?ConnectionInterface $link = null;

    private bool $blocked = false;

    public function accept(ConnectionInterface $socket, Hub $hub, array $limits, #[\SensitiveParameter] string $key): void
    {
        $buffer = '';
        $timeout = Loop::addTimer($limits['handshake_seconds'], fn () => $socket->close());
        $socket->on('error', fn () => $socket->close());
        $socket->on('close', function () use ($socket, &$timeout) {
            if ($timeout) {
                Loop::cancelTimer($timeout);
            }
            if ($this->link === $socket) {
                $this->link = null;
            }
        });
        $socket->on('drain', function () use ($socket) {
            if ($this->link === $socket) {
                $this->blocked = false;
            }
        });
        $socket->on('data', function ($chunk) use (&$buffer, &$timeout, $socket, $key, $hub, $limits) {
            $buffer .= $chunk;
            while (strlen($buffer) >= 4) {
                $size = unpack('N', $buffer)[1];
                if ($size < 1 || $size > ($timeout ? 64 : $limits['envelope_max_bytes'])) {
                    $socket->close();

                    return;
                }
                if (strlen($buffer) < 4 + $size) {
                    return;
                }
                $data = substr($buffer, 4, $size);
                $buffer = substr($buffer, 4 + $size);
                if ($timeout) {
                    if ($this->link || ! hash_equals($key, $data)) {
                        $socket->close();

                        return;
                    }
                    Loop::cancelTimer($timeout);
                    $timeout = null;
                    $this->link = $socket;
                    $this->blocked = false;
                    $this->send('ready');

                    continue;
                }
                try {
                    $hub->deliver($data);
                    if (! $socket->isWritable()) {
                        return;
                    }
                } catch (Throwable) {
                    $socket->close();

                    return;
                }
            }
        });
    }

    public function send(#[\SensitiveParameter] string $data): bool
    {
        if (! $this->link || ! $this->link->isWritable() || $this->blocked) {
            $this->link?->close();

            return false;
        }
        $this->blocked = ! $this->link->write(pack('N', strlen($data)).$data);

        return true;
    }
}
