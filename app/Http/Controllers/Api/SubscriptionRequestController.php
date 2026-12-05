<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Place;
use App\Models\SubscriptionRequest;
use App\Services\SubscriptionRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Owner side: ask for a Featured subscription, optionally with a coupon code. */
class SubscriptionRequestController extends Controller
{
    public function mine(Request $request): JsonResponse
    {
        $acct = $request->user()->businessAccount;
        $rows = $acct ? SubscriptionRequest::with('place:id,name')->where('business_account_id', $acct->id)->orderByDesc('id')->limit(50)->get() : collect();

        return response()->json(['data' => $rows->map->toOwner()]);
    }

    public function store(Request $request, Place $place, SubscriptionRequestService $service): JsonResponse
    {
        $data = $request->validate(['coupon_code' => ['nullable', 'string', 'max:40']]);

        return response()->json($service->submit($request->user(), $place, $data['coupon_code'] ?? null)->toOwner(), 201);
    }

    public function cancel(Request $request, SubscriptionRequest $subscriptionRequest, SubscriptionRequestService $service): JsonResponse
    {
        return response()->json($service->cancel($request->user(), $subscriptionRequest)->load('place:id,name')->toOwner());
    }
}
