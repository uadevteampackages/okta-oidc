<?php

use Ua\LaravelOktaOidc\Support\OidcConfig;

it('returns the configured driver', function () {
    config()->set('okta-oidc.driver', 'custom');

    expect(OidcConfig::driver())->toBe('custom');
});

it('defaults driver to okta', function () {
    expect(OidcConfig::driver())->toBe('okta');
});

it('returns configured scopes', function () {
    config()->set('okta-oidc.scopes', ['openid', 'profile']);

    expect(OidcConfig::scopes())->toBe(['openid', 'profile']);
});

it('defaults scopes to openid, profile, email', function () {
    expect(OidcConfig::scopes())->toBe(['openid', 'profile', 'email']);
});

it('builds route names with prefix', function () {
    config()->set('okta-oidc.routes.name_prefix', 'oidc.');

    expect(OidcConfig::routeName('login'))->toBe('oidc.login');
    expect(OidcConfig::routeName('callback'))->toBe('oidc.callback');
});

it('returns principal session key', function () {
    config()->set('okta-oidc.session_keys.principal', 'user_id');

    expect(OidcConfig::principalSessionKey())->toBe('user_id');
});

it('defaults principal session key to username', function () {
    expect(OidcConfig::principalSessionKey())->toBe('username');
});

it('returns id token session key', function () {
    config()->set('okta-oidc.session_keys.id_token', 'custom.id_token');

    expect(OidcConfig::idTokenSessionKey())->toBe('custom.id_token');
});

it('defaults id token session key', function () {
    expect(OidcConfig::idTokenSessionKey())->toBe('okta.id_token');
});

it('returns expires at session key', function () {
    config()->set('okta-oidc.session_keys.expires_at', 'custom.expires');

    expect(OidcConfig::expiresAtSessionKey())->toBe('custom.expires');
});

it('defaults expires at session key', function () {
    expect(OidcConfig::expiresAtSessionKey())->toBe('okta.session_expires_at');
});

it('returns after login redirect', function () {
    config()->set('okta-oidc.redirects.after_login', '/dashboard');

    expect(OidcConfig::afterLoginRedirect())->toBe('/dashboard');
});

it('defaults after login redirect to /', function () {
    expect(OidcConfig::afterLoginRedirect())->toBe('/');
});

it('returns after logout redirect', function () {
    config()->set('okta-oidc.redirects.after_logout', '/goodbye');

    expect(OidcConfig::afterLogoutRedirect())->toBe('/goodbye');
});

it('returns null for after logout redirect by default', function () {
    expect(OidcConfig::afterLogoutRedirect())->toBeNull();
});

it('returns federated logout setting', function () {
    config()->set('okta-oidc.federated_logout', false);

    expect(OidcConfig::federatedLogout())->toBeFalse();
});

it('defaults federated logout to true', function () {
    expect(OidcConfig::federatedLogout())->toBeTrue();
});

it('returns configured user model', function () {
    config()->set('okta-oidc.user_model', 'App\\Models\\Employee');

    expect(OidcConfig::userModel())->toBe('App\\Models\\Employee');
});

it('defaults user model to App\\Models\\User', function () {
    expect(OidcConfig::userModel())->toContain('App\\Models\\User');
});

it('defaults to expiring with the access token', function () {
    expect(OidcConfig::expiresWithAppSession())->toBeFalse();
});

it('expires with the app session when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    expect(OidcConfig::expiresWithAppSession())->toBeTrue();
});

it('accepts session_expiry app in any case and with surrounding spaces', function () {
    config()->set('okta-oidc.session_expiry', ' APP ');

    expect(OidcConfig::expiresWithAppSession())->toBeTrue();
});

it('falls back to the access token expiry for an unknown session_expiry value', function () {
    config()->set('okta-oidc.session_expiry', 'forever');

    expect(OidcConfig::expiresWithAppSession())->toBeFalse();
});

it('defaults session_max_lifetime to 10 hours', function () {
    expect(OidcConfig::sessionMaxLifetime())->toBe(600);
});

it('returns a configured session_max_lifetime from an env string', function () {
    config()->set('okta-oidc.session_max_lifetime', '120');

    expect(OidcConfig::sessionMaxLifetime())->toBe(120);
});

it('uses the default session_max_lifetime for a value that is not a whole number', function (mixed $value) {
    config()->set('okta-oidc.session_max_lifetime', $value);

    expect(OidcConfig::sessionMaxLifetime())->toBe(600);
})->with([null, '', '   ', 'abc', 'ten', '10h', '0.5', 1.5, true, false]);

it('accepts a whole-number session_max_lifetime with surrounding spaces', function () {
    config()->set('okta-oidc.session_max_lifetime', ' 120 ');

    expect(OidcConfig::sessionMaxLifetime())->toBe(120);
});

it('removes the session_max_lifetime limit for 0 or less', function (mixed $value) {
    config()->set('okta-oidc.session_max_lifetime', $value);

    expect(OidcConfig::sessionMaxLifetime())->toBeNull();
})->with([0, '0', -5]);

it('returns the configured authenticated_at session key', function () {
    config()->set('okta-oidc.session_keys.authenticated_at', 'custom.signed_in');

    expect(OidcConfig::authenticatedAtSessionKey())->toBe('custom.signed_in');
});

it('defaults the authenticated_at session key', function () {
    expect(OidcConfig::authenticatedAtSessionKey())->toBe('okta.authenticated_at');
});

it('caps session_max_lifetime at a year', function () {
    config()->set('okta-oidc.session_max_lifetime', PHP_INT_MAX);

    expect(OidcConfig::sessionMaxLifetime())->toBe(525600);
});
