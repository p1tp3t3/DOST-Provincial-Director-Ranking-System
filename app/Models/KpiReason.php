<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

// A province's explanation of one KPI's result for a year. See KpiReasonService.
class KpiReason extends Model
{
    protected $fillable = ['province_id', 'kpi_id', 'year', 'reason', 'written_by'];

    protected $casts = [
        'year' => 'integer',
    ];

    public function writer()
    {
        return $this->belongsTo(User::class, 'written_by');
    }
}
