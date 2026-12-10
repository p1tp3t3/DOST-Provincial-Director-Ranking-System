<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // AI-written recommendations for a province's year, from its KPI results
        // and reasons (ManCom 2026: "show recommendations, based on the KPI
        // results, for the PD to improve performance"). One current set per
        // province and year; generating again replaces it. See
        // KpiRecommendationService.
        Schema::create('kpi_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->cascadeOnDelete();
            $table->year('year');
            $table->string('status', 16);            // pending · ready · failed
            // Fingerprint of what was sent, so the page can tell when the
            // figures or reasons have changed since.
            $table->string('input_hash', 64)->nullable();
            $table->text('summary')->nullable();
            $table->json('items')->nullable();       // [{ title, kpis, action, rationale, priority }]
            $table->string('model', 64)->nullable();
            $table->string('error')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();

            $table->unique(['province_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_recommendations');
    }
};
