<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\StegoPay\StegoPay;

Route::post(StegoPay::WEBHOOK_PATH, [StegoPay::class, 'webhook'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('extensions.gateways.stegopay.webhook');
