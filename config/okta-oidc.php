<?php

use Ua\LaravelOktaOidc\Resolvers\UsernamePrincipalResolver;
use Ua\LaravelOktaOidc\Resolvers\SessionUserBootstrapper;

return [
    'driver' => 'okta',

    'okta' => [
        'base_url' => env('OKTA_BASE_URL'),
        'client_id' => env('OKTA_CLIENT_ID'),
        'client_secret' => env('OKTA_CLIENT_SECRET'),
        'redirect' => env('OKTA_REDIRECT_URI'),
        'auth_server_id' => env('OKTA_AUTH_SERVER_ID'),
    ],

    // Timeouts, in seconds, for the calls to Okta during sign-in (the token
    // exchange and the userinfo request). When one fires, the user lands on the
    // sign-in failed page. 0 removes the limit. Other Guzzle options (proxy, verify,
    // handler) go in services.okta.guzzle, which also overrides these.
    'http' => [
        'connect_timeout' => env('OKTA_OIDC_CONNECT_TIMEOUT', 5),
        'timeout' => env('OKTA_OIDC_TIMEOUT', 10),
    ],

    'routes' => [
        'prefix' => 'auth/oidc',
        'middleware' => ['web'],
        'name_prefix' => 'okta-oidc.',
    ],

    'middleware_alias' => 'okta-oidc.auth',

    'scopes' => ['openid', 'profile', 'email'],

    'principal_resolver' => UsernamePrincipalResolver::class,
    'user_bootstrapper' => SessionUserBootstrapper::class,

    'hydrate_guard' => false,

    'user_model' => env('OKTA_OIDC_USER_MODEL', 'App\\Models\\User'),

    'session_keys' => [
        'principal' => 'username',
        'id_token' => 'okta.id_token',
        'expires_at' => 'okta.session_expires_at',
        'authenticated_at' => 'okta.authenticated_at',
    ],

    // What ends an OIDC session:
    //  'token' - the access token's lifetime (expires_in), a fixed cutoff from sign-in.
    //  'app'   - ignore the token's expiry; the session lasts as long as Laravel's
    //            session does (SESSION_LIFETIME, an idle timeout reset on every request).
    'session_expiry' => env('OKTA_OIDC_SESSION_EXPIRY', 'token'),

    // Absolute limit, in minutes from sign-in, for 'app' sessions, however active the
    // user is. Past it the next request goes back through Okta. 0 removes the limit;
    // values above a year (525600) are capped at a year.
    // Ignored in 'token' mode, where the token expiry already sets an absolute limit.
    'session_max_lifetime' => env('OKTA_OIDC_SESSION_MAX_LIFETIME', 600),

    'session_claims' => [
        'okta.name' => 'getName',
        'okta.email' => 'getEmail',
        'okta.raw_claims' => '@raw',
    ],

    'redirects' => [
        'after_login' => '/',
        'after_logout' => null,
    ],

    'messages' => [
        'expired' => 'Your session expired. Sign in again and retry the action.',
        'failed' => 'We could not sign you in. Try again, and contact support if this keeps happening.',
        'logged_out' => 'You have been successfully signed out. Please use the button below to sign in again.',
    ],

    'expired_request_status' => 419,
    'federated_logout' => true,

    // Local-only sign-in that skips Okta, for developers and AI agents testing the
    // app in a browser. It signs in through the same principal resolver and user
    // bootstrapper as the Okta callback, with claims you choose. The route exists
    // only when this is true AND APP_ENV is 'local'; never set it in Vault.
    'dev_login' => [
        'enabled' => env('OKTA_OIDC_DEV_LOGIN', false),

        // Required on every dev login request as ?key=. Random, at least 32
        // characters, local .env only. Without it the route is not registered.
        // php -r 'echo bin2hex(random_bytes(16)), PHP_EOL;'
        'key' => env('OKTA_OIDC_DEV_LOGIN_KEY'),

        // Seconds until the session expires in 'token' mode (Okta's expires_in).
        'expires_in' => 28800,

    ],
];
