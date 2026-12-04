<?php

namespace App\Http\Controllers\Api;

use App\Enums\BusinessTier;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\BusinessAccount;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validated();
        $role = UserRole::from($data['account_type'] ?? 'user');

        $user = DB::transaction(function () use ($data, $role, $audit) {
            $user = new User(collect($data)->only(['name', 'email', 'phone', 'password'])->all());
            $user->role = $role;
            $user->save();

            if ($role === UserRole::Owner) {
                BusinessAccount::create([
                    'user_id' => $user->id,
                    'display_name' => $data['business_name'] ?? $data['name'],
                    'tier' => BusinessTier::Free,
                ]);
            }

            $audit->record('auth.register', $user, $user, null, ['role' => $role->value]);

            return $user;
        });

        return response()->json([
            'user' => $this->present($user),
            'token' => $user->createToken('register')->plainTextToken,
        ], 201);
    }

    public function login(LoginRequest $request, AuditLogger $audit): JsonResponse
    {
        $login = trim($request->string('login')->toString());
        $user = str_contains($login, '@')
            ? User::where('email', mb_strtolower($login))->first()
            : ($this->phoneOf($login) ? User::where('phone', $this->phoneOf($login))->first() : null);

        // Same cost and same message for unknown user and wrong password: no account enumeration.
        $hash = $user?->password ?? '$2y$12$'.str_repeat('a', 53);
        $ok = Hash::check($request->string('password')->toString(), $hash) && $user !== null;

        if (! $ok) {
            $audit->record('auth.login_failed', null, null, null, ['login_hash' => substr(hash('sha256', mb_strtolower($login)), 0, 16)]);

            return response()->json(['message' => 'Invalid credentials.'], 422);
        }

        $audit->record('auth.login', $user, $user);

        return response()->json([
            'user' => $this->present($user),
            'token' => $user->createToken(Str::limit($request->input('device_name', 'login'), 80, ''))->plainTextToken,
        ]);
    }

    public function logout(Request $request, AuditLogger $audit): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        $audit->record('auth.logout', $request->user(), $request->user());

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->present($request->user())]);
    }

    private function phoneOf(string $raw): ?string
    {
        return Phone::normalize($raw);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role->value,
        ];
    }
}
