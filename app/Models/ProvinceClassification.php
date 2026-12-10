<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

// One period of a province's classification: `category` from `effective_year`
// on, until the province's next row. effective_year ORIGINAL (0) is the
// classification it had before its first move. A province with no rows has
// never moved, and provinces.category applies to every year; once it has
// rows, provinces.category holds its latest one (the classification going
// forward). Moves are made by ProvinceClassificationService.
class ProvinceClassification extends Model
{
    public const ORIGINAL = 0;

    protected $fillable = ['province_id', 'effective_year', 'category', 'changed_by', 'note'];

    protected $casts = [
        'effective_year' => 'integer',
    ];

    public function province()
    {
        return $this->belongsTo(Province::class);
    }

    public function changer()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    // Every province's classification in $year: province_id => tier.
    public static function tiersFor(int $year): array
    {
        $tiers = DB::table('provinces')->pluck('category', 'id')->all();

        $rows = DB::table('province_classifications')
            ->where('effective_year', '<=', $year)
            ->orderBy('effective_year')
            ->get(['province_id', 'category']);
        foreach ($rows as $row) {
            $tiers[$row->province_id] = $row->category; // a later period wins
        }

        return $tiers;
    }

    // One province's classification in $year.
    public static function tierOf(int $provinceId, int $year): ?string
    {
        return self::where('province_id', $provinceId)
            ->where('effective_year', '<=', $year)
            ->orderByDesc('effective_year')
            ->value('category')
            ?? Province::whereKey($provinceId)->value('category');
    }
}
