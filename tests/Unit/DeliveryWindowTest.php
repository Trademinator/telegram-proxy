<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Transport\DeliveryWindow;
use PHPUnit\Framework\TestCase;
use Trademinator\TelegramProtocol\DeliveryMessage;
use Trademinator\TelegramProtocol\ErrorCode;
use Trademinator\TelegramProtocol\ProtocolException;
use Trademinator\TelegramProtocol\Sender;

final class DeliveryWindowTest extends TestCase
{
    private const LIMITS = ['delivery_reference_limit' => 8, 'delivery_reference_seconds' => 60];

    private function record(string $kind, string $id, ?string $reply = null, string $callback = '1000'): DeliveryMessage
    {
        $data = ['protocol_version' => '1', 'kind' => $kind, 'id' => $id, 'instance_id' => 'fixture', 'priority' => 'normal'];
        if ($reply !== null) {
            $data['reply_to'] = $reply;
        }
        if ($kind === 'receipt') {
            $data['status'] = 'delivered';
        } else {
            $data['telegram'] = ['bot_id' => '1', 'user_id' => '2', 'update_id' => '3', 'callback_query_id' => $callback];
            $data['payload'] = 'synthetic opaque marker';
        }
        if ($kind === 'request') {
            $data += ['received_at' => 100, 'deadline_at' => 130];
        }

        return DeliveryMessage::fromArray($data);
    }

    private function rejected(callable $call, ErrorCode $error = ErrorCode::InvalidEnvelope): void
    {
        try {
            $call();
            self::fail('Expected rejection');
        } catch (ProtocolException $exception) {
            self::assertSame($error, $exception->errorCode);
        }
    }

    public function test_records_are_scoped_to_one_live_socket_and_never_retain_bodies(): void
    {
        $window = new DeliveryWindow;
        $window->track($this->record('request', 'a'), Sender::Proxy, self::LIMITS, 100);
        $this->assertStringNotContainsString('synthetic opaque marker', serialize($window));
        $ack = $this->record('receipt', 'r', 'a');
        $this->rejected(fn () => $window->track($ack, Sender::Proxy, self::LIMITS, 101));
        $window->track($ack, Sender::Client, self::LIMITS, 101);
        $this->rejected(fn () => $window->track($ack, Sender::Client, self::LIMITS, 101));
        $wrong = $this->record('progress', 'bad', 'a', '1e3');
        $this->rejected(fn () => $window->track($wrong, Sender::Client, self::LIMITS, 102));
        $window->track($this->record('progress', 'p', 'a'), Sender::Client, self::LIMITS, 103);
        $window->track($this->record('receipt', 'r2', 'p'), Sender::Proxy, self::LIMITS, 104);
        $late = $this->record('late_response', 'l', 'a');
        $window->track($late, Sender::Client, self::LIMITS, 132);
        $this->rejected(fn () => $window->track($this->record('response', 'l2', 'a'), Sender::Client, self::LIMITS, 133));
        $this->rejected(fn () => (new DeliveryWindow)->track($late, Sender::Client, self::LIMITS, 132));
    }

    public function test_expiry_and_capacity_fail_closed(): void
    {
        $window = new DeliveryWindow;
        $limits = ['delivery_reference_limit' => 1] + self::LIMITS;
        $window->track($this->record('request', 'a'), Sender::Proxy, $limits, 100);
        $this->rejected(fn () => $window->track($this->record('request', 'b'), Sender::Proxy, $limits, 110), ErrorCode::RateLimited);
        $this->rejected(fn () => $window->track($this->record('response', 'b', 'a'), Sender::Client, $limits, 160));
        $window->track($this->record('request', 'b'), Sender::Proxy, $limits, 160);
    }
}
