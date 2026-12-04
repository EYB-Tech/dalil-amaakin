<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BusinessAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesPlaces;
use Tests\TestCase;

/**
 * Real parallel use: separate PHP processes hit the real MySQL at the same moment. The data has to be committed for
 * other processes to see it, so this class does not wrap the test in a transaction. It empties the tables it uses
 * before and after, and the other tests seed their own data, so they are not affected.
 */
class CouponParallelTest extends TestCase
{
    use MakesPlaces;

    private const TABLES = ['coupon_redemptions', 'featured_grants', 'invoices', 'coupons', 'audit_log', 'place_events', 'places', 'business_accounts', 'users', 'categories', 'areas', 'governorates', 'settings'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->wipe();
        $this->seedReference();
        DB::table('governorates')->where('slug', 'cairo')->update(['is_active' => true]);
    }

    protected function tearDown(): void
    {
        $this->wipe();
        parent::tearDown();
    }

    private function wipe(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (self::TABLES as $t) {
            DB::table($t)->truncate();
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function place(): int
    {
        $u = User::factory()->role(UserRole::Owner)->create();
        $acct = BusinessAccount::create(['user_id' => $u->id, 'display_name' => 'تجريبي '.$u->id, 'tier' => 'verified']);

        return $this->insertPlace(['name' => 'تجريبي متوازي '.$u->id, 'location_status' => 'pinned', 'latitude' => '30.0450000', 'longitude' => '31.2360000',
            'claimed_business_account_id' => $acct->id]);
    }

    /** @param list<int> $placeIds one worker per entry @return list<array<string, mixed>> */
    private function race(string $code, int $adminId, array $placeIds): array
    {
        $c = config('database.connections.mysql');
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) ($c['password'] ?? ''),
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'DB_URL' => '',
        ]);
        $start = microtime(true) + 2.5; // every worker boots first, then they all fire together
        $procs = [];
        foreach ($placeIds as $i => $pid) {
            $cmd = [PHP_BINARY, base_path('tests/Support/redeem_worker.php'), $code, (string) $pid, (string) $adminId, (string) $start];
            $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }
        $out = [];
        foreach ($procs as $i => $p) {
            $out[] = json_decode(stream_get_contents($pipes[$i][1]), true) ?? ['ok' => false, 'error' => 'worker said nothing: '.stream_get_contents($pipes[$i][2])];
            proc_close($p);
        }

        return $out;
    }

    public function test_ten_processes_racing_for_three_uses_give_exactly_three_winners(): void
    {
        $admin = User::factory()->role(UserRole::Admin)->create();
        DB::table('coupons')->insert(['code' => 'RACE3', 'type' => 'fixed', 'value' => 1000, 'max_total_uses' => 3, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $places = array_map(fn () => $this->place(), range(1, 10));

        $results = $this->race('RACE3', $admin->id, $places);

        $this->assertSame(3, count(array_filter($results, fn ($r) => $r['ok'])), json_encode($results));
        $this->assertSame(3, (int) DB::table('coupons')->value('uses_count'));
        $this->assertSame(3, DB::table('coupon_redemptions')->count());
        $this->assertSame(3, DB::table('invoices')->count());
        $this->assertSame(3, DB::table('audit_log')->where('action', 'coupon.redeemed')->count());
        foreach (array_filter($results, fn ($r) => ! $r['ok']) as $r) {
            $this->assertStringContainsString('no uses left', $r['error']);
        }
    }

    public function test_many_processes_using_the_same_place_give_exactly_one_winner(): void
    {
        $admin = User::factory()->role(UserRole::Admin)->create();
        DB::table('coupons')->insert(['code' => 'SAMEPLACE', 'type' => 'fixed', 'value' => 1000, 'max_total_uses' => 100, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $pid = $this->place();

        $results = $this->race('SAMEPLACE', $admin->id, array_fill(0, 8, $pid));

        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['ok'])), json_encode($results));
        $this->assertSame(1, (int) DB::table('coupons')->value('uses_count'), 'losers must not keep a use');
        $this->assertSame(1, DB::table('coupon_redemptions')->count());
        $this->assertSame(1, DB::table('invoices')->count());
    }
}
