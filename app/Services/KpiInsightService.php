<?php

namespace App\Services;

use App\Models\KPI;
use App\Models\KpiQuarterApproval;
use App\Models\KpiQuarterValue;
use App\Models\ProvincialDirectorKPI;

// What a province's KPI results say, for the Performance Insights page and the
// director's dashboard. A year is read one of two ways:
//
//   released    — the official result (see RankingRelease): each KPI's rating
//                 and points, the change since the previous released year, and
//                 the next rating band within reach. "Closest wins" are the
//                 KPIs where the smallest push earns the most points.
//   in_progress — a year still being reported. Its ratings and points stay
//                 hidden until release, as everywhere else, so this shows only
//                 progress against the province's own targets and the pace
//                 needed for the rest of the year.
//
// Everything is computed from the figures already entered; nothing is stored.
// Each KPI row also carries the province's reason for its result, if one was
// written (see KpiReasonService).
class KpiInsightService
{
    // How many KPIs each highlight list holds.
    private const TOP = 3;

    private const DELINQUENCY_INPUTS = ['input_setup_ongoing_count', 'input_setup_delinquent_count'];

    public function __construct(
        private RankingService $ranking,
        private RankingRelease $release,
    ) {}

    // ── Years ────────────────────────────────────────────────────────────────

    // Years the province has figures for, plus the current year, newest first.
    public function years(int $provinceId): array
    {
        return ProvincialDirectorKPI::where('province_id', $provinceId)->distinct()->pluck('year')
            ->merge(KpiQuarterValue::where('province_id', $provinceId)->distinct()->pluck('year'))
            ->push(now()->year)
            ->map(fn($y) => (int) $y)->unique()->sortDesc()->values()->all();
    }

    // The newest year the province has figures for: the current year once it
    // has started reporting, otherwise the year before.
    public function defaultYear(int $provinceId): int
    {
        foreach ($this->years($provinceId) as $year) {
            if ($this->hasFigures($provinceId, $year)) return $year;
        }
        return (int) now()->year;
    }

    private function hasFigures(int $provinceId, int $year): bool
    {
        return ProvincialDirectorKPI::where('province_id', $provinceId)->where('year', $year)->exists()
            || KpiQuarterValue::where('province_id', $provinceId)->where('year', $year)->exists();
    }

    // ── The insights ─────────────────────────────────────────────────────────

    public function forProvince(int $provinceId, int $year): array
    {
        $released = $this->release->isReleased($year);

        return [
            'year'    => $year,
            'mode'    => $released ? 'released' : 'in_progress',
            'release' => $this->release->status($year),
            'bands'   => [
                'standard' => array_map(fn($b) => ['label' => $b['label'], 'min' => $b['min']], config('ranking.score_bands_standard')),
                'inverse'  => array_map(fn($b) => ['label' => $b['label'], 'max' => $b['max']], config('ranking.score_bands_inverse')),
            ],
            ...($released ? $this->released($provinceId, $year) : $this->inProgress($provinceId, $year)),
        ];
    }

    // The released year's closest wins, for the director's dashboard:
    // { year, kpis: [rows], total_gain, gap_to_next_rank }, or null when the
    // province isn't ranked that year.
    public function closestWins(int $provinceId, int $year): ?array
    {
        if (!$this->release->isReleased($year)) return null;

        $insights = $this->released($provinceId, $year);
        if (($insights['standing']['status'] ?? null) !== 'ranked') return null;

        $rows = collect($insights['kpis'])->keyBy('kpi_id');
        $wins = collect($insights['highlights']['closest_wins'])->map(fn($id) => $rows[$id])->values();

        return [
            'year'             => $year,
            'kpis'             => $wins->all(),
            'total_gain'       => round($wins->sum(fn($r) => $r['next']['gain']), 2),
            'gap_to_next_rank' => $insights['standing']['gap_to_next_rank'],
        ];
    }

    // ── Released year ────────────────────────────────────────────────────────

    private function released(int $provinceId, int $year): array
    {
        [$tier, $mine] = ProvinceOverviewService::tierAndRow($this->ranking->rankByYear($year), $provinceId);

        if (!$mine || $mine['status'] !== 'ranked') {
            return [
                'standing'      => $mine ? ['status' => $mine['status']] : null,
                'previous_year' => null,
                'kpis'          => [],
                'highlights'    => ['closest_wins' => [], 'strengths' => [], 'losses' => [], 'improved' => [], 'declined' => []],
                'rating_counts' => [],
            ];
        }

        // The previous released year, when the province was ranked in it.
        $previousYear   = collect($this->release->releasedYears())->first(fn($y) => $y < $year);
        $previousScores = null;
        if ($previousYear) {
            [, $prevRow] = ProvinceOverviewService::tierAndRow($this->ranking->rankByYear($previousYear), $provinceId);
            if ($prevRow && $prevRow['status'] === 'ranked') {
                $previousScores = collect($prevRow['kpi_scores'])->keyBy('kpi_id');
            }
        }

        $values     = self::valuesFor($provinceId, $year);
        $prevValues = $previousYear ? self::valuesFor($provinceId, $previousYear) : [];
        $medians    = $this->ranking->medianTargets($year);
        $inputs     = self::delinquencyInputs($values);
        $kpis       = KPI::withTrashed()->whereIn('id', array_column($mine['kpi_scores'], 'kpi_id'))->get()->keyBy('id');
        $reasons    = KpiReasonService::reasonsFor($provinceId, $year);

        $rows = [];
        foreach ($mine['kpi_scores'] as $score) {
            $kpi     = $kpis[$score['kpi_id']];
            $derived = $kpi->derivation_type === 'delinquent_ratio';
            $inverse = $derived || $kpi->inverse_scoring;
            $own     = $values[$kpi->id]['target'] ?? null;
            $acc     = $values[$kpi->id]['accomplished'] ?? null;
            $hasOwn  = $own !== null && $own > 0;
            $median  = $medians[$kpi->id] ?? null;

            // Scored against the national median when the target was left blank
            // but work was reported — the same rule RankingService applies.
            $usesMedian = !$derived && !$hasOwn && $acc !== null && $acc > 0 && $median !== null && $median > 0;
            $base       = $derived ? $inputs['ongoing'] : ($hasOwn ? $own : ($usesMedian ? (float) $median : null));
            $value      = $derived ? $inputs['delinquent'] : $acc;

            $earned   = $score['weighted_score'] * 100;
            $possible = (float) $kpi->weight * 100;
            // Compared only when the previous year had a figure: rising from
            // "no data" is reporting, not improvement.
            $prev = $previousScores?->get($kpi->id);
            if ($prev && $prev['adjective_label'] === 'No data') $prev = null;

            $notes = [];
            if ($derived) {
                if ($score['adjective_label'] === 'No data') $notes[] = ['type' => 'missing_inputs'];
            } else {
                if ($usesMedian)  $notes[] = ['type' => 'median_target', 'value' => (float) $median];
                elseif (!$hasOwn) $notes[] = ['type' => 'no_target'];
                if ($acc === null) $notes[] = ['type' => 'no_accomplishment'];

                $prevAcc = $prevValues[$kpi->id]['accomplished'] ?? null;
                if (!$inverse && $hasOwn && $prevAcc !== null && $prevAcc > $own) {
                    $notes[] = ['type' => 'target_below_last_year', 'value' => $prevAcc, 'year' => $previousYear];
                }
            }

            $rows[] = [
                'kpi_id'       => $kpi->id,
                'code'         => $kpi->code,
                'name'         => $kpi->name,
                'category'     => $score['category_code'],
                'rollup_rule'  => $kpi->rollup_rule ?? 'sum',
                'derived'      => $derived,
                'inverse'      => $inverse,
                'target'       => $derived ? null : $own,
                'target_used'  => $derived ? null : $base,
                'accomplished' => $derived ? null : $acc,
                'inputs'       => $derived ? $inputs : null,
                'actual_pct'   => $score['actual_pct'],
                'rating'       => $score['adjective_label'],
                'earned'       => round($earned, 2),
                'possible'     => round($possible, 2),
                'missed'       => round($possible - $earned, 2),
                'previous'     => $prev ? [
                    'actual_pct' => $prev['actual_pct'],
                    'rating'     => $prev['adjective_label'],
                    'earned'     => round($prev['weighted_score'] * 100, 2),
                ] : null,
                'change'       => $prev ? round($earned - $prev['weighted_score'] * 100, 2) : null,
                'next'         => self::nextBand($score, (float) $kpi->weight, $inverse, $base, $value),
                'notes'        => $notes,
                'reason'       => $reasons[$kpi->id] ?? null,
            ];
        }

        $all = collect($rows);
        $ids = fn($c) => $c->take(self::TOP)->pluck('kpi_id')->values()->all();

        $ranked = array_values(array_filter($tier, fn($r) => $r['status'] === 'ranked'));

        return [
            'standing' => [
                'status'           => 'ranked',
                'tier'             => $mine['category'],
                'rank'             => $mine['rank'],
                'tier_size'        => $mine['tier_size'],
                'bucket'           => $mine['bucket'],
                'total_pct'        => $mine['total_pct'],
                'rating'           => $mine['adjective_label'],
                'gap_to_next_rank' => ProvinceOverviewService::gapToNextRank($ranked, $mine),
            ],
            'previous_year' => $previousScores ? $previousYear : null,
            'kpis'          => $rows,
            'highlights'    => [
                // The most points for the least extra work: gain per percentage
                // point of target still to cover.
                'closest_wins' => $ids($all->filter(fn($r) => $r['next'] && $r['next']['gain'] > 0)
                    ->sortByDesc(fn($r) => $r['next']['gain'] / $r['next']['effort'])),
                'strengths'    => $ids($all->filter(fn($r) => in_array($r['rating'], ['Outstanding', 'Very Satisfactory'], true) && $r['earned'] > 0)
                    ->sortByDesc('earned')),
                'losses'       => $ids($all->filter(fn($r) => $r['missed'] > 0)->sortByDesc('missed')),
                'improved'     => $ids($all->filter(fn($r) => $r['change'] !== null && $r['change'] > 0)->sortByDesc('change')),
                'declined'     => $ids($all->filter(fn($r) => $r['change'] !== null && $r['change'] < 0)->sortBy('change')),
            ],
            'rating_counts' => collect([...array_column(config('ranking.score_bands_standard'), 'label'), 'No data'])
                ->mapWithKeys(fn($label) => [$label => $all->where('rating', $label)->count()])
                ->filter()->all(),
        ];
    }

    // The next rating band up from the KPI's current one, and what reaching it
    // takes: the figure to reach (or, for inverse KPIs such as % Delinquent
    // SETUP, to come down to) and the points it adds. Null when the KPI is
    // already Outstanding or has nothing to measure against.
    //   $base  — the target scored against (the ongoing projects, for the delinquency %)
    //   $value — the accomplishment (the delinquent projects)
    public static function nextBand(array $score, float $weight, bool $inverse, ?float $base, ?float $value): ?array
    {
        if ($base === null || $base <= 0 || $value === null) return null;

        // Both band lists run best first: Outstanding is index 0.
        $bands = config($inverse ? 'ranking.score_bands_inverse' : 'ranking.score_bands_standard');
        $i     = array_search($score['adjective_label'], array_column($bands, 'label'), true);
        if ($i === false || $i === 0) return null;

        $next  = $bands[$i - 1];
        $whole = self::isWhole($base) && self::isWhole($value);
        $pct   = $value / $base * 100;

        if ($inverse) {
            $limit  = $base * $next['max'] / 100;
            $goal   = $whole ? floor($limit + 1e-9) : floor($limit * 100 + 1e-9) / 100;
            $change = $value - $goal;
            $effort = $pct - $next['max'];
        } else {
            $need   = $base * $next['min'] / 100;
            $goal   = $whole ? ceil($need - 1e-9) : ceil($need * 100 - 1e-9) / 100;
            $change = $goal - $value;
            $effort = $next['min'] - $pct;
        }
        if ($change <= 0) return null;

        return [
            'rating'    => $next['label'],
            'threshold' => $inverse ? $next['max'] : $next['min'],
            'direction' => $inverse ? 'down' : 'up',
            'goal'      => $goal,
            'change'    => round($change, 2),
            'gain'      => round(($next['score'] - $score['score']) * $weight * 100, 2),
            'effort'    => round(max($effort, 0.01), 4),
        ];
    }

    // ── Year in progress ─────────────────────────────────────────────────────

    // The scored KPIs falling short of their target so far, which the KPI
    // entry screen asks a reason for: kpi_id => { status, pct, rate,
    // expected_pct, through }. Status is behind (a total behind pace, or below
    // target once the year is over), below (an average or latest figure under
    // target), above (a KPI where lower is better, over its target) or
    // delinquent (% Delinquent SETUP above zero). Figures only, never ratings,
    // so it holds for a year that isn't released.
    public function shortfalls(int $provinceId, int $year): array
    {
        $progress = $this->inProgress($provinceId, $year);

        $out = [];
        foreach ($progress['kpis'] as $row) {
            $status = $row['derived'] ? (($row['rate'] ?? 0) > 0 ? 'delinquent' : null) : $row['status'];
            if (!in_array($status, ['behind', 'below', 'above', 'delinquent'], true)) continue;

            $out[$row['kpi_id']] = [
                'status'       => $status,
                'pct'          => $row['pct'] ?? null,
                'rate'         => $row['rate'] ?? null,
                'expected_pct' => $progress['progress']['expected_pct'],
                'through'      => $progress['progress']['through'],
            ];
        }
        return $out;
    }

    private function inProgress(int $provinceId, int $year): array
    {
        $kpis = KPI::with('category')->where('is_scored', true)->orderBy('sort_order')->get();

        $values   = self::valuesFor($provinceId, $year);
        $last     = self::valuesFor($provinceId, $year - 1);
        $reasons  = KpiReasonService::reasonsFor($provinceId, $year);
        $inputs   = self::delinquencyInputs($values);
        $quarters = KpiQuarterValue::where('province_id', $provinceId)->where('year', $year)->get()
            ->groupBy('kpi_id')
            ->map(fn($rows) => $rows->mapWithKeys(fn($r) => [$r->quarter => $r->accomplished === null ? null : (float) $r->accomplished])->all());

        $reported = KpiQuarterValue::where('province_id', $provinceId)->where('year', $year)
            ->whereNotNull('accomplished')->distinct()->pluck('quarter')->map(fn($q) => (int) $q)->sort()->values();
        $approved = KpiQuarterApproval::where('province_id', $provinceId)->where('year', $year)
            ->pluck('quarter')->map(fn($q) => (int) $q)->sort()->values();

        // Where the year should be by now: every quarter that is over, or the
        // latest one with figures if the province is ahead of the calendar.
        $ended     = self::quartersEnded($year);
        $through   = max($ended, (int) ($reported->max() ?? 0));
        $expected  = $through / 4 * 100;
        $remaining = 4 - $through;

        $rows = [];
        foreach ($kpis as $kpi) {
            $derived = $kpi->derivation_type === 'delinquent_ratio';
            $row = [
                'kpi_id'      => $kpi->id,
                'code'        => $kpi->code,
                'name'        => $kpi->name,
                'category'    => $kpi->category?->code,
                'weight'      => (float) $kpi->weight,
                'rollup_rule' => $kpi->rollup_rule ?? 'sum',
                'derived'     => $derived,
                'notes'       => [],
                'reason'      => $reasons[$kpi->id] ?? null,
            ];

            if ($derived) {
                $rate = ($inputs['ongoing'] ?? 0) > 0 && $inputs['delinquent'] !== null
                    ? round($inputs['delinquent'] / $inputs['ongoing'] * 100, 2) : null;
                $rows[] = $row + ['inputs' => $inputs, 'rate' => $rate, 'status' => $rate === null ? 'no_figures' : 'figure'];
                continue;
            }

            $target = $values[$kpi->id]['target'] ?? null;
            $soFar  = $values[$kpi->id]['accomplished'] ?? null;
            $rule   = $kpi->rollup_rule ?? 'sum';
            $pct    = $target !== null && $target > 0 && $soFar !== null ? round($soFar / $target * 100, 2) : null;

            $status = match (true) {
                $target === null || $target <= 0 => 'no_target',
                $soFar === null                  => 'no_figures',
                (bool) $kpi->inverse_scoring     => $pct <= 100 ? 'met' : 'above',
                $pct >= 100                      => 'met',
                $rule === 'sum'                  => $pct + 1e-9 >= $expected ? 'on_pace' : 'behind',
                default                          => 'below',
            };

            $lastAcc = $last[$kpi->id]['accomplished'] ?? null;
            if (!$kpi->inverse_scoring && $target !== null && $target > 0 && $lastAcc !== null && $lastAcc > $target) {
                $row['notes'][] = ['type' => 'target_below_last_year', 'value' => $lastAcc, 'year' => $year - 1];
            }

            $counts = $rule === 'sum' && $target !== null && $target > 0;
            $rows[] = $row + [
                'quarters'           => array_replace([1 => null, 2 => null, 3 => null, 4 => null], $quarters[$kpi->id] ?? []),
                'target'             => $target,
                'so_far'             => $soFar,
                'pct'                => $pct,
                'status'             => $status,
                // How far below where the year should be by now, in points of target.
                'pace_gap'           => $status === 'behind' ? round($expected - $pct, 2) : null,
                // What each remaining quarter needs to bring in to reach the target.
                'needed_per_quarter' => $counts && $remaining > 0 && in_array($status, ['on_pace', 'behind', 'no_figures'], true)
                    ? round(($target - ($soFar ?? 0)) / $remaining, 2) : null,
            ];
        }

        $all = collect($rows);
        $ids = fn($c) => $c->pluck('kpi_id')->values()->all();

        return [
            'progress' => [
                'through'          => $through,
                'quarters_ended'   => $ended,
                'expected_pct'     => round($expected, 2),
                'reported'         => $reported->all(),
                'approved'         => $approved->all(),
                'missing_quarters' => $ended > 0 ? collect(range(1, $ended))->diff($reported)->values()->all() : [],
                'unapproved'       => $reported->diff($approved)->values()->all(),
            ],
            'kpis'          => $rows,
            'highlights'    => [
                // Furthest behind pace first, weighed by what the KPI is worth.
                'behind'   => $all->where('status', 'behind')->sortByDesc(fn($r) => $r['pace_gap'] * $r['weight'])
                    ->take(self::TOP)->pluck('kpi_id')->values()->all(),
                'met'      => $ids($all->where('status', 'met')),
                'below'    => $ids($all->whereIn('status', ['below', 'above'])),
                'no_target'=> $ids($all->where('status', 'no_target')),
            ],
            'status_counts' => $all->countBy('status')->all(),
        ];
    }

    // Quarters of $year that are over: all four for a past year, none for a
    // future one, and for this year the ones whose last month has ended.
    private static function quartersEnded(int $year): int
    {
        $now = now();
        if ($year < $now->year) return 4;
        if ($year > $now->year) return 0;
        return intdiv($now->month - 1, 3);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    // kpi_id => [target, accomplished], parsed the way the ranking parses them.
    private static function valuesFor(int $provinceId, int $year): array
    {
        return ProvincialDirectorKPI::where('province_id', $provinceId)->where('year', $year)->get()
            ->mapWithKeys(fn($r) => [$r->kpi_id => [
                'target'       => RankingService::parseNumber($r->target),
                'accomplished' => RankingService::parseNumber($r->accomplished),
            ]])->all();
    }

    // The two figures % Delinquent SETUP is calculated from.
    private static function delinquencyInputs(array $values): array
    {
        $ids = KPI::withTrashed()->whereIn('code', self::DELINQUENCY_INPUTS)->pluck('id', 'code');

        return [
            'ongoing'    => $values[$ids['input_setup_ongoing_count'] ?? 0]['accomplished'] ?? null,
            'delinquent' => $values[$ids['input_setup_delinquent_count'] ?? 0]['accomplished'] ?? null,
        ];
    }

    private static function isWhole(float $n): bool
    {
        return abs($n - round($n)) < 1e-9;
    }
}
