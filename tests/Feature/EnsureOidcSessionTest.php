<?php

use Illuminate\Support\Facades\Route;
use Ua\LaravelOktaOidc\Support\OidcConfig;

beforeEach(function () {
    Route::middleware(['web', 'okta-oidc.auth'])->group(function () {
        Route::get('/protected', fn () => 'ok');
        Route::post('/protected', fn () => 'ok');
    });
});

it('allows access with a valid session', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->get('/protected')
        ->assertOk()
        ->assertSee('ok');
});

it('redirects safe methods to login when session is missing', function () {
    $this->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('redirects safe methods to login when principal is missing', function () {
    $this->withSession([
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('redirects safe methods to login when session is expired', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('redirects safe methods to login when expires_at is empty', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('stores the intended url for safe methods', function () {
    $this->get('/protected');

    expect(session('url.intended'))->toBe('http://localhost/protected');
});

it('redirects unsafe methods to expired page', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->post('/protected')
        ->assertRedirect(route(OidcConfig::routeName('expired')));
});

it('returns json for expired ajax requests', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->postJson('/protected')
        ->assertStatus(419)
        ->assertJsonStructure(['message', 'reauth_url']);
});

it('returns json for expired ajax GET requests', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->getJson('/protected')
        ->assertStatus(419)
        ->assertJsonStructure(['message', 'reauth_url']);
});

it('returns 409 with X-Inertia-Location to login for safe Inertia requests when session is missing', function () {
    $response = $this->withHeaders(['X-Inertia' => 'true'])->get('/protected');

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))
        ->toBe(route(OidcConfig::routeName('login')));
});

it('returns 409 with X-Inertia-Location to login for safe Inertia requests when session is expired', function () {
    $response = $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->withHeaders(['X-Inertia' => 'true'])->get('/protected');

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))
        ->toBe(route(OidcConfig::routeName('login')));
});

it('stores the intended url for safe Inertia requests', function () {
    $this->withHeaders(['X-Inertia' => 'true'])->get('/protected');

    expect(session('url.intended'))->toBe('http://localhost/protected');
});

it('returns 409 with X-Inertia-Location to expired page for unsafe Inertia requests', function () {
    $response = $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->withHeaders(['X-Inertia' => 'true'])->post('/protected');

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))
        ->toBe(route(OidcConfig::routeName('expired')));
});

it('does not store intended url for unsafe Inertia requests', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->withHeaders(['X-Inertia' => 'true'])->post('/protected');

    expect(session('url.intended'))->toBeNull();
});

it('allows valid sessions for Inertia requests', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->withHeaders(['X-Inertia' => 'true'])->get('/protected')
        ->assertOk()
        ->assertSee('ok');
});

it('prefers Inertia branch over JSON branch when both headers are present', function () {
    $response = $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subMinute()->toIso8601String(),
    ])->withHeaders([
        'X-Inertia' => 'true',
        'Accept' => 'application/json',
    ])->post('/protected');

    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))->not->toBeNull();
});

it('ignores an expired access token when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subHours(3)->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => now()->subHours(4)->toIso8601String(),
    ]);

    $this->get('/protected')->assertOk();
    $this->post('/protected')->assertOk();
});

it('rejects a principal the OIDC callback did not write when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession([OidcConfig::principalSessionKey() => 'jdoe'])
        ->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('rejects an empty principal', function (string $mode) {
    config()->set('okta-oidc.session_expiry', $mode);

    $this->withSession([
        OidcConfig::principalSessionKey() => '',
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
})->with(['token', 'app']);

it('still requires the principal when session_expiry is app', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession([
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));

    $this->post('/protected')
        ->assertRedirect(route(OidcConfig::routeName('expired')));
});

function appSessionSignedInAgo(int $hours): array
{
    return [
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->subHours($hours - 1)->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => now()->subHours($hours)->toIso8601String(),
    ];
}

it('keeps an app session that is within the 10 hour default limit', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession(appSessionSignedInAgo(9))->get('/protected')->assertOk();
});

it('ends an app session past the 10 hour default limit, however active', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession(appSessionSignedInAgo(11))->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('ends an app session past the limit on unsafe requests too', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession(appSessionSignedInAgo(11))->post('/protected')
        ->assertRedirect(route(OidcConfig::routeName('expired')));
});

it('uses a configured session_max_lifetime', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    config()->set('okta-oidc.session_max_lifetime', 120);

    $this->withSession(appSessionSignedInAgo(3))->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('has no limit when session_max_lifetime is 0', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    config()->set('okta-oidc.session_max_lifetime', 0);

    $this->withSession(appSessionSignedInAgo(48))->get('/protected')->assertOk();
});

it('sends an app session without a sign-in time back through Okta', function () {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('ignores session_max_lifetime in token mode', function () {
    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->addHour()->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => now()->subHours(11)->toIso8601String(),
    ])->get('/protected')->assertOk();
});

it('ends an app session exactly at the limit', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    $this->freezeSecond();

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => now()->subMinutes(600)->toIso8601String(),
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
});

it('keeps an app session one second before the limit', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    $this->freezeSecond();

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => now()->subMinutes(600)->addSecond()->toIso8601String(),
    ])->get('/protected')->assertOk();
});

it('treats a sign-in time not in the callback format as expired', function (mixed $value) {
    config()->set('okta-oidc.session_expiry', 'app');

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->toIso8601String(),
        OidcConfig::authenticatedAtSessionKey() => $value,
    ])->get('/protected')
        ->assertRedirect(route(OidcConfig::routeName('login')));
})->with(['unknown', 'now', '+1 hour', [['2026-01-01']], 1700000000]);

it('treats an impossible sign-in time that would roll forward into the limit as expired', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    $this->freezeSecond();

    // Yesterday at hour 24+N rolls forward to today at hour N, inside the limit, and
    // 30 February next year rolls forward to March: both would look valid if accepted.
    $yesterday = now()->subDay();
    $rolledHour = $yesterday->format('Y-m-d').'T'.sprintf('%02d', $yesterday->hour + 24).$yesterday->format(':i:sP');
    $rolledDate = (now()->year + 1).'-02-30T10:00:00'.now()->format('P');

    foreach ([$rolledHour, $rolledDate] as $value) {
        $this->withSession([
            OidcConfig::principalSessionKey() => 'jdoe',
            OidcConfig::expiresAtSessionKey() => now()->toIso8601String(),
            OidcConfig::authenticatedAtSessionKey() => $value,
        ])->get('/protected')
            ->assertRedirect(route(OidcConfig::routeName('login')));
    }
});

it('does not need a sign-in time when the limit is off', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    config()->set('okta-oidc.session_max_lifetime', 0);

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        OidcConfig::expiresAtSessionKey() => now()->toIso8601String(),
    ])->get('/protected')->assertOk();
});
