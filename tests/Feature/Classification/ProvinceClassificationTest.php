<?php

use App\Events\KpiCatalogUpdated;
use App\Models\ActivityLog;
use App\Models\ClassificationVersion;
use App\Models\Province;
use App\Models\ProvinceClassification;
use App\Models\User;
use App\Services\ClassificationVersionService;
use App\Services\ProvinceClassificationService;
use App\Services\ProvinceOverviewService;
use App\Services\RankingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

// Moving a province to another classification from a chosen year on: the
// rankings of that year and later follow it, earlier years keep the
// classification they were ranked under, and only the super admin moves one.

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');   // 2024 and 2025 are released; 2026 is in progress

    $this->kpis   = makeCatalog();
    $this->region = makeRegion('Region II');
    $this->super  = makeUser('super_admin');
    $this->svc    = app(ProvinceClassificationService::class);

    // core_proposals (weight 0.40) done out of 10, in 2024 and 2025:
    // 12 → 40 pts, 10 → 32, 8 → 24, 5 → 16, 2 → 8.
    $this->isabela = classifiedProvince('Isabela', 'small', 12);
    $this->cagayan = classifiedProvince('Cagayan', 'small', 8);
    $this->quirino = classifiedProvince('Quirino', 'small', 2);
    $this->nueva   = classifiedProvince('Nueva Vizcaya', 'medium', 10);
    $this->batanes = classifiedProvince('Batanes', 'medium', 5);
});
afterEach(fn() => Carbon::setTestNow());

// A province that is ranked: a director, and figures for 2024 and 2025.
function classifiedProvince(string $name, string $tier, int $done): Province
{
    $province = makeProvince(test()->region, $name, $tier);
    makeUser('provincial_director', $province);
    foreach ([2024, 2025] as $year) {
        setAnnual($province, test()->kpis['core_proposals'], $year, 10, $done);
    }
    return $province;
}

// province name => rank, for one classification in one year.
function ranksInTier(int $year, string $tier): array
{
    return collect(app(RankingService::class)->rankByYear($year)[$tier] ?? [])
        ->mapWithKeys(fn($r) => [$r['province'] => $r['rank']])->all();
}

function periodsOf(Province $province): array
{
    return ProvinceClassification::where('province_id', $province->id)->orderBy('effective_year')
        ->get()->map(fn($r) => [$r->effective_year, $r->category])->all();
}

describe('moving a province', function () {
    it('ranks a province that never moved in its classification every year', function () {
        expect(ranksInTier(2024, 'small'))->toBe(['Isabela' => 1, 'Cagayan' => 2, 'Quirino' => 3])
            ->and(ProvinceClassification::tiersFor(2025)[$this->isabela->id])->toBe('small')
            ->and(periodsOf($this->isabela))->toBe([]);
    });

    it('changes the rankings from the chosen year on and leaves earlier years alone', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super, 'More municipalities since 2025');

        expect(ranksInTier(2024, 'small'))->toBe(['Isabela' => 1, 'Cagayan' => 2, 'Quirino' => 3])
            ->and(ranksInTier(2024, 'medium'))->toBe(['Nueva Vizcaya' => 1, 'Batanes' => 2])
            ->and(ranksInTier(2025, 'small'))->toBe(['Cagayan' => 1, 'Quirino' => 2])
            ->and(ranksInTier(2025, 'medium'))->toBe(['Isabela' => 1, 'Nueva Vizcaya' => 2, 'Batanes' => 3])
            ->and(periodsOf($this->isabela))->toBe([[0, 'small'], [2025, 'medium']])
            ->and($this->isabela->fresh()->category)->toBe('medium')
            ->and($this->isabela->tierIn(2024))->toBe('small')
            ->and($this->isabela->tierIn(2026))->toBe('medium');
    });

    it('replaces a later move of the same province', function () {
        $this->svc->move($this->isabela, 'medium', 2026, $this->super);
        $this->svc->move($this->isabela, 'large', 2025, $this->super);

        expect(periodsOf($this->isabela))->toBe([[0, 'small'], [2025, 'large']])
            ->and($this->isabela->tierIn(2026))->toBe('large')
            ->and($this->isabela->fresh()->category)->toBe('large');
    });

    it('needs no new period to move a province back', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);
        $this->svc->move($this->isabela, 'small', 2025, $this->super);

        expect(periodsOf($this->isabela))->toBe([[0, 'small']])
            ->and($this->isabela->fresh()->category)->toBe('small')
            ->and(ranksInTier(2025, 'small'))->toHaveKey('Isabela');
    });

    it('refuses a move that changes nothing', function () {
        expect(fn() => $this->svc->move($this->isabela, 'small', 2025, $this->super))
            ->toThrow(ValidationException::class, 'Isabela is already Small from 2025 on.');
    });

    it('refuses an unknown classification or a year with no figures', function () {
        expect(fn() => $this->svc->move($this->isabela, 'huge', 2025, $this->super))->toThrow(ValidationException::class)
            ->and(fn() => $this->svc->move($this->isabela, 'medium', 2019, $this->super))->toThrow(ValidationException::class)
            ->and(periodsOf($this->isabela))->toBe([]);
    });

    it('tells the province, its regional director and every open screen', function () {
        Event::fake([KpiCatalogUpdated::class]);
        $admin    = makeUser('provincial_admin', $this->isabela);
        $regional = makeUser('regional_director', null, $this->region);
        $director = User::whereRole('provincial_director')->whereProvince($this->isabela->id)->first();
        $this->actingAs($this->super);

        $this->svc->move($this->isabela, 'medium', 2025, $this->super);

        foreach ([$admin, $regional, $director] as $user) {
            expect($user->notifications()->first()?->data['title'])->toBe('Isabela is now Medium');
        }
        expect($this->super->notifications()->count())->toBe(0)
            ->and(ActivityLog::where('description', 'like', '%moved Isabela from Small to Medium from 2025 on.')->exists())->toBeTrue();
        Event::assertDispatched(KpiCatalogUpdated::class, fn($e) => $e->action === 'reclassified' && $e->kpiName === 'Isabela');
    });
});

describe('previewing a move', function () {
    it('shows the standing before and after in each released year, and changes nothing', function () {
        $preview = $this->svc->preview($this->isabela, 'medium', 2025);

        [$y2025, $y2026] = $preview['years'];
        expect($y2025)->toMatchArray(['year' => 2025, 'released' => true, 'was' => 'small', 'unchanged' => false, 'others_moved' => 4])
            ->and($y2025['before'])->toMatchArray(['tier' => 'small', 'rank' => 1, 'tier_size' => 3])
            ->and($y2025['after'])->toMatchArray(['tier' => 'medium', 'rank' => 1, 'tier_size' => 3])
            ->and($y2025['sizes'])->toBe([
                'small'  => ['before' => 3, 'after' => 2],
                'medium' => ['before' => 2, 'after' => 3],
            ])
            ->and($y2026)->toMatchArray(['year' => 2026, 'released' => false, 'was' => 'small', 'unchanged' => false])
            ->and($y2026)->not->toHaveKey('before')
            ->and(periodsOf($this->isabela))->toBe([]);
    });

    it('lists the later moves it replaces and the years already in the new classification', function () {
        $this->svc->move($this->isabela, 'medium', 2026, $this->super);

        $preview = $this->svc->preview($this->isabela, 'medium', 2025);

        expect($preview['replaces'])->toBe([['from' => 2026, 'tier' => 'medium']])
            ->and(collect($preview['years'])->pluck('unchanged', 'year')->all())->toBe([2025 => false, 2026 => true]);
    });
});

describe('the classification page', function () {
    it('is the super admin\'s only', function () {
        $users = [
            makeUser('sub_admin'),
            makeUser('regional_director', null, $this->region),
            makeUser('provincial_admin', $this->isabela),
            User::whereRole('provincial_director')->whereProvince($this->isabela->id)->first(),
        ];
        foreach ($users as $user) {
            $this->actingAs($user)->get('/classifications')->assertForbidden();
            $this->actingAs($user)->put("/classifications/{$this->isabela->id}", ['tier' => 'medium', 'from_year' => 2025])->assertForbidden();
            $this->actingAs($user)->getJson("/classifications/{$this->isabela->id}/preview?tier=medium&from_year=2025")->assertForbidden();
        }
        expect(periodsOf($this->isabela))->toBe([]);
    });

    it('shows each province in the classification of the year chosen', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);
        $isabela = fn($year) => collect(inertiaProps($this->actingAs($this->super)->get("/classifications?year={$year}"))['provinces'])
            ->firstWhere('name', 'Isabela');

        expect($isabela(2024))->toMatchArray(['tier' => 'small', 'current' => 'medium'])
            ->and($isabela(2025))->toMatchArray(['tier' => 'medium', 'current' => 'medium'])
            ->and(array_column($isabela(2025)['periods'], 'from'))->toBe([null, 2025]);
    });

    it('moves a province and previews a move', function () {
        $this->actingAs($this->super)
            ->getJson("/classifications/{$this->isabela->id}/preview?tier=medium&from_year=2025")
            ->assertOk()->assertJsonPath('years.0.after.tier', 'medium');

        $this->actingAs($this->super)
            ->put("/classifications/{$this->isabela->id}", ['tier' => 'medium', 'from_year' => 2025, 'note' => 'Grew'])
            ->assertRedirect()->assertSessionHasNoErrors();

        expect(periodsOf($this->isabela))->toBe([[0, 'small'], [2025, 'medium']])
            ->and(ProvinceClassification::where('effective_year', 2025)->value('note'))->toBe('Grew');
    });

    it('reports a refused move as a form error', function () {
        $this->actingAs($this->super)
            ->put("/classifications/{$this->isabela->id}", ['tier' => 'small', 'from_year' => 2025])
            ->assertSessionHasErrors('tier');
    });
});

describe('screens that compare years', function () {
    it('does not compare places across classifications on the director dashboard', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);

        $performance = app(ProvinceOverviewService::class)->performance($this->isabela->id);

        expect($performance['standing'])->toMatchArray(['year' => 2025, 'tier' => 'medium', 'rank' => 1])
            ->and($performance['standing']['change'])->toMatchArray(['points' => 0.0, 'places' => null, 'previous_tier' => 'small'])
            ->and(array_column($performance['trend'], 'tier'))->toBe(['small', 'medium']);
    });

    it('still compares places within the same classification', function () {
        $change = app(ProvinceOverviewService::class)->performance($this->cagayan->id)['standing']['change'];

        expect($change)->toMatchArray(['places' => 0, 'previous_tier' => null]);
    });

    it('heads the insights page with the classification of the year shown', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);
        $director = User::whereRole('provincial_director')->whereProvince($this->isabela->id)->first();

        expect(inertiaProps($this->actingAs($director)->get('/insights/2024'))['province']['category'])->toBe('small')
            ->and(inertiaProps($this->actingAs($director)->get('/insights/2025'))['province']['category'])->toBe('medium');
    });
});

describe('saved versions', function () {
    beforeEach(function () {
        $this->versions = app(ClassificationVersionService::class);
    });

    it('saves the classification in use as the default on first use', function () {
        $versions = inertiaProps($this->actingAs($this->super)->get('/classifications'))['versions'];

        expect($versions)->toHaveCount(1)
            ->and($versions[0])->toMatchArray([
                'label' => 'Default classification', 'is_baseline' => true, 'differs' => 0, 'missing' => 0,
                'counts' => ['micro' => 0, 'small' => 3, 'medium' => 2, 'large' => 0],
            ]);
    });

    it('keeps the default as it was before the first move', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);

        $default = ClassificationVersion::where('is_baseline', true)->sole();
        expect($default->tiers()[$this->isabela->id])->toBe('small')
            ->and(collect($this->versions->list())->firstWhere('is_baseline', true)['differs'])->toBe(1);
    });

    it('saves the current classification as a version', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);
        $this->actingAs($this->super)->post('/classifications/versions', ['label' => 'After the review'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $saved = collect($this->versions->list())->firstWhere('label', 'After the review');
        expect($saved)->toMatchArray(['is_baseline' => false, 'differs' => 0])
            ->and(ClassificationVersion::where('label', 'After the review')->sole()->tiers()[$this->isabela->id])->toBe('medium');
    });

    it('restores a version from the chosen year on and leaves earlier years alone', function () {
        $this->svc->move($this->isabela, 'medium', 2024, $this->super);
        $this->svc->move($this->cagayan, 'large', 2024, $this->super);
        Event::fake([KpiCatalogUpdated::class]);
        $default = ClassificationVersion::where('is_baseline', true)->sole();

        $this->actingAs($this->super);
        $moved = $this->versions->restore($default, 2025, $this->super);

        expect(array_column($moved, 'name'))->toBe(['Cagayan', 'Isabela'])
            ->and(ranksInTier(2024, 'small'))->toBe(['Quirino' => 1])
            ->and(ranksInTier(2025, 'small'))->toBe(['Isabela' => 1, 'Cagayan' => 2, 'Quirino' => 3])
            ->and(periodsOf($this->isabela))->toBe([[0, 'small'], [2024, 'medium'], [2025, 'small']])
            ->and(ProvinceClassification::where('effective_year', 2025)->pluck('note')->unique()->all())
                ->toBe(['Restored the version "Default classification"'])
            ->and(ActivityLog::where('description', 'like', '%restored the classification version "Default classification" from 2025 on: 2 provinces moved.')->exists())
                ->toBeTrue();
        Event::assertDispatchedTimes(KpiCatalogUpdated::class, 1);
    });

    it('refuses a restore that changes nothing', function () {
        ClassificationVersion::ensureDefault();
        $default = ClassificationVersion::where('is_baseline', true)->sole();

        expect(fn() => $this->versions->restore($default, 2025, $this->super))
            ->toThrow(ValidationException::class, 'Every province is already as in "Default classification" from 2025 on.');
    });

    it('previews a restore', function () {
        $this->svc->move($this->isabela, 'medium', 2025, $this->super);

        $preview = $this->versions->preview(ClassificationVersion::where('is_baseline', true)->sole(), 2025);

        [$y2025, $y2026] = $preview['years'];
        expect($preview['moves'])->toBe([['province' => 'Isabela', 'was' => 'medium', 'tier' => 'small']])
            ->and($preview['missing'])->toBe([])
            ->and($y2025)->toMatchArray(['year' => 2025, 'released' => true, 'moving' => 1])
            ->and($y2025['sizes']['small'])->toBe(['before' => 2, 'after' => 3])
            ->and($y2025['sizes']['medium'])->toBe(['before' => 3, 'after' => 2])
            ->and($y2026)->toMatchArray(['year' => 2026, 'released' => false, 'moving' => 1])
            ->and(periodsOf($this->isabela))->toBe([[0, 'small'], [2025, 'medium']]);
    });

    it('leaves provinces added after the version alone', function () {
        $version = $this->versions->save('Five provinces', null, $this->super);
        makeProvince($this->region, 'Apayao', 'micro');
        $this->svc->move($this->isabela, 'large', 2026, $this->super);

        expect($this->versions->preview($version, 2026)['missing'])->toBe(['Apayao']);
        $moved = $this->versions->restore($version, 2026, $this->super);

        expect(array_column($moved, 'name'))->toBe(['Isabela'])
            ->and(Province::where('name', 'Apayao')->value('category'))->toBe('micro');
    });

    it('deletes a saved version but never the default', function () {
        $saved   = $this->versions->save('Spare', null, $this->super);
        $default = ClassificationVersion::where('is_baseline', true)->sole();

        $this->actingAs($this->super)->delete("/classifications/versions/{$default->id}")->assertSessionHasErrors('version');
        $this->actingAs($this->super)->delete("/classifications/versions/{$saved->id}")->assertSessionHasNoErrors();

        expect(ClassificationVersion::pluck('label')->all())->toBe(['Default classification']);
    });

    it('is the super admin\'s only', function () {
        $version = $this->versions->save('Spare', null, $this->super);
        $sub     = makeUser('sub_admin');

        $this->actingAs($sub)->post('/classifications/versions', ['label' => 'Mine'])->assertForbidden();
        $this->actingAs($sub)->getJson("/classifications/versions/{$version->id}/preview?from_year=2025")->assertForbidden();
        $this->actingAs($sub)->post("/classifications/versions/{$version->id}/restore", ['from_year' => 2025])->assertForbidden();
        $this->actingAs($sub)->delete("/classifications/versions/{$version->id}")->assertForbidden();

        expect(ClassificationVersion::count())->toBe(2);
    });
});

it('lets only the super admin add a province', function () {
    $admin = makeUser('provincial_admin', $this->isabela);

    $this->actingAs($admin)->post('/province-directories/add', [
        'name' => 'New Province', 'category' => 'micro',
        'admin_employee_id' => 'X-1', 'admin_email' => 'new@dost.test',
        'admin_password' => 'password123', 'confirm_admin_password' => 'password123',
    ])->assertForbidden();

    expect(Province::where('name', 'New Province')->exists())->toBeFalse();
});
