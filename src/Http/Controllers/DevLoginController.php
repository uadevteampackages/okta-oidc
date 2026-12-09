<?php

namespace Ua\LaravelOktaOidc\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Ua\LaravelOktaOidc\Auth\OidcSignIn;
use Ua\LaravelOktaOidc\Support\DevLogin;
use Ua\LaravelOktaOidc\Support\OidcConfig;

/**
 * Local-only sign-in without Okta. The route is registered only when DevLogin is
 * enabled; the check here also covers a route cache built while it was on.
 */
class DevLoginController extends Controller
{
    public function __invoke(Request $request, OidcSignIn $signIn): Response
    {
        $allowed = DevLogin::enabled() && DevLogin::authorized($request);

        // Laravel records the full GET URL as the session's previous URL after the
        // response, a 404 included, and a page may render it (a Back link). Drop the
        // key from the request before any response, so it is never recorded.
        DevLogin::forgetKey($request);

        // 404 rather than 403 for a wrong or missing key, so the response does not
        // reveal that the route exists.
        abort_unless($allowed, 404);

        try {
            $oidcUser = DevLogin::oidcUser($request);
        } catch (InvalidArgumentException $e) {
            // Plain text, so the reason is readable by whoever called it, person or agent.
            return response($e->getMessage(), 422, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $returnTo = DevLogin::returnTo($request);

        if ($returnTo !== null) {
            $request->session()->put('url.intended', $returnTo);
        }

        $intendedUrl = $signIn->signIn($request, $oidcUser, freshSession: true);
        $request->session()->put(DevLogin::SESSION_KEY, true);

        Log::info('Dev login: signed in without Okta.', [
            'principal' => $request->session()->get(OidcConfig::principalSessionKey()),
        ]);

        return redirect()->to($intendedUrl);
    }
}
