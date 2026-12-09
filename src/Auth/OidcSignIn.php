<?php

namespace Ua\LaravelOktaOidc\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Throwable;
use Ua\LaravelOktaOidc\Contracts\PrincipalResolver;
use Ua\LaravelOktaOidc\Contracts\UserBootstrapper;
use Ua\LaravelOktaOidc\Support\DevLogin;
use Ua\LaravelOktaOidc\Support\OidcConfig;

/**
 * Turns a signed-in OIDC user into an app session: resolves the principal, resets
 * or keeps the session, writes the session keys and runs the user bootstrapper.
 *
 * The Okta callback and the local dev login both go through here, so a dev login
 * builds exactly the session a real sign-in would, including whatever the app's own
 * resolver and bootstrapper do.
 */
class OidcSignIn
{
    public function __construct(
        protected PrincipalResolver $principalResolver,
        protected UserBootstrapper $userBootstrapper,
    ) {}

    /**
     * Sign the user in and return the URL to send them to next.
     *
     * $freshSession always starts a new session, even for the same principal. The
     * dev login uses it so each sign-in starts clean: signing in again with fewer
     * groups must not keep app state cached under the old ones.
     *
     * @param  \Laravel\Socialite\Two\User  $oidcUser
     */
    public function signIn(Request $request, object $oidcUser, bool $freshSession = false): string
    {
        $principal = $this->principalResolver->resolve($oidcUser, $request);
        $intendedUrl = $request->session()->pull('url.intended', OidcConfig::afterLoginRedirect());

        $previousPrincipal = $request->session()->get(OidcConfig::principalSessionKey());

        // A session that came from a dev login is never carried into another
        // sign-in, so a real Okta session cannot keep the dev login flag or claims.
        $keepSession = $previousPrincipal === $principal
            && ! $freshSession
            && ! $request->session()->has(DevLogin::SESSION_KEY);

        if ($keepSession) {
            // The same person re-authenticating, typically after the token expired.
            // Keep their app state (forms, filters, cached lookups) and only rotate
            // the session ID. Drop the stored claims, though: the bootstrapper only
            // writes claims that are filled, so a group Okta no longer sends would
            // otherwise survive the re-check.
            $request->session()->regenerate(true);
            $request->session()->forget(array_keys(OidcConfig::sessionClaims()));
        } else {
            // A different person, or a session with no principal at all. Nothing in
            // it may carry over: apps cache user-keyed data in the session, and
            // SessionUserBootstrapper only overwrites claims that are filled. Flush
            // it, rotate the ID and the CSRF token. State was already validated by
            // ->user() and url.intended was pulled above, so nothing needed is lost.
            $request->session()->invalidate();
            // invalidate() leaves the session without a CSRF token until the next
            // request; issue one now, so a bootstrapper or the redirect target in this
            // request can use csrf_token().
            $request->session()->regenerateToken();
        }

        $request->session()->put(OidcConfig::principalSessionKey(), $principal);

        if (filled($oidcUser->id_token ?? null)) {
            $request->session()->put(OidcConfig::idTokenSessionKey(), $oidcUser->id_token);
        }

        $request->session()->put(OidcConfig::authenticatedAtSessionKey(), now()->toIso8601String());

        if (filled($oidcUser->expiresIn ?? null)) { // @phpstan-ignore nullCoalesce.property
            $request->session()->put(
                OidcConfig::expiresAtSessionKey(),
                now()->addSeconds((int) $oidcUser->expiresIn)->toIso8601String()
            );
        }

        try {
            $this->userBootstrapper->bootstrap($request, $principal, $oidcUser);
        } catch (Throwable $e) {
            // The session keys are written before the bootstrapper so it can read
            // them. If it rejects the user (abort(403)) or fails, undo the sign-in:
            // otherwise the saved session would still pass the okta-oidc.auth
            // middleware, or Laravel's auth middleware after an Auth::login().
            $request->session()->forget([
                OidcConfig::principalSessionKey(),
                OidcConfig::idTokenSessionKey(),
                OidcConfig::expiresAtSessionKey(),
                OidcConfig::authenticatedAtSessionKey(),
                DevLogin::SESSION_KEY,
                ...array_keys(OidcConfig::sessionClaims()),
            ]);

            $this->logOutDefaultGuard($request);

            throw $e;
        }

        return $intendedUrl;
    }

    /**
     * Log out the default guard after a rejected sign-in. The user may be held only
     * in the session (an earlier sign-in, or an Auth::login() whose Login listener
     * threw), so check() rather than hasUser(). Cleanup must not replace the
     * bootstrapper's exception: the session guard's key and remember-me cookie are
     * always removed directly, and any failure is reported only after that, with a
     * failing reporter ignored.
     */
    private function logOutDefaultGuard(Request $request): void
    {
        $guard = null;
        $failure = null;

        try {
            $guard = Auth::guard();

            if ($guard instanceof StatefulGuard && $guard->check()) {
                $guard->logout();
            }
        } catch (Throwable $e) {
            $failure = $e;
        }

        if ($guard instanceof SessionGuard) {
            $request->session()->forget($guard->getName());
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
            // Also drop it from this request, so a later Auth::id() (the exception
            // handler's log context, an @auth error view) cannot log back in from it.
            $request->cookies->remove($guard->getRecallerName());
            $guard->forgetUser();
        }

        if ($failure !== null) {
            try {
                report($failure);
            } catch (Throwable) {
                // A failing reporter must not replace the bootstrapper's exception.
            }
        }
    }
}
