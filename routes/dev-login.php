<?php

use Illuminate\Support\Facades\Route;
use Ua\LaravelOktaOidc\Http\Controllers\DevLoginController;

// Loaded only when DevLogin::enabled(): APP_ENV=local, OKTA_OIDC_DEV_LOGIN=true, a key
// of at least 32 characters, and no cached config.
Route::group([
    'prefix' => config('okta-oidc.routes.prefix', 'auth/oidc'),
    'as' => config('okta-oidc.routes.name_prefix', 'okta-oidc.'),
    'middleware' => config('okta-oidc.routes.middleware', ['web']),
], function () {
    Route::get('dev-login', DevLoginController::class)->name('dev-login');
});
