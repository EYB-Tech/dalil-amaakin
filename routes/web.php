<?php

use App\Http\Controllers\Web\LegalPageController;
use App\Http\Controllers\Web\PageController;
use App\Services\SlaSettings;
use Illuminate\Support\Facades\Route;

Route::get('/', [PageController::class, 'home']);
Route::get('/nearby', [PageController::class, 'nearby']);
Route::get('/c/{category:slug}', [PageController::class, 'category']);
Route::get('/g/{governorate:slug}', [PageController::class, 'governorate']);
Route::get('/g/{governorate:slug}/{area}', [PageController::class, 'area']);
Route::get('/places/{place}', [PageController::class, 'place'])->whereNumber('place');
Route::get('/sitemap.xml', [PageController::class, 'sitemap']);
Route::get('/robots.txt', [PageController::class, 'robots']);
Route::get('/offline', [PageController::class, 'offline']);
Route::get('/service-levels', fn () => view('pages.service-levels', ['sla' => app(SlaSettings::class)->all()]));
Route::view('/owner', 'pages.owner');
Route::view('/owner/pin/{place}', 'pages.pin')->whereNumber('place');
Route::view('/owner/verify/{place}', 'pages.verify')->whereNumber('place');
Route::view('/owner/hours/{place}', 'pages.hours')->whereNumber('place');
Route::view('/owner/reviews/{place}', 'pages.owner-reviews')->whereNumber('place');
Route::view('/owner/stats/{place}', 'pages.owner-stats')->whereNumber('place');
Route::view('/admin/queue', 'pages.queue');
Route::view('/admin/settings', 'pages.settings');
Route::view('/admin/billing', 'pages.billing');
Route::view('/admin/subscriptions', 'pages.subscriptions');
Route::view('/admin/featured', 'pages.featured');
Route::view('/admin/coupons', 'pages.coupons');

// Legal texts. Each document keeps its own friendly path from config/legal.php.
foreach ((array) config('legal.documents') as $legalKey => $legalMeta) {
    Route::get($legalMeta['route'], [LegalPageController::class, 'show'])->defaults('key', $legalKey)->name('legal.'.$legalKey);
}
