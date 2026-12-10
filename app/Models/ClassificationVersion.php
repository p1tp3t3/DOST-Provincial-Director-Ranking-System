<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

// A saved version of the province classification: which classification every
// province was in (going forward) when it was saved. The baseline, "Default
// classification", is the one in use when versions were introduced and can't
// be deleted. See ClassificationVersionService.
class ClassificationVersion extends Model
{
    public const DEFAULT_LABEL = 'Default classification';

    protected $fillable = ['label', 'note', 'payload', 'is_baseline', 'created_by'];

    protected $casts = [
        'payload'     => 'array',
        'is_baseline' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Every province's classification going forward, in the payload's shape.
    public static function capture(): array
    {
        return [
            'version'   => 1,
            'provinces' => DB::table('provinces')->orderBy('name')->get(['id', 'name', 'category'])
                ->map(fn($p) => ['id' => (int) $p->id, 'name' => $p->name, 'tier' => $p->category])
                ->values()->all(),
        ];
    }

    // Saves the classification in use as the default, once. Nothing to save
    // while there are no provinces (a fresh database before seeding).
    public static function ensureDefault(): void
    {
        if (DB::table('classification_versions')->where('is_baseline', true)->exists()) return;
        if (!DB::table('provinces')->exists()) return;

        $payload = self::capture();
        $counts  = collect($payload['provinces'])->countBy('tier');

        self::create([
            'label'       => self::DEFAULT_LABEL,
            'note'        => 'The classification in use when versions were introduced: '
                . collect(Province::TIERS)->map(fn($t) => ($counts[$t] ?? 0) . ' ' . ucfirst($t))->join(', ') . '.',
            'payload'     => $payload,
            'is_baseline' => true,
        ]);
    }

    // province_id => tier, for the provinces that still exist.
    public function tiers(): array
    {
        $existing = DB::table('provinces')->pluck('id')->flip();

        return collect($this->payload['provinces'] ?? [])
            ->filter(fn($p) => isset($p['id'], $p['tier']) && isset($existing[$p['id']]) && in_array($p['tier'], Province::TIERS, true))
            ->mapWithKeys(fn($p) => [(int) $p['id'] => $p['tier']])
            ->all();
    }
}
