<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use PHPUnit\Framework\TestCase;

class UserRoleTest extends TestCase
{
    public function test_permission_matrix_from_the_prd(): void
    {
        $this->assertSame(
            ['user' => [false, false, false], 'owner' => [false, false, true], 'reviewer' => [true, false, false], 'admin' => [true, true, false]],
            collect(UserRole::cases())->mapWithKeys(fn ($r) => [$r->value => [$r->canReview(), $r->canManageUsers(), $r->canOwnPlaces()]])->all(),
        );
    }

    public function test_only_user_and_owner_can_be_self_assigned(): void
    {
        $this->assertSame([UserRole::User, UserRole::Owner], UserRole::selfAssignable());
    }
}
