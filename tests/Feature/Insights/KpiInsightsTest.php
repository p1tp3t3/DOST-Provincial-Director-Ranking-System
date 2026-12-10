<?php

use App\Models\KpiQuarterApproval;
use App\Services\KpiEntryService;
use App\Services\KpiInsightService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

// The Performance Insights page: a released year's ratings, points, changes
// and next rating bands; a year in progress shown only as progress against
// target; and who may open which province.

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');   // Q1 2026 is over; 2025 is released

    $this->kpis     = makeCatalog();
    $this->region   = makeRegion('Region I');
    $this->province = makeProvince($this->region, 'Pangasinan', 'small');
    $this->director = makeUser('provincial_director', $this->province);
    $this->admin    = makeUser('provincial_admin', $this->province);
    $this->svc      = app(KpiInsightService::class);
});
afterEach(fn() => Carbon::setTestNow());

function insightsFor(?int $year = null): array
{
    return app(KpiInsightService::class)->forProvince(test()->province->id, $year ?? 2025);
}

function insightRow(array $insights, string $code): array
{
    return collect($insights['kpis'])->firstWhere('code', $code);
}

function insightCodes(array $insights, array $ids): array
{
    $rows = collect($insights['kpis'])->keyBy('kpi_id');
    return array_map(fn($id) => $rows[$id]['code'], $ids);
}

describe('a released year', function () {
    beforeEach(function () {
        $p = $this->province; $k = $this->kpis;
        setAnnual($p, $k['core_proposals'], 2025, 10, 9);                  // 90%: Satisfactory
        setAnnual($p, $k['input_setup_ongoing_count'], 2025, null, 10);     // 3 of 10 delinquent: 30%
        setAnnual($p, $k['input_setup_delinquent_count'], 2025, null, 3);
        setAnnual($p, $k['supp_customer_satisfaction'], 2025, 4.8, 4.5);    // 93.75%: Satisfactory
        setAnnual($p, $k['func_linkages_established'], 2025, 4, 5);         // 125%: Outstanding
    });

    it('is read as the official result', function () {
        $i = insightsFor();
        expect($i['mode'])->toBe('released')
            ->and($i['standing'])->toMatchArray(['status' => 'ranked', 'rank' => 1, 'tier' => 'small']);
    });

    it('rates each KPI and counts its points', function () {
        $proposals = insightRow(insightsFor(), 'core_proposals');
        expect($proposals)->toMatchArray([
            'target' => 10.0, 'accomplished' => 9.0, 'actual_pct' => 90.0, 'rating' => 'Satisfactory',
            'earned' => 24.0, 'possible' => 40.0, 'missed' => 16.0,
        ]);
    });

    it('works out the next rating band within reach', function () {
        $i = insightsFor();

        expect(insightRow($i, 'core_proposals')['next'])->toMatchArray([
            'rating' => 'Very Satisfactory', 'direction' => 'up', 'goal' => 10.0, 'change' => 1.0, 'gain' => 8.0,
        ]);
        // A rating with decimals keeps decimals: 4.5 → 4.8.
        expect(insightRow($i, 'supp_customer_satisfaction')['next'])->toMatchArray([
            'rating' => 'Very Satisfactory', 'goal' => 4.8, 'change' => 0.3, 'gain' => 1.0,
        ]);
        // % Delinquent SETUP comes down: 30% → 24% or less means 2 of 10.
        expect(insightRow($i, 'core_setup_delinquent_pct')['next'])->toMatchArray([
            'rating' => 'Very Satisfactory', 'direction' => 'down', 'goal' => 2.0, 'change' => 1.0, 'gain' => 2.0,
        ]);
        expect(insightRow($i, 'func_linkages_established')['next'])->toBeNull();   // already Outstanding
    });

    it('ranks the closest wins by points per extra point of target', function () {
        // proposals 8 pts for 10 points of target, delinquency 2 for 6, satisfaction 1 for 6.25
        $i = insightsFor();
        expect(insightCodes($i, $i['highlights']['closest_wins']))
            ->toBe(['core_proposals', 'core_setup_delinquent_pct', 'supp_customer_satisfaction']);
    });

    it('lists strengths and where points were lost', function () {
        $i = insightsFor();
        expect(insightCodes($i, $i['highlights']['strengths']))->toBe(['func_linkages_established'])
            ->and(insightCodes($i, $i['highlights']['losses'])[0])->toBe('core_proposals')
            ->and($i['rating_counts'])->toMatchArray(['Outstanding' => 1, 'Satisfactory' => 3]);
    });

    it('compares each KPI with the previous released year', function () {
        setAnnual($this->province, $this->kpis['core_proposals'], 2024, 10, 12);          // 2024: Outstanding, 40 pts
        setAnnual($this->province, $this->kpis['func_linkages_established'], 2024, 4, 2); // 2024: Average, 12 pts

        $i = insightsFor();
        expect($i['previous_year'])->toBe(2024)
            ->and(insightRow($i, 'supp_customer_satisfaction')['change'])->toBeNull()   // nothing in 2024
            ->and(insightRow($i, 'core_proposals')['change'])->toBe(-16.0)
            ->and(insightRow($i, 'core_proposals')['previous'])->toMatchArray(['rating' => 'Outstanding', 'earned' => 40.0])
            ->and(insightCodes($i, $i['highlights']['improved']))->toBe(['func_linkages_established'])
            ->and(insightCodes($i, $i['highlights']['declined']))->toBe(['core_proposals']);
    });

    it('notes a target set below last year\'s result', function () {
        setAnnual($this->province, $this->kpis['core_proposals'], 2024, 10, 12);

        expect(insightRow(insightsFor(), 'core_proposals')['notes'])
            ->toContain(['type' => 'target_below_last_year', 'value' => 12.0, 'year' => 2024]);
    });

    it('explains a KPI scored against the national median target', function () {
        // Another province sets a gross sales target; this one leaves it blank.
        $other = makeProvince($this->region, 'La Union', 'small');
        makeUser('provincial_director', $other);
        setAnnual($other, $this->kpis['core_gross_sales'], 2025, 200, 100);
        setAnnual($this->province, $this->kpis['core_gross_sales'], 2025, null, 150);

        $sales = insightRow(insightsFor(), 'core_gross_sales');
        expect($sales['notes'])->toContain(['type' => 'median_target', 'value' => 200.0])
            ->and($sales['target'])->toBeNull()
            ->and($sales['target_used'])->toBe(200.0)
            ->and($sales['rating'])->toBe('Average');   // 75% of the median
    });

    it('flags a KPI with a target but no accomplishment', function () {
        setAnnual($this->province, $this->kpis['core_gross_sales'], 2025, 100, null);

        $sales = insightRow(insightsFor(), 'core_gross_sales');
        expect($sales['notes'])->toContain(['type' => 'no_accomplishment'])
            ->and($sales['next'])->toBeNull();
    });

    it('measures the closest wins against the gap to the next rank', function () {
        $rival = makeProvince($this->region, 'Abra', 'small');
        makeUser('provincial_director', $rival);
        setAnnual($rival, $this->kpis['core_proposals'], 2025, 10, 12);             // 40 pts
        setAnnual($rival, $this->kpis['func_linkages_established'], 2025, 4, 5);    // + 30 = 70: #1, ours 63

        $wins = $this->svc->closestWins($this->province->id, 2025);
        expect($wins['gap_to_next_rank'])->toBe(['rank' => 1, 'points' => 7.0])
            ->and($wins['total_gain'])->toBe(11.0)
            ->and(count($wins['kpis']))->toBe(3);
    });

    it('has nothing to show for a province that is not ranked', function () {
        $empty = makeProvince($this->region, 'Empty', 'small');
        makeUser('provincial_director', $empty);

        $i = $this->svc->forProvince($empty->id, 2025);
        expect($i['standing'])->toBe(['status' => 'no_data'])
            ->and($i['kpis'])->toBe([])
            ->and($this->svc->closestWins($empty->id, 2025))->toBeNull();
    });
});

describe('a year in progress', function () {
    beforeEach(function () {
        $entries = app(KpiEntryService::class);
        $k = $this->kpis;
        $entries->saveYear($this->province->id, 2026,
            [$k['core_proposals']->id => 20, $k['core_gross_sales']->id => 100, $k['supp_customer_satisfaction']->id => 4.8],
            [
                1 => [$k['core_proposals']->id => 4, $k['core_gross_sales']->id => 10, $k['supp_customer_satisfaction']->id => 4.9],
                2 => [$k['core_proposals']->id => 6],
            ],
            $this->admin,
        );
        KpiQuarterApproval::create(['province_id' => $this->province->id, 'year' => 2026, 'quarter' => 1, 'approved_by' => $this->director->id]);
    });

    it('shows no rating, points or rank before release', function () {
        $i = insightsFor(2026);
        expect($i['mode'])->toBe('in_progress')
            ->and($i)->not->toHaveKey('standing');
        foreach ($i['kpis'] as $row) {
            expect($row)->not->toHaveKeys(['rating', 'earned', 'missed', 'next']);
        }
    });

    it('measures pace against where the year should be', function () {
        // Q2 has figures, so the year should be half done.
        $i = insightsFor(2026);
        expect($i['progress'])->toMatchArray(['through' => 2, 'quarters_ended' => 1, 'expected_pct' => 50.0, 'unapproved' => [2]]);

        expect(insightRow($i, 'core_proposals'))->toMatchArray([
            'so_far' => 10.0, 'pct' => 50.0, 'status' => 'on_pace', 'needed_per_quarter' => 5.0,
        ]);
        expect(insightRow($i, 'core_gross_sales'))->toMatchArray([
            'so_far' => 10.0, 'pct' => 10.0, 'status' => 'behind', 'pace_gap' => 40.0, 'needed_per_quarter' => 45.0,
        ]);
        expect(insightRow($i, 'core_gross_sales')['quarters'])->toBe([1 => 10.0, 2 => null, 3 => null, 4 => null]);
    });

    it('compares rates with the target directly', function () {
        expect(insightRow(insightsFor(2026), 'supp_customer_satisfaction'))->toMatchArray(['status' => 'met', 'needed_per_quarter' => null]);
    });

    it('lists what is behind, met and missing a target', function () {
        $i = insightsFor(2026);
        expect(insightCodes($i, $i['highlights']['behind']))->toBe(['core_gross_sales'])
            ->and(insightCodes($i, $i['highlights']['met']))->toBe(['supp_customer_satisfaction'])
            ->and(insightCodes($i, $i['highlights']['no_target']))->toContain('func_linkages_established');
    });

    it('opens on the current year once it has figures', function () {
        expect($this->svc->defaultYear($this->province->id))->toBe(2026)
            ->and($this->svc->years($this->province->id))->toBe([2026]);
    });
});

describe('the page', function () {
    beforeEach(function () {
        setAnnual($this->province, $this->kpis['core_proposals'], 2025, 10, 9);
        $this->other = makeProvince(makeRegion('Region II'), 'Cagayan', 'small');
    });

    it('shows the provincial director and admin their own province', function () {
        foreach ([$this->director, $this->admin] as $user) {
            $props = inertiaProps($this->actingAs($user)->get('/insights/2025')->assertOk());
            expect($props['province']['name'])->toBe('Pangasinan')
                ->and($props['insights']['mode'])->toBe('released')
                ->and($props['base_url'])->toBe('/insights');
        }
    });

    it('opens on the newest year with figures', function () {
        expect(inertiaProps($this->actingAs($this->director)->get('/insights'))['year'])->toBe(2025);
    });

    it('lets central office open any province', function () {
        foreach (['super_admin', 'sub_admin'] as $role) {
            $this->actingAs(makeUser($role))
                ->get('/insights/province/' . Crypt::encrypt($this->other->id))->assertOk();
        }
    });

    it('keeps a regional director to their own region', function () {
        $rd = makeUser('regional_director', null, $this->region);
        $this->actingAs($rd)->get('/insights/province/' . Crypt::encrypt($this->province->id) . '/2025')->assertOk();
        $this->actingAs($rd)->get('/insights/province/' . Crypt::encrypt($this->other->id))->assertForbidden();
    });

    it('is closed to other roles', function () {
        $this->actingAs(makeUser('employee', $this->province))->get('/insights')->assertForbidden();
        $this->actingAs($this->director)->get('/insights/province/' . Crypt::encrypt($this->other->id))->assertForbidden();
    });

    it('puts the closest wins on the director\'s dashboard', function () {
        $wins = inertiaProps($this->actingAs($this->director)->get('/dashboard'))['closest_wins'];
        expect($wins['year'])->toBe(2025)
            ->and($wins['kpis'][0]['code'])->toBe('core_proposals')
            ->and($wins['total_gain'])->toBe(8.0);
    });

    it('treats a damaged link as not found', function () {
        $this->actingAs(makeUser('super_admin'))->get('/insights/province/not-a-real-id')->assertNotFound();
    });
});
