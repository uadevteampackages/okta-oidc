<?php

/*
 * The callback stores okta.session_expires_at from the access token's expires_in in
 * both session_expiry modes, so apps that read the key keep working. With
 * session_expiry=app the middleware stops enforcing the time.
 */

use Illuminate\Support\Facades\Route;
use Ua\LaravelOktaOidc\Contracts\UserBootstrapper;
use Ua\LaravelOktaOidc\Support\OidcConfig;

beforeEach(function () {
    $this->freezeTime();
});

it('stores the access token expiry by default', function () {
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session(OidcConfig::principalSessionKey()))->toBe('jdoe');
    expect(session(OidcConfig::expiresAtSessionKey()))
        ->toBe(now()->addSeconds(3600)->toIso8601String());
});

it('still stores the access token expiry when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session(OidcConfig::expiresAtSessionKey()))
        ->toBe(now()->addSeconds(3600)->toIso8601String());
});

it('keeps an app-session login valid after the access token lifetime passes', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    $this->travel(2)->hours();
    $this->get('/protected')->assertOk();
});

it('expires a token-mode login after the access token lifetime passes', function () {
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    $this->travel(2)->hours();
    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));
});

it('clears the sign-in keys when the bootstrapper rejects the user', function (string $mode) {
    config()->set('okta-oidc.session_expiry', $mode);
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    app()->instance(UserBootstrapper::class, new class implements UserBootstrapper
    {
        public function bootstrap($request, string $principal, $oidcUser): void
        {
            abort(403);
        }
    });
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertForbidden();

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
    expect(session()->has(OidcConfig::expiresAtSessionKey()))->toBeFalse();
    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));
})->with(['token', 'app']);
