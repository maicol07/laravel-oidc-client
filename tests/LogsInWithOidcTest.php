<?php

namespace Maicol07\OIDCClient\Tests;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Maicol07\OIDCClient\Models\OidcAuthMapping;
use Maicol07\OIDCClient\Models\Traits\LogsInWithOidc;
use Maicol07\OpenIDConnect\UserInfo;
use Orchestra\Testbench\TestCase;

final class LogsInWithOidcTest extends TestCase
{
    public function test_default_mapping_fills_the_user_names(): void
    {
        $user = $this->mapUser();

        $this->assertSame(['first_name' => 'Ada', 'last_name' => 'Lovelace'], $user->getAttributes());
    }

    public function test_configured_mapping_replaces_the_default_one(): void
    {
        config(['oidc.user_creation_attributes' => static fn (string $issuer, UserInfo $user_info): array => [
            'name' => "$user_info->given_name@$issuer",
        ]]);

        $this->assertSame(['name' => 'Ada@issuer'], $this->mapUser()->getAttributes());
    }

    private function mapUser(): Authenticatable
    {
        // Deliberately does not override mapOIDCUserinfo(), unlike the shared User fixture.
        $user = new class extends Authenticatable
        {
            use LogsInWithOidc;

            protected $guarded = [];
        };

        $user->mapOIDCUserinfo('issuer', new UserInfo(collect([
            'given_name' => 'Ada',
            'family_name' => 'Lovelace',
        ])), new OidcAuthMapping);

        return $user;
    }
}
