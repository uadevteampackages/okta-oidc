<?php

namespace Ua\LaravelOktaOidc\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\User as SocialiteUser;

/**
 * The local-only dev login: when it is on, and the OIDC user it signs in.
 */
class DevLogin
{
    /**
     * Session key set on a dev login, so an app can show a banner for it.
     */
    public const SESSION_KEY = 'okta.dev_login';

    /**
     * Shortest key accepted, so a placeholder like 'secret' cannot turn it on.
     */
    public const MIN_KEY_LENGTH = 32;

    /**
     * Returned when no UPN is given, so an agent probing the route learns how to use it.
     */
    public const USAGE = 'Dev login needs ?upn= with a full UPN, for example '
        . '?key=<OKTA_OIDC_DEV_LOGIN_KEY>&upn=jdoe@crimson.ua.edu. Optional: &name=, &email=, '
        . '&groups=A,B (empty for none), &claims[<claim>]=<value> for any other Okta claim, '
        . '&return_to=<same-host URL>.';

    /**
     * On only when the flag is set, the app runs with APP_ENV=local and a key of at
     * least MIN_KEY_LENGTH characters is configured. Anything else, including a
     * flag left on in test or prod, keeps the route away.
     */
    public static function enabled(): bool
    {
        return static::requested() && app()->environment('local') && static::key() !== null;
    }

    /**
     * The configured key, or null when it is missing or too short.
     */
    public static function key(): ?string
    {
        $key = config('okta-oidc.dev_login.key');

        return is_string($key) && strlen(trim($key)) >= static::MIN_KEY_LENGTH ? trim($key) : null;
    }

    /**
     * The request carries the configured key and was not sent by another site.
     *
     * The key stops another site from signing the browser in by sending it to this
     * URL, since that site cannot know it. Sec-Fetch-Site is a second check: browsers
     * mark a request another site started as cross-site, while opening the URL
     * directly (an agent, the address bar) sends none.
     */
    public static function authorized(Request $request): bool
    {
        $key = static::key();
        $given = $request->query('key', $request->input('key'));

        if ($key === null || ! is_string($given) || ! hash_equals($key, $given)) {
            return false;
        }

        return $request->headers->get('Sec-Fetch-Site') !== 'cross-site';
    }

    /**
     * The flag is set, whatever the environment.
     */
    public static function requested(): bool
    {
        return filter_var(config('okta-oidc.dev_login.enabled', false), FILTER_VALIDATE_BOOL);
    }

    /**
     * Build the Socialite user a real callback would have produced from ?upn=,
     * ?name=, ?email=, ?groups= and ?claims[...]=. There is no id_token, so logging
     * out stays local.
     *
     * The UPN (Okta's preferred_username) must be complete, domain included:
     * jbstowe@ua.edu and jbstowe@crimson.ua.edu are different accounts, so a bare
     * username is rejected rather than guessed.
     *
     * @throws \InvalidArgumentException  for a missing or incomplete UPN
     */
    public static function oidcUser(Request $request): SocialiteUser
    {
        $raw = [];

        if ($request->filled('user') || $request->filled('as')) {
            throw new \InvalidArgumentException('Use ?upn= with the full UPN, for example jdoe@ua.edu. ?user= and ?as= are not supported.');
        }

        if ($request->filled('upn')) {
            $raw['preferred_username'] = $request->string('upn')->trim()->toString();
        }

        foreach (['name', 'email'] as $key) {
            if ($request->filled($key)) {
                $raw[$key] = $request->string($key)->toString();
            }
        }

        if ($request->has('groups')) {
            $raw['groups'] = static::list($request->input('groups'));
        }

        $extra = $request->input('claims');

        if (is_array($extra)) {
            // ?upn= wins over a preferred_username in claims, so the account signed
            // in is always the one named by ?upn=.
            $raw = array_replace($extra, $raw);
        }

        $username = static::upn($raw['preferred_username'] ?? null);
        $raw['preferred_username'] = $username;
        $raw['email'] ??= $username;
        $raw['name'] ??= Str::before($username, '@');
        // Derived from the whole UPN, so two accounts that share a username in
        // different domains never share an Okta ID either.
        $raw['sub'] ??= 'dev-' . Str::lower($username);

        return (new SocialiteUser)
            ->setRaw($raw)
            ->map([
                'id' => $raw['sub'],
                'nickname' => $username,
                'name' => $raw['name'],
                'email' => $raw['email'],
            ])
            ->setExpiresIn(static::expiresIn());
    }

    /**
     * A full UPN: one @, something on each side, and a dotted domain. Kept exactly
     * as given (case included); the configured principal resolver decides how to
     * normalize it, as it does for a real sign-in.
     */
    protected static function upn(mixed $value): string
    {
        $upn = is_string($value) ? trim($value) : '';

        if ($upn === '') {
            throw new \InvalidArgumentException(static::USAGE);
        }

        if (preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $upn) !== 1) {
            throw new \InvalidArgumentException("'{$upn}' is not a full UPN. Include the domain, for example jdoe@ua.edu or jdoe@crimson.ua.edu.");
        }

        return $upn;
    }

    protected static function expiresIn(): int
    {
        $seconds = filter_var(config('okta-oidc.dev_login.expires_in', 28800), FILTER_VALIDATE_INT);

        return $seconds !== false && $seconds > 0 ? $seconds : 28800;
    }

    /**
     * ?groups=a,b or ?groups[]=a&groups[]=b, with blanks dropped. ?groups= (empty)
     * gives no groups.
     *
     * @return array<int, string>
     */
    protected static function list(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(
            array_map(fn ($item) => trim((string) $item), $items),
            fn ($item) => $item !== '',
        ));
    }
}
