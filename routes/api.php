<?php

use App\Http\Controllers\Api\Admin\CouponController;
use App\Http\Controllers\Api\Admin\FeaturedController;
use App\Http\Controllers\Api\Admin\GoldFeaturesController;
use App\Http\Controllers\Api\Admin\InvoiceController;
use App\Http\Controllers\Api\Admin\KycReviewController;
use App\Http\Controllers\Api\Admin\LegalSettingsController;
use App\Http\Controllers\Api\Admin\ReviewQueueController;
use App\Http\Controllers\Api\Admin\SlaSettingsController;
use App\Http\Controllers\Api\Admin\SubscriptionRequestController as AdminSubscriptionRequestController;
use App\Http\Controllers\Api\Admin\UserRoleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\KycController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OfferController;
use App\Http\Controllers\Api\OwnerPlaceController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\PlaceController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SubscriptionRequestController;
use App\Http\Controllers\Api\TeamController;
use Illuminate\Support\Facades\Route;

Route::get('sla', [SlaSettingsController::class, 'publicShow']);
Route::get('places/{place}/menu', [MenuController::class, 'index'])->whereNumber('place');
Route::get('places/{place}/offers', [OfferController::class, 'index'])->whereNumber('place');
Route::get('categories', [PlaceController::class, 'categories']);
Route::get('areas', [PlaceController::class, 'areas']);
Route::get('places/nearby', [PlaceController::class, 'nearby'])->middleware('throttle:nearby');
Route::get('places', [PlaceController::class, 'index']);
Route::get('places/{place}', [PlaceController::class, 'show'])->whereNumber('place');
Route::post('places/{place}/reports', [PlaceController::class, 'report'])->whereNumber('place')->middleware('throttle:reports');
Route::post('places/{place}/events', [PlaceController::class, 'event'])->whereNumber('place')->middleware('throttle:events');
Route::post('places/{place}/featured-click', [PlaceController::class, 'featuredClick'])->whereNumber('place')->middleware('throttle:events');
Route::post('reviews/{review}/report', [ReviewController::class, 'report'])->whereNumber('review')->middleware('throttle:reports');

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me/places', [OwnerPlaceController::class, 'mine']);
    Route::get('me/places/{place}/comparison', [OwnerPlaceController::class, 'comparison'])->whereNumber('place');
    Route::get('me/places/{place}/stats', [OwnerPlaceController::class, 'stats'])->whereNumber('place');
    Route::post('places', [PlaceController::class, 'store']);
    Route::post('places/{place}/claims', [OwnerPlaceController::class, 'claim'])->whereNumber('place');
    Route::patch('places/{place}', [OwnerPlaceController::class, 'update'])->whereNumber('place');
    Route::put('places/{place}/hours', [OwnerPlaceController::class, 'hours'])->whereNumber('place');
    Route::put('places/{place}/location', [OwnerPlaceController::class, 'pin'])->whereNumber('place');
    Route::post('places/{place}/reviews', [ReviewController::class, 'store'])->whereNumber('place')->middleware('throttle:reviews');
    Route::get('places/{place}/reviews', [ReviewController::class, 'index'])->whereNumber('place');
    Route::get('places/{place}/reviews/mine', [ReviewController::class, 'mine'])->whereNumber('place');
    Route::put('places/{place}/reviews/{review}/reply', [ReviewController::class, 'reply'])->whereNumber('place')->whereNumber('review');
    Route::get('me/places/{place}/menu', [MenuController::class, 'mine'])->whereNumber('place');
    Route::post('places/{place}/menu', [MenuController::class, 'store'])->whereNumber('place');
    Route::patch('places/{place}/menu/{item}', [MenuController::class, 'update'])->whereNumber('place')->whereNumber('item');
    Route::delete('places/{place}/menu/{item}', [MenuController::class, 'destroy'])->whereNumber('place')->whereNumber('item');
    Route::get('me/places/{place}/offers', [OfferController::class, 'mine'])->whereNumber('place');
    Route::get('me/team', [TeamController::class, 'index']);
    Route::post('me/team', [TeamController::class, 'store']);
    Route::patch('me/team/{member}', [TeamController::class, 'update'])->whereNumber('member');
    Route::delete('me/team/{member}', [TeamController::class, 'destroy'])->whereNumber('member');
    Route::post('places/{place}/offers', [OfferController::class, 'store'])->whereNumber('place');
    Route::patch('places/{place}/offers/{offer}', [OfferController::class, 'update'])->whereNumber('place')->whereNumber('offer');
    Route::delete('places/{place}/offers/{offer}', [OfferController::class, 'destroy'])->whereNumber('place')->whereNumber('offer');
    Route::post('places/{place}/photos', [PhotoController::class, 'store'])->whereNumber('place')->middleware('throttle:photos');

    Route::prefix('kyc/submissions')->middleware(['role:owner', 'json-only'])->group(function () {
        Route::get('consent', [KycController::class, 'consent']);
        Route::post('/', [KycController::class, 'store'])->middleware('throttle:kyc');
        Route::post('{submission}/files', [KycController::class, 'file'])->whereNumber('submission')->middleware('throttle:kyc-files');
        Route::post('{submission}/submit', [KycController::class, 'submit'])->whereNumber('submission')->middleware('throttle:kyc');
        Route::get('{submission}', [KycController::class, 'show'])->whereNumber('submission');
    });

    // Identity images: reviewer role only. The admin role is deliberately absent.
    Route::prefix('admin/kyc')->middleware('role:reviewer')->group(function () {
        Route::get('files/{file}', [KycReviewController::class, 'file'])->name('kyc.file')->whereNumber('file')->middleware('signed');
        Route::get('{submission}', [KycReviewController::class, 'show'])->whereNumber('submission');
        Route::post('{submission}/decision', [KycReviewController::class, 'decision'])->whereNumber('submission');
        Route::post('{submission}/site-check', [KycReviewController::class, 'siteCheck'])->whereNumber('submission')->middleware('throttle:kyc');
        Route::post('{submission}/revoke', [KycReviewController::class, 'revoke'])->whereNumber('submission');
    });

    Route::prefix('admin')->middleware('role:reviewer,admin')->group(function () {
        Route::get('queue', [ReviewQueueController::class, 'index']);
        Route::post('claims/{claim}/decision', [ReviewQueueController::class, 'claim']);
        Route::post('edits/{edit}/decision', [ReviewQueueController::class, 'edit']);
        Route::post('reviews/{review}/decision', [ReviewQueueController::class, 'review'])->whereNumber('review');
        Route::post('photos/{photo}/decision', [ReviewQueueController::class, 'photo'])->whereNumber('photo');
        Route::post('reports/{report}/decision', [ReviewQueueController::class, 'reportDecision'])->whereNumber('report');
    });

    Route::get('me', [AuthController::class, 'me']);
    Route::get('me/invoices', [InvoiceController::class, 'mine'])->middleware('role:owner');
    Route::middleware('role:owner')->group(function () {
        Route::get('me/subscription-requests', [SubscriptionRequestController::class, 'mine']);
        Route::post('places/{place}/subscription-requests', [SubscriptionRequestController::class, 'store'])->whereNumber('place')->middleware('throttle:subscription');
        Route::post('subscription-requests/{subscriptionRequest}/cancel', [SubscriptionRequestController::class, 'cancel'])->whereNumber('subscriptionRequest');
    });

    Route::prefix('admin')->middleware('role:admin')->group(function () {
        Route::patch('users/{user}/role', [UserRoleController::class, 'update']);
        Route::get('invoices', [InvoiceController::class, 'index']);
        Route::get('featured/settings', [FeaturedController::class, 'settings']);
        Route::put('featured/settings', [FeaturedController::class, 'updateSettings']);
        Route::get('featured', [FeaturedController::class, 'index']);
        Route::post('featured', [FeaturedController::class, 'store']);
        Route::post('featured/{grant}/cancel', [FeaturedController::class, 'cancel'])->whereNumber('grant');
        Route::post('featured/{grant}/auto-renew', [FeaturedController::class, 'autoRenew'])->whereNumber('grant');
        Route::post('featured/{grant}/renew', [FeaturedController::class, 'renew'])->whereNumber('grant');
        Route::get('coupons', [CouponController::class, 'index']);
        Route::post('coupons', [CouponController::class, 'store']);
        Route::post('coupons/redeem', [CouponController::class, 'redeem'])->middleware('throttle:60,1');
        Route::post('coupons/{coupon}/enable', [CouponController::class, 'enable'])->whereNumber('coupon');
        Route::post('coupons/{coupon}/disable', [CouponController::class, 'disable'])->whereNumber('coupon');
        Route::get('coupons/{coupon}/redemptions', [CouponController::class, 'redemptions'])->whereNumber('coupon');
        Route::get('settings/gold-features', [GoldFeaturesController::class, 'show']);
        Route::put('settings/gold-features', [GoldFeaturesController::class, 'update']);
        Route::get('settings/sla', [SlaSettingsController::class, 'show']);
        Route::put('settings/sla', [SlaSettingsController::class, 'update']);
        Route::get('settings/legal', [LegalSettingsController::class, 'show']);
        Route::put('settings/legal', [LegalSettingsController::class, 'update']);
        Route::get('subscription-requests', [AdminSubscriptionRequestController::class, 'index']);
        Route::post('subscription-requests/{subscriptionRequest}/approve', [AdminSubscriptionRequestController::class, 'approve'])->whereNumber('subscriptionRequest');
        Route::post('subscription-requests/{subscriptionRequest}/reject', [AdminSubscriptionRequestController::class, 'reject'])->whereNumber('subscriptionRequest');
        Route::get('billing/accounts', [InvoiceController::class, 'accounts']);
        Route::post('invoices', [InvoiceController::class, 'store']);
        Route::post('invoices/{invoice}/paid', [InvoiceController::class, 'paid'])->whereNumber('invoice');
        Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void'])->whereNumber('invoice');
    });
});
