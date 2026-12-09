<?php

namespace Ua\LaravelOktaOidc\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
        . '&return_to=<a path on the app, or a URL with its scheme, host and port>.';

    /**
     * On only when the flag is set, the app runs with APP_ENV=local and a key of at
     * least MIN_KEY_LENGTH characters is configured. Anything else, including a
     * flag left on in test or prod, keeps the route away.
     */
    public static function enabled(): bool
    {
        // A cached config is refused too: it would carry APP_ENV=local and the flag
        // into wherever the cache ends up, whatever the runtime environment says.
        return static::requested()
            && app()->environment('local')
            && ! static::configCached()
            && static::key() !== null;
    }

    /**
     * Whether the config is cached: this application booted from a cache (which a
     * long-running worker keeps after the file is removed), or a cache file exists
     * now. The file is read directly as well because test application classes may
     * override configurationIsCached().
     */
    public static function configCached(): bool
    {
        $app = app();

        return ($app->bound('config_loaded_from_cache') && $app->make('config_loaded_from_cache') === true)
            || is_file($app->getCachedConfigPath());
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
     * Remove ?key= from the request once it has been checked.
     */
    public static function forgetKey(Request $request): void
    {
        $request->query->remove('key');
        $request->server->set('QUERY_STRING', Arr::query($request->query->all()));
    }

    /**
     * A safe place to land after signing in: a path on this app (/reports) or an
     * http(s) URL with this request's scheme, host and port. Anything else,
     * including backslashes and user info that browsers and parse_url() read
     * differently, is ignored.
     */
    public static function returnTo(Request $request): ?string
    {
        $value = $request->query('return_to');

        if (! is_string($value) || $value === '' || preg_match('/[\\\\\s\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            return $request->getSchemeAndHttpHost() . $value;
        }

        $parts = parse_url($value);

        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (! in_array($scheme, ['http', 'https'], true)
            || $scheme !== $request->getScheme()
            || strtolower($parts['host'] ?? '') !== strtolower($request->getHost())
            || (int) $port !== (int) $request->getPort()) {
            return null;
        }

        return $value;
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
        if ($request->filled('user') || $request->filled('as')) {
            throw new \InvalidArgumentException('Use ?upn= with the full UPN, for example jdoe@ua.edu. ?user= and ?as= are not supported.');
        }

        // ?upn= itself is required: a preferred_username in claims[...] does not
        // stand in for it, so the account signed in is always the one it names.
        $raw = ['preferred_username' => static::upn($request->query('upn'))];

        foreach (['name', 'email'] as $key) {
            if ($request->filled($key)) {
                $raw[$key] = static::string($request->query($key), $key);
            }
        }

        if ($request->has('groups')) {
            $raw['groups'] = static::list($request->query('groups'));
        }

        $extra = $request->query('claims');

        if (is_array($extra) && ! $request->has('groups') && array_key_exists('groups', $extra)) {
            // groups is the claim most likely to be passed here; read it as a list
            // the same way ?groups= is, so claims[groups]=A,B is not one string.
            $extra['groups'] = static::list($extra['groups']);
        }

        if (is_array($extra)) {
            // The explicit parameters win over the same names in claims[...].
            $raw = array_replace($extra, $raw);
        }

        $username = $raw['preferred_username'];
        $raw['email'] = static::string($raw['email'] ?? $username, 'email');
        $raw['name'] = static::string($raw['name'] ?? Str::before($username, '@'), 'name');
        // Derived from the whole UPN, so two accounts that share a username in
        // different domains never share an Okta ID either.
        $raw['sub'] = static::string($raw['sub'] ?? 'dev-' . Str::lower($username), 'sub');

        // Mapped the way the Okta provider maps a real user (mapUserToObject), so
        // getNickname(), first_name and the rest read the same claims.
        return (new SocialiteUser)
            ->setRaw($raw)
            ->map([
                'id' => $raw['sub'],
                'email' => $raw['email'],
                'email_verified' => $raw['email_verified'] ?? false,
                'nickname' => $raw['nickname'] ?? null,
                'name' => $raw['name'],
                'first_name' => $raw['given_name'] ?? null,
                'last_name' => $raw['family_name'] ?? null,
                'profileUrl' => $raw['profile'] ?? null,
                'address' => $raw['address'] ?? null,
                'phone' => $raw['phone'] ?? null,
            ])
            ->setExpiresIn(static::expiresIn());
    }

    /**
     * A single text value. Query strings can carry arrays (?name[]=x); those are
     * rejected with the usage message instead of failing later.
     */
    protected static function string(mixed $value, string $name): string
    {
        if (! is_string($value) && ! is_int($value)) {
            throw new \InvalidArgumentException("'{$name}' must be a single value. " . static::USAGE);
        }

        return (string) $value;
    }

    /**
     * A full UPN: one @, something on each side, and a dotted domain. Kept exactly
     * as given (case included); the configured principal resolver decides how to
     * normalize it, as it does for a real sign-in.
     */
    protected static function upn(mixed $value): string
    {
        if (is_array($value)) {
            throw new \InvalidArgumentException("'upn' must be a single value. " . static::USAGE);
        }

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
            array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $items),
            fn ($item) => $item !== '',
        ));
    }
}
