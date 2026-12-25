<?php

namespace Maicol07\OIDCClient\Tests;

use AssertionError;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Maicol07\OIDCClient\Auth\OIDCGuard;
use Maicol07\OIDCClient\Auth\OIDCUserProvider;
use Maicol07\OIDCClient\Events\LoginWithOIDC;
use Maicol07\OIDCClient\Http\OIDCStateMiddleware;
use Maicol07\OIDCClient\Models\OidcAuthMapping;
use Maicol07\OIDCClient\Models\Traits\LogsInWithOidc;
use Maicol07\OpenIDConnect\Client;
use Maicol07\OpenIDConnect\UserInfo;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

final class OidcFlowTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('auth.guards.web.driver', 'oidc');
        $app['config']->set('oidc.client_id', 'client');
        $app['config']->set('oidc.issuer', 'https://idp.example');
        $app['config']->set('oidc.authorization_endpoint', 'https://idp.example/authorize');
        $app['config']->set('oidc.redirect_path_after_login', '/home');
        $app['config']->set('oidc.redirect_path_after_logout', '/bye');
    }

    #[TestWith(['oidc.login', 'oidc/login', ['GET', 'HEAD'], ['web']])]
    #[TestWith(['oidc.logout', 'oidc/logout', ['GET', 'HEAD'], ['web']])]
    #[TestWith(['oidc.callback', 'oidc/callback', ['GET', 'POST', 'HEAD'], ['web', OIDCStateMiddleware::class]])]
    public function test_routes_are_registered(string $name, string $uri, array $methods, array $middleware): void
    {
        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route);
        $this->assertSame($uri, $route->uri());
        $this->assertEqualsCanonicalizing($methods, $route->methods());
        $this->assertSame($middleware, $route->gatherMiddleware());
    }

    public function test_login_redirects_to_the_authorization_endpoint(): void
    {
        $this->withSession(['_token' => 'csrf-token']);

        $location = $this->get('/oidc/login')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://idp.example/authorize?', $location);
        $this->assertSame('client', $query['client_id']);
        $this->assertSame('code', $query['response_type']);
        $this->assertContains('openid', explode(' ', $query['scope']));
        $this->assertSame('csrf-token', $query['state']);
        $this->assertSame(route('oidc.callback'), $query['redirect_uri']);
    }

    public function test_callback_logs_the_user_in(): void
    {
        Event::fake([LoginWithOIDC::class]);
        $info = $this->userInfo(['sub' => 'ada', 'email' => 'ada@corp.example']);
        $this->fakeClient($info);
        $this->withSession([]);
        $session_id = session()->getId();

        $this->get('/oidc/callback')
            ->assertRedirect('/home')
            ->assertSessionHas('oidc_id_token', 'dummy.jwt.token');

        $mapping = OidcAuthMapping::query()->sole();
        $this->assertSame(['ada', 'https://idp.example'], [$mapping->sub, $mapping->issuer]);
        $this->assertAuthenticatedAs($mapping->user);
        $this->assertNotSame($session_id, session()->getId());
        Event::assertDispatched(
            LoginWithOIDC::class,
            static fn (LoginWithOIDC $event): bool => $event->guard === 'oidc'
                && $event->user->is($mapping->user)
                && $event->remember === false
                && $event->userInfo === $info
        );
    }

    public function test_callback_redirects_to_the_intended_url(): void
    {
        $this->fakeClient($this->userInfo(['email' => 'ada@corp.example']));

        $this->withSession(['url.intended' => '/reports'])->get('/oidc/callback')->assertRedirect('/reports');
    }

    public function test_logout_ends_the_session(): void
    {
        $this->actingAs(User::create(['email' => 'ada@corp.example']));

        $this->withSession(['leftover' => 'value'])
            ->get('/oidc/logout')
            ->assertRedirect('/bye')
            ->assertSessionMissing('leftover');

        $this->assertGuest();
    }

    public function test_user_model_without_the_trait_is_rejected(): void
    {
        config(['auth.providers.users.model' => Authenticatable::class]);

        $this->expectException(AssertionError::class);
        $this->expectExceptionMessage('User model must use '.LogsInWithOidc::class);

        (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $this->userInfo([]));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_new_user_email_is_verified_only_when_the_provider_says_so(bool $verified): void
    {
        $user = (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $this->userInfo([
            'email' => 'ada@corp.example',
            'email_verified' => $verified,
        ]));

        $this->assertSame($verified, $user->email_verified_at !== null);
    }

    public function test_linking_keeps_the_existing_verification_state(): void
    {
        config(['oidc.link_by_verified_email' => true]);
        $existing = User::create(['email' => 'ada@corp.example']);

        $user = (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $this->userInfo([
            'email' => 'ada@corp.example',
            'email_verified' => true,
        ]));

        $this->assertTrue($user->is($existing));
        $this->assertNull($user->email_verified_at);
    }

    public function test_empty_email_never_links_to_an_existing_account(): void
    {
        config(['oidc.link_by_verified_email' => true]);
        $existing = User::create(['email' => '']);
        // Lets the second user be created, so that a wrong link is the only possible failure.
        Schema::table('users', static fn ($t) => $t->dropUnique(['email']));

        $user = (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $this->userInfo([
            'email' => '',
            'email_verified' => true,
        ]));

        $this->assertFalse($user->is($existing));
    }

    public function test_provider_does_not_authenticate_by_credentials(): void
    {
        $this->assertNull((new OIDCUserProvider)->retrieveByCredentials(['email' => 'ada@corp.example']));
    }

    public function test_user_can_be_saved_after_being_resolved(): void
    {
        $info = $this->userInfo(['email' => 'ada@corp.example']);
        $user = (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $info);

        $this->assertSame($info, $user->oidcUserInfo);
        $this->assertTrue($user->update(['first_name' => 'Ada']));
        $this->assertArrayNotHasKey('oidcUserInfo', $user->toArray());
    }

    public function test_trait_inherited_from_a_parent_model_is_accepted(): void
    {
        $child = new class extends User {};
        config(['auth.providers.users.model' => $child::class]);

        $user = (new OIDCUserProvider)->retrieveByInfo('https://idp.example', $this->userInfo(['email' => 'ada@corp.example']));

        $this->assertInstanceOf($child::class, $user);
    }

    public function test_login_outside_the_callback_does_not_contact_the_provider(): void
    {
        Event::fake([Login::class, LoginWithOIDC::class]);
        $this->fakeClient($this->userInfo([]));

        auth()->login(User::create(['email' => 'ada@corp.example']));

        Event::assertDispatched(Login::class);
        Event::assertNotDispatched(LoginWithOIDC::class);
    }

    public function test_provider_is_not_contacted_until_it_is_needed(): void
    {
        // Nothing listens here, so the discovery request would fail.
        config(['oidc.provider_url' => 'http://127.0.0.1:1']);

        $this->assertTrue(auth()->guest());
    }

    public function test_post_callback_passes_csrf_verification_and_keeps_the_session_token(): void
    {
        $this->fakeClient($this->userInfo(['email' => 'ada@corp.example']));
        // Laravel skips the CSRF verification while running unit tests.
        $this->app['env'] = 'production';

        $token = null;
        Event::listen(LoginWithOIDC::class, static function () use (&$token): void {
            $token = session()->token();
        });

        $this->withSession(['_token' => 'csrf-token'])
            ->post('/oidc/callback', ['code' => 'code', 'state' => 'state-from-request'])
            ->assertRedirect('/home');
        $this->app['env'] = 'testing';

        $this->assertNotNull($token);
        $this->assertNotSame('state-from-request', $token);
    }

    #[TestWith(['get', 'code'])]
    #[TestWith(['post', 'code'])]
    #[TestWith(['post', 'id_token'])]
    public function test_callback_without_state_is_rejected(string $method, string $parameter): void
    {
        $this->fakeClient($this->userInfo(['email' => 'ada@corp.example']));

        $this->call($method, '/oidc/callback', [$parameter => 'value'])->assertStatus(419);

        $this->assertGuest();
    }

    #[DefineEnvironment('disableStateMiddleware')]
    public function test_state_middleware_can_be_disabled(): void
    {
        $route = Route::getRoutes()->getByName('oidc.callback');

        $this->assertSame(['web'], $route->gatherMiddleware());
        $this->assertSame([], $route->excludedMiddleware());
    }

    protected function disableStateMiddleware($app): void
    {
        $app['config']->set('oidc.disable_state_middleware_for_post_callback', true);
    }

    #[TestWith(['https://idp.example', true])]
    #[TestWith(['https://evil.example', false])]
    #[TestWith([null, false])]
    public function test_callback_accepts_only_the_expected_issuer(?string $iss, bool $accepted): void
    {
        config(['oidc.authorization_response_iss_parameter_supported' => true]);
        $this->fakeClient($this->userInfo(['email' => 'ada@corp.example']));

        $this->get('/oidc/callback?'.http_build_query(['code' => 'code', 'state' => 'state', 'iss' => $iss]))
            ->assertStatus($accepted ? 302 : 500);

        $this->assertSame($accepted, auth()->check());
    }

    public function test_logout_triggered_by_another_site_is_rejected(): void
    {
        $this->actingAs(User::create(['email' => 'ada@corp.example']));

        $this->get('/oidc/logout', ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
        $this->assertAuthenticated();

        $this->get('/oidc/logout', ['Sec-Fetch-Site' => 'same-origin'])->assertRedirect('/bye');
        $this->assertGuest();
    }

    /** Replaces the client held by the guard, so that no identity provider is contacted. */
    private function fakeClient(UserInfo $info): void
    {
        $client = new class($info) extends Client
        {
            public function __construct(private readonly UserInfo $info)
            {
                parent::__construct(issuer: 'https://idp.example', redirect_uri: 'https://app.example');
            }

            public function authenticate(): bool
            {
                return true;
            }

            public function getUserInfo(): UserInfo
            {
                return $this->info;
            }
        };

        (new ReflectionProperty(OIDCGuard::class, 'oidc'))->setValue(auth()->guard(), $client);
    }
}
