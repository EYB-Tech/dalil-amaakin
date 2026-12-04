<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Featured settings: admin-edited values from the settings table over the config defaults. */
final class FeaturedSettings
{
    /** Allowed range per key, so a typo cannot turn the feature into something unapproved. */
    public const RULES = [
        'enabled' => ['boolean'],
        'price_minor' => ['integer', 'min:1', 'max:100000000'],
        'duration_days' => ['integer', 'min:1', 'max:365'],
        'trial_days' => ['integer', 'min:1', 'max:90'],
        'max_category' => ['integer', 'min:0', 'max:3'],
        'max_nearby' => ['integer', 'min:0', 'max:2'],
        'renewal_notice_days' => ['integer', 'min:0', 'max:60'],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->cache === null) {
            $stored = DB::table('settings')->where('key', 'like', 'featured.%')->pluck('value', 'key')->map(fn ($v) => json_decode($v, true))->all();
            $out = [];
            foreach ((array) config('dalil.featured.defaults') as $k => $default) {
                $out[$k] = array_key_exists("featured.$k", $stored) ? $stored["featured.$k"] : $default;
            }
            $this->cache = $out;
        }

        return $this->cache;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }

    public function enabled(): bool
    {
        return (bool) $this->get('enabled');
    }

    /**
     * @param  array<string, mixed>  $values  already validated against RULES
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function update(array $values, User $actor): array
    {
        $before = $this->all();
        foreach ($values as $k => $v) {
            DB::table('settings')->updateOrInsert(['key' => "featured.$k"], ['value' => json_encode($v), 'updated_by' => $actor->id, 'updated_at' => now()]);
        }
        $this->cache = null;

        return ['before' => $before, 'after' => $this->all()];
    }
}
