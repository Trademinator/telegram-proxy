<?php

declare(strict_types=1);

namespace App\Support;

use Trademinator\TelegramProtocol\HandshakeOffer;
use Trademinator\TelegramProtocol\Negotiator;
use Trademinator\TelegramProtocol\ProtocolVersion;

/** Pure bootstrap adapter; authentication and connection binding belong to later milestones. */
final class ProtocolGateway
{
    public function negotiate(#[\SensitiveParameter] string $offer): ProtocolVersion
    {
        return Negotiator::select(HandshakeOffer::fromJson($offer), [ProtocolVersion::V1]);
    }
}
