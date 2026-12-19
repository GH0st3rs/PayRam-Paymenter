<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\PayRam\PayRam;

// The CSRF middleware has a different class name depending on the Laravel version
// Paymenter runs on (VerifyCsrfToken, ValidateCsrfToken, PreventRequestForgery).
// Excluding a subclass does not remove its parent from the route, so exclude every
// class that exists. A webhook is a server-to-server POST and never has a CSRF token.
$csrfMiddleware = array_values(array_filter([
    PreventRequestForgery::class,
    ValidateCsrfToken::class,
    VerifyCsrfToken::class,
], 'class_exists'));

Route::post('/extensions/gateways/payram/webhook', [PayRam::class, 'webhook'])
    ->withoutMiddleware($csrfMiddleware)
    ->name('extensions.gateways.payram.webhook');
