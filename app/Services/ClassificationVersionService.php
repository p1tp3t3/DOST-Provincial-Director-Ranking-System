<?php

namespace App\Services;

use App\Helpers\ActivityLogHelper;
use App\Models\ClassificationVersion;
use App\Models\Province;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Saved versions of the province classification, like the KPI catalog's
// versions. A version records which classification every province is in going
// forward. "Default classification", the one in use when versions were
// introduced, is always there and can't be deleted.
//
// Restoring a version moves each province that differs, from a chosen year on,
// exactly as moving it by hand would (ProvinceClassificationService::moveMany):
// earlier years keep the classification they were ranked under. A province
// added after the version was saved keeps its classification.
class ClassificationVersionService
{
    public function __construct(private ProvinceClassificationService $classifications) {}

    // Newest first, the default on top: each with its counts per
    // classification and how many provinces differ from now.
    public function list(): array
    {
        ClassificationVersion::ensureDefault();
        $current = DB::table('provinces')->pluck('category', 'id')->all();

        return ClassificationVersion::with('creator.profile')
            ->orderByDesc('is_baseline')->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(function (ClassificationVersion $version) use ($current) {
                $tiers  = $version->tiers();
                $counts = array_count_values($tiers);

                return [
                    'id'          => $version->id,
                    'label'       => $version->label,
                    'note'        => $version->note,
                    'is_baseline' => $version->is_baseline,
                    'counts'      => collect(Province::TIERS)->mapWithKeys(fn($t) => [$t => $counts[$t] ?? 0])->all(),
                    // Provinces in another classification now, and provinces added since.
                    'differs'     => count(array_filter($tiers, fn($tier, $id) => ($current[$id] ?? null) !== $tier, ARRAY_FILTER_USE_BOTH)),
                    'missing'     => count(array_diff_key($current, $tiers)),
                    'created_by'  => $version->creator?->displayName(),
                    'created_at'  => $version->created_at?->toIso8601String(),
                ];
            })->values()->all();
    }

    // Saves every province's classification going forward under $label.
    public function save(string $label, ?string $note, User $by): ClassificationVersion
    {
        ClassificationVersion::ensureDefault();

        $version = ClassificationVersion::create([
            'label'       => trim($label),
            'note'        => filled($note) ? trim($note) : null,
            'payload'     => ClassificationVersion::capture(),
            'is_baseline' => false,
            'created_by'  => $by->id,
        ]);
        ActivityLogHelper::classificationVersion('saved', $version->label);

        return $version;
    }

    // What restoring $version from $fromYear would do (see
    // ProvinceClassificationService::previewMany), plus the provinces it
    // doesn't cover, which keep their classification.
    public function preview(ClassificationVersion $version, int $fromYear): array
    {
        $tiers = $this->tiers($version);

        return $this->classifications->previewMany($tiers, $fromYear) + [
            'missing' => Province::whereNotIn('id', array_keys($tiers))->orderBy('name')->pluck('name')->all(),
        ];
    }

    // Moves every province that differs from $version, from $fromYear on.
    // Returns the provinces moved: [{id, name, was, tier}].
    public function restore(ClassificationVersion $version, int $fromYear, User $by): array
    {
        $moved = $this->classifications->moveMany(
            $this->tiers($version), $fromYear, $by, "Restored the version \"{$version->label}\""
        );
        if (!$moved) {
            throw ValidationException::withMessages([
                'version' => "Every province is already as in \"{$version->label}\" from {$fromYear} on.",
            ]);
        }

        ActivityLogHelper::classificationVersion('restored', $version->label, $fromYear, $moved);
        return $moved;
    }

    public function delete(ClassificationVersion $version): void
    {
        if ($version->is_baseline) {
            throw ValidationException::withMessages(['version' => "The default classification can't be deleted."]);
        }

        $version->delete();
        ActivityLogHelper::classificationVersion('deleted', $version->label);
    }

    private function tiers(ClassificationVersion $version): array
    {
        $tiers = $version->tiers();
        if (!$tiers) {
            throw ValidationException::withMessages(['version' => "That saved version is damaged and can't be restored."]);
        }
        return $tiers;
    }
}
