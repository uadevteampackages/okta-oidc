---
name: okta-oidc-dev-login
description: "Signs in to a locally running app that uses ua/okta-oidc as any user, without Okta, through the package's local-only dev login. Activate when you need to open, browse, or test pages that require sign-in; check a change in a browser; try a page as a particular user, role, group, or set of Okta claims; check authorization (what a regular user versus an admin can reach); or when the user asks you to log them in as someone. Covers turning the dev login on, checking which database the sign-in writes to (and asking before using one that is not clearly local), building the sign-in URL, picking the claims the app reads, and reading its errors."
license: MIT
metadata:
  author: ua
---

# Dev Login (ua/okta-oidc)

The dev login signs a browser in without Okta. It runs the same sign-in steps as the real
Okta callback (the app's principal resolver, user bootstrapper, session reset and session
keys), with claims you choose. It exists only on a local machine.

Never edit authentication code, middleware, the resolver, the bootstrapper or
`config/okta-oidc.php` to get around sign-in. If the dev login does not work, find out why
(below) or ask the user.

## 1. Check it is turned on

It works only when all three hold. Read the local `.env`:

- `APP_ENV=local`
- `OKTA_OIDC_DEV_LOGIN=true`
- `OKTA_OIDC_DEV_LOGIN_KEY` is a random value of at least 32 characters

If the last two are missing, you may add them to the local `.env` and tell the user you did:

```dotenv
OKTA_OIDC_DEV_LOGIN=true
OKTA_OIDC_DEV_LOGIN_KEY=<output of: php -r 'echo bin2hex(random_bytes(16)), PHP_EOL;'>
```

Never put them in `.env.example`, Vault, a deploy file, or a commit. If `APP_ENV` is not
`local`, stop and ask the user: the dev login is deliberately unavailable there. A local
`.env` that says `APP_ENV=dev` was pulled from Vault by an older team skill; ask the user
whether to change it to `local` (it also turns on the app's other local-only behaviour, such
as Debugbar), and re-pulling gives `local` anyway. Pulling a `.env` from Vault replaces the
file, so add the flag and key again afterwards.

The dev login is also off while the config is cached, and its route is missing from a route
cache built while it was off. If `bootstrap/cache/config.php` or `bootstrap/cache/routes-v7.php`
exists, run `php artisan config:clear` and `php artisan route:clear`.

## 2. Work out which claims the app needs

The app reads Okta claims; a dev login only gets the ones you pass. Look at:

- `config/okta-oidc.php`: `principal_resolver` (which claim identifies the user),
  `user_bootstrapper` (the app's sign-in code, often in `app/Auth/`), and `session_claims`.
- The bootstrapper and anything it calls (for example `SynchronizeOktaUser`): which claims it
  reads from `getRaw()`, and whether it creates or updates database rows.
- Authorization: grep `app/`, `routes/` and `resources/` for `okta.raw_claims`,
  `session('okta.`, `groups`, `getRaw()` and gate or policy checks, to find group names and
  other claims that decide access.

Use the claim names and types Okta really sends: `groups` is a list of group names. When the
user names someone ("log me in as jdoe in the admins group"), use exactly what they gave.

## 3. Check which database the sign-in writes to

A dev login runs the app's real sign-in code, which may create or update user rows, here for
a user and groups you made up. Before the first dev login in a conversation, find out where
that goes and tell the user.

- Print the default connection without credentials:

  ```sh
  php artisan tinker --execute='$n = config("database.default"); echo json_encode(["connection" => $n] + array_intersect_key(config("database.connections.$n", []), array_flip(["driver", "host", "port", "database", "service_name", "tns"]))), PHP_EOL;'
  ```

- If the bootstrapper, or a model it uses, writes through another connection
  (`protected $connection = '...'` on a model, or `DB::connection('...')`), run the same
  command with `$n = "<that connection>";` and report it too.
- Never print or repeat usernames, passwords or full `DATABASE_URL` values.

Then:

- **Clearly local** (driver `sqlite`, or host `127.0.0.1`, `localhost`, `::1`, or a service
  name from the app's `docker-compose` file): tell the user which database it is and go on.
- **Anything else**, including the shared test database servers: stop and ask the user to
  confirm, naming the connection, host and database, before signing in. Do not decide for
  yourself that a remote database is safe because of its name; production hosts do not always
  say so. One confirmation covers that database for the rest of the conversation; ask again
  if the database changes. If the user declines, suggest pointing the local `.env` at a local
  database instead.

## 4. Sign in

Open this URL in the browser you are testing with (the session cookie stays in that browser):

```
<APP_URL>/auth/oidc/dev-login?key=<OKTA_OIDC_DEV_LOGIN_KEY>&upn=<full UPN>
```

| Parameter | Required | Meaning |
|---|---|---|
| `key` | yes | `OKTA_OIDC_DEV_LOGIN_KEY` from `.env` |
| `upn` | yes | The full UPN, Okta's `preferred_username`, domain included. `jdoe@ua.edu` and `jdoe@crimson.ua.edu` are different accounts; a bare `jdoe` is rejected |
| `groups` | no | Comma-separated group names; `groups=` for none |
| `name`, `email` | no | Default to the part of the UPN before the `@`, and the UPN |
| `claims[<claim>]` | no | Any other claim, for example `claims[department]=OIT`; `claims[sub]=<Okta ID>` if the app looks users up by Okta ID; `claims[given_name]`, `claims[family_name]`, `claims[nickname]` fill the matching user properties as Okta's would. Values arrive as text (`claims[x][]=` for a list; `claims[groups]` is split on commas like `groups`), so a claim the app compares to `true` or a number cannot be set this way |
| `return_to` | no | A path on the app (`/reports`) to land on afterwards; a full URL must have the app's own scheme, host and port |

URL-encode the values. Example:

```
http://localhost:8000/auth/oidc/dev-login?key=3f9c...&upn=jdoe%40crimson.ua.edu&groups=App-Admins,App-Editors&claims[department]=OIT&return_to=%2Freports
```

Every dev login starts a fresh session, so open the URL again to switch users or to
retry the same user with other claims; nothing the app kept in the session carries over. To sign out, open `<APP_URL>/auth/oidc/logout`.

Outside a browser (curl, an HTTP client), keep the session cookie between requests, for
example `curl -g -c jar -b jar -L '<url>'` (`-g` stops curl reading the `[ ]` in
`claims[...]` as a pattern; without it curl fails with "bad range in URL").

## 5. Read the result

- **Redirect into the app**: signed in. The session has `okta.dev_login = true`.
- **422 with a plain-text message**: the parameters are wrong (missing or incomplete UPN,
  or the unsupported `?user=` / `?as=`). The message says what to send.
- **404**: the dev login is off, the key is wrong, or the request was cross-site. Check step 1
  instead of retrying with other URLs.
- **An error from the app's own sign-in code** (for example a 403 from the bootstrapper):
  the claims you sent do not satisfy the app. Revisit step 2; a real user with those claims
  would see the same thing.

## Things to tell the user

- Say which UPN and claims you signed in with.
- Which database the sign-in wrote to (step 3).
- With the default `UsernamePrincipalResolver`, the principal is the UPN without its domain,
  so `jdoe@ua.edu` and `jdoe@crimson.ua.edu` share one principal, just as they do through
  Okta. Report it if that matters for what you are testing.
- If you find a problem only with claims Okta would not really send, say so, so it is not
  mistaken for something a real user can hit.
