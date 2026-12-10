<?php

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\ClassificationVersion;
use App\Services\ClassificationVersionService;
use Illuminate\Http\Request;

// Super admin: saved versions of the province classification, on the Province
// Classification page. See ClassificationVersionService.
class ClassificationVersionController extends Controller
{
    public function __construct(private ClassificationVersionService $versions) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'note'  => ['nullable', 'string', 'max:1000'],
        ]);

        $version = $this->versions->save($data['label'], $data['note'] ?? null, $request->user());

        return back()->with('success', "Saved the current classification as \"{$version->label}\".");
    }

    public function preview(Request $request, ClassificationVersion $version)
    {
        $data = $request->validate(['from_year' => ['required', 'integer']]);

        return response()->json($this->versions->preview($version, (int) $data['from_year']));
    }

    public function restore(Request $request, ClassificationVersion $version)
    {
        $data  = $request->validate(['from_year' => ['required', 'integer']]);
        $moved = $this->versions->restore($version, (int) $data['from_year'], $request->user());

        $count = count($moved);
        return back()->with('success', "Restored \"{$version->label}\" from {$data['from_year']} on: {$count} "
            . ($count === 1 ? 'province' : 'provinces') . ' moved.');
    }

    public function destroy(ClassificationVersion $version)
    {
        $this->versions->delete($version);

        return back()->with('success', "Deleted the version \"{$version->label}\".");
    }
}
