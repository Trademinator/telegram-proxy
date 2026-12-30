<?php

declare(strict_types=1);

use App\Http\Controllers\InstanceControl;
use App\Http\Controllers\TelegramWebhook;
use Illuminate\Support\Facades\Route;

Route::post('v1/control', InstanceControl::class);
Route::post('v1/webhook', TelegramWebhook::class);
