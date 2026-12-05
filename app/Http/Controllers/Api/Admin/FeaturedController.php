<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\FeaturedKind;
use App\Http\Controllers\Controller;
use App\Models\FeaturedGrant;
use App\Models\Invoice;
use App\Models\Place;
use App\Services\AuditLogger;
use App\Services\FeaturedService;
use App\Services\FeaturedSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin panel for Featured: settings (price, duration, trial, caps), grants, cancel. All audited. */
class FeaturedController extends Controller
{
    public function settings(FeaturedSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->all()]);
    }

    public function updateSettings(Request $request, FeaturedSettings $settings, AuditLogger $audit): JsonResponse
    {
        $rules = collect(FeaturedSettings::RULES)->map(fn ($r) => ['sometimes', ...$r])->all();
        $data = $request->validate($rules);
        abort_if($data === [], 422, 'Nothing to change.');

        $diff = $settings->update($data, $request->user());
        $audit->record('featured.settings_changed', $request->user(), null, $diff['before'], $diff['after']);

        return response()->json(['data' => $diff['after']]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['place_id' => ['nullable', 'integer']]);
        $rows = FeaturedGrant::with('place:id,name')->when(! empty($data['place_id']), fn ($q) => $q->where('place_id', $data['place_id']))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($g) => $g->toAdmin() + ['place_name' => $g->place?->name])]);
    }

    public function store(Request $request, FeaturedService $featured): JsonResponse
    {
        $data = $request->validate([
            'place_id' => ['required', 'integer', 'exists:places,id'],
            'kind' => ['required', Rule::in([FeaturedKind::Trial->value, FeaturedKind::Paid->value])], // coupon grants come from a coupon redemption only
            // Per place: the trial length (or an override of the paid length) is the admin's call, bounded.
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
        ]);
        $kind = FeaturedKind::from($data['kind']);
        if ($kind === FeaturedKind::Trial) {
            abort_if(($data['days'] ?? 0) > 90, 422, 'A trial is 90 days at most.');
        }

        $grant = $featured->grant($request->user(), Place::findOrFail($data['place_id']), $kind, $data['days'] ?? null,
            ! empty($data['invoice_id']) ? Invoice::find($data['invoice_id']) : null);

        return response()->json($grant->toAdmin(), 201);
    }

    public function cancel(Request $request, FeaturedGrant $grant, FeaturedService $featured): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return response()->json($featured->cancel($request->user(), $grant, $data['reason'])->toAdmin());
    }

    /** Automatic renewal: the daily job then issues an invoice before the grant ends. Nothing is charged here. */
    public function autoRenew(Request $request, FeaturedGrant $grant, FeaturedService $featured): JsonResponse
    {
        $data = $request->validate(['auto_renew' => ['required', 'boolean']]);

        return response()->json($featured->setAutoRenew($request->user(), $grant, (bool) $data['auto_renew'])->toAdmin());
    }

    /** Renewal with a paid invoice: the new grant starts where the old one ends. */
    public function renew(Request $request, FeaturedGrant $grant, FeaturedService $featured): JsonResponse
    {
        $data = $request->validate(['invoice_id' => ['required', 'integer', 'exists:invoices,id']]);

        return response()->json($featured->renew($request->user(), $grant, Invoice::findOrFail($data['invoice_id']))->toAdmin(), 201);
    }
}
