<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionRequest;
use App\Services\SubscriptionRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin side: the admin decides every request. Approving redeems the coupon (if any) and issues the invoice. */
class SubscriptionRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'canceled'])]]);
        $q = SubscriptionRequest::with(['place:id,name', 'businessAccount:id,display_name'])->orderByDesc('id');
        if (! empty($data['status'])) {
            $q->where('status', $data['status']);
        }

        return response()->json(['data' => $q->limit(200)->get()->map->toAdmin()]);
    }

    public function approve(Request $request, SubscriptionRequest $subscriptionRequest, SubscriptionRequestService $service): JsonResponse
    {
        $data = $request->validate(['drop_coupon' => ['nullable', 'boolean']]);
        $r = $service->approve($request->user(), $subscriptionRequest, (bool) ($data['drop_coupon'] ?? false));

        return response()->json($r->load(['place:id,name', 'businessAccount:id,display_name'])->toAdmin());
    }

    public function reject(Request $request, SubscriptionRequest $subscriptionRequest, SubscriptionRequestService $service): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return response()->json($service->reject($request->user(), $subscriptionRequest, $data['reason'])->load(['place:id,name', 'businessAccount:id,display_name'])->toAdmin());
    }
}
