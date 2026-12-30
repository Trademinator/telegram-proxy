<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Storage\OperationalSettings;
use App\Telegram\Bot;
use App\Telegram\InboundUpdate;
use App\Telegram\UpdateReceipts;
use Illuminate\Http\Request;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class TelegramWebhook
{
    public function __invoke(#[SensitiveParameter] Request $request, OperationalSettings $settings, UpdateReceipts $receipts): Response
    {
        $headers = ['Cache-Control' => 'no-store'];
        $bot = Bot::configured();
        if (! $bot) {
            return response('', 404, $headers);
        }
        if (! $request->isSecure() || $request->getQueryString() !== null || $request->getRealMethod() !== 'POST') {
            return response('', 400, $headers);
        }
        if (! $bot->accepts($request->headers->all('X-Telegram-Bot-Api-Secret-Token'))) {
            return response('', 403, $headers);
        }
        if ($request->getContentTypeFormat() !== 'json') {
            return response('', 415, $headers);
        }
        try {
            $limits = $settings->all();
        } catch (Throwable) {
            return response('', 503, $headers);
        }
        $body = $request->getContent();
        if (strlen($body) > $limits['webhook_max_bytes']) {
            return response('', 413, $headers);
        }
        try {
            $update = InboundUpdate::parse($bot->id, $body, $limits['webhook_max_bytes']);
        } catch (Throwable) {
            return response('', 400, $headers);
        }
        $now = time();
        if (! $update || ($update->date !== null && ($update->date < $now - $limits['telegram_max_age_seconds']
            || $update->date > $now + $limits['telegram_clock_skew_seconds']))) {
            return response('', 204, $headers);
        }
        try {
            if (! $receipts->first($update->context)) {
                return response('', 204, $headers);
            }
        } catch (Throwable) {
            return response('', 503, $headers);
        }

        // T4 has no paired destination. Reply inline, without a second API call.
        return response()->json($update->unavailable(), 200, $headers);
    }
}
