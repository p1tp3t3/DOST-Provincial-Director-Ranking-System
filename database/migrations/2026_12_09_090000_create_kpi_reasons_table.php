<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The province's explanation of a KPI's result for a year (ManCom 2026:
        // "show the reason for each KPI result"). Optional: the entry screen asks
        // for one when a KPI falls short, and the provincial admin or director
        // writes it. One per KPI and year, updated as the year goes on, and
        // closed with the year's reporting (see KpiReasonService). It never
        // changes a score.
        Schema::create('kpi_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->cascadeOnDelete();
            $table->foreignId('kpi_id')->constrained('kpis')->cascadeOnDelete();
            $table->year('year');
            $table->text('reason');
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['province_id', 'kpi_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_reasons');
    }
};
