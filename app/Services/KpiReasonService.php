<?php

namespace App\Services;

use App\Models\KPI;
use App\Models\KpiReason;
use App\Models\User;
use Illuminate\Validation\ValidationException;

// Reasons: the province's own explanation of a KPI's result for a year
// (ManCom 2026, "show the reason for each KPI result").
//
//   - Optional. The KPI entry screen asks for one when a KPI falls short of
//     its target (KpiInsightService::shortfalls), but never requires it.
//   - Written by the province: its provincial admin or director. Read by the
//     province, its regional director and central office, beside the result
//     on the Performance Insights page.
//   - One per scored KPI and year, rewritten as the year goes on. It closes
//     with the year's reporting: once the targets and every quarter are
//     locked (the Q4 deadline), only a correction that reopens a period
//     reopens it.
//   - It never changes a score.
class KpiReasonService
{
    public const MAX_LENGTH = 1000;

    public function __construct(private KpiEntryService $entries) {}

    // Open while any of the year's reporting is: its targets, or a quarter
    // (including one reopened by an approved correction).
    public function isOpen(int $provinceId, int $year): bool
    {
        if ($this->entries->areTargetsOpen($provinceId, $year)) return true;

        foreach ([1, 2, 3, 4] as $quarter) {
            if ($this->entries->isQuarterOpen($provinceId, $year, $quarter)) return true;
        }
        return false;
    }

    // Saves the reason for a KPI's result; an empty one removes it.
    public function save(int $provinceId, int $year, KPI $kpi, ?string $reason, User $by): ?KpiReason
    {
        if (!$kpi->is_scored) {
            throw ValidationException::withMessages(['reason' => 'Reasons are for scored KPIs only.']);
        }
        if (!$this->isOpen($provinceId, $year)) {
            throw ValidationException::withMessages(['reason' => "{$year} reporting is closed, so its reasons are locked. Request a correction to reopen a period."]);
        }

        $reason = trim((string) $reason);
        $key    = ['province_id' => $provinceId, 'kpi_id' => $kpi->id, 'year' => $year];

        if ($reason === '') {
            KpiReason::where($key)->delete();
            return null;
        }

        return KpiReason::updateOrCreate($key, ['reason' => $reason, 'written_by' => $by->id]);
    }

    // kpi_id => { reason, by, at } for a province's year.
    public static function reasonsFor(int $provinceId, int $year): array
    {
        return KpiReason::with('writer.profile')
            ->where('province_id', $provinceId)->where('year', $year)->get()
            ->mapWithKeys(fn(KpiReason $r) => [$r->kpi_id => [
                'reason' => $r->reason,
                'by'     => $r->writer?->displayName(),
                'at'     => $r->updated_at->toIso8601String(),
            ]])->all();
    }
}
