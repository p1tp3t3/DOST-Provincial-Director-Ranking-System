<?php

namespace App\Http\Controllers\Modules;

use App\Helpers\ActivityLogHelper;
use App\Http\Controllers\Controller;
use App\Models\KPI;
use App\Models\KpiReason;
use App\Models\Province;
use App\Services\KpiReasonService;
use Illuminate\Http\Request;

// The provincial admin or director writing their province's reason for a
// KPI's result, from the KPI entry screen. See KpiReasonService.
class KpiReasonController extends Controller
{
    public function __construct(private KpiReasonService $reasons) {}

    public function save(Request $request, int $year, KPI $kpi)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:' . KpiReasonService::MAX_LENGTH],
        ]);
        $provinceId = $request->user()->province_id ?? abort(403, 'Your account is not assigned to a province.');

        $before = KpiReason::where(['province_id' => $provinceId, 'kpi_id' => $kpi->id, 'year' => $year])->value('reason');
        $saved  = $this->reasons->save($provinceId, $year, $kpi, $data['reason'] ?? null, $request->user());

        ActivityLogHelper::kpiReason($saved ? 'wrote' : 'removed', Province::find($provinceId)->name, $year, $kpi->name, $before, $saved?->reason);

        return back()->with('success', $saved ? "Reason saved for {$kpi->name}." : "Reason removed for {$kpi->name}.");
    }
}
