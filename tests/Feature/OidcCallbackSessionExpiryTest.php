<?php

use Illuminate\Support\Facades\Route;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Ua\LaravelOktaOidc\Support\OidcConfig;

/**
 * The callback stamps okta.session_expires_at from the access token's expires_in in
 * both session_expiry modes, so apps that read the key keep working. With
 * session_expiry=app the middleware simply stops enforcing it.
 */
function fakeOktaCallback(?int $expiresIn): void
{
    $user = (new SocialiteUser)
        ->setRaw(['preferred_username' => 'JDoe@example.edu'])
        ->map(['id' => '00u1', 'name' => 'Jane Doe', 'email' => 'jdoe@example.edu']);

    if ($expiresIn !== null) {
        $user->setExpiresIn($expiresIn);
    }

    $provider = Mockery::mock(AbstractProvider::class);
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->andReturn($provider);
}

beforeEach(function () {
    $this->freezeTime();
});

it('stores the access token expiry by default', function () {
    fakeOktaCallback(3600);

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session(OidcConfig::principalSessionKey()))->toBe('jdoe');
    expect(session(OidcConfig::expiresAtSessionKey()))
        ->toBe(now()->addSeconds(3600)->toIso8601String());
});

it('still stores the access token expiry when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    fakeOktaCallback(3600);

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session(OidcConfig::expiresAtSessionKey()))
        ->toBe(now()->addSeconds(3600)->toIso8601String());
});

it('keeps an app-session login valid after the access token lifetime passes', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    fakeOktaCallback(3600);

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    $this->travel(2)->hours();
    $this->get('/protected')->assertOk();
});

it('expires a token-mode login after the access token lifetime passes', function () {
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    fakeOktaCallback(3600);

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    $this->travel(2)->hours();
    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));
});
