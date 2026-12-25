<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;
use Maicol07\OIDCClient\Controllers\OIDCController;
use Maicol07\OIDCClient\Http\OIDCStateMiddleware;

Route::group([
    'prefix' => config('oidc.routes.prefix', 'oidc'),
    'middleware' => config('oidc.routes.middleware', ['web']),
    'as' => config('oidc.routes.name', 'oidc.'),
], static function (): void {
    Route::get(config('oidc.routes.login', 'login'), [OIDCController::class, 'login'])
        ->name('login');
    Route::get(config('oidc.routes.logout', 'logout'), [OIDCController::class, 'logout'])
        ->name('logout');
    $callback = Route::match(['get', 'post'], config('oidc.routes.callback', 'callback'), [OIDCController::class, 'callback'])
        ->name('callback');

    if (! config('oidc.disable_state_middleware_for_post_callback', false)) {
        // The provider cannot send a CSRF token: the state is verified instead.
        // PreventRequestForgery is the parent of VerifyCsrfToken since Laravel 13.
        $callback->middleware(OIDCStateMiddleware::class)
            ->withoutMiddleware([VerifyCsrfToken::class, PreventRequestForgery::class]);
    }
});
