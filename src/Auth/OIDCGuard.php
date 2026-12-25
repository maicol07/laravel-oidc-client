<?php

/** @noinspection InterfacesAsConstructorDependenciesInspection */

namespace Maicol07\OIDCClient\Auth;

use Exception;
use Illuminate\Auth\SessionGuard;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Maicol07\OIDCClient\Events\LoginWithOIDC;
use Maicol07\OpenIDConnect\Client;
use Maicol07\OpenIDConnect\ClientAuthMethod;
use Maicol07\OpenIDConnect\CodeChallengeMethod;
use Maicol07\OpenIDConnect\JwtSigningAlgorithm;
use Maicol07\OpenIDConnect\OIDCClientException;
use Maicol07\OpenIDConnect\ResponseType;
use Maicol07\OpenIDConnect\Scope;
use Maicol07\OpenIDConnect\UserInfo;
use Override;

class OIDCGuard extends SessionGuard
{
    private ?Client $oidc = null;

    /** @var Dispatcher|null @phpstan-ignore-next-line */
    protected $events;

    public function __construct(
        $name,
        OIDCUserProvider $provider,
        Session $session,
        private readonly Application $app,
        ?Request $request = null,
    ) {
        parent::__construct($name, $provider, $session, $request);
    }

    /**
     * @throws BindingResolutionException
     * @throws ConnectionException
     */
    public function buildOIDCClient(): void
    {
        $config = $this->app->make('config')->get('oidc');
        $this->oidc = new Client(
            client_id: $config['client_id'],
            client_secret: $config['client_secret'],
            provider_url: $config['provider_url'],
            issuer: $config['issuer'],
            scopes: array_map(static fn (string $scope): Scope => Scope::from($scope), array_filter($config['scopes'])),
            redirect_uri: route(config('oidc.routes.name').'callback'),
            enable_pkce: $config['enable_pkce'],
            enable_nonce: $config['enable_nonce'],
            code_challenge_method: CodeChallengeMethod::from($config['code_challenge_method']),
            time_drift: $config['time_drift'],
            response_types: array_map(static fn (string $type): ResponseType => ResponseType::from($type), array_filter($config['response_types'])),
            id_token_signing_alg_values_supported: array_map(static fn (string $alg): JwtSigningAlgorithm => JwtSigningAlgorithm::fromName($alg), array_filter($config['id_token_signing_alg_values_supported'])),
            authorization_endpoint: $config['authorization_endpoint'],
            token_endpoint: $config['token_endpoint'],
            userinfo_endpoint: $config['userinfo_endpoint'],
            end_session_endpoint: $config['end_session_endpoint'],
            registration_endpoint: $config['registration_endpoint'],
            introspect_endpoint: $config['introspect_endpoint'],
            revocation_endpoint: $config['revocation_endpoint'],
            jwks_endpoint: $config['jwks_endpoint'],
            jwt_audience: $config['jwt_audience'],
            // Verified by validateIssuer(): the client (4.0.4) rejects the matching issuer instead of the others.
            authorization_response_iss_parameter_supported: false,
            token_endpoint_auth_methods_supported: array_map(static fn (string $method): ClientAuthMethod => ClientAuthMethod::from($method), array_filter($config['token_endpoint_auth_methods_supported'])),
            http_proxy: $config['http_proxy'],
            cert_path: $config['cert_path'],
            verify_ssl: $config['verify'],
            timeout: $config['timeout'],
            client_name: $config['client_name'],
            allow_implicit_flow: $config['allow_implicit_flow'],
            jwks: $config['jwks']
        );
    }

    /**
     * Built on first use: the client runs the discovery request in its constructor,
     * while the guard is created on every request that checks the authentication.
     *
     * @throws BindingResolutionException
     * @throws ConnectionException
     */
    private function client(): Client
    {
        if ($this->oidc === null) {
            $this->buildOIDCClient();
        }

        return $this->oidc;
    }

    /**
     * @throws Exception
     */
    final public function getAuthorizationUrl(): string
    {
        return $this->client()->getAuthorizationUrl(config('oidc.authorization_endpoint_query_params'), csrf_token());
    }

    /**
     * @throws Exception
     */
    final public function getUserInfo(): UserInfo
    {
        $this->validateIssuer();
        $this->client()->authenticate();

        return $this->client()->getUserInfo();
    }

    /**
     * @throws Exception
     */
    final public function generateUser(?UserInfo $user_info = null): User
    {
        $user_info ??= $this->getUserInfo();

        assert($this->provider instanceof OIDCUserProvider);

        return $this->provider->retrieveByInfo($this->client()->issuer, $user_info);
    }

    /**
     * Protects against mix-up attacks (RFC 9207).
     *
     * @throws OIDCClientException
     */
    private function validateIssuer(): void
    {
        $request = request();

        if (config('oidc.authorization_response_iss_parameter_supported')
            && $request->hasAny(['error', 'code', 'id_token'])
            && $request->input('iss') !== $this->client()->issuer) {
            throw new OIDCClientException('Error: validation of iss response parameter failed');
        }
    }

    #[Override]
    protected function fireLoginEvent($user, $remember = false): void
    {
        $user_info = $user->oidcUserInfo ?? null;

        // Not an OIDC login, e.g. Auth::login(): asking for the UserInfo would redirect to the provider.
        if ($user_info === null) {
            parent::fireLoginEvent($user, $remember);

            return;
        }

        $this->events?->dispatch(new LoginWithOIDC($this->name, $user, $remember, $user_info));
    }
}
