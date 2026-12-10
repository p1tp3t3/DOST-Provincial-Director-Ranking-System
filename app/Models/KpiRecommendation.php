<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// The AI-written recommendations for a province's year. See KpiRecommendationService.
class KpiRecommendation extends Model
{
    public const PENDING = 'pending';
    public const READY   = 'ready';
    public const FAILED  = 'failed';

    protected $fillable = [
        'province_id', 'year', 'status', 'input_hash', 'summary', 'items',
        'model', 'error', 'requested_by', 'generated_at',
    ];

    protected $casts = [
        'year'         => 'integer',
        'items'        => 'array',
        'generated_at' => 'datetime',
    ];
}
