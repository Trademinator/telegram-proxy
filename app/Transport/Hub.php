<?php

declare(strict_types=1);

namespace App\Transport;

use App\Storage\InstanceCredentials;
use App\Storage\TransientLeases;
use App\Support\ProtocolGateway;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use Throwable;
use Trademinator\TelegramProtocol\ControlFailure;
use Trademinator\TelegramProtocol\ControlKind;
use Trademinator\TelegramProtocol\ControlMessage;
use Trademinator\TelegramProtocol\ControlOperation;
use Trademinator\TelegramProtocol\Decoder;
use Trademinator\TelegramProtocol\DeliveryKind;
use Trademinator\TelegramProtocol\DeliveryMessage;
use Trademinator\TelegramProtocol\Negotiator;
use Trademinator\TelegramProtocol\ProtocolException;
use Trademinator\TelegramProtocol\ProtocolVersion;
use Trademinator\TelegramProtocol\Sender;

final class Hub
{
    private array $active = [];

    private array $waiting = [];

    private array $probes = [];

    private array $beats = [];

    private bool $stopping = false;

    public function __construct(private TransientLeases $leases, private ProtocolGateway $protocol,
        private Bridge $bridge, private array $limits, private InstanceCredentials $credentials) {}

    public function message(Peer $peer, #[\SensitiveParameter] string $data): void
    {
        if ($peer->instance === null) {
            $auth = ControlMessage::fromJson($data, $this->limits['control_max_bytes']);
            if ($auth->operation !== ControlOperation::Authenticate || $auth->kind !== ControlKind::Request) {
                $peer->close();

                return;
            }
            $peer->identify($auth);
            try {
                $peer->credentialVersion = $this->credentials->authenticate($auth->instanceId, $auth->jsonSerialize()['secret']);
            } catch (Throwable) {
                $peer->answer(ControlFailure::InternalError);

                return;
            }
            if ($peer->credentialVersion === null) {
                $peer->answer(ControlFailure::Unauthenticated);

                return;
            }
            $this->claim($peer);

            return;
        }
        if (! $this->current($peer)) {
            $peer->close();

            return;
        }
        if (! $peer->version) {
            $peer->version = $this->protocol->negotiate($data);
            $peer->send(Negotiator::selectionJson($peer->version));

            return;
        }
        $envelope = Decoder::fromJson($data, Sender::Client, $peer->version,
            $this->limits['envelope_max_bytes'], $this->limits['control_max_bytes'], $this->limits['file_metadata_max_bytes']);
        if ($envelope->instanceId !== $peer->instance) {
            $peer->close();

            return;
        }
        if ($envelope instanceof DeliveryMessage) {
            $peer->deliveries->track($envelope, Sender::Client, $this->limits, time());
        }
        if (! $this->bridge->send($data)) {
            $peer->close(1013);
        }
    }

    public function deliver(#[\SensitiveParameter] string $data): void
    {
        $envelope = Decoder::fromJson($data, Sender::Proxy, ProtocolVersion::V1,
            $this->limits['envelope_max_bytes'], $this->limits['control_max_bytes'], $this->limits['file_metadata_max_bytes']);
        $peer = $this->active[$envelope->instanceId] ?? null;
        $suffix = ' '.$envelope->instanceId.' '.$envelope->id;
        if (! $peer || $peer->version !== $envelope->protocolVersion || ! $this->current($peer)) {
            $this->bridge->send('unavailable'.$suffix);

            return;
        }
        if ($envelope instanceof DeliveryMessage) {
            try {
                $now = time();
                if ($envelope->kind === DeliveryKind::Request) {
                    $envelope->assertFreshAt($now, $this->limits['telegram_max_age_seconds'], $this->limits['telegram_clock_skew_seconds']);
                    if ($envelope->deadlineAt - $envelope->receivedAt > $this->limits['delivery_timeout_seconds']
                        || ! $this->leases->claimUpdate($envelope)) {
                        $this->bridge->send('rejected'.$suffix);

                        return;
                    }
                }
                $peer->deliveries->track($envelope, Sender::Proxy, $this->limits, $now);
            } catch (ProtocolException) {
                $this->bridge->send('rejected'.$suffix);

                return;
            } catch (Throwable) {
                $this->bridge->send('unavailable'.$suffix);

                return;
            }
        }
        if (! $peer->send($data)) {
            $this->bridge->send('unavailable'.$suffix);
        }
    }

    private function ttl(): int
    {
        return 3 * $this->limits['heartbeat_seconds'] + 10;
    }

    private function current(Peer $peer): bool
    {
        if (($this->active[$peer->instance] ?? null) !== $peer) {
            return false;
        }
        try {
            if ($this->credentials->current($peer->instance, $peer->credentialVersion)
                && $this->leases->refresh($peer->instance, $peer->owner, $this->ttl())) {
                return true;
            }
        } catch (Throwable) {
        }
        $peer->close(1011);

        return false;
    }

    private function claim(Peer $peer): void
    {
        $id = $peer->instance;
        if ($this->stopping || $peer->closed) {
            return;
        }
        try {
            if (! $this->credentials->current($id, $peer->credentialVersion)) {
                $peer->answer(ControlFailure::Unauthenticated);

                return;
            }
        } catch (Throwable) {
            $peer->answer(ControlFailure::InternalError);

            return;
        }
        if (isset($this->waiting[$id])) {
            $peer->answer(ControlFailure::ConnectionConflict);

            return;
        }
        if (($old = $this->active[$id] ?? null) && $this->current($old)) {
            $nonce = random_bytes(12);
            $this->waiting[$id] = $peer;
            $timer = Loop::addTimer($this->limits['connection_probe_seconds'], function () use ($old, $id) {
                if (($this->active[$id] ?? null) === $old) {
                    $old->close(1001);
                }
            });
            $this->probes[$id] = [$nonce, $timer];
            $old->send($nonce, Frame::OP_PING);

            return;
        }
        try {
            if (! $this->leases->acquire($id, $peer->owner, $this->ttl())) {
                $peer->answer(ControlFailure::ConnectionConflict);

                return;
            }
        } catch (Throwable) {
            $peer->answer(ControlFailure::InternalError);

            return;
        }
        $this->active[$id] = $peer;
        $this->beats[$id] = Loop::addPeriodicTimer($this->limits['heartbeat_seconds'], function () use ($peer, $id) {
            if (! $this->current($peer) || isset($this->waiting[$id])) {
                return;
            }
            if ($peer->ping !== null && ++$peer->misses >= $this->limits['missed_heartbeats']) {
                $peer->close(1001);

                return;
            }
            $peer->ping = random_bytes(12);
            $peer->send($peer->ping, Frame::OP_PING);
        });
        $peer->answer();
    }

    public function pong(Peer $peer, string $nonce): void
    {
        $id = $peer->instance;
        if (($this->active[$id] ?? null) !== $peer) {
            return;
        }
        if (($this->probes[$id][0] ?? null) === $nonce) {
            if (! $this->current($peer)) {
                return;
            }
            $this->cancelProbe($id)->answer(ControlFailure::ConnectionConflict);
        } elseif ($peer->ping !== $nonce) {
            return;
        }
        $peer->ping = null;
        $peer->misses = 0;
    }

    private function cancelProbe(string $id): Peer
    {
        $peer = $this->waiting[$id];
        Loop::cancelTimer($this->probes[$id][1]);
        unset($this->waiting[$id],$this->probes[$id]);

        return $peer;
    }

    public function detach(Peer $peer): void
    {
        $id = $peer->instance;
        if (($this->waiting[$id] ?? null) === $peer) {
            $this->cancelProbe($id);

            return;
        }
        if (($this->active[$id] ?? null) !== $peer) {
            return;
        }
        Loop::cancelTimer($this->beats[$id]);
        unset($this->active[$id],$this->beats[$id]);
        try {
            $this->leases->release($id, $peer->owner);
        } catch (Throwable) {
        }
        if (isset($this->waiting[$id])) {
            $this->claim($this->cancelProbe($id));
        }
    }

    public function stop(): void
    {
        $this->stopping = true;
        foreach ([...array_values($this->waiting), ...array_values($this->active)] as $peer) {
            $peer->close(1001);
        }
    }
}
