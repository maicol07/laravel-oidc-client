<?php

namespace Maicol07\OIDCClient\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Maicol07\OIDCClient\OIDCServiceProvider;
use Maicol07\OpenIDConnect\UserInfo;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected function getPackageProviders($app): array
    {
        return [OIDCServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('oidc.link_by_verified_email', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', static function (Blueprint $t): void {
            $t->id();
            $t->string('email')->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->timestamps();
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function userInfo(array $claims): UserInfo
    {
        return new UserInfo(collect(array_merge([
            'sub' => 'sub-default',
            'email' => null,
            'email_verified' => false,
            'id_token' => 'dummy.jwt.token',
            'given_name' => 'Test',
            'family_name' => 'User',
        ], $claims)));
    }
}
