<?php

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Province;
use App\Services\ClassificationVersionService;
use App\Services\ProvinceClassificationService;
use App\Services\RankingRelease;
use Illuminate\Http\Request;

// Super admin: which classification each province is ranked in, and moving a
// province to another one from a chosen year on. See
// ProvinceClassificationService.
class ProvinceClassificationController extends Controller
{
    public function __construct(
        private ProvinceClassificationService $classifications,
        private ClassificationVersionService $versions,
        private RankingRelease $release,
    ) {}

    public function index(Request $request)
    {
        $years = $this->classifications->years();
        $year  = (int) $request->query('year', (int) now()->year);
        if (!in_array($year, $years, true)) $year = $years[0];

        return inertia('Admin/Classification/Main', [
            'year'      => $year,
            'years'     => $years,
            'released'  => array_values(array_filter($years, fn($y) => $this->release->isReleased($y))),
            'tiers'     => Province::TIERS,
            'provinces' => $this->classifications->board($year),
            'recent'    => $this->classifications->recentMoves(),
            // Saved versions, the default first (ClassificationVersionService::list).
            'versions'  => $this->versions->list(),
            'min_for_groups' => (int) config('ranking.min_group_size_for_buckets', 5),
        ]);
    }

    public function preview(Request $request, Province $province)
    {
        $data = $request->validate([
            'tier'      => ['required', 'string'],
            'from_year' => ['required', 'integer'],
        ]);

        return response()->json(
            $this->classifications->preview($province, $data['tier'], (int) $data['from_year'])
        );
    }

    public function update(Request $request, Province $province)
    {
        $data = $request->validate([
            'tier'      => ['required', 'string'],
            'from_year' => ['required', 'integer'],
            'note'      => ['nullable', 'string', 'max:500'],
        ]);

        $this->classifications->move($province, $data['tier'], (int) $data['from_year'], $request->user(), $data['note'] ?? null);

        $tier = ucfirst($data['tier']);
        return back()->with('success', "{$province->name} is ranked among {$tier} provinces from {$data['from_year']} on.");
    }
}
