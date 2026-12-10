<?php

namespace App\Services;

use App\Events\KpiCatalogUpdated;
use App\Helpers\ActivityLogHelper;
use App\Helpers\NotificationHelper;
use App\Models\ClassificationVersion;
use App\Models\Province;
use App\Models\ProvinceClassification;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

// Moving a province to another classification (Micro / Small / Medium / Large).
//
// A province is ranked only against provinces in the same classification, so a
// move changes who it competes with. It takes effect from a chosen year on:
// earlier years keep the classification they were ranked under, and a move
// replaces any later move of the same province. RankingService reads each
// year's classification, so every ranking, dashboard, map and report follows
// at once. Only the super admin moves provinces. Restoring a saved version
// (ClassificationVersionService) moves every province that differs, the same way.
class ProvinceClassificationService
{
    public function __construct(
        private RankingService $ranking,
        private RankingRelease $release,
    ) {}

    // The years a move can start in: every year with figures, and this year.
    // Newest first.
    public function years(): array
    {
        return collect($this->ranking->availableYears())
            ->map(fn($y) => (int) $y)
            ->push((int) now()->year)
            ->unique()->sortDesc()->values()->all();
    }

    // Every province with its classification in $year, its classification
    // going forward, and the periods it has been in each.
    public function board(int $year): array
    {
        $tiers   = ProvinceClassification::tiersFor($year);
        $history = ProvinceClassification::with('changer.profile')
            ->orderBy('effective_year')->get()->groupBy('province_id');

        return Province::with('region')->orderBy('name')->get()
            ->map(fn(Province $p) => [
                'id'      => $p->id,
                'name'    => $p->name,
                'region'  => $p->region?->name,
                'tier'    => $tiers[$p->id] ?? $p->category,
                'current' => $p->category,
                'periods' => self::periods($history->get($p->id, collect()), $p->category),
            ])->values()->all();
    }

    // The latest moves, newest first, for the page's "Recent moves" list.
    public function recentMoves(int $limit = 10): array
    {
        return ProvinceClassification::with(['province', 'changer.profile'])
            ->where('effective_year', '>', ProvinceClassification::ORIGINAL)
            ->latest('updated_at')->latest('id')->limit($limit)->get()
            ->map(fn(ProvinceClassification $row) => [
                'province' => $row->province?->name,
                'tier'     => $row->category,
                'from'     => $row->effective_year,
                'by'       => $row->changer?->displayName(),
                'at'       => $row->updated_at?->toIso8601String(),
                'note'     => $row->note,
            ])->values()->all();
    }

    // What moving $province to $tier from $fromYear would do, year by year:
    // its standing before and after in each released year, and how many
    // ranked provinces the two classifications would have. Years still in
    // progress show no ranks yet, so they only list the change.
    public function preview(Province $province, string $tier, int $fromYear): array
    {
        $this->check($tier, $fromYear);

        $min   = (int) config('ranking.min_group_size_for_buckets', 5);
        $years = collect($this->years())->filter(fn($y) => $y >= $fromYear)->sort()->values();

        $rows = $years->map(function (int $year) use ($province, $tier, $min) {
            $was      = ProvinceClassification::tierOf($province->id, $year);
            $released = $this->release->isReleased($year);
            $row = ['year' => $year, 'released' => $released, 'was' => $was, 'unchanged' => $was === $tier];
            if (!$released || $was === $tier) return $row;

            $before = $this->ranking->rankByYear($year);
            $after  = $this->ranking->rankByYear($year, null, [$province->id => $tier]);

            $mine = fn(array $ranking) => self::standing(ProvinceOverviewService::tierAndRow($ranking, $province->id)[1]);
            $size = fn(array $ranking, string $t) => count(array_filter($ranking[$t] ?? [], fn($r) => $r['status'] === 'ranked'));

            return $row + [
                'before' => $mine($before),
                'after'  => $mine($after),
                // Ranked provinces in the classification it leaves and the one it joins.
                'sizes'  => [
                    $was  => ['before' => $size($before, $was),  'after' => $size($after, $was)],
                    $tier => ['before' => $size($before, $tier), 'after' => $size($after, $tier)],
                ],
                'others_moved' => self::othersMoved($before, $after, $province->id),
                'min_for_groups' => $min,
            ];
        })->all();

        return [
            'years'    => $rows,
            // Later moves this one replaces.
            'replaces' => $province->classifications()->where('effective_year', '>', $fromYear)->get()
                ->map(fn($r) => ['from' => $r->effective_year, 'tier' => $r->category])->values()->all(),
        ];
    }

    // What moving several provinces at once (province_id => tier) would do,
    // from $fromYear on: the provinces that move, and for each year how many
    // move and, in released years, the ranked provinces per classification
    // before and after and how many provinces change classification, rank or
    // group. Used to preview restoring a saved version.
    public function previewMany(array $targets, int $fromYear): array
    {
        $this->checkYear($fromYear);
        $targets = self::validTargets($targets);

        $changes = $this->changes($targets, $fromYear);
        $names   = Province::whereIn('id', array_keys($changes))->pluck('name', 'id');
        $min     = (int) config('ranking.min_group_size_for_buckets', 5);
        $years   = collect($this->years())->filter(fn($y) => $y >= $fromYear)->sort()->values();

        $rows = $years->map(function (int $year) use ($targets, $changes, $min) {
            $tiers  = ProvinceClassification::tiersFor($year);
            $moving = array_filter(array_intersect_key($targets, $changes),
                fn($tier, $id) => ($tiers[$id] ?? null) !== $tier, ARRAY_FILTER_USE_BOTH);

            $released = $this->release->isReleased($year);
            $row = ['year' => $year, 'released' => $released, 'moving' => count($moving)];
            if (!$released || !$moving) return $row;

            $before = $this->ranking->rankByYear($year);
            $after  = $this->ranking->rankByYear($year, null, $moving);
            $size   = fn(array $ranking, string $t) => count(array_filter($ranking[$t] ?? [], fn($r) => $r['status'] === 'ranked'));

            return $row + [
                'sizes' => collect(Province::TIERS)->mapWithKeys(fn($t) => [$t => [
                    'before' => $size($before, $t), 'after' => $size($after, $t),
                ]])->all(),
                'changed'        => self::standingChanges($before, $after),
                'min_for_groups' => $min,
            ];
        })->all();

        return [
            'moves' => collect($changes)
                ->map(fn($was, $id) => ['province' => $names[$id] ?? null, 'was' => $was, 'tier' => $targets[$id]])
                ->sortBy('province')->values()->all(),
            'years' => $rows,
        ];
    }

    // Moves $province to $tier from $fromYear on. Earlier years keep their
    // classification; any later move of the province is replaced.
    public function move(Province $province, string $tier, int $fromYear, User $by, ?string $note = null): void
    {
        $this->check($tier, $fromYear);

        $was = ProvinceClassification::tierOf($province->id, $fromYear);
        if (!$this->changes([$province->id => $tier], $fromYear)) {
            throw ValidationException::withMessages([
                'tier' => "{$province->name} is already " . ucfirst($tier) . " from {$fromYear} on.",
            ]);
        }

        $this->apply([$province->id => $tier], $fromYear, $by, $note);
        ActivityLogHelper::reclassifyProvince($province->name, $was, $tier, $fromYear, $note);
    }

    // Moves every province in $targets (province_id => tier) whose
    // classification differs from $fromYear on, at once. Returns those moved,
    // by name: [{id, name, was, tier}]; empty if nothing differed.
    public function moveMany(array $targets, int $fromYear, User $by, ?string $note = null): array
    {
        $this->checkYear($fromYear);

        return $this->apply(self::validTargets($targets), $fromYear, $by, $note);
    }

    // The provinces in $targets whose classification would change in some
    // year from $fromYear on: province_id => its classification in $fromYear.
    private function changes(array $targets, int $fromYear): array
    {
        $at    = ProvinceClassification::tiersFor($fromYear);
        $later = ProvinceClassification::where('effective_year', '>', $fromYear)
            ->get(['province_id', 'category'])->groupBy('province_id');

        $out = [];
        foreach ($targets as $id => $tier) {
            if (!isset($at[$id])) continue; // no such province
            $laterDiffers = $later->get($id, collect())->contains(fn($row) => $row->category !== $tier);
            if ($at[$id] !== $tier || $laterDiffers) $out[$id] = $at[$id];
        }
        return $out;
    }

    // Moves the provinces in $targets that change, in one transaction, then
    // tells each one's team and every open screen. [{id, name, was, tier}].
    private function apply(array $targets, int $fromYear, User $by, ?string $note): array
    {
        $changes = $this->changes($targets, $fromYear);
        if (!$changes) return [];

        // Keep the classification as it was before its first change.
        ClassificationVersion::ensureDefault();

        $provinces = Province::whereIn('id', array_keys($changes))->orderBy('name')->get();
        DB::transaction(function () use ($provinces, $targets, $fromYear, $by, $note) {
            foreach ($provinces as $province) {
                $this->applyOne($province, $targets[$province->id], $fromYear, $by, $note);
            }
        });

        foreach ($provinces as $province) {
            $this->notify($province, $changes[$province->id], $targets[$province->id], $fromYear, $by);
        }

        // Every open dashboard, map and insights page re-fetches its rankings.
        try {
            broadcast(new KpiCatalogUpdated('reclassified', 0,
                $provinces->count() === 1 ? $provinces->first()->name : $provinces->count() . ' provinces'));
        } catch (Throwable $e) {
            Log::warning('Classification broadcast failed (the move was still saved): ' . $e->getMessage());
        }

        return $provinces->map(fn(Province $p) => [
            'id' => $p->id, 'name' => $p->name, 'was' => $changes[$p->id], 'tier' => $targets[$p->id],
        ])->values()->all();
    }

    private function applyOne(Province $province, string $tier, int $fromYear, User $by, ?string $note): void
    {
        $rows = ProvinceClassification::where('province_id', $province->id)->lockForUpdate()->get();

        // Its first move: keep what it was before, for the earlier years.
        if ($rows->isEmpty()) {
            ProvinceClassification::create([
                'province_id'    => $province->id,
                'effective_year' => ProvinceClassification::ORIGINAL,
                'category'       => $province->category,
            ]);
        }

        ProvinceClassification::where('province_id', $province->id)
            ->where('effective_year', '>=', $fromYear)->delete();

        // Moving back to what it was just before needs no new period.
        $before = ProvinceClassification::where('province_id', $province->id)
            ->orderByDesc('effective_year')->value('category');
        if ($before !== $tier) {
            ProvinceClassification::create([
                'province_id'    => $province->id,
                'effective_year' => $fromYear,
                'category'       => $tier,
                'changed_by'     => $by->id,
                'note'           => filled($note) ? trim($note) : null,
            ]);
        }

        // provinces.category is its classification going forward.
        $province->update([
            'category' => ProvinceClassification::where('province_id', $province->id)
                ->orderByDesc('effective_year')->value('category'),
        ]);
    }

    private function check(string $tier, int $fromYear): void
    {
        if (!in_array($tier, Province::TIERS, true)) {
            throw ValidationException::withMessages(['tier' => 'Choose Micro, Small, Medium or Large.']);
        }
        $this->checkYear($fromYear);
    }

    private function checkYear(int $fromYear): void
    {
        if (!in_array($fromYear, $this->years(), true)) {
            throw ValidationException::withMessages(['from_year' => 'Choose a year with figures, or this year.']);
        }
    }

    private static function validTargets(array $targets): array
    {
        return array_filter($targets, fn($tier) => in_array($tier, Province::TIERS, true));
    }

    // The province's team and its regional director hear about the move,
    // except whoever made it.
    private function notify(Province $province, string $was, string $tier, int $fromYear, User $by): void
    {
        $users = User::whereRoleIn(['provincial_admin', 'provincial_director'])->whereProvince($province->id)->get()
            ->merge(User::whereRole('regional_director')->where('region_id', $province->region_id)->get())
            ->unique('id')->reject(fn(User $u) => $u->id === $by->id)->values();
        if ($users->isEmpty()) return;

        $to   = ucfirst($tier);
        // Same classification: only a later move of the province was undone.
        $was  = $was === $tier ? '' : ' (it was ' . ucfirst($was) . ')';
        NotificationHelper::notify(
            $users,
            "{$province->name} is now {$to}",
            "From {$fromYear} on, {$province->name} is ranked among {$to} provinces{$was}. Earlier years keep their classification.",
            '/dashboard',
            'kpi',
            "classification-{$province->id}",
            $by,
        );
    }

    // [{from, to, tier, by, at, note}], oldest first. from null: from the
    // start; to null: onward.
    private static function periods(Collection $rows, string $current): array
    {
        if ($rows->isEmpty()) {
            return [['from' => null, 'to' => null, 'tier' => $current, 'by' => null, 'at' => null, 'note' => null]];
        }

        $rows = $rows->values();
        return $rows->map(fn(ProvinceClassification $row, int $i) => [
            'from' => $row->effective_year === ProvinceClassification::ORIGINAL ? null : $row->effective_year,
            'to'   => isset($rows[$i + 1]) ? $rows[$i + 1]->effective_year - 1 : null,
            'tier' => $row->category,
            'by'   => $row->changer?->displayName(),
            'at'   => $row->effective_year === ProvinceClassification::ORIGINAL ? null : $row->updated_at?->toIso8601String(),
            'note' => $row->note,
        ])->all();
    }

    private static function standing(?array $row): ?array
    {
        if (!$row) return null;

        return [
            'tier'      => $row['category'],
            'status'    => $row['status'],
            'rank'      => $row['rank'],
            'tier_size' => $row['tier_size'],
            'bucket'    => $row['bucket'],
            'total_pct' => $row['total_pct'],
        ];
    }

    // Other provinces whose rank or group changes because of the move.
    private static function othersMoved(array $before, array $after, int $provinceId): int
    {
        $index = function (array $ranking) use ($provinceId) {
            $out = [];
            foreach ($ranking as $rows) {
                foreach ($rows as $r) {
                    if ((int) $r['province_id'] !== $provinceId) $out[$r['province_id']] = [$r['rank'], $r['bucket']];
                }
            }
            return $out;
        };

        $a = $index($before);
        $b = $index($after);
        return count(array_filter(array_keys($a), fn($id) => ($b[$id] ?? null) !== $a[$id]));
    }

    // Provinces whose classification, rank or group differs between two rankings.
    private static function standingChanges(array $before, array $after): int
    {
        $index = function (array $ranking) {
            $out = [];
            foreach ($ranking as $tier => $rows) {
                foreach ($rows as $r) $out[$r['province_id']] = [$tier, $r['rank'], $r['bucket']];
            }
            return $out;
        };

        $a = $index($before);
        $b = $index($after);
        return count(array_filter(array_keys($a), fn($id) => ($b[$id] ?? null) !== $a[$id]));
    }
}
