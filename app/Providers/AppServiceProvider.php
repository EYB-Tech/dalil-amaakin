<?php

namespace App\Providers;

use App\Services\AuditLogger;
use App\Services\FeaturedSettings;
use App\Services\IdentifierHasher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FeaturedSettings::class);
        $this->app->bind(IdentifierHasher::class, fn () => IdentifierHasher::fromConfig());
        $this->app->bind(AuditLogger::class, fn ($app) => new AuditLogger($app->make(Request::class)));
    }

    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $r->input('login')).'|'.$r->ip()),
            Limit::perMinute(30)->by($r->ip()),
        ]);
        RateLimiter::for('nearby', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));
        RateLimiter::for('reports', fn (Request $r) => Limit::perHour(20)->by($r->ip()));
        RateLimiter::for('events', fn (Request $r) => Limit::perHour(60)->by($r->ip()));
        RateLimiter::for('reviews', fn (Request $r) => [Limit::perHour(5)->by('reviews|'.$r->user()?->id), Limit::perHour(15)->by('reviews-ip|'.$r->ip())]);
        RateLimiter::for('photos', fn (Request $r) => [Limit::perHour(10)->by('photos|'.$r->user()?->id), Limit::perHour(20)->by('photos-ip|'.$r->ip())]);
        RateLimiter::for('kyc', fn (Request $r) => Limit::perHour(20)->by('kyc|'.$r->user()?->id.'|'.$r->ip()));
        RateLimiter::for('kyc-files', fn (Request $r) => Limit::perHour(60)->by('kyc-files|'.$r->user()?->id));
        RateLimiter::for('subscription', fn (Request $r) => [Limit::perHour(10)->by('sub|'.$r->user()?->id), Limit::perHour(30)->by('sub-ip|'.$r->ip())]);
        RateLimiter::for('register', fn (Request $r) => Limit::perHour(10)->by($r->ip()));

        // Ability names the later phases will use. Roles come from the database on every request.
        Gate::define('review-queue', fn ($u) => $u->role->canReview());
        Gate::define('manage-users', fn ($u) => $u->role->canManageUsers());
        Gate::define('own-places', fn ($u) => $u->role->canOwnPlaces());
    }
}
