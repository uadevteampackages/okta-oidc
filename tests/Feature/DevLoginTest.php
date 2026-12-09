<?php

use Illuminate\Http\Request;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Ua\LaravelOktaOidc\Contracts\PrincipalResolver;
use Ua\LaravelOktaOidc\Contracts\UserBootstrapper;
use Ua\LaravelOktaOidc\OktaOidcServiceProvider;
use Ua\LaravelOktaOidc\Resolvers\UserPrincipalNamePrincipalResolver;
use Ua\LaravelOktaOidc\Support\DevLogin;
use Ua\LaravelOktaOidc\Support\OidcConfig;

/**
 * Run the provider's dev login registration again with the current environment and
 * config, the way it runs at boot.
 */
const DEV_LOGIN_KEY = '0123456789abcdef0123456789abcdef';

function registerDevLogin(string $environment, bool $flag, ?string $key = DEV_LOGIN_KEY): void
{
    app()->detectEnvironment(fn () => $environment);
    config(['okta-oidc.dev_login.enabled' => $flag, 'okta-oidc.dev_login.key' => $key]);

    (fn () => $this->registerDevLogin())->call(new OktaOidcServiceProvider(app()));

    app('router')->getRoutes()->refreshNameLookups();
}

/**
 * Bind a user bootstrapper that keeps the OIDC user it was given.
 */
function recordingBootstrapper(): object
{
    $bootstrapper = new class implements UserBootstrapper {
        public ?object $oidcUser = null;

        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            $this->oidcUser = $oidcUser;
        }
    };
    app()->instance(UserBootstrapper::class, $bootstrapper);

    return $bootstrapper;
}

function devLoginUrl(array $query = [], ?string $key = DEV_LOGIN_KEY): string
{
    return route(OidcConfig::routeName('dev-login'), $key === null ? $query : ['key' => $key, ...$query]);
}

const DEV_ADMIN = ['upn' => 'DevAdmin@ua.edu', 'name' => 'Dev Admin', 'groups' => 'App-Admins'];

it('does not register the route without the flag', function () {
    registerDevLogin('local', false);

    expect(Route::has(OidcConfig::routeName('dev-login')))->toBeFalse();
});

it('does not register the route outside local, and logs the stray flag', function (string $environment) {
    Log::spy();

    registerDevLogin($environment, true);

    expect(Route::has(OidcConfig::routeName('dev-login')))->toBeFalse();
    Log::shouldHaveReceived('warning')->once();
})->with(['production', 'test', 'staging']);

it('does not log the stray flag under APP_ENV=testing, where a local .env is read by the test suite', function () {
    Log::spy();

    registerDevLogin('testing', true);

    expect(Route::has(OidcConfig::routeName('dev-login')))->toBeFalse();
    Log::shouldNotHaveReceived('warning');
});

it('stays off while the config is cached, and says why', function () {
    $cached = app()->getCachedConfigPath();
    @mkdir(dirname($cached), 0777, true);
    file_put_contents($cached, '<?php return [];');

    try {
        Log::spy();
        registerDevLogin('local', true);

        expect(Route::has(OidcConfig::routeName('dev-login')))->toBeFalse()
            ->and(DevLogin::enabled())->toBeFalse();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'config is cached'));
    } finally {
        @unlink($cached);
    }
});

it('does not register the route without a key, and says why', function (?string $key) {
    Log::spy();

    registerDevLogin('local', true, $key);

    expect(Route::has(OidcConfig::routeName('dev-login')))->toBeFalse();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'OKTA_OIDC_DEV_LOGIN_KEY'));
})->with([
    'missing' => [null],
    'empty' => [''],
    'too short' => ['secret'],
    'blank padding' => [str_repeat(' ', 40)],
]);

it('returns 404 for a missing or wrong key', function (?string $key) {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN, $key))->assertNotFound();
    $this->get(devLoginUrl([], $key))->assertNotFound();

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
})->with([
    'missing' => [null],
    'wrong' => [str_repeat('x', 32)],
    'prefix' => [substr(DEV_LOGIN_KEY, 0, 31)],
]);

it('returns 404 for a request another site started, even with the key', function () {
    registerDevLogin('local', true);

    $this->withHeader('Sec-Fetch-Site', 'cross-site')
        ->get(devLoginUrl(DEV_ADMIN))
        ->assertNotFound();

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
});

it('allows a request opened directly or from the app itself', function (string $site) {
    registerDevLogin('local', true);

    $this->withHeader('Sec-Fetch-Site', $site)
        ->get(devLoginUrl(DEV_ADMIN))
        ->assertRedirect('/');
})->with(['none', 'same-origin', 'same-site']);

it('treats a flag that is not a true value as off', function () {
    registerDevLogin('local', false);
    config(['okta-oidc.dev_login.enabled' => 'no']);

    expect(DevLogin::enabled())->toBeFalse();
});

it('returns 404 from a route registered earlier once the app is no longer local', function () {
    registerDevLogin('local', true);
    app()->detectEnvironment(fn () => 'production');

    $this->get(devLoginUrl(DEV_ADMIN))->assertNotFound();

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
});

it('signs in through the normal sign-in steps', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('devadmin')
        ->and(session('okta.name'))->toBe('Dev Admin')
        ->and(session('okta.email'))->toBe('DevAdmin@ua.edu')
        ->and(session('okta.raw_claims.groups'))->toBe(['App-Admins'])
        ->and(session(OidcConfig::authenticatedAtSessionKey()))->not->toBeNull()
        ->and(session(OidcConfig::expiresAtSessionKey()))->not->toBeNull()
        ->and(session(OidcConfig::idTokenSessionKey()))->toBeNull()
        ->and(session(DevLogin::SESSION_KEY))->toBeTrue();
});

it('signs in any UPN with the given groups', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'jdoe@ua.edu', 'groups' => 'A, B,,']))->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('jdoe')
        ->and(session('okta.email'))->toBe('jdoe@ua.edu')
        ->and(session('okta.raw_claims.groups'))->toBe(['A', 'B']);
});

it('sets arbitrary claims and an empty group list', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([
        ...DEV_ADMIN,
        'groups' => '',
        'claims' => ['department' => 'OIT'],
    ]))->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('devadmin')
        ->and(session('okta.raw_claims.groups'))->toBe([])
        ->and(session('okta.raw_claims.department'))->toBe('OIT');
});

it('rejects a UPN without a domain instead of guessing one', function (string $upn) {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => $upn]))
        ->assertStatus(422)
        ->assertSee('not a full UPN');

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
})->with(['jdoe', 'jdoe@', '@ua.edu', 'jdoe@ua', 'jdoe@ua.edu@crimson.ua.edu']);

it('rejects the ?user= and ?as= parameters', function (array $query) {
    registerDevLogin('local', true);

    $this->get(devLoginUrl($query))
        ->assertStatus(422)
        ->assertSee('Use ?upn=');

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
})->with([
    'user' => [['user' => 'jdoe']],
    'as' => [['as' => 'admin']],
]);

it('explains how to use it, in plain text, when no UPN is given', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl())
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertContent(DevLogin::USAGE);

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
});

it('derives the Okta ID from the whole UPN unless claims[sub] is given', function () {
    $bootstrapper = recordingBootstrapper();
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'other@crimson.ua.edu']))->assertRedirect('/');
    expect($bootstrapper->oidcUser->getId())->toBe('dev-other@crimson.ua.edu')
        ->and($bootstrapper->oidcUser->getEmail())->toBe('other@crimson.ua.edu');

    $this->get(devLoginUrl(['upn' => 'other@crimson.ua.edu', 'claims' => ['sub' => '00uREAL']]))->assertRedirect('/');
    expect($bootstrapper->oidcUser->getId())->toBe('00uREAL');
});

it('signs in the ?upn= account even if claims carry another preferred_username', function () {
    $bootstrapper = recordingBootstrapper();
    registerDevLogin('local', true);

    $this->get(devLoginUrl([
        'upn' => 'jdoe@crimson.ua.edu',
        'claims' => ['preferred_username' => 'someone@ua.edu'],
    ]))->assertRedirect('/');

    expect($bootstrapper->oidcUser->getRaw()['preferred_username'])->toBe('jdoe@crimson.ua.edu');
});

it('passes the full UPN to the resolver, so same-name accounts in different domains stay apart', function () {
    config(['okta-oidc.principal_resolver' => UserPrincipalNamePrincipalResolver::class]);
    app()->bind(PrincipalResolver::class, UserPrincipalNamePrincipalResolver::class);
    $bootstrapper = recordingBootstrapper();
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'jbstowe@ua.edu']))->assertRedirect('/');
    $staff = [session(OidcConfig::principalSessionKey()), $bootstrapper->oidcUser->getId()];

    $this->get(devLoginUrl(['upn' => 'jbstowe@crimson.ua.edu']))->assertRedirect('/');
    $student = [session(OidcConfig::principalSessionKey()), $bootstrapper->oidcUser->getId()];

    expect($staff)->toBe(['jbstowe@ua.edu', 'dev-jbstowe@ua.edu'])
        ->and($student)->toBe(['jbstowe@crimson.ua.edu', 'dev-jbstowe@crimson.ua.edu'])
        ->and($bootstrapper->oidcUser->getRaw()['preferred_username'])->toBe('jbstowe@crimson.ua.edu');
});

it('keeps what the default username resolver does with the domain, as a real sign-in would', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'jbstowe@crimson.ua.edu']))->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('jbstowe')
        ->and(session('okta.raw_claims.preferred_username'))->toBe('jbstowe@crimson.ua.edu');
});

it('passes the okta-oidc.auth middleware afterwards', function () {
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'secret');
    registerDevLogin('local', true);

    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));

    // The middleware stored /protected as the intended URL.
    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect(url('/protected'));
    $this->get('/protected')->assertOk()->assertSee('secret');
});

it('honors a same-host return_to and ignores another host', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => url('/reports')]))
        ->assertRedirect(url('/reports'));

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => 'https://evil.example/']))
        ->assertRedirect('/');
});

it('runs the app\'s own user bootstrapper', function () {
    $bootstrapper = new class implements UserBootstrapper {
        public ?string $principal = null;

        public array $raw = [];

        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            $this->principal = $principal;
            $this->raw = $oidcUser->getRaw();
        }
    };
    app()->instance(UserBootstrapper::class, $bootstrapper);
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');

    expect($bootstrapper->principal)->toBe('devadmin')
        ->and($bootstrapper->raw['groups'])->toBe(['App-Admins']);
});

it('clears the previous user\'s session when switching users', function () {
    registerDevLogin('local', true);

    $this->withSession([OidcConfig::principalSessionKey() => 'someone', 'isAdmin' => 'Y'])
        ->get(devLoginUrl(['upn' => 'jdoe@ua.edu']))
        ->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('jdoe')
        ->and(session()->has('isAdmin'))->toBeFalse();
});

it('logs out locally, since there is no Okta session to end', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN));

    $this->get(route(OidcConfig::routeName('logout')))
        ->assertRedirect(route(OidcConfig::routeName('logged-out')));
});

/**
 * Make the real Okta callback return this user.
 *
 * @param  array<string, mixed>  $raw
 */
function fakeOktaUserForDevLoginTest(array $raw, ?string $idToken = null): void
{
    $user = (new SocialiteUser)->setRaw($raw)->map([
        'id' => $raw['sub'] ?? '00uREAL',
        'email' => $raw['email'] ?? null,
        'name' => $raw['name'] ?? null,
        'id_token' => $idToken,
    ])->setExpiresIn(3600);

    $provider = Mockery::mock(AbstractProvider::class);
    $provider->shouldReceive('scopes')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($user);

    Socialite::shouldReceive('driver')->andReturn($provider);
}

it('starts a fresh session when signing in again as the same person with other claims', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');
    session()->put('isAdmin', 'Y');

    $this->get(devLoginUrl([...DEV_ADMIN, 'groups' => '']))->assertRedirect('/');

    expect(session(OidcConfig::principalSessionKey()))->toBe('devadmin')
        ->and(session()->has('isAdmin'))->toBeFalse()
        ->and(session('okta.raw_claims.groups'))->toBe([]);
});

it('drops a real Okta session\'s ID token when the same person uses the dev login', function () {
    registerDevLogin('local', true);

    $this->withSession([
        OidcConfig::principalSessionKey() => 'devadmin',
        OidcConfig::idTokenSessionKey() => 'real-okta-id-token',
    ])->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');

    expect(session()->has(OidcConfig::idTokenSessionKey()))->toBeFalse()
        ->and(session(DevLogin::SESSION_KEY))->toBeTrue();
});

it('does not carry a dev session into a real Okta sign-in by the same person', function () {
    fakeOktaUserForDevLoginTest(['preferred_username' => 'devadmin@ua.edu', 'name' => 'Dev Admin'], 'real-id-token');

    $this->withSession([
        OidcConfig::principalSessionKey() => 'devadmin',
        DevLogin::SESSION_KEY => true,
        'isAdmin' => 'Y',
    ])->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session(OidcConfig::principalSessionKey()))->toBe('devadmin')
        ->and(session()->has(DevLogin::SESSION_KEY))->toBeFalse()
        ->and(session()->has('isAdmin'))->toBeFalse()
        ->and(session(OidcConfig::idTokenSessionKey()))->toBe('real-id-token');
});

it('leaves no dev login flag behind when the bootstrapper rejects the sign-in', function () {
    registerDevLogin('local', true);
    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');

    app()->instance(UserBootstrapper::class, new class implements UserBootstrapper {
        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            abort(403);
        }
    });

    $this->get(devLoginUrl(DEV_ADMIN))->assertForbidden();

    expect(session()->has(DevLogin::SESSION_KEY))->toBeFalse()
        ->and(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
});

it('does not record the key in the session\'s previous URL', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => '/reports']))->assertRedirect(url('/reports'));

    expect(session()->previousUrl())->not->toContain(DEV_LOGIN_KEY)
        ->and(session()->previousUrl())->toContain('upn=');
});

it('accepts a path on this app as return_to', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => '/reports?year=2026']))
        ->assertRedirect(url('/reports?year=2026'));
});

it('ignores a return_to that could send the browser to another site', function (string $returnTo) {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => $returnTo]))->assertRedirect('/');
})->with([
    'protocol-relative' => ['//evil.example/'],
    'backslash' => ['http://evil.example\\@localhost/'],
    'leading backslash' => ['/\\evil.example/'],
    'user info' => ['http://user@localhost/'],
    'javascript' => ['javascript://localhost/%0Aalert(1)'],
    'other host' => ['https://evil.example/'],
    'other port' => ['http://localhost:9999/x'],
    'other scheme' => ['https://localhost/x'],
    'control character' => ["/x\x00y"],
    'delete character' => ["/x\x7Fy"],
]);

it('accepts a same-origin URL whatever the case of its host', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl([...DEV_ADMIN, 'return_to' => 'http://LOCALHOST/reports']))
        ->assertRedirect('http://LOCALHOST/reports');
});

it('does not record the key in the previous URL when it refuses a request', function () {
    registerDevLogin('local', true);

    $this->withHeader('Sec-Fetch-Site', 'cross-site')
        ->get(devLoginUrl(DEV_ADMIN))
        ->assertNotFound();

    expect((string) session()->previousUrl())->not->toContain(DEV_LOGIN_KEY);
});

it('stays off in an application that booted from a cached config, even once the file is gone', function () {
    registerDevLogin('local', true);
    app()->instance('config_loaded_from_cache', true);

    expect(DevLogin::enabled())->toBeFalse();
    $this->get(devLoginUrl(DEV_ADMIN))->assertNotFound();
});

it('reads claims[groups] as a list, like ?groups=', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'jdoe@ua.edu', 'claims' => ['groups' => 'A, B']]))->assertRedirect('/');

    expect(session('okta.raw_claims.groups'))->toBe(['A', 'B']);
});

it('gives the new session a CSRF token before the bootstrapper runs', function () {
    $token = null;
    app()->instance(UserBootstrapper::class, new class($token) implements UserBootstrapper {
        public function __construct(public mixed &$token) {}

        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            $this->token = $request->session()->token();
        }
    });
    registerDevLogin('local', true);

    $this->withSession(['_token' => 'old-token'])->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');

    expect($token)->toBeString()->not->toBe('old-token')
        ->and(session()->token())->toBe($token);
});

it('answers 422 instead of failing for array parameters', function (array $query) {
    registerDevLogin('local', true);

    $this->get(devLoginUrl($query))
        ->assertStatus(422)
        ->assertSee('must be a single value');

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
})->with([
    'upn' => [['upn' => ['jdoe@ua.edu']]],
    'name' => [['upn' => 'jdoe@ua.edu', 'name' => ['x']]],
    'email claim' => [['upn' => 'jdoe@ua.edu', 'claims' => ['email' => ['x']]]],
    'sub claim' => [['upn' => 'jdoe@ua.edu', 'claims' => ['sub' => ['x']]]],
]);

it('ignores nested values in the group list', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['upn' => 'jdoe@ua.edu', 'groups' => ['A', ['B']]]))->assertRedirect('/');

    expect(session('okta.raw_claims.groups'))->toBe(['A']);
});

it('requires ?upn= itself, not a preferred_username in claims', function () {
    registerDevLogin('local', true);

    $this->get(devLoginUrl(['claims' => ['preferred_username' => 'jdoe@ua.edu']]))
        ->assertStatus(422)
        ->assertSee('Dev login needs ?upn=', false);
});

it('lets name, email and groups win over the same claims', function () {
    $bootstrapper = recordingBootstrapper();
    registerDevLogin('local', true);

    $this->get(devLoginUrl([
        'upn' => 'jdoe@ua.edu',
        'name' => 'Real Name',
        'email' => 'real@ua.edu',
        'groups' => 'Real',
        'claims' => ['name' => 'Claim Name', 'email' => 'claim@ua.edu', 'groups' => ['Claim']],
    ]))->assertRedirect('/');

    expect($bootstrapper->oidcUser->getName())->toBe('Real Name')
        ->and($bootstrapper->oidcUser->getEmail())->toBe('real@ua.edu')
        ->and($bootstrapper->oidcUser->getRaw()['groups'])->toBe(['Real']);
});

it('maps claims onto the user the way the Okta provider does', function () {
    $bootstrapper = recordingBootstrapper();
    registerDevLogin('local', true);

    $this->get(devLoginUrl([
        'upn' => 'jdoe@ua.edu',
        'claims' => ['given_name' => 'Jane', 'family_name' => 'Doe', 'nickname' => 'jd'],
    ]))->assertRedirect('/');

    $user = $bootstrapper->oidcUser;

    expect($user->getNickname())->toBe('jd')
        ->and($user->first_name)->toBe('Jane')
        ->and($user->last_name)->toBe('Doe')
        ->and($user->email_verified)->toBeFalse();
});

it('matches return_to against the port and scheme the app is served on', function (string $origin, string $returnTo, bool $accepted) {
    registerDevLogin('local', true);

    $path = parse_url(devLoginUrl([...DEV_ADMIN, 'return_to' => $returnTo]));
    $response = $this->get($origin . $path['path'] . '?' . $path['query']);

    $accepted
        ? $response->assertRedirect($returnTo)
        : $response->assertRedirect('/');
})->with([
    'same port' => ['http://localhost:8000', 'http://localhost:8000/reports', true],
    'default port on a non-default origin' => ['http://localhost:8000', 'http://localhost/reports', false],
    'https default port' => ['https://app.test', 'https://app.test/reports', true],
    'https explicit 443' => ['https://app.test', 'https://app.test:443/reports', true],
    'http on an https origin' => ['https://app.test', 'http://app.test/reports', false],
]);

it('does not accept a dev login session where the dev login is off', function () {
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'secret');
    registerDevLogin('local', true);

    $this->get(devLoginUrl(DEV_ADMIN))->assertRedirect('/');
    $this->get('/protected')->assertOk();

    // The same session read by an app where the dev login is not enabled, such as
    // a deployed test app sharing the local .env's APP_KEY and sessions table.
    config(['okta-oidc.dev_login.enabled' => false]);

    $this->get('/protected')->assertRedirect();
});
