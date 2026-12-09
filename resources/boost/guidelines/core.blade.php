# UA Okta OIDC (ua/okta-oidc)

- Users sign in through Okta with the `ua/okta-oidc` package. Routes that need a signed-in user use the `okta-oidc.auth` middleware; the package's `config/okta-oidc.php` names the app's principal resolver, user bootstrapper and the claims kept in the session.
- To use or test the app as a signed-in user on a local machine (browser checks, trying a page as a given user, role or claim set), use the package's dev login. IMPORTANT: Activate `okta-oidc-dev-login` before signing in. A dev login can write made-up users to the app's database, so before the first one, tell the user which database it uses and get their confirmation unless it is clearly local (SQLite, `127.0.0.1`, `localhost`, or a Docker service).
- Never edit authentication code, middleware, the principal resolver, the user bootstrapper, or the Okta config to get around sign-in, and never set `OKTA_OIDC_DEV_LOGIN` anywhere except a local `.env`.
