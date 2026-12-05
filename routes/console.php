<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('kyc:purge-files')->hourly()->withoutOverlapping()
    ->onFailure(fn () => Log::critical('kyc:purge-files failed'));
Schedule::command('kyc:purge-files --check')->dailyAt('06:00')
    ->onFailure(fn () => Log::critical('kyc image deletion is overdue'));
Schedule::command('kyc:expire')->dailyAt('02:00');
Schedule::command('featured:renewals')->dailyAt('03:00');
