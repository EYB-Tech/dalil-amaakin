<?php

namespace App\Http\Controllers\Api;

use App\Enums\KycFileKind;
use App\Enums\KycTier;
use App\Http\Controllers\Controller;
use App\Models\KycSubmission;
use App\Models\Place;
use App\Services\IdentifierHasher;
use App\Services\Kyc\KycSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Owner side. There is no multipart upload anywhere: captures arrive as JSON data URLs taken from a canvas frame.
 * A file upload request is refused with 415 before any validation.
 */
class KycController extends Controller
{
    /** The approved consent text and the capture limits the device must respect. Fails closed like start(). */
    public function consent(): JsonResponse
    {
        $version = config('dalil.kyc.consent_version');
        $file = config('dalil.kyc.consent_file');
        $text = $file && is_readable($file) ? trim((string) file_get_contents($file)) : '';
        abort_if(blank($version) || $text === '', 503, 'Verification is not open yet: no approved consent text is configured.');

        return response()->json(['version' => $version, 'text' => $text, 'capture' => [
            'min_sharpness' => config('dalil.kyc.min_sharpness'), 'min_width' => config('dalil.kyc.min_width'),
            'min_height' => config('dalil.kyc.min_height'), 'max_bytes' => config('dalil.kyc.max_image_bytes'),
        ]]);
    }

    public function store(Request $request, KycSubmissionService $svc): JsonResponse
    {
        $v = $request->validate([
            'place_id' => ['required', 'integer', 'exists:places,id'],
            'tier' => ['required', Rule::in(KycTier::values())],
            'consent' => ['required', 'accepted'],
            'consent_version' => ['required', 'string', 'max:40'],
        ]);
        $s = $svc->start($request->user(), Place::findOrFail($v['place_id']), KycTier::from($v['tier']), $v['consent_version'], $request->ip());

        return response()->json($svc->ownerView($s->load('files')), 201);
    }

    public function file(Request $request, int $submission, KycSubmissionService $svc): JsonResponse
    {
        $s = $this->mine($request, $submission);
        $v = $request->validate([
            'kind' => ['required', Rule::in(KycFileKind::values())],
            'image' => ['required', 'string'],
            'capture_meta' => ['required', 'array'],
            'capture_meta.width' => ['required', 'integer', 'min:1'], 'capture_meta.height' => ['required', 'integer', 'min:1'],
            'capture_meta.bytes' => ['required', 'integer', 'min:1'], 'capture_meta.sharpness' => ['required', 'numeric', 'min:0'],
            'capture_meta.glare' => ['sometimes', 'boolean'],
        ]);
        $svc->addFile($s, $request->user(), KycFileKind::from($v['kind']), $v['image'], $v['capture_meta'], $request->ip(), $request->userAgent());

        return response()->json($svc->ownerView($s->fresh('files')), 201);
    }

    public function submit(Request $request, int $submission, KycSubmissionService $svc): JsonResponse
    {
        $s = $this->mine($request, $submission);
        $v = $request->validate([
            'owner_id_number' => ['required', 'string', 'max:40', function ($a, $value, $fail) {
                // Egyptian national ID: 14 digits, first digit 2 or 3. Checked on the normalised value, never stored.
                $n = app(IdentifierHasher::class)->normalize($value);
                if (! preg_match('/^[23][0-9]{13}$/', $n)) {
                    $fail('The national ID number must be 14 digits.');
                }
            }],
            'owner_name_on_id' => ['required', 'string', 'min:3', 'max:200'],
            'register_no' => ['nullable', 'string', 'min:3', 'max:40'],
            'tax_no' => ['nullable', 'string', 'min:3', 'max:40'],
            'business_name_on_register' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($svc->ownerView($svc->submit($s, $request->user(), $v)->load('files')));
    }

    public function show(Request $request, int $submission, KycSubmissionService $svc): JsonResponse
    {
        return response()->json($svc->ownerView($this->mine($request, $submission)->load('files')));
    }

    private function mine(Request $request, int $id): KycSubmission
    {
        $acct = $request->user()->businessAccount;

        // Someone else's submission is a 404, not a 403: its existence is not disclosed.
        return KycSubmission::where('business_account_id', $acct?->id ?? 0)->findOrFail($id);
    }
}
