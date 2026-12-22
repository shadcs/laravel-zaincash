<?php

use Ferga\ZainCash\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::post(trim((string) config('zaincash.webhook.path'), '/'), WebhookController::class)
    ->middleware(config('zaincash.webhook.middleware', []))
    ->name('zaincash.webhook');
