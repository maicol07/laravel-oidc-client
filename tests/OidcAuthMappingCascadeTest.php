<?php

namespace Maicol07\OIDCClient\Tests;

use Maicol07\OIDCClient\Auth\OIDCUserProvider;
use Maicol07\OIDCClient\Models\OidcAuthMapping;

final class OidcAuthMappingCascadeTest extends TestCase
{
    public function test_removing_a_user_removes_its_auth_mappings(): void
    {
        $user = User::create(['email' => 'leaver@corp.example']);

        $mapping = OidcAuthMapping::firstOrNew(['sub' => 'leaver-sub', 'issuer' => 'https://idp.example']);
        $mapping->user()->associate($user);
        $mapping->save();

        $user->delete();

        $this->assertSame(
            0,
            OidcAuthMapping::query()->count(),
            'A removed user must not leave its auth mappings behind.'
        );
    }

    public function test_a_returning_person_can_sign_up_again_after_deleting_their_account(): void
    {
        // The pair the identity provider will keep sending for this person.
        $issuer = 'https://idp.example';
        $sub = 'returning-sub';

        $first = (new OIDCUserProvider)->retrieveByInfo($issuer, $this->userInfo(['sub' => $sub, 'email' => 'comeback@corp.example', 'email_verified' => true]));
        $first->delete();

        $second = (new OIDCUserProvider)->retrieveByInfo($issuer, $this->userInfo(['sub' => $sub, 'email' => 'comeback@corp.example', 'email_verified' => true]));

        $this->assertNotNull($second);
        $this->assertNotSame($first->id, $second->id);
    }
}
