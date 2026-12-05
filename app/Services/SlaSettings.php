<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The service levels shown to customers: availability, support reply time and review time. Owner decision
 * (5 Dec 2026): 99%, 24 working hours, 48 working hours, all editable by an admin and none written into code paths.
 * Everything a customer reads about them comes from here.
 */
final class SlaSettings
{
    public const RULES = [
        'uptime_percent' => ['numeric', 'min:90', 'max:100'],
        'support_reply_hours' => ['integer', 'min:1', 'max:240'],
        'review_hours' => ['integer', 'min:1', 'max:240'],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** @return array{uptime_percent: float, support_reply_hours: int, review_hours: int} */
    public function all(): array
    {
        if ($this->cache === null) {
            $stored = DB::table('settings')->where('key', 'like', 'sla.%')->pluck('value', 'key')->map(fn ($v) => json_decode($v, true))->all();
            $out = [];
            foreach ((array) config('dalil.sla.defaults') as $k => $default) {
                $out[$k] = array_key_exists("sla.$k", $stored) ? $stored["sla.$k"] : $default;
            }
            $out['uptime_percent'] = (float) $out['uptime_percent'];
            $out['support_reply_hours'] = (int) $out['support_reply_hours'];
            $out['review_hours'] = (int) $out['review_hours'];
            $this->cache = $out;
        }

        return $this->cache;
    }

    public function get(string $key): int|float
    {
        return $this->all()[$key];
    }

    /**
     * @param  array<string, mixed>  $values  already validated against RULES
     * @return array{before: array<string, mixed>, after: array<string, mixed>}
     */
    public function update(array $values, User $actor): array
    {
        $before = $this->all();
        foreach ($values as $k => $v) {
            DB::table('settings')->updateOrInsert(['key' => "sla.$k"], ['value' => json_encode($v), 'updated_by' => $actor->id, 'updated_at' => now()]);
        }
        $this->cache = null;

        return ['before' => $before, 'after' => $this->all()];
    }
}
