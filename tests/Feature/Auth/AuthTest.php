<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-horse-9battery';

    public function test_register_with_email_creates_a_plain_user_and_returns_a_working_token(): void
    {
        $res = $this->postJson('/api/auth/register', ['name' => 'Mona', 'email' => 'Mona@Example.com', 'password' => self::PASSWORD]);

        $res->assertCreated()->assertJsonPath('user.role', 'user')->assertJsonPath('user.email', 'mona@example.com');
        $this->assertSame(0, DB::table('business_accounts')->count());

        $this->withToken($res->json('token'))->getJson('/api/me')->assertOk()->assertJsonPath('user.name', 'Mona');
    }

    public function test_register_with_phone_normalises_it(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Ali', 'phone' => '010 1234 5678', 'password' => self::PASSWORD])
            ->assertCreated()->assertJsonPath('user.phone', '+201012345678');
    }

    public function test_registering_as_owner_creates_a_free_business_account(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Hassan', 'email' => 'h@example.com', 'password' => self::PASSWORD,
            'account_type' => 'owner', 'business_name' => 'Hassan Pharmacy'])->assertCreated()->assertJsonPath('user.role', 'owner');

        $acct = DB::table('business_accounts')->first();
        $this->assertSame('Hassan Pharmacy', $acct->display_name);
        $this->assertSame('free', $acct->tier);
    }

    public function test_nobody_can_register_as_reviewer_or_admin(): void
    {
        foreach (['admin', 'reviewer', 'superuser'] as $type) {
            $this->postJson('/api/auth/register', ['name' => 'X', 'email' => "{$type}@example.com", 'password' => self::PASSWORD, 'account_type' => $type])
                ->assertUnprocessable()->assertJsonValidationErrors('account_type');
        }
        $this->assertSame(0, User::count());
    }

    public function test_a_role_field_smuggled_into_registration_is_ignored(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Xavier', 'email' => 'x@example.com', 'password' => self::PASSWORD, 'role' => 'admin'])
            ->assertCreated()->assertJsonPath('user.role', 'user');
    }

    public function test_registration_validation(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->postJson('/api/auth/register', ['name' => 'A', 'password' => self::PASSWORD])->assertJsonValidationErrors(['email', 'phone', 'name']);
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'email' => 'taken@example.com', 'password' => self::PASSWORD])->assertJsonValidationErrors('email');
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'email' => 'a@example.com', 'password' => 'short1'])->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'email' => 'a@example.com', 'password' => 'onlyletterslong'])->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'phone' => '0233445566', 'password' => self::PASSWORD])->assertJsonValidationErrors('phone');
    }

    public function test_the_same_phone_in_another_spelling_is_a_duplicate(): void
    {
        User::factory()->create(['email' => null, 'phone' => '+201012345678']);
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'phone' => '01012345678', 'password' => self::PASSWORD])->assertJsonValidationErrors('phone');
    }

    public function test_login_by_email_or_phone(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'phone' => '+201112345678', 'password' => self::PASSWORD]);

        $this->postJson('/api/auth/login', ['login' => 'A@example.com', 'password' => self::PASSWORD])->assertOk()->assertJsonStructure(['token', 'user']);
        $this->postJson('/api/auth/login', ['login' => '011 1234 5678', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_wrong_password_and_unknown_user_get_the_same_answer(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'password' => self::PASSWORD]);

        $wrong = $this->postJson('/api/auth/login', ['login' => 'a@example.com', 'password' => 'nope-nope-nope']);
        $unknown = $this->postJson('/api/auth/login', ['login' => 'ghost@example.com', 'password' => 'nope-nope-nope']);

        $wrong->assertStatus(422);
        $this->assertSame($wrong->status(), $unknown->status());
        $this->assertSame($wrong->json(), $unknown->json());
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['login' => 'a@example.com', 'password' => 'bad-bad-bad-bad'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['login' => 'a@example.com', 'password' => 'bad-bad-bad-bad'])->assertStatus(429);
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = User::factory()->create(['password' => self::PASSWORD]);
        $token = $this->postJson('/api/auth/login', ['login' => $user->email, 'password' => self::PASSWORD])->json('token');

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_protected_routes_need_a_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/auth/logout')->assertUnauthorized();
        $this->patchJson('/api/admin/users/1/role', ['role' => 'admin'])->assertUnauthorized();
    }

    public function test_passwords_are_hashed_at_rest(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'email' => 'a@example.com', 'password' => self::PASSWORD])->assertCreated();
        $stored = DB::table('users')->value('password');
        $this->assertNotSame(self::PASSWORD, $stored);
        $this->assertTrue(password_verify(self::PASSWORD, $stored));
    }

    public function test_register_and_login_are_audited_without_secrets(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Aya', 'email' => 'a@example.com', 'password' => self::PASSWORD])->assertCreated();
        $this->postJson('/api/auth/login', ['login' => 'a@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/auth/login', ['login' => 'a@example.com', 'password' => 'bad-bad-bad-bad'])->assertStatus(422);

        $this->assertEqualsCanonicalizing(['auth.register', 'auth.login', 'auth.login_failed'], DB::table('audit_log')->pluck('action')->all());
        $dump = json_encode(DB::table('audit_log')->get());
        $this->assertStringNotContainsString(self::PASSWORD, $dump);
        $this->assertStringNotContainsString('bad-bad-bad-bad', $dump);
        $this->assertStringNotContainsString('a@example.com', DB::table('audit_log')->where('action', 'auth.login_failed')->value('after'));
    }
}
