<?php

declare(strict_types=1);

namespace App\Transport;

use SensitiveParameter;
use Trademinator\TelegramProtocol\Decoder;
use Trademinator\TelegramProtocol\DeliveryKind;
use Trademinator\TelegramProtocol\DeliveryMessage;
use Trademinator\TelegramProtocol\DeliveryReference;
use Trademinator\TelegramProtocol\ErrorCode;
use Trademinator\TelegramProtocol\ProtocolException;
use Trademinator\TelegramProtocol\Sender;

/** Per-socket correlation only. No payloads, timers for replay, or authority beyond the connection. */
final class DeliveryWindow
{
    /** @var array<string,array{ref:DeliveryReference,until:int,ack:bool,final:bool,deleted:bool}> */
    private array $pending = [];

    public function track(#[SensitiveParameter] DeliveryMessage $record, Sender $sender, array $limits, int $now): void
    {
        foreach ($this->pending as $key => $entry) {
            if ($now >= $entry['until']) {
                unset($this->pending[$key]);
            }
        }
        if (isset($this->pending[$record->id])) {
            throw new ProtocolException(ErrorCode::InvalidEnvelope);
        }
        if ($record->kind === DeliveryKind::Notification) {
            return;
        }
        if ($record->replyTo !== null) {
            $id = $record->replyTo;
            $original = $this->pending[$id] ?? throw new ProtocolException(ErrorCode::InvalidEnvelope);
            if ($record->kind === DeliveryKind::Receipt) {
                Decoder::assertReceiptTo($record, $sender, $original['ref']);
                if ($original['ack']) {
                    throw new ProtocolException(ErrorCode::InvalidEnvelope);
                }
                if ($original['ref']->kind === DeliveryKind::Request) {
                    $this->pending[$id]['ack'] = true;
                } else {
                    unset($this->pending[$id]);
                }

                return;
            }
            $record->assertReplyTo($original['ref']);
            if ($record->kind === DeliveryKind::DeleteOriginal) {
                if ($original['deleted']) {
                    throw new ProtocolException(ErrorCode::InvalidEnvelope);
                }
                $this->pending[$id]['deleted'] = true;
            } elseif ($original['final']) {
                throw new ProtocolException(ErrorCode::InvalidEnvelope);
            } elseif (in_array($record->kind, [DeliveryKind::Response, DeliveryKind::LateResponse], true)) {
                $this->pending[$id]['final'] = true;
            }
        }
        if (count($this->pending) >= $limits['delivery_reference_limit']) {
            throw new ProtocolException(ErrorCode::RateLimited);
        }
        $this->pending[$record->id] = ['ref' => $record->reference(),
            'until' => $now + $limits['delivery_reference_seconds'],
            'ack' => false, 'final' => false, 'deleted' => false];
    }
}
