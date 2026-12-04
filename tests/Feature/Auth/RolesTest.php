<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RolesTest extends TestCase
{
    use RefreshDatabase;

    private function as(UserRole $role): User
    {
        $u = User::factory()->role($role)->create();
        Sanctum::actingAs($u);

        return $u;
    }

    public function test_only_admin_reaches_the_role_endpoint(): void
    {
        $target = User::factory()->create();

        foreach ([UserRole::User, UserRole::Owner, UserRole::Reviewer] as $role) {
            $this->as($role);
            $this->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'reviewer'])->assertForbidden();
        }
        $this->assertSame(UserRole::User, $target->fresh()->role);
    }

    public function test_admin_changes_a_role_and_the_change_is_audited_with_before_and_after(): void
    {
        $admin = $this->as(UserRole::Admin);
        $target = User::factory()->create();

        $this->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'reviewer'])->assertOk()->assertJsonPath('role', 'reviewer');

        $this->assertSame(UserRole::Reviewer, $target->fresh()->role);
        $log = DB::table('audit_log')->where('action', 'user.role_changed')->first();
        $this->assertSame($admin->id, $log->actor_id);
        $this->assertSame($target->id, $log->subject_id);
        $this->assertSame('users', $log->subject_type);
        $this->assertSame(['role' => 'user'], json_decode($log->before, true));
        $this->assertSame(['role' => 'reviewer'], json_decode($log->after, true));
    }

    public function test_an_admin_cannot_change_their_own_role(): void
    {
        $admin = $this->as(UserRole::Admin);
        $this->patchJson("/api/admin/users/{$admin->id}/role", ['role' => 'user'])->assertUnprocessable();
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_unknown_roles_are_rejected(): void
    {
        $this->as(UserRole::Admin);
        $target = User::factory()->create();
        $this->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'root'])->assertUnprocessable();
    }

    public function test_a_demoted_admin_loses_access_on_the_next_request_with_the_same_token(): void
    {
        $admin = User::factory()->role(UserRole::Admin)->create(['password' => 'correct-horse-9battery']);
        $target = User::factory()->create();
        $token = $this->postJson('/api/auth/login', ['login' => $admin->email, 'password' => 'correct-horse-9battery'])->json('token');

        $this->withToken($token)->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'owner'])->assertOk();

        DB::table('users')->where('id', $admin->id)->update(['role' => 'user']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->patchJson("/api/admin/users/{$target->id}/role", ['role' => 'owner'])->assertForbidden();
    }

    public function test_gates_follow_the_roles(): void
    {
        $matrix = ['user' => [false, false, false], 'owner' => [false, false, true], 'reviewer' => [true, false, false], 'admin' => [true, true, false]];
        foreach ($matrix as $role => [$review, $manage, $own]) {
            $u = User::factory()->role(UserRole::from($role))->make();
            $this->assertSame($review, Gate::forUser($u)->allows('review-queue'), "{$role} review-queue");
            $this->assertSame($manage, Gate::forUser($u)->allows('manage-users'), "{$role} manage-users");
            $this->assertSame($own, Gate::forUser($u)->allows('own-places'), "{$role} own-places");
        }
    }

    public function test_the_database_refuses_an_unknown_role(): void
    {
        $this->expectException(QueryException::class);
        DB::table('users')->insert(['name' => 'x', 'email' => 'x@example.com', 'password' => 'x', 'role' => 'god']);
    }

    public function test_a_user_needs_an_email_or_a_phone(): void
    {
        $this->expectException(QueryException::class);
        DB::table('users')->insert(['name' => 'x', 'password' => 'x']);
    }
}
