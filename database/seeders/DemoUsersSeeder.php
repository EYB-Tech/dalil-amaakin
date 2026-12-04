<?php

namespace Database\Seeders;

use App\Enums\BusinessTier;
use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Local and demo data only. Refuses to run in production. Invoked by `php artisan db:seed --class=DemoUsersSeeder`. */
class DemoUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoUsersSeeder must not run in production.');
        }

        foreach ([UserRole::Admin, UserRole::Reviewer, UserRole::Owner, UserRole::User] as $role) {
            $user = User::firstOrNew(['email' => "{$role->value}@dalil.test"]);
            if (! $user->exists) {
                $user->fill(['name' => 'Demo '.ucfirst($role->value), 'password' => 'demo-password-123']);
                $user->role = $role;
                $user->save();
            }
            if ($role === UserRole::Owner) {
                BusinessAccount::firstOrCreate(['user_id' => $user->id], ['display_name' => 'Demo business', 'tier' => BusinessTier::Free]);
            }
        }
    }
}
