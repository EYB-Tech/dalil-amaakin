<?php

use App\Http\Controllers\Api\Admin\ReviewQueueController;
use App\Http\Controllers\Api\Admin\UserRoleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OwnerPlaceController;
use App\Http\Controllers\Api\PlaceController;
use Illuminate\Support\Facades\Route;

Route::get('categories', [PlaceController::class, 'categories']);
Route::get('areas', [PlaceController::class, 'areas']);
Route::get('places/nearby', [PlaceController::class, 'nearby'])->middleware('throttle:nearby');
Route::get('places', [PlaceController::class, 'index']);
Route::get('places/{place}', [PlaceController::class, 'show'])->whereNumber('place');
Route::post('places/{place}/reports', [PlaceController::class, 'report'])->whereNumber('place')->middleware('throttle:reports');

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me/places', [OwnerPlaceController::class, 'mine']);
    Route::post('places', [PlaceController::class, 'store']);
    Route::post('places/{place}/claims', [OwnerPlaceController::class, 'claim'])->whereNumber('place');
    Route::patch('places/{place}', [OwnerPlaceController::class, 'update'])->whereNumber('place');
    Route::put('places/{place}/location', [OwnerPlaceController::class, 'pin'])->whereNumber('place');

    Route::prefix('admin')->middleware('role:reviewer,admin')->group(function () {
        Route::get('queue', [ReviewQueueController::class, 'index']);
        Route::post('claims/{claim}/decision', [ReviewQueueController::class, 'claim']);
        Route::post('edits/{edit}/decision', [ReviewQueueController::class, 'edit']);
    });

    Route::get('me', [AuthController::class, 'me']);

    Route::prefix('admin')->middleware('role:admin')->group(function () {
        Route::patch('users/{user}/role', [UserRoleController::class, 'update']);
    });
});
