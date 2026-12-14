# UA Laravel Okta OIDC

A reusable Okta OIDC authentication package for Laravel applications. Provides login, callback, logout, and session-expiry flows out of the box — without forcing any particular local user model on your app.

## Requirements

- PHP 8.2+ (PHP 8.3+ for Laravel 13)
- Laravel 11, 12, or 13

## Quick Start

### 1. Install the package

```bash
composer require ua/okta-oidc
```

### 2. Publish the config

```bash
php artisan vendor:publish --tag=okta-oidc-config
```

### 3. Add your Okta credentials to `.env`

```env
OKTA_BASE_URL=https://your-org.okta.com
OKTA_CLIENT_ID=your_client_id
OKTA_CLIENT_SECRET=your_client_secret
OKTA_REDIRECT_URI=https://your-app.com/auth/oidc/callback
OKTA_AUTH_SERVER_ID=default
```

### 4. Protect your routes

```php
Route::middleware(['okta-oidc.auth'])->group(function () {
    Route::get('/', HomeController::class);
    Route::get('/dashboard', DashboardController::class);
});
```

That's it. Unauthenticated users are redirected to Okta, and after login they land back on the page they originally requested.

## How It Works

When a user hits a protected route:

1. The `okta-oidc.auth` middleware checks for a valid OIDC session
2. If missing/expired, the user is redirected to Okta to sign in
3. After Okta authentication, the callback route:
   - Resolves a **principal** (username, email, etc.) via a `PrincipalResolver`
   - If the session already belongs to that principal (re-authentication after expiry), keeps
     the session data and rotates the session ID. Otherwise (a different person, or no
     principal yet) the whole session is **invalidated**, so nothing an app cached for the
     previous user survives
   - Stores the principal, ID token, expiration, and sign-in time in the session
   - Runs a **UserBootstrapper** to perform any additional setup (session claims, database user, etc.)
   - Redirects back to the originally requested page

If the `state` parameter Okta returns does not match the one stored in the session, the
callback cannot be trusted and the user is redirected to the **expired page** with the
`okta_oidc_expired` flash flag — the same state the `okta-oidc.auth` middleware uses for a
dead session. This usually means a stale login tab, a back-button revisit, or a session
that did not survive the round trip.

The callback also handles failures from Okta itself instead of returning a 500:

| What happened | Where the user goes | Logged |
|---|---|---|
| Okta sent `?error=...` instead of a code (e.g. `access_denied` when the user is not assigned to the app) and the `state` matches | Failed page (`okta_oidc_failed` flash flag) | `warning` with `error` and `error_description` |
| Same, but the `state` is missing or does not match | Expired page | Nothing; the request did not come from a login this session started |
| Okta rejected the code as `invalid_grant` (it expired before the app exchanged it, was already used, or no longer matches the request; `error_description` says which) | Expired page | `notice` with `error_description` |
| Okta rate-limited the request (429) or returned 408 | Failed page | Reported through the exception handler |
| Okta was unreachable, timed out, or returned a 5xx | Failed page | Reported through the exception handler |
| Any other 4xx, such as `invalid_client` after a client secret rotation | Not handled: surfaces as an error | Reported through the exception handler |

The last row is left as an error on purpose: it points at configuration, which signing in
again cannot fix, so it should stay loud.

The expired page is deliberately a terminal destination with a sign-in link, rather than an
automatic bounce back to `okta-oidc.login`. If the underlying cause is that sessions are not
persisting at all, an automatic retry would loop between the callback and Okta indefinitely,
since Okta still holds an authenticated session and redirects back without any user
interaction.

### Timeouts on the calls to Okta

The callback makes two calls to Okta: it exchanges the authorization code for a token, then
fetches the user's profile. With Guzzle's default cURL handler, each call gets a **5 second
connect timeout** and a **10 second total timeout** by default, so a slow or hung Okta sends
the user to the failed page instead of holding the request open until the web server or
gateway gives up. The calls run one after the other, so a user waits at most about 20
seconds before seeing the failed page. No configuration is needed.

To change them, set these in `.env`:

```env
OKTA_OIDC_CONNECT_TIMEOUT=5
OKTA_OIDC_TIMEOUT=10
```

`0` removes the package's limit, leaving Guzzle's own behaviour (on Guzzle 7 with cURL, that
still means curl's 300 second connect limit). A value that is empty, not a number, negative,
below 0.001 or absurdly large falls back to the default, so a typo cannot turn the timeouts
off or break sign-in. If your app
caches its config (`php artisan config:cache`), rebuild the cache after changing these.

Other Guzzle options, such as `proxy`, `verify` or a test `handler`, go in the `okta` entry
of `config/services.php`. Options there are merged one by one over the defaults, and win
over the `.env` values above, so setting only a proxy keeps both timeouts:

```php
'okta' => [
    // Your app's own Okta settings (an API token, for example) can live here too.
    'guzzle' => ['proxy' => 'http://proxy.example.edu:3128'],
],
```

A timeout set there with `env()` works: a variable that is not set or is empty leaves the
default in place, and a number is used as given. Use `0` to remove a limit.

If your app already sets `guzzle` timeouts in `config/services.php`, as earlier versions of
this README told you to, they still apply and nothing needs to change. Make sure there is
only one `'okta'` key in that file: PHP keeps the last of two duplicate keys, so a second
`'okta'` array silently replaces the first.

## Routes

The package registers these routes under the `auth/oidc` prefix (configurable):

| Method     | URI                    | Name                  | Purpose                        |
|------------|------------------------|-----------------------|--------------------------------|
| `GET`      | `/auth/oidc/login`     | `okta-oidc.login`     | Redirect to Okta               |
| `GET`      | `/auth/oidc/callback`  | `okta-oidc.callback`  | Handle Okta response           |
| `GET\|POST`| `/auth/oidc/logout`    | `okta-oidc.logout`    | Destroy session + Okta logout  |
| `GET`      | `/auth/oidc/expired`   | `okta-oidc.expired`   | Session expired page           |
| `GET`      | `/auth/oidc/failed`    | `okta-oidc.failed`    | Sign-in failed page            |
| `GET`      | `/auth/oidc/logged-out`| `okta-oidc.logged-out` | Logout confirmation page      |
| `GET`      | `/auth/oidc/dev-login` | `okta-oidc.dev-login` | Sign in without Okta; **local only** and off by default ([Dev Login](#dev-login-local-only)) |

## Principal Resolvers

A **PrincipalResolver** extracts a user identifier from the OIDC user object returned by Okta. This identifier is stored in the session as the "principal" — typically a username or email.

### Built-in Resolvers

| Resolver | Config Value | Behavior | Example Output |
|----------|-------------|----------|----------------|
| `UsernamePrincipalResolver` | Default | `preferred_username` local part, lowercased | `jdoe` |
| `UserPrincipalNamePrincipalResolver` | Opt-in | Full `preferred_username`, lowercased | `jdoe@ua.edu` |
| `EmailPrincipalResolver` | Opt-in | Full email, lowercased | `john.doe@ua.edu` |
| `OktaIdPrincipalResolver` | Opt-in | Okta user ID | `00u21yawsni0DL5V51d8` |

To switch resolvers, update `config/okta-oidc.php`:

```php
use Ua\LaravelOktaOidc\Resolvers\EmailPrincipalResolver;

'principal_resolver' => EmailPrincipalResolver::class,
```

### Creating Your Own

Implement `Ua\LaravelOktaOidc\Contracts\PrincipalResolver`:

```php
namespace App\Auth;

use Illuminate\Http\Request;
use Ua\LaravelOktaOidc\Contracts\PrincipalResolver;
use Ua\LaravelOktaOidc\Exceptions\OidcAuthenticationException;

class CwidPrincipalResolver implements PrincipalResolver
{
    /**
     * @param \Laravel\Socialite\Two\User $oidcUser
     */
    public function resolve(object $oidcUser, Request $request): string
    {
        $cwid = data_get($oidcUser->getRaw(), 'cwid');

        if (! filled($cwid)) {
            throw new OidcAuthenticationException('OIDC user does not have a CWID claim.');
        }

        return $cwid;
    }
}
```

Then reference it in config:

```php
'principal_resolver' => \App\Auth\CwidPrincipalResolver::class,
```

## User Bootstrappers

A **UserBootstrapper** runs after authentication to perform app-specific setup — storing claims in the session, creating database records, calling `Auth::login()`, etc. The bootstrapper is called after the core session keys (principal, ID token, expiration, sign-in time) are already stored.

If `bootstrap()` throws (including `abort()` or an `HttpResponseException` redirect), the sign-in is undone: the core keys and `session_claims` keys are removed, the default guard is logged out (including a login left from an earlier sign-in), and the exception is rethrown. Don't throw to redirect a user who should stay signed in, and point a thrown redirect at a page outside `okta-oidc.auth`, or the user loops through Okta and back.

### Built-in Bootstrappers

#### `NullUserBootstrapper`

Does nothing. Use this if you only need the core session keys and handle everything else yourself.

```php
'user_bootstrapper' => \Ua\LaravelOktaOidc\Resolvers\NullUserBootstrapper::class,
```

#### `SessionUserBootstrapper` (Default)

Stores configurable OIDC claims into the session. Controlled by the `session_claims` config:

```php
'session_claims' => [
    'okta.name'       => 'getName',       // calls $oidcUser->getName()
    'okta.email'      => 'getEmail',      // calls $oidcUser->getEmail()
    'okta.raw_claims' => '@raw',          // stores $oidcUser->getRaw() (all claims)
],
```

**Accessor types:**

| Accessor | Behavior | Example |
|----------|----------|---------|
| `'getName'` | Calls the method on the Socialite user object | `getName()`, `getEmail()` |
| `'@raw'` | Stores the entire raw OIDC claims array | All JWT claims |
| `'preferred_username'` | Looks up a key in the raw claims via `data_get()` | Supports dot notation like `'address.city'` |

After login, access the claims from the session:

```php
session('okta.name');       // "Joey Stowe"
session('okta.email');      // "jbstowe@ua.edu"
session('okta.raw_claims'); // ['sub' => '00u...', 'preferred_username' => '...', ...]
```

You can add your own claims to the mapping:

```php
'session_claims' => [
    'okta.name'       => 'getName',
    'okta.email'      => 'getEmail',
    'okta.groups'     => 'groups',          // raw claim key
    'okta.department' => 'department',      // raw claim key
    'okta.raw_claims' => '@raw',
],
```

#### `EloquentUserBootstrapper`

Extends `SessionUserBootstrapper` — stores session claims **and** creates/updates a local Eloquent User record, then calls `Auth::login()`. This gives you full `Auth::user()` support backed by Laravel's default users table.

```php
'user_bootstrapper' => \Ua\LaravelOktaOidc\Resolvers\EloquentUserBootstrapper::class,
```

On each login it:

1. Stores OIDC claims in the session (inherited from `SessionUserBootstrapper`)
2. Finds or creates a User by email (`firstOrCreate`)
3. Syncs the user's name from Okta
4. Sets a random hashed password on first creation (users authenticate via OIDC, not passwords)
5. Calls `Auth::login($user)`

The User model class is configurable:

```php
'user_model' => App\Models\User::class,
```

Or via environment variable:

```env
OKTA_OIDC_USER_MODEL=App\Models\User
```

### Guard Hydration (`hydrate_guard`)

By default, the session-only bootstrappers never touch Laravel's auth guard, so `Auth::user()` returns `null` even though the OIDC session is valid. That means guard-based tooling — monitoring like Laravel Nightwatch, `Auth::id()` in logs, etc. — sees every request as a guest.

If your app has no local users table (or you just don't want database-backed users), enable guard hydration:

```php
'hydrate_guard' => true,
```

When enabled, the `okta-oidc.auth` middleware populates the default guard on every request with a valid OIDC session, using a `GenericUser` built from the session:

- `id` — the principal (e.g. the username)
- `name` — from the `getName` session claim, when stored
- `email` — from the `getEmail` session claim, when stored

This is **request-scoped only**: `Auth::setUser()` does not log the user in or store anything in the session, and no user provider or database lookup is involved. If a real user is already authenticated (e.g. via `EloquentUserBootstrapper`), hydration is skipped and the real user wins.

With `SESSION_DRIVER=database`, Laravel copies `Auth::id()` into `sessions.user_id` on every session write. That column is a numeric `foreignId` in Laravel's default migration, so the package registers its own `database` session handler that stores `null` there for the hydrated user. The principal still reaches `Auth::id()`, logs, and Nightwatch; real authenticated users are stored exactly as before. No migration change is needed.

> **Note:** With hydration enabled, anything guard-based — the `auth` middleware, policies, `Auth::check()` — will see the generic user on routes behind `okta-oidc.auth`. If parts of your app rely on `Auth::check()` being `false` for OIDC-only sessions, leave this off.

### Creating Your Own

Implement `Ua\LaravelOktaOidc\Contracts\UserBootstrapper`:

```php
namespace App\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Ua\LaravelOktaOidc\Contracts\UserBootstrapper;

class MyUserBootstrapper implements UserBootstrapper
{
    /**
     * @param \Laravel\Socialite\Two\User $oidcUser
     */
    public function bootstrap(Request $request, string $principal, object $oidcUser): void
    {
        // Store custom session data
        $request->session()->put('department', data_get($oidcUser->getRaw(), 'department'));

        // Find or create a local user with custom logic
        $user = User::firstOrCreate(
            ['cwid' => data_get($oidcUser->getRaw(), 'cwid')],
            [
                'name' => $oidcUser->getName(),
                'email' => $oidcUser->getEmail(),
            ],
        );

        Auth::login($user);
    }
}
```

Or extend `SessionUserBootstrapper` to keep the session claim behavior and add your own logic on top:

```php
namespace App\Auth;

use Illuminate\Http\Request;
use Ua\LaravelOktaOidc\Resolvers\SessionUserBootstrapper;

class MyUserBootstrapper extends SessionUserBootstrapper
{
    public function bootstrap(Request $request, string $principal, object $oidcUser): void
    {
        parent::bootstrap($request, $principal, $oidcUser);

        // Your additional setup here...
    }
}
```

Then reference it in config:

```php
'user_bootstrapper' => \App\Auth\MyUserBootstrapper::class,
```

## Session Data

After a successful login, the following session keys are available:

| Session Key | Source | Description |
|-------------|--------|-------------|
| `username` | Controller | The resolved principal |
| `okta.id_token` | Controller | JWT ID token (used for federated logout) |
| `okta.session_expires_at` | Controller | ISO 8601 access token expiration timestamp (see [Session Expiry](#session-expiry)) |
| `okta.authenticated_at` | Controller | ISO 8601 sign-in time, for `session_max_lifetime` |
| `okta.name` | SessionUserBootstrapper | User's display name |
| `okta.email` | SessionUserBootstrapper | User's email address |
| `okta.raw_claims` | SessionUserBootstrapper | Full array of OIDC claims |

The first four are set by the controller. The rest depend on your `session_claims` config and which bootstrapper you're using.

Session keys are configurable:

```php
'session_keys' => [
    'principal'  => 'username',
    'id_token'   => 'okta.id_token',
    'expires_at' => 'okta.session_expires_at',
    'authenticated_at' => 'okta.authenticated_at',
],
```

## Session Expiry

By default an OIDC session ends when the access token expires (`expires_in`, 1 hour on a
default Okta authorization server). That is a fixed cutoff from sign-in: activity does not
extend it. Page loads after that point re-authenticate with Okta, usually without a prompt,
but a form or Livewire request sent after it lands on the expired page and its input is lost.

Apps that only use Okta for sign-in (and never call an API with the access token) can ignore
the token's expiry and let Laravel's session decide:

```dotenv
OKTA_OIDC_SESSION_EXPIRY=app
SESSION_LIFETIME=120   # minutes of inactivity before the session ends
OKTA_OIDC_SESSION_MAX_LIFETIME=600   # minutes from sign-in, however active (default 600)
```

| `session_expiry` | Session ends |
|---|---|
| `token` (default) | When the access token expires, measured from sign-in, or earlier if Laravel's session expires first |
| `app` | When Laravel's session expires (`SESSION_LIFETIME` minutes after the last request), or at `session_max_lifetime` minutes after sign-in, whichever comes first |

Things to know about `app`:

- `session_max_lifetime` (default 600 minutes, 10 hours) is an absolute limit from sign-in.
  An active user, or a page with `wire:poll` left open, still goes back through Okta once
  it passes. That re-checks the account and replaces the stored `session_claims` (a claim
  Okta no longer sends is removed), and is usually silent while the Okta session is alive.
  A form or Livewire request sent just after the limit gets the expired-session response,
  like any expired session. Set `OKTA_OIDC_SESSION_MAX_LIFETIME=0` to remove the limit.
  The value must be a whole number of minutes; anything else uses the 600 default, and
  values above a year (525600) are capped at a year.
- Livewire update requests (including `wire:poll`) don't run a page's route middleware.
  For the limit to apply to them, put `okta-oidc.auth` on Livewire's update route with
  `Livewire::setUpdateRoute()`, in a service provider's `boot()`. Follow Livewire's
  "customizing the update endpoint" docs for your version (Livewire 4 passes the path to
  use as a second argument; Livewire 3 uses `/livewire/update`):

  ```php
  Livewire::setUpdateRoute(fn ($handle, $path = '/livewire/update') => Route::post($path, $handle)
      ->middleware(['web', 'okta-oidc.auth']));
  ```

  Then run `php artisan route:list -v --name=livewire.update` and check that it shows
  exactly one update route and that its middleware includes `EnsureOidcSession`. Without
  `-v` the middleware isn't listed. A second route alongside Livewire's default one would
  leave the default unprotected. That route serves every Livewire component, so only do
  this when all Livewire pages require sign-in. Persistent middleware is not a
  substitute: depending on the Livewire version it ignores the middleware's response or
  replays the page's GET, which sends a background poll toward Okta instead of to the
  expired page.
- Changes in Okta are not picked up until the session ends. That includes a deactivated
  user, and claims stored at sign-in (`okta.raw_claims`, groups), which stay as they were.
- Sessions created before `okta.authenticated_at` existed have no sign-in time, so with a
  limit set they end on the first request after upgrading: a page load goes back through
  Okta, and a form or Livewire request gets the expired-session response.
- Once Laravel's session itself has expired, a form post either fails Laravel's CSRF check
  with a `419` or, when Laravel accepts it as same-origin, reaches this middleware and
  gets the expired-session response for its request type (the expired page for an HTML
  form; see [Middleware Behavior](#middleware-behavior)). Either way the input is lost,
  as with any Laravel app.
- `okta.session_expires_at` is still stored and must be present (only the callback writes
  it); its time is just not enforced.
- The value is case-insensitive; anything other than `app` uses `token`.

## Dev Login (local only)

For local testing, by a developer or by an AI agent driving a browser, the package can sign
someone in without Okta. It is off by default and only exists when **all three** of these hold:

- `APP_ENV=local`
- `OKTA_OIDC_DEV_LOGIN=true`
- `OKTA_OIDC_DEV_LOGIN_KEY` is a random value of at least 32 characters

```dotenv
OKTA_OIDC_DEV_LOGIN=true
OKTA_OIDC_DEV_LOGIN_KEY=   # php -r 'echo bin2hex(random_bytes(16)), PHP_EOL;'
```

Every request must include the key as `?key=`; a missing or wrong key gets a 404. The key is
what stops another website from signing your browser in by sending it to this URL while the
app runs locally, since that site cannot know it. Cross-site requests are not refused: a
browser agent's navigation (the Claude in Chrome extension, for one) reaches the app marked
`Sec-Fetch-Site: cross-site`, with the same headers another site's redirect would send.
It is not meant to keep out an agent working in your checkout: the agent reads the key from
`.env`, which is how it signs in. It does not need hashing for the same reason.

A `.env` pulled from Vault with `ua-pull-env-from-vault` gets `APP_ENV=local` (older pulls wrote `dev`; change it to `local`), and pulling replaces the file, so add the flag and key again after each pull.

Set these in your local `.env` only. Never put it in Vault: if it is set in any other
environment the route is still not registered, and a warning is logged on every request so
the stray flag gets noticed and removed (except under `APP_ENV=testing`, where the test suite
reads your local `.env`). The dev login is also off while the config is cached
(`php artisan config:clear`), and a route cache built while it was off leaves the route out
(`php artisan route:clear`).

A dev login runs the **same sign-in steps as the Okta callback**: your configured principal
resolver and user bootstrapper, and the same session keys, with the user built the way the
Okta provider builds one. The differences are that the claims come from you instead of Okta,
there is no ID token (so logout stays local), the session gets an `okta.dev_login` flag you
can use to show a banner, and every dev login starts a fresh session, even for the same
person, so retrying with fewer groups cannot keep state cached under the old ones. A real
Okta sign-in after a dev login starts a fresh session too.

Because the principal comes from your configured resolver, a dev login keeps whatever
that resolver does with the UPN. With the default `UsernamePrincipalResolver`,
`jdoe@ua.edu` and `jdoe@crimson.ua.edu` both become the principal `jdoe`, exactly as they
do through Okta. Use `UserPrincipalNamePrincipalResolver` if your app has to tell them apart.

### Signing in

Open `GET /auth/oidc/dev-login` (route `okta-oidc.dev-login`) with the key and a UPN. It signs
in straight away and redirects, so an agent can just open the URL:

```
http://localhost:8000/auth/oidc/dev-login?key=<key>&upn=jdoe@crimson.ua.edu&groups=App-Admins
```

| Parameter | Example | Meaning |
|---|---|---|
| `key` | `?key=3f9c…` | Required. `OKTA_OIDC_DEV_LOGIN_KEY` from `.env` |
| `upn` | `?upn=jdoe@crimson.ua.edu` | Required. The full UPN (Okta's `preferred_username`). The domain is required: `jdoe@ua.edu` and `jdoe@crimson.ua.edu` are different accounts, so a bare username is rejected |
| `name`, `email` | `?name=Jane%20Doe` | Override those claims (default: the part of the UPN before `@`, and the UPN) |
| `groups` | `?groups=App-Admins,App-Editors` | The `groups` claim (`?groups=` for none) |
| `claims[...]` | `?claims[department]=OIT` | Any other raw claim your resolver, bootstrapper or `session_claims` read. Values are text (or lists with `claims[x][]=`; `claims[groups]` is split on commas like `groups`), so a claim compared to `true` or a number cannot be set |
| `return_to` | `?return_to=/reports` | A path on the app, or a URL with the same scheme, host and port, to land on afterwards. Anything else is ignored |

`upn`, `name`, `email` and `groups` win over the same names in `claims[...]`. The Okta ID
(`sub`) defaults to `dev-<upn>`; set `claims[sub]` to use a real one. Without a UPN, or with
an incomplete one, the route answers 422 with a plain-text explanation of these parameters.

Without `return_to`, it goes to the page the `okta-oidc.auth` middleware stored (if you were
bounced from a protected page) or to `redirects.after_login`.

Signing in as a regular user and trying the admin pages is the quickest way to check
authorization.

If your bootstrapper looks users up in the database (`EloquentUserBootstrapper` matches by
email), a dev login creates or updates that row just like a real sign-in does, here for users
and groups you made up. Check which database your local `.env` points at before letting an
agent loose. The agent skill has agents report the database before the first dev login and
ask you to confirm any database that is not clearly local (SQLite, `127.0.0.1`, `localhost`,
or a Docker service).

### Using it from an AI agent

The package ships [Laravel Boost](https://github.com/laravel/boost) guidance, so agents in
your app learn about the dev login without you writing instructions:

- `resources/boost/guidelines/core.blade.php`: a few lines Boost adds to the app's
  `CLAUDE.md`/`AGENTS.md`: use the dev login to sign in, never edit auth code to get around it.
- `resources/boost/skills/okta-oidc-dev-login/SKILL.md`: the full how-to (turning it on, the
  URL and parameters, working out which claims the app reads, reading errors), loaded by the
  agent when it needs to sign in.

To turn it on, add `ua/okta-oidc` to `packages` in the app's `boost.json` and run
`php artisan boost:update` (`ua-configure-laravel-app` does this). Boost only adds a
third-party package's guidance when it is listed there.

### Guarding it in your app

The package's own tests cover the guards (environment, flag, key, cached config). If you want a smoke check in your app that its test environment never exposes the
route, this is enough; it does not test a deployed environment:

```php
it('has no dev login in the test environment', function () {
    expect(Route::has('okta-oidc.dev-login'))->toBeFalse();
});
```

## Middleware Behavior

The `okta-oidc.auth` middleware protects routes by checking for a valid OIDC session. It handles expired sessions differently based on the request type:

Branches are evaluated in this order; the first match wins:

| Request Type | Behavior |
|---|---|
| **Inertia request** (`X-Inertia: true`) | Returns `409` with `X-Inertia-Location` header so the Inertia client triggers a full-page navigation. Safe methods point at login (and store the intended URL); unsafe methods point at the expired page. |
| **JSON/AJAX request** | Returns `419` status with `{ "message": "...", "reauth_url": "..." }` (any HTTP verb) |
| **Safe HTML method** (GET, HEAD, OPTIONS) | Stores current URL as intended, redirects to login |
| **Unsafe HTML method** (POST, PUT, DELETE) | Redirects to the expired page — does **not** replay the request |

This prevents accidental form resubmission after session expiry.

### Inertia.js Support

If you're using Inertia.js, the middleware automatically detects Inertia requests via the `X-Inertia` header and responds with HTTP `409` plus an `X-Inertia-Location` header. The Inertia client treats this as an external redirect and performs a full-page browser navigation — which is required to handle the redirect chain to Okta correctly. Detection is header-based, so the package does not depend on `inertiajs/inertia-laravel`.

Logout handles Inertia requests the same way. An Inertia logout (for example `<Link href={logout.post()} as="button">`) is a background XHR, which cannot follow the cross-origin redirect to Okta's logout endpoint. So when the request has the `X-Inertia` header, `/auth/oidc/logout` still invalidates the session but responds `409` with `X-Inertia-Location` set to the Okta logout URL (federated logout, when the session holds an ID token) or otherwise to the post-logout redirect (the `logged-out` page or `redirects.after_logout`), and Inertia makes a full browser visit there. Non-Inertia logout still returns a normal redirect.

Log out from Inertia with POST (`method="post"` or `logout.post()`), not GET. On an Inertia GET whose asset version is stale (a tab left open across a deploy), the app's Inertia middleware replaces the response with a visit back to the logout URL. By then the session and its ID token are gone, so that second request cannot send the user to Okta and the Okta session stays alive.

## Federated Logout

By default, logging out clears the local session **and** redirects to Okta's logout endpoint to end the Okta session. This prevents users from being silently re-authenticated on the next visit.

Disable it if you only want to clear the local session:

```php
'federated_logout' => false,
```

## Configuration Reference

Publish with `php artisan vendor:publish --tag=okta-oidc-config`.

| Key | Default | Description |
|-----|---------|-------------|
| `driver` | `'okta'` | Socialite driver name |
| `okta.base_url` | `env('OKTA_BASE_URL')` | Okta org URL |
| `okta.client_id` | `env('OKTA_CLIENT_ID')` | OAuth client ID |
| `okta.client_secret` | `env('OKTA_CLIENT_SECRET')` | OAuth client secret |
| `okta.redirect` | `env('OKTA_REDIRECT_URI')` | Callback URL |
| `okta.auth_server_id` | `env('OKTA_AUTH_SERVER_ID')` | Auth server ID |
| `http.connect_timeout` | `env('OKTA_OIDC_CONNECT_TIMEOUT', 5)` | Seconds to connect to Okta; `0` removes the limit |
| `http.timeout` | `env('OKTA_OIDC_TIMEOUT', 10)` | Seconds for each whole call to Okta; `0` removes the limit |
| `routes.prefix` | `'auth/oidc'` | Route prefix |
| `routes.middleware` | `['web']` | Route middleware |
| `routes.name_prefix` | `'okta-oidc.'` | Route name prefix |
| `middleware_alias` | `'okta-oidc.auth'` | Middleware alias |
| `scopes` | `['openid', 'profile', 'email']` | OAuth scopes |
| `principal_resolver` | `UsernamePrincipalResolver::class` | Principal resolver class |
| `user_bootstrapper` | `SessionUserBootstrapper::class` | User bootstrapper class |
| `hydrate_guard` | `false` | Populate the auth guard with a request-scoped `GenericUser` from session claims |
| `user_model` | `env('OKTA_OIDC_USER_MODEL', 'App\\Models\\User')` | Eloquent user model |
| `session_keys.principal` | `'username'` | Session key for principal |
| `session_keys.id_token` | `'okta.id_token'` | Session key for ID token |
| `session_keys.expires_at` | `'okta.session_expires_at'` | Session key for expiry |
| `session_keys.authenticated_at` | `'okta.authenticated_at'` | Session key for sign-in time |
| `session_expiry` | `env('OKTA_OIDC_SESSION_EXPIRY', 'token')` | `token` ends the session with the access token; `app` uses Laravel's session lifetime |
| `session_max_lifetime` | `env('OKTA_OIDC_SESSION_MAX_LIFETIME', 600)` | Minutes from sign-in before an `app` session must re-authenticate; `0` removes the limit |
| `session_claims` | See above | Claim-to-session mapping |
| `redirects.after_login` | `'/'` | Redirect after login |
| `redirects.after_logout` | `null` | Redirect after logout |
| `messages.expired` | Session expired message | Shown on expired page |
| `messages.failed` | Sign-in failed message | Shown on failed page |
| `messages.logged_out` | Signed out message | Shown on logged-out page |
| `expired_request_status` | `419` | HTTP status for expired JSON responses |
| `federated_logout` | `true` | Enable Okta federated logout |
| `dev_login.enabled` | `false` (`OKTA_OIDC_DEV_LOGIN`) | Turn on the dev login; also requires `APP_ENV=local` and a key |
| `dev_login.key` | `null` (`OKTA_OIDC_DEV_LOGIN_KEY`) | Required `?key=` value, at least 32 characters; without it the route is not registered |
| `dev_login.expires_in` | `28800` | Seconds until a dev session expires in `token` mode |

## Security Notes

- The callback **regenerates the session** after successful OIDC authentication, preventing session fixation.
- The callback **verifies the OAuth `state` parameter**; a mismatch is rejected rather than exchanged, and the user is sent to the expired page instead of receiving a 500. An `?error=` callback gets the same `state` check before anything is logged. The failed and expired pages never redirect back to Okta on their own, so a failure that repeats cannot become a redirect loop.
- The `return_to` parameter is validated to be a **same-host URL** before being stored as the intended redirect.
- **Unsafe methods** (POST, PUT, DELETE) are never automatically replayed after session expiry.
- Federated logout clears both the local session and the Okta session.
- The **dev login** route is registered only when `APP_ENV=local`, `OKTA_OIDC_DEV_LOGIN=true` and a key of at least 32 characters is set, and the config is not cached; the controller checks again on every request, so a cached route list cannot expose it either. Each request needs the key (compared in constant time; 404 otherwise). The package never logs the key or stores it in the session, and removes it from the request's query once checked, but it is part of the URL: your local web server's access log, and any tool that reads the raw request URI, may record it. The flag set anywhere else is logged as a warning.
