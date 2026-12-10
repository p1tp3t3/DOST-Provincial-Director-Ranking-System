<?php

use App\Helpers\ActivityLogHelper;
use App\Models\ActivityLog;
use Illuminate\Support\Facades\View;

// The report pages count log-ins and log-outs, which the log stores as
// 'log in' and 'log out' while the reports name them 'login' and 'logout'.

beforeEach(function () {
    $this->region   = makeRegion('Region I');
    $this->province = makeProvince($this->region, 'Pangasinan');
    $this->super    = makeUser('super_admin');
    $this->admin    = makeUser('provincial_admin', $this->province);

    // The provincial admin logs in twice and out once, and changes something.
    $this->actingAs($this->admin);
    ActivityLogHelper::login();
    ActivityLogHelper::logout();
    ActivityLogHelper::login();
    ActivityLogHelper::updateProvince('Pangasinan');
});

it('counts log-ins and log-outs on every report page', function ($role, $url) {
    $viewer = match ($role) {
        'super_admin'         => $this->super,
        'provincial_admin'    => $this->admin,
        'regional_director'   => makeUser($role, null, $this->region),
        'provincial_director' => makeUser($role, $this->province),
        default               => makeUser($role),
    };

    $props = inertiaProps($this->actingAs($viewer)->get($url)->assertOk());

    expect($props['log_stats'])->toMatchArray(['login' => 2, 'logout' => 1, 'update' => 1])
        ->and(collect($props['recent_logs'])->pluck('type')->unique()->sort()->values()->all())->toBe(['login', 'logout', 'update']);
})->with([
    ['super_admin',       '/super-admin-report'],
    ['sub_admin',         '/sub-admin-report'],
    ['regional_director', '/regional-director-report'],
    ['provincial_admin',  '/provincial-admin-report'],
    ['provincial_director', '/provincial-director-report'],
]);

it('filters the activity log report by log-ins', function () {
    $logs = null;
    View::composer('reports.activity-logs-report', function ($view) use (&$logs) { $logs = $view->getData()['logs']; });

    $this->actingAs($this->super)->get('/activity-logs/report?date_from=2000-01-01&date_to=2100-01-01&type=log+in')->assertOk();

    expect(collect($logs)->pluck('type')->all())->toBe(['login', 'login']);

    expect(ActivityLog::storedTypes('log in'))->toEqualCanonicalizing(['login', 'log in'])
        ->and(ActivityLog::storedTypes('login'))->toEqualCanonicalizing(['login', 'log in'])
        ->and(ActivityLog::storedTypes('update'))->toBe(['update']);
});
