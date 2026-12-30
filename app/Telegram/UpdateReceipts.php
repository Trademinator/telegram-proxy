<?php

declare(strict_types=1);

namespace App\Telegram;

use Illuminate\Support\Facades\Redis;
use Trademinator\TelegramProtocol\TelegramContext;

class UpdateReceipts
{
    public function first(TelegramContext $context): bool
    {
        $ids = $context->jsonSerialize();

        return (bool) Redis::connection('proxy_state')->set('proxy:webhook:'.$ids['bot_id'].':'.$ids['update_id'], '1', 'EX', 86400, 'NX');
    }
}
