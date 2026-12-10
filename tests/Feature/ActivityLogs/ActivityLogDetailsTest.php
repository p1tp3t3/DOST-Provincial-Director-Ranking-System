<?php

use App\Models\ActivityLog;
use App\Models\Province;
use Illuminate\Support\Carbon;

// What an activity log entry records beyond its one-line summary, and what
// the Activity Logs page shows when an entry is opened: the facts, what
// changed (before and after), a note, and, for the super admin only, where
// it was done from.

const CHROME_ON_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');

    $this->kpis     = makeCatalog();
    $this->region   = makeRegion('Region I');
    $this->province = makeProvince($this->region, 'Pangasinan', 'small');
    $this->admin    = makeUser('provincial_admin', $this->province);
    $this->super    = makeUser('super_admin');
});
afterEach(fn() => Carbon::setTestNow());

function saveFigures(array $targets = [], array $quarters = [])
{
    $ids = fn(array $byCode) => collect($byCode)->mapWithKeys(fn($v, $code) => [test()->kpis[$code]->id => $v])->all();

    return test()->actingAs(test()->admin)
        ->withHeader('User-Agent', CHROME_ON_WINDOWS)
        ->put('/provincial-kpi/2026', ['targets' => $ids($targets), 'quarters' => collect($quarters)->map($ids)->all()]);
}

function pageLogs($viewer): array
{
    return inertiaProps(test()->actingAs($viewer)->get('/activity-logs')->assertOk())['logs']['data'];
}

describe('recording', function () {
    it('keeps each KPI figure that changed, before and after', function () {
        saveFigures(['core_proposals' => 40], [1 => ['core_proposals' => 12]])->assertSessionHasNoErrors();
        saveFigures(['core_proposals' => 45], [1 => ['core_proposals' => 12]])->assertSessionHasNoErrors();

        [$first, $second] = ActivityLog::orderBy('id')->get()->all();

        expect($first->details['changes'])->toBe([
            ['item' => 'Core proposals', 'field' => 'Target',            'from' => null, 'to' => '40'],
            ['item' => 'Core proposals', 'field' => 'Q1 accomplishment', 'from' => null, 'to' => '12'],
        ])->and($first->details['facts'])->toBe([
            ['label' => 'Province',        'value' => 'Pangasinan'],
            ['label' => 'Year',            'value' => '2026'],
            ['label' => 'Figures changed', 'value' => '2'],
        ]);

        // The quarter was sent again unchanged, so only the target is listed.
        expect($second->details['changes'])->toBe([
            ['item' => 'Core proposals', 'field' => 'Target', 'from' => '40', 'to' => '45'],
        ]);
    });

    it('keeps where it was done from', function () {
        saveFigures(['core_proposals' => 40]);

        $log = ActivityLog::sole();
        expect($log->ip_address)->toBe('127.0.0.1')
            ->and($log->user_agent)->toBe(CHROME_ON_WINDOWS)
            ->and($log->device())->toBe('Chrome on Windows')
            ->and($log->route)->toBe('PUT /provincial-kpi/2026');
    });

    it('keeps the deadlines before and after', function () {
        $this->actingAs($this->super)->put('/kpi-deadlines/2026', ['deadlines' => [1 => '2026-04-15', 2 => '2026-07-15']]);
        $this->actingAs($this->super)->put('/kpi-deadlines/2026', ['deadlines' => [1 => '2026-04-30', 2 => null]]);

        expect(ActivityLog::latest('id')->first()->details['changes'])->toBe([
            ['item' => 'Q1 deadline', 'field' => null, 'from' => '2026-04-15', 'to' => '2026-04-30'],
            ['item' => 'Q2 deadline', 'field' => null, 'from' => '2026-07-15', 'to' => null],
        ]);
    });

    it('keeps a reason\'s old and new text', function () {
        $sales = $this->kpis['core_gross_sales'];
        $this->actingAs($this->admin)->put("/provincial-kpi/2026/reasons/{$sales->id}", ['reason' => 'Two buyers delayed their orders.']);
        $this->actingAs($this->admin)->put("/provincial-kpi/2026/reasons/{$sales->id}", ['reason' => 'Two buyers moved their orders to Q3.']);

        expect(ActivityLog::latest('id')->first()->details['changes'])->toBe([
            ['item' => $sales->name, 'field' => 'Reason', 'from' => 'Two buyers delayed their orders.', 'to' => 'Two buyers moved their orders to Q3.'],
        ]);
    });

    it('keeps a reclassification\'s move and note', function () {
        $this->actingAs($this->super)
            ->put("/classifications/{$this->province->id}", ['tier' => 'medium', 'from_year' => 2026, 'note' => 'Grew past the threshold.'])
            ->assertSessionHasNoErrors();

        $details = ActivityLog::latest('id')->first()->details;
        expect($details['changes'])->toBe([['item' => 'Pangasinan', 'field' => 'Classification', 'from' => 'Small', 'to' => 'Medium']])
            ->and($details['note'])->toBe('Grew past the threshold.');
    });

    it('keeps who a deleted account belonged to', function () {
        $employee = makeUser('employee', $this->province);

        $this->actingAs($this->super)->delete("/users/{$employee->id}")->assertSessionHasNoErrors();

        $facts = collect(ActivityLog::latest('id')->first()->details['facts'])->pluck('value', 'label');
        expect($facts['Role'])->toBe('Employee')
            ->and($facts['Email'])->toBe($employee->email)
            ->and($facts['Province'])->toBe('Pangasinan');
    });
});

describe('the Activity Logs page', function () {
    it('gives each entry its details and who did it', function () {
        saveFigures(['core_proposals' => 40]);

        $log = pageLogs($this->super)[0];
        expect($log['details']['changes'][0])->toMatchArray(['field' => 'Target', 'to' => '40'])
            ->and($log['email'])->toBe($this->admin->email)
            ->and($log['province'])->toBe('Pangasinan')
            ->and($log['region'])->toBe('Region I')
            ->and($log['summary_only'])->toBeFalse();
    });

    it('shows where it was done from to the super admin only', function () {
        saveFigures(['core_proposals' => 40]);

        expect(pageLogs($this->super)[0]['origin'])->toBe([
            'ip_address' => '127.0.0.1',
            'device'     => 'Chrome on Windows',
            'route'      => 'PUT /provincial-kpi/2026',
        ]);
        expect(pageLogs($this->admin)[0]['origin'])->toBeNull();
    });

    it('marks entries written before details were kept', function () {
        ActivityLog::create(['user_id' => $this->admin->id, 'type' => 'update', 'description' => 'An older entry.']);

        expect(pageLogs($this->super)[0])->toMatchArray(['details' => null, 'summary_only' => true]);
    });
});
