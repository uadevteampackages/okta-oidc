<?php

namespace Ua\LaravelOktaOidc\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Ua\LaravelOktaOidc\Auth\OidcGuardUser;
use Ua\LaravelOktaOidc\Http\Concerns\RespondsToInertia;
use Ua\LaravelOktaOidc\Support\DevLogin;
use Ua\LaravelOktaOidc\Support\OidcConfig;

class EnsureOidcSession
{
    use RespondsToInertia;

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->hasValidSession($request)) {
            $this->hydrateGuard($request);

            return $next($request);
        }

        if ($this->isInertiaRequest($request)) {
            if ($request->isMethodSafe()) {
                $request->session()->put('url.intended', $request->fullUrl());

                return $this->inertiaLocation(route(OidcConfig::routeName('login')));
            }

            $request->session()->flash('okta_oidc_expired', true);

            return $this->inertiaLocation(route(OidcConfig::routeName('expired')));
        }

        if ($request->expectsJson()) {
            return new JsonResponse([
                'message' => config('okta-oidc.messages.expired'),
                'reauth_url' => route(OidcConfig::routeName('login')),
            ], (int) config('okta-oidc.expired_request_status', 419));
        }

        if ($request->isMethodSafe()) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route(OidcConfig::routeName('login'));
        }

        return redirect()
            ->route(OidcConfig::routeName('expired'))
            ->with('okta_oidc_expired', true);
    }

    protected function hydrateGuard(Request $request): void
    {
        if (! OidcConfig::hydrateGuard() || Auth::check()) {
            return;
        }

        // setUser() does not log in or store anything in the session and no
        // user provider lookup is involved. The database session driver would
        // still copy Auth::id() into sessions.user_id; OidcDatabaseSessionHandler
        // skips OidcGuardUser so a username never lands in that numeric column.
        Auth::setUser(new OidcGuardUser([
            'id' => $request->session()->get(OidcConfig::principalSessionKey()),
            'name' => $this->claimValue($request, 'getName'),
            'email' => $this->claimValue($request, 'getEmail'),
        ]));
    }

    protected function claimValue(Request $request, string $accessor): mixed
    {
        $sessionKey = OidcConfig::claimSessionKey($accessor);

        return $sessionKey !== null ? $request->session()->get($sessionKey) : null;
    }

    protected function hasValidSession(Request $request): bool
    {
        if (! filled($request->session()->get(OidcConfig::principalSessionKey()))) {
            return false;
        }

        // A dev login session is only good where the dev login is on. A local .env
        // pulled from Vault can share the deployed test app's APP_KEY and sessions
        // table, so the deployed app must not accept a session a dev login wrote.
        if ($request->session()->get(DevLogin::SESSION_KEY) && ! DevLogin::enabled()) {
            return false;
        }

        // Only the OIDC callback writes the expiry, so it also marks the principal
        // as coming from an Okta sign-in rather than something else in the app.
        $expiresAt = $request->session()->get(OidcConfig::expiresAtSessionKey());

        if (! filled($expiresAt)) {
            return false;
        }

        // In 'app' mode Laravel's session lifetime decides, up to the absolute limit
        // from sign-in; the token expiry is ignored.
        if (OidcConfig::expiresWithAppSession()) {
            return $this->withinMaxLifetime($request);
        }

        return now()->lt($expiresAt);
    }

    protected function withinMaxLifetime(Request $request): bool
    {
        $maxMinutes = OidcConfig::sessionMaxLifetime();

        if ($maxMinutes === null) {
            return true;
        }

        // A session from before this key existed has no sign-in time; send it back
        // through Okta once rather than letting it run without a limit.
        $authenticatedAt = $request->session()->get(OidcConfig::authenticatedAtSessionKey());

        if (! filled($authenticatedAt)) {
            return false;
        }

        // Only the exact format the callback writes: a relative value such as 'now'
        // would otherwise give a fresh limit on every request.
        try {
            $signedInAt = is_string($authenticatedAt)
                ? Date::createFromFormat('Y-m-d\\TH:i:sP', $authenticatedAt)
                : null;
        } catch (Throwable) {
            $signedInAt = null;
        }

        // createFromFormat() rolls impossible values forward (an hour of 25 becomes the
        // next day), so also require the value to read back unchanged.
        if (! $signedInAt || $signedInAt->toIso8601String() !== $authenticatedAt) {
            return false;
        }

        $limit = $signedInAt->addMinutes($maxMinutes);

        return now()->lt($limit);
    }
}
