<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserRoleController extends Controller
{
    public function update(Request $request, User $user, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(UserRole::values())]]);

        abort_if($request->user()->is($user), 422, 'You cannot change your own role.');

        $before = $user->role;
        $user->role = UserRole::from($data['role']);
        $user->save();
        // Existing tokens stay valid but the role is read from the database on every request.

        $audit->record('user.role_changed', $request->user(), $user, ['role' => $before->value], ['role' => $user->role->value]);

        return response()->json(['id' => $user->id, 'role' => $user->role->value]);
    }
}
