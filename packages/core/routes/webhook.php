<?php

use Cobrancas\Core\Http\WebhookController;
use Illuminate\Support\Facades\Route;

// Sem grupo "web": não há CSRF nem sessão. A autenticidade é checada pelo driver.
Route::post(config('cobrancas.webhook.path', 'cobrancas/webhook').'/{driver}/{account?}', WebhookController::class)
    ->middleware(config('cobrancas.webhook.middleware', []))
    ->name('cobrancas.webhook');
