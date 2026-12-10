<?php

namespace App\Http\Controllers\Modules;

use App\Helpers\ActivityLogHelper;
use App\Http\Controllers\Controller;
use App\Models\KPICategory;
use App\Models\Province;
use App\Models\Region;
use App\Services\KpiInsightService;
use App\Services\KpiRecommendationService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

// The Performance Insights page: what a province's KPI results say, KPI by
// KPI, and the AI recommendations written from them. The provincial admin and
// director see their own province; central office (super admin, sub admin)
// any province, and a regional director the provinces in their region. See
// KpiInsightService and KpiRecommendationService.
class KpiInsightController extends Controller
{
    public function __construct(
        private KpiInsightService $insights,
        private KpiRecommendationService $recommendations,
    ) {}

    public function own(?int $year = null)
    {
        return $this->page($this->ownProvinceId(), $year, '/insights', null);
    }

    public function province(string $id, ?int $year = null)
    {
        return $this->page($this->provinceIdFrom($id), $year, "/insights/province/{$id}", "/province-directories/{$id}");
    }

    // Asks for the year's AI recommendations; they're written in the background.
    public function recommendOwn(Request $request, int $year)
    {
        return $this->recommend($request, $this->ownProvinceId(), $year);
    }

    public function recommendProvince(Request $request, string $id, int $year)
    {
        return $this->recommend($request, $this->provinceIdFrom($id), $year);
    }

    // ── Shared ────────────────────────────────────────────────────────────

    private function ownProvinceId(): int
    {
        return auth()->user()->province_id ?? abort(403, 'Your account is not assigned to a province.');
    }

    // The province in the link is encrypted; a damaged link is "not found". A
    // regional director only opens the provinces in their region.
    private function provinceIdFrom(string $id): int
    {
        try {
            $provinceId = (int) Crypt::decrypt($id);
        } catch (DecryptException) {
            abort(404);
        }

        if (auth()->user()->role === 'regional_director') {
            $inRegion = Region::with('provinces')->find(auth()->user()->region_id)
                ?->provinces->pluck('id')->contains($provinceId);
            abort_unless($inRegion, 403);
        }

        return $provinceId;
    }

    private function recommend(Request $request, int $provinceId, int $year)
    {
        $province = Province::findOrFail($provinceId);
        $this->recommendations->request($provinceId, $year, $request->user());
        ActivityLogHelper::aiRecommendations($province->name, $year, ucfirst((string) config('services.ai.provider')));

        return back()->with('success', 'Writing the recommendations. They appear here in a minute or so.');
    }

    private function page(int $provinceId, ?int $year, string $baseUrl, ?string $backUrl)
    {
        $province = Province::with('region')->findOrFail($provinceId);
        $years    = $this->insights->years($provinceId);
        $year   ??= $this->insights->defaultYear($provinceId);
        $insights = $this->insights->forProvince($provinceId, $year);

        return inertia('Kpi/Insights', [
            'province'   => [
                'name'     => $province->name,
                // Its classification in the year shown, not today's.
                'category' => $province->tierIn($year),
                'region'   => $province->region?->name,
            ],
            'year'       => $year,
            'years'      => $years,
            'base_url'   => $baseUrl,
            'back_url'   => $backUrl,
            'categories' => collect(KPICategory::catalog())->map(fn($c) => [
                'code' => $c['code'], 'name' => $c['name'], 'weight' => $c['weight'],
            ])->values(),
            'insights'   => $insights,
            // See KpiRecommendationService::present.
            'recommendations' => $this->recommendations->present($provinceId, $year, $insights),
        ]);
    }
}
