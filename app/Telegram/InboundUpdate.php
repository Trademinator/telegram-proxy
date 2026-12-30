<?php

declare(strict_types=1);

namespace App\Telegram;

use InvalidArgumentException;
use SensitiveParameter;
use Telegram\Bot\Objects\Update;
use Trademinator\TelegramProtocol\Json;
use Trademinator\TelegramProtocol\TelegramContext;

final readonly class InboundUpdate
{
    private function __construct(public TelegramContext $context, #[SensitiveParameter] public Update $update, public ?int $date) {}

    public static function parse(string $bot, #[SensitiveParameter] string $body, int $limit): ?self
    {
        $data = Json::decode($body, $limit);
        $fields = ['bot_id' => $bot, 'update_id' => self::number($data['update_id'] ?? null)];
        if (count($data) !== 2) {
            throw new InvalidArgumentException;
        }
        if (! array_key_exists('message', $data) && ! array_key_exists('callback_query', $data)) {
            return null;
        }

        $date = null;
        if (array_key_exists('callback_query', $data)) {
            $callback = $data['callback_query'];
            $fields['callback_query_id'] = $callback->id ?? null;
            $sender = $callback->from ?? null;
            $message = $callback->message ?? null;
            if (isset($callback->inline_message_id)) {
                $fields['inline_message_id'] = $callback->inline_message_id;
            } elseif (! $message) {
                throw new InvalidArgumentException;
            }
        } else {
            $message = $data['message'];
            $sender = $message->from ?? null;
            $date = $message->date ?? null;
            if (! is_int($date) || $date <= 0) {
                throw new InvalidArgumentException;
            }
        }

        $fields['user_id'] = self::number($sender->id ?? null);
        if ($message !== null) {
            $fields['chat_id'] = self::number($message->chat->id ?? null);
            $fields['message_id'] = self::number($message->message_id ?? null);
            if (isset($message->message_thread_id)) {
                $fields['message_thread_id'] = self::number($message->message_thread_id);
            }
            if (isset($message->business_connection_id)) {
                $fields['business_connection_id'] = $message->business_connection_id;
            }
        }

        return new self(TelegramContext::fromArray($fields), new Update(json_decode($body, true, 32, JSON_THROW_ON_ERROR)), $date);
    }

    private static function number(mixed $value): string
    {
        if (! is_int($value)) {
            throw new InvalidArgumentException;
        }

        return (string) $value;
    }

    public function unavailable(): array
    {
        $ids = $this->context->jsonSerialize();
        $text = 'Trademinator Client unavailable. Nothing was forwarded.';
        if (isset($ids['callback_query_id'])) {
            return ['method' => 'answerCallbackQuery', 'callback_query_id' => $ids['callback_query_id'], 'text' => $text];
        }

        return ['method' => 'sendMessage', 'text' => $text] + array_intersect_key($ids, array_flip(['chat_id', 'message_thread_id', 'business_connection_id']));
    }
}
