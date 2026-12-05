<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessAccountMember;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\GoldFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gold feature "team": the account holder manages the people who may work on the account's places.
 * Managing the team needs the switch on and at least one currently gold place on the account.
 * Rows are kept, only ineffective, when the switch or gold goes off.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $acct = $this->account($request);

        return response()->json([
            'enabled' => app(GoldFeatures::class)->accountHas($acct, 'team'),
            'data' => BusinessAccountMember::with('user')->where('business_account_id', $acct->id)->get()->map->present()->values(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $acct = $this->account($request);
        $this->guard($acct);
        $v = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in(BusinessAccountMember::ROLES)],
        ]);
        $user = User::where('email', $v['email'])->first();
        abort_unless($user, 422, 'No user with this email.');
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['email' => 'The account holder is already the owner.']);
        }
        if (BusinessAccountMember::where('business_account_id', $acct->id)->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'This user is already on the team.']);
        }
        if (BusinessAccountMember::where('business_account_id', $acct->id)->count() >= BusinessAccountMember::MAX_PER_ACCOUNT) {
            throw ValidationException::withMessages(['email' => 'The team is full.']);
        }
        $member = BusinessAccountMember::create(['business_account_id' => $acct->id, 'user_id' => $user->id, 'role' => $v['role']]);
        $audit->record('team.member_added', $request->user(), $acct, null, ['member_id' => $member->id, 'role' => $member->role]);

        return response()->json(['data' => $member->present()], 201);
    }

    public function update(Request $request, BusinessAccountMember $member, AuditLogger $audit): JsonResponse
    {
        $acct = $this->account($request);
        $this->guard($acct);
        abort_unless($member->business_account_id === $acct->id, 404);
        $v = $request->validate(['role' => ['required', Rule::in(BusinessAccountMember::ROLES)]]);
        $member->update(['role' => $v['role']]);
        $audit->record('team.member_role_changed', $request->user(), $acct, null, ['member_id' => $member->id, 'role' => $member->role]);

        return response()->json(['data' => $member->present()]);
    }

    public function destroy(Request $request, BusinessAccountMember $member, AuditLogger $audit): JsonResponse
    {
        $acct = $this->account($request);
        $this->guard($acct);
        abort_unless($member->business_account_id === $acct->id, 404);
        $member->delete();
        $audit->record('team.member_removed', $request->user(), $acct, null, ['member_id' => $member->id]);

        return response()->json(null, 204);
    }

    private function account(Request $request)
    {
        $acct = $request->user()->businessAccount;
        abort_unless($acct, 403, 'Only business owners manage a team.');

        return $acct;
    }

    private function guard($acct): void
    {
        if (! app(GoldFeatures::class)->accountHas($acct, 'team')) {
            throw ValidationException::withMessages(['team' => 'The team is a gold feature and is not available for this account.']);
        }
    }
}
