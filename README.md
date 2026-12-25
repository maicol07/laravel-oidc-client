# OIDC Client

A Laravel package for delegating authentication to an OpenID Provider.

> This package is an heavenly modified fork of [cabinetoffice / oidc-client — Bitbucket](https://bitbucket.org/cabinetoffice/oidc-client)

## Requirements

- PHP 8.3+
- Laravel 11+
- Composer 2

## Installation

Begin by adding this package to your depedencies with the command:

```powershell
composer require maicol07/laravel-oidc-client
```

If you have opted out from auto discovery, you'll need to add the following line to the list of registered service
providers in `config/app.php`:

```php
Maicol07\OIDCClient\OIDCServiceProvider::class
```

Edit your `config/auth.php` file to use OpenID as the authentication method for your users:

```php
'guards' => [
    'web' => [
        'driver' => 'oidc',
        ...
    ],
    ...
],
```

## Configuration

You can set the following environment variables to adjust the package settings:

- `OIDC_CLIENT_ID`: Client ID of your app. This is commonly provided by your OIDC provider.
- `OIDC_CLIENT_SECRET`: Client secret of your app. This is commonly provided by your OIDC provider.
- `OIDC_PROVIDER_URL`: URL of your OIDC provider. This is used if your provider supports OIDC Auto Discovery.
- `OIDC_ROUTE_CALLBACK`: A path (with or without leading slash) to append to the provider name, to make the
  callback route path. Defaults to `callback`
  Example with the default values: `oidc/callback` (`OIDC_ROUTE_PREFIX` + `/` + `OIDC_ROUTE_CALLBACK`)
- `OIDC_VERIFY`: Verify SSL when sending requests to the server. Defaults to `true`. (Optional: You can
  set `OIDC_CERT_PATH` to an SSL certificate path if you set this option to `false`)
- `OIDC_HTTP_PROXY`: If you have a proxy, set it here.
- `OIDC_SCOPES`: A list of scopes, separated by a space (` `). Defaults to `['openid']`.
  Example of valid value: `openid email`
- `OIDC_AUTHORIZATION_ENDPOINT_QUERY_PARAMS`: A list of query parameters to add to the authorization endpoint encoded as
  a JSON object.
  Example of valid value: `{"response_type":"code"}`
- `OIDC_DISABLE_STATE_MIDDLEWARE_FOR_POST_CALLBACK`: A boolean to disable the registration of the `OIDCStateMiddleware` middleware.  
  This middleware requires the `state` parameter on the `callback` route, which is excluded from Laravel's CSRF
  verification because the `state` is verified instead. If you disable it, the CSRF verification applies again and `POST`
  callbacks are rejected unless you exclude the route yourself.
- `OIDC_TIMEOUT`: Timeout in seconds of the requests to the provider. Defaults to `30`. Set it to `0` to wait indefinitely.

You can find other options to set and their env variables in `config/oidc.php`. Note that some options are not
required (like endpoints) if you use OIDC auto discovery!

You can also publish the config file (`config/oidc.php`) if you want:

```powershell
php artisan vendor:publish --provider="Maicol07\OIDCClient\OIDCServiceProvider"
```

## How to use

Once everything is set up, you can replace your login system with a call to the route `route('oidc.login')`. For
logouts, use the route `route('oidc.logout')`. Logout requests coming from another site are rejected.

You can set the following environment variables to specify the routes/URLs you want your users to be redirected to upon
successful authentication/logout: `OIDC_REDIRECT_PATH_AFTER_LOGIN` and `OIDC_REDIRECT_PATH_AFTER_LOGOUT`.

You must add the `Maicol07\OIDCClient\Models\Traits\LogsInWithOidc` trait to your `User` model.

### Customizing user mappings
You can customize how the user information received from the OIDC provider is mapped to your `User` model by
overriding the `mapOIDCUserinfo` method from the `LogsInWithOidc` trait in your `User` model.
Here's an example of how to do this:

```php
use Maicol07\OIDCClient\Models\Traits\LogsInWithOidc;
use Maicol07\OIDCClient\Models\OidcAuthMapping;
use Maicol07\OpenIDConnect\UserInfo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, LogsInWithOidc;

    // Other model properties and methods...

    /**
     * Map OIDC UserInfo attributes to User model attributes.
     * 
     * This method can be overridden in the User model to customize the mapping.
     * 
     * @param string $issuer The OIDC issuer.
     * @param UserInfo $user_info The OIDC UserInfo object.
     * @param OidcAuthMapping $mapping The OIDC Auth Mapping instance.
     */
    public function mapOIDCUserinfo(string $issuer, UserInfo $user_info, OidcAuthMapping $mapping): void
    {
        // Custom mapping logic here
        $this->name = $user_info->attrs()->get('name', $this->name);
        $this->email = $user_info->attrs()->get('email', $this->email);
        // Add more mappings as needed
    }
}
```

---

> Originally developed by Cabinet Office Digital Development in October 2019.
>
> Currently maintained by [maicol07](https://maicol07.it) from October 2021
