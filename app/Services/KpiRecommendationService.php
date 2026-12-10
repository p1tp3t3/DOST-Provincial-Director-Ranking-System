<?php

namespace App\Services;

use App\Jobs\GenerateKpiRecommendations;
use App\Models\KPICategory;
use App\Models\KpiRecommendation;
use App\Models\User;
use App\Services\Ai\AiClient;
use Illuminate\Validation\ValidationException;
use RuntimeException;

// AI recommendations for the provincial director (ManCom 2026: "show
// recommendations, based on the KPI results, for the PD to improve
// performance"), written by an AI model (Google's Gemini by default, or
// Anthropic's Claude: see AiClient) from the same figures the Performance
// Insights page shows, plus the province's own reasons.
//
//   - Off unless switched on (config/services.php → ai): DOST has to settle
//     who holds the API key and clear sending this data out first.
//   - Written only when someone asks (the button on the insights page), in a
//     queued job, and stored: one current set per province and year. Asking
//     again is refused while the figures and reasons are unchanged, so the
//     same answer is never paid for twice.
//   - What is sent: the year's KPI names, targets, figures, ratings, points
//     and the province's reasons. Not the province's name, and no one's name.
//   - A year that isn't released is sent without ratings or points, as
//     everywhere else; the advice is then about reaching the targets.
//   - Advice only: it never touches a score.
class KpiRecommendationService
{
    // At most this many recommendations are kept from an answer.
    private const MAX_ITEMS = 5;

    // A request still queued after this long can be made again (the queue
    // worker may have been down).
    private const STUCK_AFTER_MINUTES = 10;

    public function __construct(private KpiInsightService $insights) {}

    public static function enabled(): bool
    {
        $provider = config('services.ai.provider') === 'anthropic' ? 'anthropic' : 'gemini';

        return (bool) config('services.ai.recommendations') && filled(config("services.{$provider}.key"));
    }

    // ── For the page ─────────────────────────────────────────────────────────

    // The insights page's `recommendations` prop. $insights is
    // KpiInsightService::forProvince() for the same province and year.
    public function present(int $provinceId, int $year, array $insights): array
    {
        $row   = KpiRecommendation::where('province_id', $provinceId)->where('year', $year)->first();
        $names = collect($insights['kpis'])->pluck('name', 'code');

        return [
            'enabled'      => self::enabled(),
            // Who receives what is sent: "Google's Gemini".
            'provider'     => app(AiClient::class)->label(),
            'has_data'     => self::hasData($insights),
            'status'       => $row?->status,
            // Figures or reasons changed since these were written.
            'stale'        => $row?->status === KpiRecommendation::READY && $row->input_hash !== self::hash($this->input($insights)),
            'stuck'        => $row?->status === KpiRecommendation::PENDING && $row->updated_at->lt(now()->subMinutes(self::STUCK_AFTER_MINUTES)),
            'summary'      => $row?->summary,
            'items'        => collect($row?->items ?? [])->map(fn($item) => [
                ...$item,
                'kpis' => collect($item['kpis'])->map(fn($code) => ['code' => $code, 'name' => $names[$code] ?? $code])->values()->all(),
            ])->all(),
            'model'        => $row?->model,
            'generated_at' => $row?->generated_at?->toIso8601String(),
            'error'        => $row?->status === KpiRecommendation::FAILED ? $row->error : null,
        ];
    }

    // ── Asking ───────────────────────────────────────────────────────────────

    // Queues a new set for the province's year.
    public function request(int $provinceId, int $year, User $by): void
    {
        $fail = fn(string $message) => throw ValidationException::withMessages(['recommendations' => $message]);

        if (!self::enabled()) $fail('AI recommendations are switched off.');

        $insights = $this->insights->forProvince($provinceId, $year);
        if (!self::hasData($insights)) $fail("There are no {$year} KPI results to base recommendations on yet.");

        $row = KpiRecommendation::firstOrNew(['province_id' => $provinceId, 'year' => $year]);
        if ($row->status === KpiRecommendation::PENDING && $row->updated_at->gt(now()->subMinutes(self::STUCK_AFTER_MINUTES))) {
            $fail('The recommendations are already being written.');
        }
        if ($row->status === KpiRecommendation::READY && $row->input_hash === self::hash($this->input($insights))) {
            $fail('The recommendations are up to date: the figures and reasons haven\'t changed since they were written.');
        }

        $row->fill(['status' => KpiRecommendation::PENDING, 'requested_by' => $by->id, 'error' => null]);
        $row->touch();   // saves, and restarts the "stuck" clock
        GenerateKpiRecommendations::dispatch($row->id);
    }

    // ── Writing (the queued job) ─────────────────────────────────────────────

    public function generate(KpiRecommendation $row, AiClient $ai): void
    {
        $insights = $this->insights->forProvince($row->province_id, $row->year);
        $input    = $this->input($insights);

        try {
            $answer = $ai->json(self::instructions($insights['mode']), self::prompt($input), self::SCHEMA);
            [$summary, $items] = self::clean($answer['data'], array_column($input['kpis'], 'code'));
            if (!$items) throw new RuntimeException('The AI answer had no recommendations in it.');

            $row->update([
                'status'       => KpiRecommendation::READY,
                'input_hash'   => self::hash($input),
                'summary'      => $summary,
                'items'        => $items,
                'model'        => $answer['model'],
                'generated_at' => now(),
                'error'        => null,
            ]);
        } catch (RuntimeException $e) {
            $row->update(['status' => KpiRecommendation::FAILED, 'error' => $e->getMessage()]);
        }
    }

    // ── What is sent ─────────────────────────────────────────────────────────

    // The year's results, trimmed to what the advice needs. Deliberately
    // without the province's name or anyone's name.
    public function input(array $insights): array
    {
        $categories = collect(KPICategory::catalog())->pluck('name', 'code');
        $released   = $insights['mode'] === 'released';
        $compact    = fn(array $a) => array_filter($a, fn($v) => $v !== null && $v !== []);

        $kpis = array_map(function ($k) use ($categories, $released, $compact) {
            $base = [
                'code'            => $k['code'],
                'name'            => $k['name'],
                'category'        => $categories[$k['category']] ?? $k['category'],
                'weight_points'   => $released ? $k['possible'] : round($k['weight'] * 100, 2),
                'lower_is_better' => $k['derived'] || ($k['inverse'] ?? false) ? true : null,
                'notes'           => array_values(array_filter(array_map(fn($n) => self::noteText($n, $k), $k['notes']))),
                'province_reason' => $k['reason']['reason'] ?? null,
            ];

            $figures = $k['derived']
                ? [
                    'ongoing_setup_projects'    => $k['inputs']['ongoing'],
                    'delinquent_setup_projects' => $k['inputs']['delinquent'],
                    'pct_delinquent'            => $released ? $k['actual_pct'] : $k['rate'],
                ]
                : [
                    'target'          => $k['target'],
                    'quarters'        => $released ? null : array_values($k['quarters']),
                    'how_quarters_combine' => $released ? null : $k['rollup_rule'],
                    'accomplished'    => $released ? $k['accomplished'] : $k['so_far'],
                    'pct_of_target'   => $released ? $k['actual_pct'] : $k['pct'],
                ];

            $result = $released
                ? [
                    'rating'                 => $k['rating'],
                    'points'                 => $k['earned'],
                    'previous_rating'        => $k['previous']['rating'] ?? null,
                    'points_change_vs_previous_year' => $k['change'],
                    'next_rating'            => $k['next'] ? [
                        'rating'      => $k['next']['rating'],
                        'needs'       => self::nextText($k),
                        'points_gain' => $k['next']['gain'],
                    ] : null,
                ]
                : [
                    'status'                       => $k['derived'] ? null : str_replace('_', ' ', $k['status']),
                    'pace_gap_points_of_target'    => $k['pace_gap'] ?? null,
                    'needed_per_remaining_quarter' => $k['needed_per_quarter'] ?? null,
                ];

            return $compact([...$base, ...$figures, ...$result]);
        }, $insights['kpis']);

        $context = $released
            ? $compact([
                'tier'                => $insights['standing']['tier'] ?? null,
                'rank_in_tier'        => $insights['standing']['rank'] ?? null,
                'provinces_in_tier'   => $insights['standing']['tier_size'] ?? null,
                'score_out_of_100'    => $insights['standing']['total_pct'] ?? null,
                'overall_rating'      => $insights['standing']['rating'] ?? null,
                'points_behind_next_rank' => $insights['standing']['gap_to_next_rank']['points'] ?? null,
                'compared_with_year'  => $insights['previous_year'] ?? null,
            ])
            : $compact([
                'quarters_over'                  => $insights['progress']['quarters_ended'],
                'figures_through_quarter'        => $insights['progress']['through'],
                'share_of_year_expected_done_pct' => $insights['progress']['expected_pct'],
            ]);

        return [
            'year'   => $insights['year'],
            'status' => $released ? 'released (official result)' : 'in progress (not released: no ratings or points yet)',
            ...$context,
            'kpis'   => $kpis,
        ];
    }

    private static function hash(array $input): string
    {
        return hash('sha256', json_encode($input));
    }

    private static function hasData(array $insights): bool
    {
        if ($insights['mode'] === 'released') return ($insights['standing']['status'] ?? null) === 'ranked';

        return collect($insights['kpis'])->contains(fn($k) => $k['derived']
            ? $k['rate'] !== null
            : $k['target'] !== null || $k['so_far'] !== null);
    }

    // ── What is asked ────────────────────────────────────────────────────────

    private static function instructions(string $mode): string
    {
        $standard = collect(config('ranking.score_bands_standard'))
            ->map(fn($b) => "{$b['label']} from {$b['min']}% (earns " . ($b['score'] * 100) . '% of the KPI\'s points)')->implode('; ');
        $inverse = collect(config('ranking.score_bands_inverse'))
            ->map(fn($b) => "{$b['label']} up to {$b['max']}%")->implode('; ');

        $task = $mode === 'released'
            ? <<<TXT
            This year is released, so its ratings and points are official. Recommend what the provincial director should do in the coming year to earn more points. Each KPI's next_rating says what reaching the next rating would have taken and the points it adds: favour KPIs where a small change earns many points, and the KPIs that lost the most points.
            TXT
            : <<<TXT
            This year is still being reported, so it has no ratings or points yet, and your advice must not guess any. Each KPI's status compares its figure with where it should be by now. Recommend what the provincial director should do in the rest of the year to reach the targets: start with the KPIs furthest behind pace, weighed by how many points each is worth.
            TXT;

        return <<<TXT
        You advise the provincial director of a DOST Provincial Science and Technology Office (PSTO) in the Philippines on improving the province's KPI results. DOST rates and ranks its provinces on these KPIs in a system called MIRROR, and the director will read your advice beside the figures.

        How MIRROR scores a year: each KPI's accomplishment is divided by the province's own annual target. The percentage falls in a rating band: {$standard}. A KPI where lower is better (the share of SETUP projects that are delinquent) is rated the other way: {$inverse}. Each KPI's weight_points is the most it can earn, and the weights add up to 100 points. Provinces are ranked against others in the same size tier. A KPI with no target set is scored against the national median target if the province reported a figure.

        {$task}

        Write three to five recommendations, most important first, and a one- or two-sentence summary of the overall picture.
        - Ground each recommendation in the figures given, and cite them. Don't invent figures, programmes, partners or events.
        - Where the province gives a reason for a result, take it into account. If it names a cause outside the office's control, suggest how to work around it or reduce the risk next time rather than repeating it.
        - Never suggest lowering targets, setting easy targets, or changing how figures are reported to raise a score. The score is a percentage of the province's own target, so a lower target raises it, and DOST treats that as gaming the system.
        - Keep each action to what a provincial office can do, in plain English for a busy director: two to four sentences.
        - In kpis, list the codes of the KPIs the recommendation addresses, exactly as given.
        TXT;
    }

    private static function prompt(array $input): string
    {
        return "The province's KPI results:\n\n<results>\n"
            . json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n</results>\n\nWrite the recommendations.";
    }

    private const SCHEMA = [
        'type'       => 'object',
        'properties' => [
            'summary'         => ['type' => 'string', 'description' => 'One or two sentences on the overall picture.'],
            'recommendations' => [
                'type'  => 'array',
                'items' => [
                    'type'       => 'object',
                    'properties' => [
                        'title'     => ['type' => 'string', 'description' => 'A short imperative headline.'],
                        'kpis'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Codes of the KPIs addressed.'],
                        'action'    => ['type' => 'string', 'description' => 'What to do, in two to four sentences.'],
                        'rationale' => ['type' => 'string', 'description' => 'Why, citing the figures.'],
                        'priority'  => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                    ],
                    'required'             => ['title', 'kpis', 'action', 'rationale', 'priority'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required'             => ['summary', 'recommendations'],
        'additionalProperties' => false,
    ];

    // Keeps what the page can show: trimmed text, known KPI codes, at most
    // MAX_ITEMS recommendations.
    private static function clean(array $data, array $codes): array
    {
        $text  = fn($v) => is_string($v) ? trim($v) : '';
        $items = collect($data['recommendations'] ?? [])
            ->filter(fn($r) => is_array($r) && $text($r['title'] ?? null) !== '' && $text($r['action'] ?? null) !== '')
            ->take(self::MAX_ITEMS)
            ->map(fn($r) => [
                'title'     => $text($r['title']),
                'kpis'      => array_values(array_intersect(array_unique((array) ($r['kpis'] ?? [])), $codes)),
                'action'    => $text($r['action']),
                'rationale' => $text($r['rationale'] ?? null),
                'priority'  => in_array($r['priority'] ?? null, ['high', 'medium', 'low'], true) ? $r['priority'] : 'medium',
            ])
            ->values()->all();

        return [$text($data['summary'] ?? null) ?: null, $items];
    }

    // ── Wording shared with the page ─────────────────────────────────────────

    private static function noteText(array $n, array $k): ?string
    {
        return match ($n['type']) {
            'median_target'          => "No target was set, so it was scored against the national median target of {$n['value']}.",
            'no_target'              => 'No target was set.',
            'no_accomplishment'      => 'No accomplishment was reported.',
            'target_below_last_year' => "The target ({$k['target']}) is below the {$n['year']} result of {$n['value']}.",
            'missing_inputs'         => 'The ongoing and delinquent SETUP project counts are incomplete.',
            default                  => null,
        };
    }

    private static function nextText(array $k): string
    {
        $n = $k['next'];
        if ($k['derived']) return "bring delinquent projects from {$k['inputs']['delinquent']} down to {$n['goal']} of {$k['inputs']['ongoing']}";
        return $n['direction'] === 'down'
            ? "bring {$k['accomplished']} down to {$n['goal']}"
            : "reach {$n['goal']} (was {$k['accomplished']})";
    }
}
