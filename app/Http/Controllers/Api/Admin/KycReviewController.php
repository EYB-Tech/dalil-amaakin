<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CallbackResult;
use App\Enums\KycReasonCode;
use App\Enums\ReviewDecisionType;
use App\Http\Controllers\Controller;
use App\Models\KycFile;
use App\Models\KycSubmission;
use App\Services\Kyc\KycReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Reviewer role only. The general admin role has no route here: images are for reviewers (PRD section 12). */
class KycReviewController extends Controller
{
    public function show(Request $request, KycSubmission $submission, KycReviewService $svc): JsonResponse
    {
        abort_unless($submission->status->value !== 'not_submitted', 404);

        return response()->json($svc->detail($submission->load(['place', 'account', 'files']), $request->user()))
            ->header('Cache-Control', 'no-store');
    }

    /** Target of the signed links. Valid signature, this reviewer, this login session. Every open is logged before bytes are sent. */
    public function file(Request $request, KycFile $file, KycReviewService $svc): Response
    {
        $user = $request->user();
        abort_unless((int) $request->query('u') === $user->id, 403, 'This link was issued to someone else.');
        abort_unless((int) $request->query('t') === (int) ($user->currentAccessToken()?->id ?? 0), 403, 'This link belongs to another session.');

        [$bytes, $mime] = $svc->openFile($file->load('submission'), $user, $request->ip());

        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="capture"']);
    }

    public function decision(Request $request, KycSubmission $submission, KycReviewService $svc): JsonResponse
    {
        $v = $request->validate([
            'decision' => ['required', Rule::in(ReviewDecisionType::values())],
            'reason_code' => ['nullable', Rule::in(KycReasonCode::values())],
            'callback_result' => ['required', Rule::in(CallbackResult::values())],
            'checklist' => ['required', 'array'],
            'checklist.face_matches' => ['nullable', 'boolean'], 'checklist.id_valid' => ['nullable', 'boolean'],
            'checklist.no_tampering' => ['nullable', 'boolean'], 'checklist.names_match' => ['nullable', 'boolean'],
            'checklist.place_matches' => ['nullable', 'boolean'],
            // Gold criteria the reviewer answers (each one is its own switch in config('dalil.gold.criteria')).
            'checklist.commercial_register' => ['nullable', 'boolean'],
            'checklist.premises_proof' => ['nullable', 'boolean'],
            // Read off the card by the reviewer. Hashed and compared with the owner's entry, then dropped.
            'observed_id_number' => ['nullable', 'string', 'max:40'],
            // End date of the premises proof (lease end, deed date + validity). Gold ends there, capped at 12 months.
            'premises_valid_until' => ['nullable', 'date', 'after:today'],
        ]);

        $s = $svc->decide($submission, $request->user(), ReviewDecisionType::from($v['decision']),
            isset($v['reason_code']) ? KycReasonCode::from($v['reason_code']) : null, $v['checklist'],
            CallbackResult::from($v['callback_result']), $v['observed_id_number'] ?? null, $v['premises_valid_until'] ?? null);

        return response()->json(['id' => $s->id, 'status' => $s->status->value, 'valid_until' => $s->valid_until]);
    }

    /** Gold criterion 6: check the listed website for this request's code (DNS TXT record or on the page). */
    public function siteCheck(Request $request, KycSubmission $submission, KycReviewService $svc): JsonResponse
    {
        return response()->json($svc->checkSite($submission->load('place'), $request->user()))
            ->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, KycSubmission $submission, KycReviewService $svc): JsonResponse
    {
        $v = $request->validate(['reason_code' => ['required', Rule::in(KycReasonCode::values())]]);
        $s = $svc->revoke($submission, $request->user(), KycReasonCode::from($v['reason_code']));

        return response()->json(['id' => $s->id, 'status' => $s->status->value]);
    }
}
