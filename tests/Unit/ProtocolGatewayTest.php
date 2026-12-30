<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ProtocolGateway;
use PHPUnit\Framework\TestCase;
use Trademinator\TelegramProtocol\ErrorCode;
use Trademinator\TelegramProtocol\ProtocolException;
use Trademinator\TelegramProtocol\ProtocolVersion;

final class ProtocolGatewayTest extends TestCase
{
    public function test_selects_supported_protocol_without_requiring_client_software_version(): void
    {
        $this->assertSame(ProtocolVersion::V1, (new ProtocolGateway)->negotiate('{"protocol_versions":["2","1"]}'));
    }

    public function test_rejects_unsupported_protocol_without_downgrading_silently(): void
    {
        try {
            (new ProtocolGateway)->negotiate('{"protocol_versions":["2"]}');
            $this->fail('Unsupported protocol accepted.');
        } catch (ProtocolException $error) {
            $this->assertSame(ErrorCode::IncompatibleProtocol, $error->errorCode);
        }
    }

    public function test_cannot_turn_bootstrap_into_feature_negotiation(): void
    {
        $this->expectException(ProtocolException::class);
        (new ProtocolGateway)->negotiate('{"protocol_versions":["1"],"permissions":["trade"]}');
    }
}
