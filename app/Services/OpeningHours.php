<?php

namespace App\Services;

use App\Models\Place;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Working hours and "open now". Everything is computed on the server in Africa/Cairo.
 * A place with no hours has no status at all (null): it never matches the "open now" filter and shows no label.
 */
final class OpeningHours
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<int>  $placeIds
     * @return array<int, array{open: bool, until: ?string}|null> null = no hours set
     */
    public function statusMany(array $placeIds, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->timezone(config('dalil.timezone'));
        $out = array_fill_keys($placeIds, null);
        if ($placeIds === []) {
            return $out;
        }
        $weekly = DB::table('place_hours')->whereIn('place_id', $placeIds)->get()->groupBy('place_id');
        $from = $now->subDay()->toDateString();
        $exc = DB::table('place_hour_exceptions')->whereIn('place_id', $placeIds)->whereBetween('date', [$from, $now->toDateString()])->get()->groupBy('place_id');
        foreach ($placeIds as $id) {
            $rows = $weekly[$id] ?? collect();
            if ($rows->isEmpty()) {
                continue; // no hours: no status
            }
            $out[$id] = $this->evaluate($rows, $exc[$id] ?? collect(), $now);
        }

        return $out;
    }

    public function status(int $placeId, ?CarbonInterface $now = null): ?array
    {
        return $this->statusMany([$placeId], $now)[$placeId];
    }

    /** Slots that cover `now`: today's and the tail of yesterday's overnight slots. */
    private function evaluate($weekly, $exceptions, CarbonImmutable $now): array
    {
        $open = false;
        $until = null;
        foreach ([$now->subDay(), $now] as $day) {
            foreach ($this->slotsFor($day, $weekly, $exceptions) as [$start, $end]) {
                if ($now->gte($start) && $now->lt($end) && (! $open || $end->gt($until))) {
                    $open = true;
                    $until = $end;
                }
            }
        }

        return ['open' => $open, 'until' => $open ? $until->format('H:i') : null];
    }

    /** @return list<array{CarbonImmutable, CarbonImmutable}> */
    private function slotsFor(CarbonImmutable $day, $weekly, $exceptions): array
    {
        $ex = $exceptions->where('date', $day->toDateString());
        $rows = $ex->isNotEmpty() ? $ex : $weekly->where('weekday', $day->dayOfWeekIso);
        $slots = [];
        foreach ($rows as $r) {
            if ($r->is_closed || $r->opens_at === null) {
                continue;
            }
            $start = $day->setTimeFromTimeString($r->opens_at);
            $end = $day->setTimeFromTimeString($r->closes_at);
            if (substr($r->closes_at, 0, 5) === '23:59') {
                $end = $end->setTime(0, 0)->addDay(); // 23:59 is how an all-day slot is stored (the DB refuses equal times)
            } elseif ($end->lte($start)) {
                $end = $end->addDay(); // past midnight
            }
            $slots[] = [$start, $end];
        }

        return $slots;
    }

    /** What the owner entered, as the API and page show it. */
    public function describe(int $placeId): array
    {
        $weekly = DB::table('place_hours')->where('place_id', $placeId)->where('is_closed', false)->orderBy('weekday')->orderBy('slot')->get();
        $days = [];
        foreach ($weekly as $r) {
            $days[$r->weekday][] = ['open' => substr($r->opens_at, 0, 5), 'close' => substr($r->closes_at, 0, 5)];
        }
        $today = CarbonImmutable::now(config('dalil.timezone'))->toDateString();
        $exc = DB::table('place_hour_exceptions')->where('place_id', $placeId)->where('date', '>=', $today)->orderBy('date')->orderBy('slot')->limit(60)->get()
            ->map(fn ($e) => ['date' => $e->date, 'closed' => (bool) $e->is_closed, 'open' => $e->opens_at ? substr($e->opens_at, 0, 5) : null, 'close' => $e->closes_at ? substr($e->closes_at, 0, 5) : null, 'note' => $e->note])->all();

        return ['weekly' => $days, 'exceptions' => $exc];
    }

    /**
     * Replaces the whole schedule. Up to two slots a day, no overlaps (an overnight slot counts into the next day).
     *
     * @param  array<int, list<array{open:string,close:string}>>  $weekly  ISO weekday (1 = Monday ... 7 = Sunday) => slots
     * @param  list<array{date:string,closed:bool,open?:?string,close?:?string,note?:?string}>  $exceptions
     */
    public function replace(Place $place, User $actor, array $weekly, array $exceptions): void
    {
        $mins = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $ranges = []; // absolute minutes in the week, to detect overlaps incl. overnight spill
        foreach ($weekly as $day => $slots) {
            if (count($slots) > 2) {
                throw ValidationException::withMessages(['weekly' => "Day {$day} has more than two slots."]);
            }
            foreach ($slots as $s) {
                $a = ($day - 1) * 1440 + $mins($s['open']);
                $b = ($day - 1) * 1440 + $mins($s['close']);
                if ($s['open'] === $s['close']) {
                    throw ValidationException::withMessages(['weekly' => 'A slot cannot open and close at the same time. Use 00:00 to 23:59 for all day.']);
                }
                $ranges[] = [$a, $b <= $a ? $b + 1440 : $b];
            }
        }
        sort($ranges);
        for ($i = 1; $i < count($ranges); $i++) {
            if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                throw ValidationException::withMessages(['weekly' => 'Opening slots overlap.']);
            }
        }
        // Sunday's overnight slot spills into Monday (wraps the week).
        $last = $ranges ? end($ranges) : null;
        if ($last && $last[1] > 7 * 1440 && ($last[1] - 7 * 1440) > $ranges[0][0]) {
            throw ValidationException::withMessages(['weekly' => 'Opening slots overlap.']);
        }

        DB::transaction(function () use ($place, $actor, $weekly, $exceptions) {
            $before = ['slots' => DB::table('place_hours')->where('place_id', $place->id)->count(), 'exceptions' => DB::table('place_hour_exceptions')->where('place_id', $place->id)->count()];
            DB::table('place_hours')->where('place_id', $place->id)->delete();
            DB::table('place_hour_exceptions')->where('place_id', $place->id)->delete();
            $now = now();
            foreach ($weekly as $day => $slots) {
                foreach ($slots as $i => $s) {
                    DB::table('place_hours')->insert(['place_id' => $place->id, 'weekday' => $day, 'slot' => $i + 1, 'opens_at' => $s['open'], 'closes_at' => $s['close'], 'is_closed' => false, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            foreach ($exceptions as $e) {
                $closed = (bool) $e['closed'];
                DB::table('place_hour_exceptions')->insert(['place_id' => $place->id, 'date' => $e['date'], 'slot' => 1, 'is_closed' => $closed,
                    'opens_at' => $closed ? null : $e['open'], 'closes_at' => $closed ? null : $e['close'], 'note' => $e['note'] ?? null, 'created_at' => $now, 'updated_at' => $now]);
            }
            $after = ['slots' => array_sum(array_map('count', $weekly)), 'exceptions' => count($exceptions)];
            $this->audit->record('place.hours_updated', $actor, $place, $before, $after);
        });
    }
}
