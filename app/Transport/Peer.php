<?php

declare(strict_types=1);

namespace App\Transport;

use GuzzleHttp\Psr7\Message;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use React\Socket\ConnectionInterface;
use Throwable;
use Trademinator\TelegramProtocol\ControlFailure;
use Trademinator\TelegramProtocol\ControlMessage;
use Trademinator\TelegramProtocol\ProtocolVersion;

final class Peer
{
    public readonly string $owner;

    public readonly DeliveryWindow $deliveries;

    public ?string $instance = null;

    public ?ProtocolVersion $version = null;

    public ?string $ping = null;

    public ?int $credentialVersion = null;

    public int $misses = 0;

    public bool $closed = false;

    private bool $blocked = false;

    private string $headers = '';

    private ?MessageBuffer $frames = null;

    private ?string $requestId = null;

    public function __construct(private ConnectionInterface $socket, private Hub $hub, private int $limit)
    {
        $this->owner = bin2hex(random_bytes(16));
        $this->deliveries = new DeliveryWindow;
        $socket->on('data', $this->receive(...));
        $socket->on('drain', function () {
            $this->blocked = false;
        });
        $socket->on('error', fn () => $socket->close());
        $socket->on('close', function () {
            $this->closed = true;
            $this->frames = null;
            $this->hub->detach($this);
        });
    }

    private function receive(#[\SensitiveParameter] string $bytes): void
    {
        if ($this->closed) {
            return;
        }
        try {
            if (! $this->frames) {
                $this->headers .= $bytes;
                $end = strpos($this->headers, "\r\n\r\n");
                if (($end === false ? strlen($this->headers) : $end) > 8192) {
                    $this->close();

                    return;
                }
                if ($end === false) {
                    return;
                }
                $request = Message::parseRequest(substr($this->headers, 0, $end + 4));
                $bytes = substr($this->headers, $end + 4);
                $this->headers = '';
                $response = (new ServerNegotiator(new RequestVerifier))->handshake($request);
                if ($request->getRequestTarget() !== '/ws/' || $request->hasHeader('Origin') || $response->getStatusCode() !== 101) {
                    $this->close();

                    return;
                }
                $this->socket->write(Message::toString($response));
                $this->frames = new BoundedBuffer(new CloseFrameChecker, function ($message) {
                    if ($this->closed) {
                        return;
                    }
                    if ($message->isBinary()) {
                        $this->close(1003);

                        return;
                    }
                    $this->hub->message($this, $message->getPayload());
                }, function (Frame $frame) {
                    if ($this->closed) {
                        return;
                    }
                    match ($frame->getOpcode()) {
                        Frame::OP_PING => $this->send($frame->getPayload(), Frame::OP_PONG),
                        Frame::OP_PONG => $this->hub->pong($this, $frame->getPayload()),
                        default => $this->close(1000, $frame->getPayload()),
                    };
                }, true, null, $this->limit, $this->limit);
            }
            if ($bytes !== '') {
                $this->frames->onData($bytes);
            }
        } catch (Throwable) {
            $this->close(1002);
        }
    }

    public function identify(#[\SensitiveParameter] ControlMessage $auth): void
    {
        $this->requestId = $auth->id;
        $this->instance = $auth->instanceId;
    }

    public function answer(?ControlFailure $error = null): void
    {
        $reply = ['protocol_version' => '1', 'operation' => 'authenticate', 'kind' => $error ? 'failure' : 'success',
            'id' => bin2hex(random_bytes(16)), 'instance_id' => $this->instance, 'reply_to' => $this->requestId];
        if ($error) {
            $reply['error'] = $error->value;
        }
        $this->send(ControlMessage::fromArray($reply)->toJson());
        if ($error) {
            $this->close();
        }
    }

    public function send(#[\SensitiveParameter] string $data, int $opcode = Frame::OP_TEXT): bool
    {
        if ($this->closed || $this->blocked || ! $this->socket->isWritable()) {
            $this->socket->close();

            return false;
        }
        // React accepts this write even when it signals backpressure.
        $this->blocked = ! $this->socket->write((new Frame($data, true, $opcode))->getContents());

        return true;
    }

    public function close(int $code = 1008, ?string $payload = null): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->hub->detach($this);
        if (! $this->frames || $this->blocked) {
            $this->socket->close();

            return;
        }
        $this->socket->end((new Frame($payload ?? pack('n', $code), true, Frame::OP_CLOSE))->getContents());
    }
}
