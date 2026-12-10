<?php

namespace App\Services;

use App\Models\ProvinceClassification;
use Illuminate\Support\Facades\DB;

// Implements the official PSTD Ranking Matrix scoring + ranking logic.
//
//   1. Each scored KPI's accomplishment % vs target is mapped to an adjective score
//      (1.0 / 0.8 / 0.6 / 0.4 / 0.2 / 0.0) per config('ranking.score_bands_standard').
//   2. The "% Delinquent SETUP" KPI (inverse_scoring=true, derivation_type='delinquent_ratio')
//      derives its actual % from two input-only KPIs and uses the inverse bands.
//   3. weighted_score = kpi.weight * adjective_score
//   4. Total = sum of all KPI weighted scores (max 1.0)
//   5. Provinces are ranked WITHIN their classification tier (micro/small/medium/large),
//      then bucketed into Top / Average / Under by rank percentile. The tier is the
//      one the province had in that year (see ProvinceClassification), so a move
//      changes the rankings from its year on and leaves earlier years alone.
class RankingService
{
    private array $kpis;             // [kpi_id => row]
    private array $kpiCategories;    // [category_id => row]
    private array $categoryCodes;    // category codes in matrix (sort_order) order
    private array $kpisByCode;       // [code => kpi_id]
    private array $bands;
    private array $bandsInverse;

    public function __construct()
    {
        $this->kpiCategories = DB::table('kpi_categories')->orderBy('sort_order')
            ->get()->keyBy('id')->map(fn($c) => (array) $c)->toArray();

        $this->categoryCodes = array_values(array_column($this->kpiCategories, 'code'));

        $this->kpis = DB::table('kpis')->whereNull('deleted_at')->orderBy('sort_order')
            ->get()->keyBy('id')->map(fn($k) => (array) $k)->toArray();

        $this->kpisByCode = [];
        foreach ($this->kpis as $id => $k) {
            $this->kpisByCode[$k['code']] = $id;
        }

        $this->bands        = config('ranking.score_bands_standard');
        $this->bandsInverse = config('ranking.score_bands_inverse');
    }

    public function availableYears(): array
    {
        return DB::table('provincial_director_kpis')
            ->distinct()->orderByDesc('year')->pluck('year')->values()->toArray();
    }

    // Returns the structure expected by the dashboard / map views:
    //   [
    //     <year> => [
    //       <province_category> => [   // 'micro' | 'small' | 'medium' | 'large'
    //         {
    //           rank, bucket, province, category, director, total, total_pct, adjective_label,
    //           subtotals:     {<category code> => float, ...},   // keys come from kpi_categories
    //           subtotals_pct: {<category code> => float, ...},
    //           kpi_scores: [{kpi_id, score, weighted_score, actual_pct, adjective_label}]
    //         }, ...
    //       ]
    //     ]
    //   ]
    // $provinceIds optionally restricts the result to a subset of provinces
    // (e.g. all provinces within a given region for the Regional Admin views).
    // $years defaults to every year with data; pass RankingRelease::releasedYears()
    // to rank only the years whose rankings may be shown.
    public function rankAllYears(?array $provinceIds = null, ?array $years = null): array
    {
        $out = [];
        foreach ($years ?? $this->availableYears() as $year) {
            $out[$year] = $this->rankByYear($year, $provinceIds);
        }
        return $out;
    }

    // Official MIRROR standing for a subset of provinces (e.g. one region). Each
    // province keeps the rank and bucket it earned against every province in its
    // tier nationally — unlike rankByYear($year, $provinceIds), which re-ranks the
    // subset among itself. Only rows for $provinceIds are returned; each row's
    // tier_size is still the national count of ranked provinces in its tier.
    public function officialRankingsFor(int $year, array $provinceIds): array
    {
        $wanted = array_flip(array_map('intval', $provinceIds));

        $out = [];
        foreach ($this->rankByYear($year) as $tier => $rows) {
            foreach ($rows as $r) {
                if (isset($wanted[(int) $r['province_id']])) {
                    $out[$tier][] = $r;
                }
            }
        }
        return $out;
    }

    // $tierOverrides (province_id => tier) ranks provinces as if they were in
    // another tier, to preview a move before it is made.
    public function rankByYear(int $year, ?array $provinceIds = null, array $tierOverrides = []): array
    {
        $records = $this->scoreAllProvinces($year, $provinceIds, $tierOverrides);

        // Group by classification tier so each tier is ranked independently
        $byCategory = [];
        foreach ($records as $r) {
            $byCategory[$r['category']][] = $r;
        }

        $out = [];
        foreach ($byCategory as $cat => $rows) {
            $out[$cat] = $this->rankAndBucket($rows);
        }
        return $out;
    }

    // Computes the weighted score for every province for the given year, including
    // provinces that have no data (they show up with total = 0). Pass $provinceIds
    // to restrict the result to a subset of provinces (e.g. one region).
    public function scoreAllProvinces(int $year, ?array $provinceIds = null, array $tierOverrides = []): array
    {
        // Each province's tier in this year, not its current one.
        $tiers = array_replace(ProvinceClassification::tiersFor($year), $tierOverrides);

        $directorNameSql = "CONCAT_WS(' ',
            NULLIF(TRIM(IFNULL(pr.prefix,'')), ''),
            NULLIF(TRIM(IFNULL(pr.first_name,'')), ''),
            NULLIF(TRIM(IFNULL(pr.middle_name,'')), ''),
            NULLIF(TRIM(IFNULL(pr.last_name,'')), ''),
            NULLIF(TRIM(IFNULL(pr.suffix,'')), '')
        )";

        $directors = DB::table('user_province as up')
            ->join('users as u', 'u.id', '=', 'up.user_id')
            ->join('user_roles as ur', 'ur.user_id', '=', 'u.id')
            ->join('roles as r', 'r.id', '=', 'ur.role_id')
            ->where('r.name', 'provincial_director')
            ->where('ur.locked', true)
            ->select('up.province_id', 'up.user_id as director_id');

        $provinceMeta = DB::table('provinces as p')
            ->leftJoinSub($directors, 'd', 'd.province_id', '=', 'p.id')
            ->leftJoin('users as u', 'u.id', '=', 'd.director_id')
            ->leftJoin('profiles as pr', 'pr.user_id', '=', 'u.id')
            ->leftJoin('region as r', 'r.id', '=', 'p.region_id')
            ->when($provinceIds !== null, fn($q) => $q->whereIn('p.id', $provinceIds))
            ->select(
                'p.id as province_id',
                'p.name as province',
                'p.category',
                'p.region_id as region_id',
                'r.name as region_name',
                'r.island_under as island_under',
                'u.id as director_id',
                DB::raw("$directorNameSql as director")
            )->get()->keyBy('province_id');

        // Values belong to the province, whoever was director when they were entered.
        $rows = DB::table('provincial_director_kpis as pk')
            ->where('pk.year', $year)
            ->whereNotNull('pk.province_id')
            ->when($provinceIds !== null, fn($q) => $q->whereIn('pk.province_id', $provinceIds))
            ->select('pk.province_id', 'pk.kpi_id', 'pk.target', 'pk.accomplished')
            ->get();

        // valuesByProvince[province_id][kpi_id] = ['target' => ..., 'accomplished' => ...]
        $valuesByProvince = [];
        foreach ($rows as $r) {
            $valuesByProvince[$r->province_id][$r->kpi_id] = [
                'target'       => $r->target,
                'accomplished' => $r->accomplished,
            ];
        }

        // Peer-median target per KPI: lets a province with effort but a blank
        // target still be scored against what its peers committed to, instead
        // of being zeroed out for a data-entry omission. See scoreKpi() below.
        $medianTargetByKpi = $this->computeMedianTargets($valuesByProvince);

        $records = [];
        foreach ($provinceMeta as $provinceId => $meta) {
            $meta->category = $tiers[$provinceId] ?? $meta->category;
            $records[] = $this->scoreProvince(
                $provinceId, (array) $meta,
                $valuesByProvince[$provinceId] ?? [],
                $medianTargetByKpi
            );
        }
        return $records;
    }

    // The national median target per KPI for $year: what a province that left
    // its own target blank is scored against (see scoreKpi). kpi_id => float.
    public function medianTargets(int $year): array
    {
        $valuesByProvince = [];
        $rows = DB::table('provincial_director_kpis')
            ->where('year', $year)->whereNotNull('province_id')
            ->get(['province_id', 'kpi_id', 'target']);
        foreach ($rows as $r) {
            $valuesByProvince[$r->province_id][$r->kpi_id] = ['target' => $r->target];
        }
        return $this->computeMedianTargets($valuesByProvince);
    }

    // Median submitted target per KPI, computed across all provinces that
    // submitted a usable (>0) target for that KPI in the year. Used as a
    // fallback so a province with accomplishments but no target gets scored
    // against the peer benchmark instead of being marked No data.
    private function computeMedianTargets(array $valuesByProvince): array
    {
        $byKpi = [];
        foreach ($valuesByProvince as $rows) {
            foreach ($rows as $kpiId => $row) {
                $t = self::parseNumber($row['target'] ?? null);
                if ($t !== null && $t > 0) {
                    $byKpi[$kpiId][] = $t;
                }
            }
        }
        $medians = [];
        foreach ($byKpi as $kpiId => $targets) {
            sort($targets);
            $n = count($targets);
            $medians[$kpiId] = $n % 2 === 1
                ? $targets[intdiv($n, 2)]
                : ($targets[intdiv($n, 2) - 1] + $targets[intdiv($n, 2)]) / 2;
        }
        return $medians;
    }

    private function scoreProvince(int $provinceId, array $meta, array $values, array $medianTargetByKpi): array
    {
        $kpiScores  = [];
        $subtotals  = []; // category_id => float
        foreach ($this->kpiCategories as $cat) {
            $subtotals[$cat['code']] = 0.0;
        }

        foreach ($this->kpis as $kpiId => $kpi) {
            if (!$kpi['is_scored']) continue;

            $catCode = $this->kpiCategories[$kpi['category_id']]['code'];
            $score   = $this->scoreKpi($kpiId, $kpi, $values, $medianTargetByKpi);
            $weighted = $score['score'] * (float) $kpi['weight'];
            $subtotals[$catCode] += $weighted;

            $kpiScores[] = [
                'kpi_id'          => $kpiId,
                'code'            => $kpi['code'],
                'category_code'   => $catCode,
                'actual_pct'      => $score['actual_pct'],
                'score'           => $score['score'],
                'adjective_label' => $score['adjective_label'],
                'weighted_score'  => round($weighted, 6),
            ];
        }

        $total = array_sum($subtotals);

        // Status determines whether this province competes for a rank:
        //   no_director — vacant PSTD position; cannot have submitted anything
        //   no_data     — director assigned but hasn't submitted KPI data this year
        //   ranked      — has director + at least one KPI value for this year
        $hasDirector = !empty($meta['director_id']);
        $hasData     = !empty($values);
        $status      = !$hasDirector ? 'no_director' : (!$hasData ? 'no_data' : 'ranked');

        $totalBand = $this->lookupStandardBand(self::percent($total * 100));

        return [
            'province_id'      => $provinceId,
            'province'         => $meta['province'],
            // `region` keeps the legacy string contract the dashboard map panel reads
            // (entry.region); region_id / region_name / island_under back the newer
            // region-aware views. All derive from the region table via p.region_id.
            'region'           => $meta['region_name'] ?? null,
            'category'         => $meta['category'],
            'region_id'        => $meta['region_id'],
            'region_name'      => $meta['region_name'],
            'island_under'     => $meta['island_under'],
            'director'         => $meta['director'] ?? null,
            'director_id'      => $meta['director_id'] ?? null,
            'status'           => $status,
            'total'            => round($total, 6),
            'total_pct'        => round($total * 100, 2),
            'adjective_label'  => $totalBand['label'],
            'subtotals'        => array_map(fn($v) => round($v, 6), $subtotals),
            'subtotals_pct'    => array_map(fn($v) => round($v * 100, 2), $subtotals),
            'kpi_scores'       => $kpiScores,
        ];
    }

    // Returns ['score'=>float, 'actual_pct'=>?float, 'adjective_label'=>string]
    private function scoreKpi(int $kpiId, array $kpi, array $values, array $medianTargetByKpi): array
    {
        // Derived KPI: % Delinquent SETUP = delinquent_count / ongoing_count * 100, inverse-scored
        if ($kpi['derivation_type'] === 'delinquent_ratio') {
            $ongoingId    = $this->kpisByCode['input_setup_ongoing_count']    ?? null;
            $delinquentId = $this->kpisByCode['input_setup_delinquent_count'] ?? null;

            $ongoing    = self::parseNumber($values[$ongoingId]['accomplished']    ?? null);
            $delinquent = self::parseNumber($values[$delinquentId]['accomplished'] ?? null);

            if ($ongoing === null || $ongoing <= 0 || $delinquent === null) {
                return ['score' => 0.0, 'actual_pct' => null, 'adjective_label' => 'No data'];
            }
            $pct  = self::percent($delinquent / $ongoing * 100);
            $band = $this->lookupInverseBand($pct);
            return ['score' => $band['score'], 'actual_pct' => round($pct, 2), 'adjective_label' => $band['label']];
        }

        // Standard: % accomplishment = accomplished / target * 100
        $target = self::parseNumber($values[$kpiId]['target']       ?? null);
        $acc    = self::parseNumber($values[$kpiId]['accomplished'] ?? null);

        // Effort credit: a province that delivered real work but left the
        // target field blank should not be zeroed out. Score them against
        // the peer-median target so the accomplishment still counts.
        if (($target === null || $target <= 0) && $acc !== null && $acc > 0) {
            $fallback = $medianTargetByKpi[$kpiId] ?? null;
            if ($fallback !== null && $fallback > 0) {
                $target = $fallback;
            }
        }

        if ($target === null || $target <= 0 || $acc === null) {
            return ['score' => 0.0, 'actual_pct' => null, 'adjective_label' => 'No data'];
        }
        $pct  = self::percent($acc / $target * 100);
        $band = $kpi['inverse_scoring']
            ? $this->lookupInverseBand($pct)
            : $this->lookupStandardBand($pct);
        return ['score' => $band['score'], 'actual_pct' => round($pct, 2), 'adjective_label' => $band['label']];
    }

    // Strips floating-point noise before a band lookup: 11.1 / 10 * 100 comes out
    // as 110.99999999999999, which would miss the 111% Outstanding band while
    // being shown as 111.00%. Six decimals keeps every real difference.
    private static function percent(float $value): float
    {
        return round($value, 6);
    }

    private function lookupStandardBand(float $pct): array
    {
        foreach ($this->bands as $band) {
            if ($pct >= $band['min']) return $band;
        }
        return end($this->bands);
    }

    private function lookupInverseBand(float $pct): array
    {
        foreach ($this->bandsInverse as $band) {
            if ($pct <= $band['max']) return $band;
        }
        return end($this->bandsInverse);
    }

    // Ranks within a single classification tier and assigns Top / Average / Under buckets.
    //   - Provinces with status != 'ranked' (no director or no submitted data) are
    //     EXCLUDED from the bucket math — they shouldn't dilute N or steal an
    //     "Under" slot from a province that genuinely underperformed. They're
    //     appended at the end of the returned array with rank=null, bucket=null.
    //   - Tiebreaker: total DESC, then each category subtotal DESC in matrix order
    //     (heaviest category first), then province name ASC (deterministic).
    //   - Bucketing rule: Top = round(N * top_pct, min 1), Under = round(N * under_pct, min 1),
    //     Average absorbs the remainder. Skipped entirely when N < min_group_size_for_buckets.
    private function rankAndBucket(array $rows): array
    {
        $ranked   = array_values(array_filter($rows, fn($r) => ($r['status'] ?? 'ranked') === 'ranked'));
        $unranked = array_values(array_filter($rows, fn($r) => ($r['status'] ?? 'ranked') !== 'ranked'));

        usort($ranked, function ($a, $b) {
            $cmp = $b['total'] <=> $a['total'];
            if ($cmp !== 0) return $cmp;
            foreach ($this->categoryCodes as $c) {
                $cmp = ($b['subtotals'][$c] ?? 0) <=> ($a['subtotals'][$c] ?? 0);
                if ($cmp !== 0) return $cmp;
            }
            return strcmp($a['province'], $b['province']);
        });

        $n = count($ranked);
        foreach ($ranked as $i => &$row) {
            $row['rank']      = $i + 1;
            $row['bucket']    = $this->bucketFor($i, $n);
            $row['tier_size'] = $n;
        }
        unset($row);

        // Official standing on each category alone (same tier, same bucket
        // rule), so a dashboard filtered to one category shows the province's
        // national place on it instead of re-ranking whatever rows it displays.
        // Ties fall back to the overall order above.
        foreach ($this->categoryCodes as $code) {
            $order = array_keys($ranked);
            usort($order, fn($a, $b) =>
                ($ranked[$b]['subtotals'][$code] ?? 0) <=> ($ranked[$a]['subtotals'][$code] ?? 0) ?: $a <=> $b);
            foreach ($order as $i => $idx) {
                $ranked[$idx]['category_ranks'][$code] = ['rank' => $i + 1, 'bucket' => $this->bucketFor($i, $n)];
            }
        }

        // Unranked provinces sort alphabetically and carry no rank or bucket
        usort($unranked, fn($a, $b) => strcmp($a['province'], $b['province']));
        foreach ($unranked as &$row) {
            $row['rank']           = null;
            $row['bucket']         = null;
            $row['tier_size']      = $n;
            $row['category_ranks'] = (object) [];
        }
        unset($row);

        return array_merge($ranked, $unranked);
    }

    // Top / Average / Low for 0-based position $i among $n ranked provinces:
    // Top = round(N * top_pct, min 1), Low = round(N * under_pct, min 1), Average
    // the rest. Null when the tier is smaller than min_group_size_for_buckets.
    private function bucketFor(int $i, int $n): ?string
    {
        if ($n < (int) config('ranking.min_group_size_for_buckets', 5)) {
            return null;
        }
        $topCount   = max(1, (int) round($n * (float) config('ranking.buckets.top_pct', 0.20)));
        $underCount = max(1, (int) round($n * (float) config('ranking.buckets.under_pct', 0.10)));
        if ($topCount + $underCount >= $n) {
            $underCount = max(1, $n - $topCount - 1);
        }

        if ($i < $topCount)       return 'Top';
        if ($i < $n - $underCount) return 'Average';
        return 'Low';
    }

    // Parses a raw string from the legacy data into a number, or null if unparseable.
    // Handles: clean numbers, percentages stored as decimals, currency strings with
    // commas, and compound "X - keyword" / "keyword: X" multi-line values by summing
    // the numeric components.
    public static function parseNumber(mixed $raw): ?float
    {
        if ($raw === null) return null;
        $s = trim((string) $raw);
        if ($s === '' || $s === '-' || strcasecmp($s, 'n/a') === 0) return null;

        $clean = str_replace([','], '', $s);
        if (preg_match('/^-?\d+(\.\d+)?$/', $clean)) return (float) $clean;

        // Compound value: sum every numeric token across all lines.
        if (preg_match_all('/-?\d+(?:\.\d+)?/', $clean, $m)) {
            if (count($m[0]) === 0) return null;
            $sum = 0.0;
            foreach ($m[0] as $n) $sum += (float) $n;
            return $sum;
        }
        return null;
    }
}
