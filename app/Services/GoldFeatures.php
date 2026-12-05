<?php

namespace App\Services;

use App\Models\BusinessAccount;
use App\Models\Place;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The nine gold features. A feature is available for a place when its admin switch is on AND the place currently
 * shows the gold badge. Each switch is separate, so removing one never touches another. Featured is not here.
 */
final class GoldFeatures
{
    /** @var array<string, bool>|null */
    private ?array $cache = null;

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys((array) config('dalil.gold.features'));
    }

    /** @return array<string, bool> */
    public function all(): array
    {
        if ($this->cache === null) {
            $stored = DB::table('settings')->where('key', 'like', 'gold.feature.%')->pluck('value', 'key')->map(fn ($v) => (bool) json_decode($v, true))->all();
            $out = [];
            foreach ((array) config('dalil.gold.features') as $k => $default) {
                $out[$k] = array_key_exists("gold.feature.$k", $stored) ? $stored["gold.feature.$k"] : (bool) $default;
            }
            $this->cache = $out;
        }

        return $this->cache;
    }

    public function switchedOn(string $key): bool
    {
        return $this->all()[$key] ?? false;
    }

    public function placeHas(Place $place, string $key): bool
    {
        return $this->switchedOn($key) && $place->badgeLevel() === 'gold';
    }

    /** Account-level features (branches, team): on when any place of the account is gold. */
    public function accountHas(BusinessAccount $account, string $key): bool
    {
        if (! $this->switchedOn($key)) {
            return false;
        }

        return Place::where('claimed_business_account_id', $account->id)->get()->contains(fn (Place $p) => $p->badgeLevel() === 'gold');
    }

    /** @return list<string> the enabled feature keys of one place, for the owner screens */
    public function forPlace(Place $place): array
    {
        return array_values(array_filter($this->keys(), fn ($k) => $this->placeHas($place, $k)));
    }

    /**
     * @param  array<string, bool>  $values
     * @return array{before: array<string, bool>, after: array<string, bool>}
     */
    public function update(array $values, User $actor): array
    {
        $before = $this->all();
        foreach ($values as $k => $v) {
            DB::table('settings')->updateOrInsert(['key' => "gold.feature.$k"], ['value' => json_encode((bool) $v), 'updated_by' => $actor->id, 'updated_at' => now()]);
        }
        $this->cache = null;

        return ['before' => $before, 'after' => $this->all()];
    }
}
