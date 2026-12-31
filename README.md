# Laravel OIDC Client

[![Latest Version on Packagist](https://img.shields.io/packagist/v/maicol07/laravel-oidc-client.svg)](https://packagist.org/packages/maicol07/laravel-oidc-client)
[![PHP Version](https://img.shields.io/packagist/php-v/maicol07/laravel-oidc-client.svg)](https://packagist.org/packages/maicol07/laravel-oidc-client)
[![License](https://img.shields.io/packagist/l/maicol07/laravel-oidc-client.svg)](LICENSE)

Delegate Laravel authentication to any OpenID Connect (OIDC) provider, with automatic discovery, PKCE, local user mapping, and session guard integration.

> This package is a heavily modified fork of [cabinetoffice/oidc-client](https://bitbucket.org/cabinetoffice/oidc-client).

## Requirements

- PHP 8.3+
- Laravel 11+
- Composer 2

## Quick start

### 1. Install the package

```bash
composer require maicol07/laravel-oidc-client
```

Laravel auto-discovers `Maicol07\OIDCClient\OIDCServiceProvider`. If you disabled package discovery, register it manually in `bootstrap/providers.php` (or `config/app.php` in older skeletons).

### 2. Run migrations

The package stores `(issuer, sub)` to user mappings in the `oidc_auth_mappings` table. Run the migrations:

```bash
php artisan migrate
```

### 3. Configure the auth guard

Update `config/auth.php` to use the `oidc` driver on your guard:

```php
'guards' => [
    'web' => [
        'driver' => 'oidc',
        'provider' => 'users',
    ],
],
```

If you attach the `oidc` driver to a non-default guard, set `OIDC_GUARD` in `.env` to that guard's name.

### 4. Add the trait to your User model

Add `LogsInWithOidc` to your authenticatable model:

```php
use Illuminate\Foundation\Auth\User as Authenticatable;
use Maicol07\OIDCClient\Models\OidcAuthMapping;
use Maicol07\OIDCClient\Models\Traits\LogsInWithOidc;
use Maicol07\OpenIDConnect\UserInfo;

class User extends Authenticatable
{
    use LogsInWithOidc;

    public function mapOIDCUserinfo(string $issuer, UserInfo $user_info, OidcAuthMapping $mapping): void
    {
        $this->name = $user_info->name ?? $this->name;
        $this->email = $user_info->email ?? $this->email;
    }
}
```

> [!NOTE]
> The default `mapOIDCUserinfo` implementation fills `first_name` (`given_name`) and `last_name` (`family_name`). Override it as shown above if your `users` table uses Laravel's default `name` column.

### 5. Set environment variables

Add your provider credentials to `.env`:

```dotenv
OIDC_PROVIDER_URL=https://idp.example.com
OIDC_CLIENT_ID=your-client-id
OIDC_CLIENT_SECRET=your-client-secret
OIDC_SCOPES="openid profile email"
```

Register `https://your-app.example.com/oidc/callback` as an allowed redirect URI in your OIDC provider.

## Usage

### Routes

The package registers three routes out of the box:

| Route name | Method | Default URI | Purpose |
| --- | --- | --- | --- |
| `oidc.login` | `GET` | `/oidc/login` | Redirects the user to the provider's authorization endpoint |
| `oidc.callback` | `GET`, `POST` | `/oidc/callback` | Handles the provider response, creates or updates the user, and logs them in |
| `oidc.logout` | `GET` | `/oidc/logout` | Logs the user out and invalidates the Laravel session |

Link your login and logout actions to these named routes:

```blade
<a href="{{ route('oidc.login') }}">Sign in</a>
<a href="{{ route('oidc.logout') }}">Sign out</a>
```

Set `OIDC_REDIRECT_PATH_AFTER_LOGIN` and `OIDC_REDIRECT_PATH_AFTER_LOGOUT` to control where users land after login and logout (both default to `/`).

### Accessing the ID token and mappings

- The current login's raw ID token is stored in the session under `session('oidc_id_token')`.
- Every `User` using `LogsInWithOidc` exposes `$user->oidcAuthMappings()` to inspect linked `(issuer, sub)` identities.

## Customizing user mapping

When a user completes the OIDC callback, `OIDCUserProvider` resolves or creates the `User` model, calls `mapOIDCUserinfo()`, saves the user, and persists the `OidcAuthMapping`.

Override `mapOIDCUserinfo` on your `User` model to map claims or inspect the issuer and mapping record:

```php
use Maicol07\OIDCClient\Models\OidcAuthMapping;
use Maicol07\OpenIDConnect\UserInfo;

public function mapOIDCUserinfo(string $issuer, UserInfo $user_info, OidcAuthMapping $mapping): void
{
    $this->name = $user_info->attrs()->get('name', $this->name);
    $this->email = $user_info->attrs()->get('email', $this->email);
}
```

## Events

On OIDC logins, `OIDCGuard` dispatches `Maicol07\OIDCClient\Events\LoginWithOIDC` instead of Laravel's base `Illuminate\Auth\Events\Login`. Because it extends `Login`, existing listeners for `Login` still run, while listeners typed to `LoginWithOIDC` also receive `$event->userInfo`.

```php
use Illuminate\Support\Facades\Event;
use Maicol07\OIDCClient\Events\LoginWithOIDC;

Event::listen(function (LoginWithOIDC $event): void {
    $sub = $event->userInfo->sub;
});
```

Direct calls such as `Auth::login($user)` without an OIDC callback continue to dispatch Laravel's standard `Login` event.

## Account linking and security

- **Identity resolution.** Users are matched by the `(issuer, sub)` pair in `oidc_auth_mappings`, not by email. This prevents account takeover when an identity provider allows unverified or mutable email claims.
- **Opt-in email linking.** To link an incoming OIDC login to an existing local account that shares the same email, set `OIDC_LINK_BY_VERIFIED_EMAIL=true`. Linking only happens when the provider reports `email_verified` as `true`.
- **State and CSRF on callbacks.** The callback route accepts both `GET` and `POST` (`form_post`). Because an identity provider cannot submit Laravel's CSRF token, the package disables CSRF verification on the callback route and attaches `OIDCStateMiddleware` to require a valid `state` parameter instead. Set `OIDC_DISABLE_STATE_MIDDLEWARE_FOR_POST_CALLBACK=true` to restore Laravel's default CSRF check.
- **Cross-site logout protection.** Because `oidc.logout` responds to `GET`, requests with `Sec-Fetch-Site: cross-site` are rejected with HTTP 403.
- **Mix-up protection (RFC 9207).** Set `OIDC_AUTHORIZATION_RESPONSE_ISS_PARAMETER_SUPPORTED=true` if your provider returns the `iss` parameter on authorization responses.

## Configuration

Publish `config/oidc.php` if you want to customize options directly in PHP:

```bash
php artisan vendor:publish --tag=oidc.config
```

### Core settings

| Env variable | Default | Description |
| --- | --- | --- |
| `OIDC_CLIENT_ID` | `null` | Client ID from your OIDC provider |
| `OIDC_CLIENT_SECRET` | `null` | Client secret from your OIDC provider |
| `OIDC_CLIENT_NAME` | `OpenID Connect Client` | Client name used for dynamic registration |
| `OIDC_PROVIDER_URL` | `null` | Provider base URL for OIDC auto-discovery |
| `OIDC_ISSUER` | `null` | Explicit issuer identifier (optional with discovery) |
| `OIDC_SCOPES` | `openid` | Space-separated list of scopes (e.g. `openid profile email`) |
| `OIDC_GUARD` | `null` | Auth guard name used by `OIDCController` (defaults to Laravel's default guard) |

### OIDC and security options

| Env variable | Default | Description |
| --- | --- | --- |
| `OIDC_ENABLE_PKCE` | `true` | Enable PKCE on authorization requests |
| `OIDC_CODE_CHALLENGE_METHOD` | `plain` | PKCE challenge method (`plain` or `S256`) |
| `OIDC_ENABLE_NONCE` | `true` | Include and verify `nonce` in ID tokens |
| `OIDC_ALLOW_IMPLICIT_FLOW` | `false` | Allow OIDC implicit flow |
| `OIDC_LINK_BY_VERIFIED_EMAIL` | `false` | Link first-time logins to existing users with a matching verified email |
| `OIDC_AUTHORIZATION_ENDPOINT_QUERY_PARAMS` | `null` | Extra query parameters as a JSON object (e.g. `{"prompt":"login"}`) |
| `OIDC_AUTHORIZATION_RESPONSE_ISS_PARAMETER_SUPPORTED` | `false` | Validate the `iss` parameter on callback responses (RFC 9207) |
| `OIDC_RESPONSE_TYPES` | `""` | Space-separated response types |
| `OIDC_ID_TOKEN_SIGNING_ALG_VALUES_SUPPORTED` | `""` | Space-separated allowed ID token signing algorithms |
| `OIDC_TOKEN_ENDPOINT_AUTH_METHODS_SUPPORTED` | `""` | Space-separated allowed token endpoint auth methods |
| `OIDC_JWT_AUDIENCE` | `null` | Expected `aud` claim override |
| `OIDC_TIME_DRIFT` | `300` | Allowed clock skew in seconds for JWT validation |
| `OIDC_DISABLE_STATE_MIDDLEWARE_FOR_POST_CALLBACK` | `false` | Disable `OIDCStateMiddleware` and re-enable Laravel CSRF on callbacks |

### HTTP options

| Env variable | Default | Description |
| --- | --- | --- |
| `OIDC_VERIFY` | `true` | Verify SSL certificates for provider requests |
| `OIDC_CERT_PATH` | `null` | Custom CA certificate path |
| `OIDC_HTTP_PROXY` | `null` | HTTP proxy URL for outbound requests |
| `OIDC_TIMEOUT` | `30` | Request timeout in seconds (`0` waits indefinitely) |

### Routes and redirects

| Env variable | Default | Description |
| --- | --- | --- |
| `OIDC_REDIRECT_PATH_AFTER_LOGIN` | `/` | Fallback redirect path after login |
| `OIDC_REDIRECT_PATH_AFTER_LOGOUT` | `/` | Redirect path after logout |
| `OIDC_ROUTE_PREFIX` | `oidc` | URL prefix for all package routes |
| `OIDC_ROUTE_NAME` | `oidc.` | Route name prefix |
| `OIDC_ROUTE_LOGIN` | `login` | Login route segment |
| `OIDC_ROUTE_CALLBACK` | `callback` | Callback route segment |
| `OIDC_ROUTE_LOGOUT` | `logout` | Logout route segment |
| `OIDC_ROUTE_MIDDLEWARE` | `web` | Comma-separated middleware list for package routes |

### Manual endpoints

When your provider does not support OIDC discovery (`.well-known/openid-configuration`), set endpoints individually:

- `OIDC_AUTHORIZATION_ENDPOINT`
- `OIDC_TOKEN_ENDPOINT`
- `OIDC_USERINFO_ENDPOINT`
- `OIDC_END_SESSION_ENDPOINT`
- `OIDC_JWKS_ENDPOINT`
- `OIDC_INTROSPECT_ENDPOINT`
- `OIDC_REVOCATION_ENDPOINT`
- `OIDC_REGISTRATION_ENDPOINT`

## Sample application and testing

A working Laravel example lives in [`sample/`](sample/).

To run the package test suite:

```bash
vendor/bin/phpunit
```

## Credits and license

- Originally created by Cabinet Office Digital Development (October 2019).
- Maintained by [Maicol Battistini (maicol07)](https://maicol07.it) since October 2021.
- Licensed under the [MIT License](LICENSE).
