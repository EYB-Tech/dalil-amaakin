<?php

use App\Models\Place;
use App\Models\User;
use App\Services\CouponService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

// Test helper: one separate PHP process redeeming a coupon against the real database, to prove the limits hold
// under parallel use. Usage: php redeem_worker.php <code> <place_id> <admin_id> <start_at_unix_float>
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $code, $placeId, $adminId, $startAt] = $argv;
while (microtime(true) < (float) $startAt) {
    usleep(500);
}
try {
    $admin = User::findOrFail($adminId);
    $place = Place::findOrFail($placeId);
    app(CouponService::class)->redeem($admin, $code, $place);
    echo json_encode(['ok' => true]);
} catch (ValidationException $e) {
    echo json_encode(['ok' => false, 'error' => collect($e->errors())->flatten()->first()]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => get_class($e).': '.$e->getMessage()]);
}
