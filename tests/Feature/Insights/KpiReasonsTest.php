<?php

use App\Models\KpiCorrectionRequest;
use App\Models\KpiReason;
use App\Models\KpiReportingDeadline;
use App\Services\KpiEntryService;
use App\Services\KpiInsightService;
use App\Services\RankingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

// Reasons: the province's own explanation of a KPI's result. Asked for when a
// KPI falls short, never required; written by the provincial admin or
// director; read by the province, its regional director and central office;
// closed with the year's reporting; and never part of the score.

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');   // Q1 2026 is over

    $this->kpis     = makeCatalog();
    $this->region   = makeRegion('Region I');
    $this->province = makeProvince($this->region, 'Pangasinan', 'small');
    $this->director = makeUser('provincial_director', $this->province);
    $this->admin    = makeUser('provincial_admin', $this->province);
    $this->sales    = $this->kpis['core_gross_sales'];
});
afterEach(fn() => Carbon::setTestNow());

function writeReason($user, int $year, $kpi, ?string $reason)
{
    return test()->actingAs($user)->put("/provincial-kpi/{$year}/reasons/{$kpi->id}", ['reason' => $reason]);
}

describe('writing a reason', function () {
    it('lets the provincial admin and director write and rewrite it', function () {
        writeReason($this->admin, 2026, $this->sales, 'Two buyers delayed their orders to Q3.')->assertRedirect();
        writeReason($this->director, 2026, $this->sales, '  Two buyers moved their orders to Q3.  ')->assertRedirect();

        $reason = KpiReason::sole();
        expect($reason->reason)->toBe('Two buyers moved their orders to Q3.')
            ->and($reason->written_by)->toBe($this->director->id)
            ->and($reason->province_id)->toBe($this->province->id)
            ->and($reason->year)->toBe(2026);
    });

    it('removes it when emptied', function () {
        writeReason($this->admin, 2026, $this->sales, 'Two buyers delayed their orders.');
        writeReason($this->admin, 2026, $this->sales, '')->assertSessionHasNoErrors();

        expect(KpiReason::count())->toBe(0);
    });

    it('keeps it to scored KPIs and a sensible length', function () {
        writeReason($this->admin, 2026, $this->kpis['input_setup_ongoing_count'], 'An input only.')->assertSessionHasErrors('reason');
        writeReason($this->admin, 2026, $this->sales, str_repeat('a', 1001))->assertSessionHasErrors('reason');

        expect(KpiReason::count())->toBe(0);
    });

    it('is the province\'s to write, not anyone else\'s', function () {
        foreach (['super_admin', 'sub_admin', 'employee'] as $role) {
            writeReason(makeUser($role, $role === 'employee' ? $this->province : null), 2026, $this->sales, 'Not mine to write.')->assertForbidden();
        }
        writeReason(makeUser('regional_director', null, $this->region), 2026, $this->sales, 'Not mine to write.')->assertForbidden();

        expect(KpiReason::count())->toBe(0);
    });

    it('closes with the year\'s reporting, and reopens with a correction', function () {
        foreach ([1 => '2025-04-30', 2 => '2025-07-31', 3 => '2025-10-31', 4 => '2026-01-31'] as $q => $date) {
            KpiReportingDeadline::create(['year' => 2025, 'quarter' => $q, 'deadline' => $date]);
        }
        writeReason($this->admin, 2025, $this->sales, 'Too late to explain.')->assertSessionHasErrors('reason');

        KpiCorrectionRequest::create([
            'province_id' => $this->province->id, 'year' => 2025, 'quarter' => 2, 'reason' => 'Q2 sales were under-reported.',
            'requested_by' => $this->admin->id, 'status' => KpiCorrectionRequest::APPROVED, 'open_until' => now()->addDays(7),
        ]);
        writeReason($this->admin, 2025, $this->sales, 'Q2 sales were corrected upward.')->assertSessionHasNoErrors();

        expect(KpiReason::count())->toBe(1);
    });

    it('never changes the score', function () {
        setAnnual($this->province, $this->kpis['core_proposals'], 2025, 10, 9);
        $before = app(RankingService::class)->rankByYear(2025);

        writeReason($this->admin, 2025, $this->kpis['core_proposals'], 'One proposal missed the cut-off.');

        expect(app(RankingService::class)->rankByYear(2025))->toBe($before);
    });
});

describe('asking for a reason', function () {
    beforeEach(function () {
        $k = $this->kpis;
        app(KpiEntryService::class)->saveYear($this->province->id, 2026,
            [$k['core_proposals']->id => 4, $k['core_gross_sales']->id => 100, $k['supp_customer_satisfaction']->id => 4.8],
            [1 => [
                $k['core_proposals']->id => 4,                  // target met
                $k['core_gross_sales']->id => 10,               // 10%, a quarter in: behind pace
                $k['supp_customer_satisfaction']->id => 4.5,    // an average under target
                $k['input_setup_ongoing_count']->id => 10,
                $k['input_setup_delinquent_count']->id => 2,    // 20% delinquent
            ]],
            $this->admin,
        );
    });

    it('asks about the KPIs short of target, with the figures to say why', function () {
        $prompts = app(KpiInsightService::class)->shortfalls($this->province->id, 2026);

        expect($prompts[$this->sales->id])->toMatchArray(['status' => 'behind', 'pct' => 10.0, 'expected_pct' => 25.0, 'through' => 1])
            ->and($prompts[$this->kpis['supp_customer_satisfaction']->id]['status'])->toBe('below')
            ->and($prompts[$this->kpis['core_setup_delinquent_pct']->id])->toMatchArray(['status' => 'delinquent', 'rate' => 20.0])
            ->and($prompts)->not->toHaveKey($this->kpis['core_proposals']->id);
    });

    it('puts the prompts and reasons on the entry screen', function () {
        writeReason($this->admin, 2026, $this->sales, 'Two buyers delayed their orders.');

        $props = inertiaProps($this->actingAs($this->director)->get('/provincial-kpi/2026'));
        expect($props['reasons'][$this->sales->id])->toMatchArray(['reason' => 'Two buyers delayed their orders.'])
            ->and($props['reason_prompts'])->toHaveKey($this->sales->id)
            ->and($props['reasons_open'])->toBeTrue()
            ->and($props['can_write_reasons'])->toBeTrue();
    });

    it('shows central office the reasons without letting it write them', function () {
        writeReason($this->admin, 2026, $this->sales, 'Two buyers delayed their orders.');

        $props = inertiaProps($this->actingAs(makeUser('super_admin'))->get('/kpi-data/' . Crypt::encrypt($this->province->id) . '/2026'));
        expect($props['reasons'])->toHaveKey($this->sales->id)
            ->and($props['can_write_reasons'])->toBeFalse();
    });
});

describe('reading a reason', function () {
    it('shows it beside the result on the insights page, for every level', function () {
        setAnnual($this->province, $this->sales, 2025, 100, 60);
        writeReason($this->admin, 2025, $this->sales, 'The trade fair was cancelled.');

        $pages = [
            [$this->director, '/insights/2025'],
            [makeUser('regional_director', null, $this->region), '/insights/province/' . Crypt::encrypt($this->province->id) . '/2025'],
            [makeUser('sub_admin'), '/insights/province/' . Crypt::encrypt($this->province->id) . '/2025'],
        ];
        foreach ($pages as [$user, $url]) {
            $row = collect(inertiaProps($this->actingAs($user)->get($url))['insights']['kpis'])->firstWhere('code', 'core_gross_sales');
            expect($row['reason']['reason'])->toBe('The trade fair was cancelled.')
                ->and($row['reason']['by'])->toBe($this->admin->displayName());
        }
    });

    it('shows it for the year in progress too', function () {
        writeReason($this->admin, 2026, $this->sales, 'Orders come in Q3.');

        $row = collect(app(KpiInsightService::class)->forProvince($this->province->id, 2026)['kpis'])->firstWhere('code', 'core_gross_sales');
        expect($row['reason']['reason'])->toBe('Orders come in Q3.');
    });
});
