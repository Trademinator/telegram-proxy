<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\Bot;
use Illuminate\Console\Command;
use Throwable;

final class TelegramWebhook extends Command
{
    protected $signature = 'proxy:webhook {action=check : check (offline), status or install} {--drop-pending : Discard pending updates on installation}';

    protected $description = 'Check the T4 test bot locally or explicitly inspect/install its Telegram webhook';

    public function handle(): int
    {
        $bot = Bot::configured();
        if (! $bot || rtrim((string) config('app.url'), '/').'/api/v1/webhook' !== Bot::URL) {
            $this->error('Webhook disabled or configuration invalid.');

            return self::FAILURE;
        }
        $action = $this->argument('action');
        if ($action === 'check') {
            $this->info('Webhook configuration valid (offline).');

            return self::SUCCESS;
        }
        if (! in_array($action, ['status', 'install'], true) || ($action === 'install' && ! $this->option('drop-pending'))) {
            $this->error('Use status or install --drop-pending with a dedicated test bot.');

            return self::INVALID;
        }
        try {
            $api = $bot->api();
            if ($action === 'install' && ! $bot->install($api)) {
                $this->error('Webhook installation failed.');

                return self::FAILURE;
            }
            $info = $api->getWebhookInfo();
            if ($info->url === Bot::URL && ! $info->lastErrorDate) {
                $this->info('Telegram reports the expected webhook URL and no last error.');

                return self::SUCCESS;
            }
            $this->error('Webhook URL mismatch or Telegram reports a previous delivery error.');
        } catch (Throwable) {
            $this->error('Telegram operation uncertain. Check status before making changes.');
        }

        return self::FAILURE;
    }
}
