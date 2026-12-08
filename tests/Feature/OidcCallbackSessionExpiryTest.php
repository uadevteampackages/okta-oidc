<?php

/*
 * The callback stores okta.session_expires_at from the access token's expires_in in
 * both session_expiry modes, so apps that read the key keep working. With
 * session_expiry=app the middleware stops enforcing the time.
 */

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Ua\LaravelOktaOidc\Contracts\UserBootstrapper;
use Ua\LaravelOktaOidc\Resolvers\SessionUserBootstrapper;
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
    expect(session(OidcConfig::authenticatedAtSessionKey()))->toBe(now()->toIso8601String());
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

it('sends an active app-session login back through Okta after 10 hours', function () {
    config()->set('okta-oidc.session_expiry', 'app');
    Route::middleware(['web', 'okta-oidc.auth'])->get('/protected', fn () => 'ok');
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    $this->travel(9)->hours();
    $this->get('/protected')->assertOk();

    $this->travel(61)->minutes();
    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));

    // Signing in again as the same person starts a fresh 10 hours.
    fakeOktaCallback();
    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();
    $this->get('/protected')->assertOk();

    $this->travel(9)->hours();
    $this->get('/protected')->assertOk();
});

it('drops a claim Okta no longer sends when the same person signs in again', function () {
    config()->set('okta-oidc.session_claims', ['okta.groups' => 'groups', 'okta.email' => 'getEmail']);

    $this->withSession([
        OidcConfig::principalSessionKey() => 'jdoe',
        'okta.groups' => ['admins'],
        'app.filter' => 'kept',
    ]);
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertRedirect();

    expect(session()->has('okta.groups'))->toBeFalse();
    expect(session('okta.email'))->toBe('jdoe@example.edu');
    expect(session('app.filter'))->toBe('kept');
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
    app()->instance(UserBootstrapper::class, new class extends SessionUserBootstrapper
    {
        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            parent::bootstrap($request, $principal, $oidcUser);
            Auth::login(new GenericUser(['id' => 5, 'remember_token' => null]));

            abort(403);
        }
    });
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))->assertForbidden();

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
    expect(session()->has(OidcConfig::idTokenSessionKey()))->toBeFalse();
    expect(session()->has(OidcConfig::expiresAtSessionKey()))->toBeFalse();
    expect(session()->has(OidcConfig::authenticatedAtSessionKey()))->toBeFalse();
    expect(session()->has('okta.email'))->toBeFalse();
    expect(session()->has(Auth::guard()->getName()))->toBeFalse();
    $this->get('/protected')->assertRedirect(route(OidcConfig::routeName('login')));
})->with(['token', 'app']);

it('keeps a redirect and its flash message when the bootstrapper throws one', function () {
    app()->instance(UserBootstrapper::class, new class implements UserBootstrapper
    {
        public function bootstrap(Request $request, string $principal, object $oidcUser): void
        {
            throw new HttpResponseException(redirect('/not-allowed')->with('error', 'Not allowed'));
        }
    });
    fakeOktaCallback();

    $this->get(route(OidcConfig::routeName('callback')))
        ->assertRedirect('/not-allowed')
        ->assertSessionHas('error', 'Not allowed');

    expect(session()->has(OidcConfig::principalSessionKey()))->toBeFalse();
});

describe('guard cleanup on a rejected sign-in', function () {
    beforeEach(function () {
        config()->set('database.default', 'testing');
        config()->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        config()->set('auth.providers.users.model', User::class);

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        $this->user = User::forceCreate(['name' => 'Jane Doe', 'email' => 'jdoe@example.edu', 'password' => 'x']);
        Route::middleware(['web', 'auth'])->get('/app-auth', fn () => 'ok');
    });

    afterEach(function () {
        Schema::dropIfExists('users');
    });

    it('logs out a Laravel login left from an earlier sign-in', function () {
        app()->instance(UserBootstrapper::class, new class implements UserBootstrapper
        {
            public function bootstrap(Request $request, string $principal, object $oidcUser): void
            {
                abort(403);
            }
        });
        fakeOktaCallback();
        Route::middleware('web')->get('/app-login', function () {
            Auth::login(User::first());

            return 'in';
        });

        // The same principal as the callback, so it takes the regenerate() path,
        // which keeps the earlier Laravel login in the session.
        $this->withSession([
            OidcConfig::principalSessionKey() => 'jdoe',
            OidcConfig::expiresAtSessionKey() => now()->subHour()->toIso8601String(),
        ])->get('/app-login')->assertOk();
        Auth::forgetGuards();
        $this->getJson('/app-auth')->assertOk();
        Auth::forgetGuards();

        $this->get(route(OidcConfig::routeName('callback')))->assertForbidden();
        Auth::forgetGuards();

        $this->getJson('/app-auth')->assertUnauthorized();
    });

    it('keeps the bootstrapper response when logging out the guard fails', function () {
        Event::listen(Logout::class, fn () => throw new RuntimeException('logout listener failed'));
        app()->instance(UserBootstrapper::class, new class($this->user) implements UserBootstrapper
        {
            public function __construct(private User $user) {}

            public function bootstrap(Request $request, string $principal, object $oidcUser): void
            {
                Auth::login($this->user);
                abort(403);
            }
        });
        fakeOktaCallback();

        $this->get(route(OidcConfig::routeName('callback')))->assertForbidden();
        expect(Auth::hasUser())->toBeFalse();
        Auth::forgetGuards();

        expect(session()->has(Auth::guard()->getName()))->toBeFalse();
        $this->getJson('/app-auth')->assertUnauthorized();
    });

    it('falls back to clearing the guard session key and remember-me cookie when check() fails', function () {
        Event::listen(Authenticated::class, fn () => throw new RuntimeException('user provider failed'));
        app()->instance(UserBootstrapper::class, new class implements UserBootstrapper
        {
            public function bootstrap(Request $request, string $principal, object $oidcUser): void
            {
                abort(403);
            }
        });
        fakeOktaCallback();

        $response = $this->withSession([
            OidcConfig::principalSessionKey() => 'jdoe',
            Auth::guard()->getName() => $this->user->getAuthIdentifier(),
        ])->withCookie(Auth::guard()->getRecallerName(), 'remember-me')
            ->get(route(OidcConfig::routeName('callback')));

        $response->assertForbidden();
        $response->assertCookieExpired(Auth::guard()->getRecallerName());
        expect(request()->cookies->has(Auth::guard()->getRecallerName()))->toBeFalse();
        expect(Auth::hasUser())->toBeFalse();
        expect(session()->has(Auth::guard()->getName()))->toBeFalse();
    });

    it('logs out a Laravel login whose Login event listener threw', function () {
        Event::listen(Login::class, fn () => abort(403));
        app()->instance(UserBootstrapper::class, new class($this->user) implements UserBootstrapper
        {
            public function __construct(private User $user) {}

            public function bootstrap(Request $request, string $principal, object $oidcUser): void
            {
                Auth::login($this->user);
            }
        });
        fakeOktaCallback();

        $this->get(route(OidcConfig::routeName('callback')))->assertForbidden();
        Auth::forgetGuards();

        expect(session()->has(Auth::guard()->getName()))->toBeFalse();
        $this->getJson('/app-auth')->assertUnauthorized();
    });

    it('still clears the guard when reporting the cleanup failure also fails', function () {
        Event::listen(Authenticated::class, fn () => throw new RuntimeException('user provider failed'));
        app(ExceptionHandler::class)->reportable(function (RuntimeException $e) {
            if ($e->getMessage() === 'user provider failed') {
                throw new LogicException('reporter failed');
            }
        });
        app()->instance(UserBootstrapper::class, new class implements UserBootstrapper
        {
            public function bootstrap(Request $request, string $principal, object $oidcUser): void
            {
                abort(403);
            }
        });
        fakeOktaCallback();

        $this->withSession([
            OidcConfig::principalSessionKey() => 'jdoe',
            Auth::guard()->getName() => $this->user->getAuthIdentifier(),
        ])->get(route(OidcConfig::routeName('callback')))->assertForbidden();

        expect(Auth::hasUser())->toBeFalse();
        expect(session()->has(Auth::guard()->getName()))->toBeFalse();
    });
});

it('destroys the old session record when the same principal signs in again', function () {
    fakeOktaCallback();

    $this->withSession([OidcConfig::principalSessionKey() => 'jdoe', 'app.data' => 'kept']);
    session()->save();
    $oldId = session()->getId();

    $this->withCookie(config('session.cookie'), $oldId)
        ->get(route(OidcConfig::routeName('callback')))
        ->assertRedirect();

    expect(session()->getId())->not->toBe($oldId);
    expect(session('app.data'))->toBe('kept');
    expect(session()->getHandler()->read($oldId))->toBe('');
});
