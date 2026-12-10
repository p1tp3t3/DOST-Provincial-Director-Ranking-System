<?php

use App\Jobs\GenerateKpiRecommendations;
use App\Models\KpiRecommendation;
use App\Services\Ai\AiClient;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\GeminiClient;
use App\Services\KpiEntryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;

// AI recommendations: off until switched on; written by the AI model (a fake
// here, so nothing is sent or billed) from the year's figures and reasons, when
// someone asks; never paid for twice for the same figures; and never sent the
// province's name or anyone's name. The test queue runs jobs straight away.

// Stands in for the AI model: records what it was asked and gives a set answer.
class FakeAi implements AiClient
{
    public array $calls = [];

    public function __construct(public array|Throwable $answer = []) {}

    public function label(): string
    {
        return "Google's Gemini";
    }

    public function json(string $system, string $prompt, array $schema): array
    {
        $this->calls[] = compact('system', 'prompt', 'schema');
        if ($this->answer instanceof Throwable) throw $this->answer;
        return ['data' => $this->answer, 'model' => 'gemini-test'];
    }
}

function anAnswer(array $overrides = []): array
{
    return [
        'summary'         => 'Proposals are one short of Very Satisfactory.',
        'recommendations' => [[
            'title'     => 'Line up one more proposal early',
            'kpis'      => ['core_proposals', 'made_up_code'],
            'action'    => 'Start drafting the next proposal in Q1 so it clears review before the year closes.',
            'rationale' => '9 of a target of 10 earned Satisfactory; 10 earns Very Satisfactory, +8 points.',
            'priority'  => 'high',
        ]],
        ...$overrides,
    ];
}

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');   // 2025 is released; 2026 is in progress

    $this->kpis     = makeCatalog();
    $this->region   = makeRegion('Region I');
    $this->province = makeProvince($this->region, 'Pangasinan', 'small');
    $this->director = makeUser('provincial_director', $this->province);
    $this->admin    = makeUser('provincial_admin', $this->province);
    setAnnual($this->province, $this->kpis['core_proposals'], 2025, 10, 9);

    $this->ai = new FakeAi(anAnswer());
    app()->instance(AiClient::class, $this->ai);
});
afterEach(fn() => Carbon::setTestNow());

function switchOn(): void
{
    config(['services.ai.recommendations' => true, 'services.ai.provider' => 'gemini', 'services.gemini.key' => 'test-key']);
}

function recommendationsProp($user, string $url): array
{
    return inertiaProps(test()->actingAs($user)->get($url))['recommendations'];
}

describe('switched off', function () {
    it('is off by default and sends nothing', function () {
        Queue::fake();

        expect(recommendationsProp($this->director, '/insights/2025')['enabled'])->toBeFalse();
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');

        Queue::assertNothingPushed();
        expect($this->ai->calls)->toBe([]);
    });

    it('stays off with the switch on but no API key', function () {
        config(['services.ai.recommendations' => true, 'services.gemini.key' => null]);

        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');
        expect($this->ai->calls)->toBe([]);
    });
});

describe('the AI provider', function () {
    it('uses Gemini unless told otherwise, and Claude when asked', function () {
        app()->forgetInstance(AiClient::class);
        expect(app(AiClient::class))->toBeInstanceOf(GeminiClient::class);

        config(['services.ai.provider' => 'anthropic']);
        expect(app(AiClient::class))->toBeInstanceOf(ClaudeClient::class);
    });

    it('needs the key of the provider in use', function () {
        config(['services.ai.recommendations' => true, 'services.ai.provider' => 'anthropic',
                'services.gemini.key' => 'a-gemini-key', 'services.anthropic.key' => null]);
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');

        config(['services.ai.provider' => 'gemini']);
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasNoErrors();
    });
});

describe('switched on', function () {
    beforeEach(fn() => switchOn());

    it('writes them when asked, and shows them to every level', function () {
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasNoErrors();

        $row = KpiRecommendation::sole();
        expect($row->status)->toBe(KpiRecommendation::READY)
            ->and($row->requested_by)->toBe($this->director->id);

        foreach ([
            [$this->admin, '/insights/2025'],
            [makeUser('regional_director', null, $this->region), '/insights/province/' . Crypt::encrypt($this->province->id) . '/2025'],
            [makeUser('super_admin'), '/insights/province/' . Crypt::encrypt($this->province->id) . '/2025'],
        ] as [$user, $url]) {
            $prop = recommendationsProp($user, $url);
            expect($prop)->toMatchArray(['status' => 'ready', 'stale' => false, 'summary' => 'Proposals are one short of Very Satisfactory.', 'model' => 'gemini-test', 'provider' => "Google's Gemini"])
                ->and($prop['items'][0]['title'])->toBe('Line up one more proposal early')
                // Made-up KPI codes are dropped; real ones carry their names.
                ->and($prop['items'][0]['kpis'])->toBe([['code' => 'core_proposals', 'name' => $this->kpis['core_proposals']->name]]);
        }
    });

    it('sends the figures and reasons, but no names', function () {
        $this->actingAs($this->admin)->put("/provincial-kpi/2025/reasons/{$this->kpis['core_proposals']->id}", ['reason' => 'One proposal missed the review cut-off.']);
        $this->actingAs($this->director)->post('/insights/2025/recommendations');

        $call = $this->ai->calls[0];
        expect($call['prompt'])->toContain('"code": "core_proposals"')
            ->toContain('"rating": "Satisfactory"')
            ->toContain('One proposal missed the review cut-off.')
            ->not->toContain('Pangasinan')
            ->not->toContain($this->admin->displayName())
            ->not->toContain($this->director->displayName());
        expect($call['system'])->toContain('Never suggest lowering targets');
    });

    it('keeps ratings and points out of a year that isn\'t released', function () {
        app(KpiEntryService::class)->saveYear($this->province->id, 2026,
            [$this->kpis['core_proposals']->id => 20], [1 => [$this->kpis['core_proposals']->id => 3]], $this->admin);

        $this->actingAs($this->director)->post('/insights/2026/recommendations')->assertSessionHasNoErrors();

        $prompt = $this->ai->calls[0]['prompt'];
        expect($prompt)->toContain('"status": "in progress')
            ->toContain('"pct_of_target": 15')
            ->not->toContain('"rating"')
            ->not->toContain('"points"');
        expect($this->ai->calls[0]['system'])->toContain('no ratings or points yet');
    });

    it('never pays twice for the same figures, and offers a rewrite once they change', function () {
        $this->actingAs($this->director)->post('/insights/2025/recommendations');
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');
        expect($this->ai->calls)->toHaveCount(1);

        $this->actingAs($this->admin)->put("/provincial-kpi/2025/reasons/{$this->kpis['core_proposals']->id}", ['reason' => 'A proposal was deferred.']);
        expect(recommendationsProp($this->director, '/insights/2025')['stale'])->toBeTrue();

        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasNoErrors();
        expect($this->ai->calls)->toHaveCount(2)
            ->and(recommendationsProp($this->director, '/insights/2025')['stale'])->toBeFalse();
    });

    it('refuses a second request while one is being written', function () {
        Queue::fake();
        $this->actingAs($this->director)->post('/insights/2025/recommendations');
        $this->actingAs($this->admin)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');

        Queue::assertPushed(GenerateKpiRecommendations::class, 1);
        expect(recommendationsProp($this->director, '/insights/2025'))->toMatchArray(['status' => 'pending', 'stuck' => false]);

        // A request the worker never picked up can be made again later.
        Carbon::setTestNow(now()->addMinutes(11));
        expect(recommendationsProp($this->director, '/insights/2025')['stuck'])->toBeTrue();
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasNoErrors();
        Queue::assertPushed(GenerateKpiRecommendations::class, 2);
    });

    it('shows a failure, and lets it be tried again', function () {
        $this->ai->answer = new RuntimeException('The AI service declined to answer.');
        $this->actingAs($this->director)->post('/insights/2025/recommendations');

        expect(recommendationsProp($this->director, '/insights/2025'))
            ->toMatchArray(['status' => 'failed', 'error' => 'The AI service declined to answer.', 'items' => []]);

        $this->ai->answer = anAnswer();
        $this->actingAs($this->director)->post('/insights/2025/recommendations')->assertSessionHasNoErrors();
        expect(KpiRecommendation::sole()->status)->toBe(KpiRecommendation::READY);
    });

    it('keeps an answer to what the page can show', function () {
        $item = anAnswer()['recommendations'][0];
        $this->ai->answer = anAnswer(['recommendations' => [
            ...array_fill(0, 6, $item),
            ['title' => '  ', 'kpis' => [], 'action' => 'No title.', 'rationale' => '', 'priority' => 'high'],
            [...$item, 'priority' => 'urgent'],
        ]]);
        $this->actingAs($this->director)->post('/insights/2025/recommendations');

        expect(KpiRecommendation::sole()->items)->toHaveCount(5);

        $this->ai->answer = anAnswer(['recommendations' => [[...$item, 'priority' => 'urgent']]]);
        $this->actingAs($this->admin)->put("/provincial-kpi/2025/reasons/{$this->kpis['core_proposals']->id}", ['reason' => 'Changed.']);
        $this->actingAs($this->director)->post('/insights/2025/recommendations');
        expect(KpiRecommendation::sole()->items[0]['priority'])->toBe('medium');
    });

    it('needs results to work from', function () {
        $empty = makeProvince($this->region, 'Empty', 'small');
        $pd    = makeUser('provincial_director', $empty);

        $this->actingAs($pd)->post('/insights/2025/recommendations')->assertSessionHasErrors('recommendations');
        expect(recommendationsProp($pd, '/insights/2025')['has_data'])->toBeFalse()
            ->and($this->ai->calls)->toBe([]);
    });

    it('lets only those who can see the province ask', function () {
        $other = makeProvince(makeRegion('Region II'), 'Cagayan', 'small');
        $rd    = makeUser('regional_director', null, $this->region);

        $this->actingAs($rd)->post('/insights/province/' . Crypt::encrypt($other->id) . '/2025/recommendations')->assertForbidden();
        $this->actingAs(makeUser('employee', $this->province))->post('/insights/2025/recommendations')->assertForbidden();
        $this->actingAs($rd)->post('/insights/province/' . Crypt::encrypt($this->province->id) . '/2025/recommendations')->assertSessionHasNoErrors();

        expect($this->ai->calls)->toHaveCount(1);
    });
});
