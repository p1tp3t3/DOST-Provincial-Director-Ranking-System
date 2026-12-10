<?php

namespace App\Jobs;

use App\Models\KpiRecommendation;
use App\Services\Ai\AiClient;
use App\Services\KpiRecommendationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

// Writes a province's AI recommendations (KpiRecommendationService). Each
// attempt is a paid call or uses up free quota, so it runs once: a failure shows on the insights
// page, where it can be asked for again.
class GenerateKpiRecommendations implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Inside the queue's 90-second retry_after, so no second worker picks it
    // up while the first is still waiting on the answer.
    public int $timeout = 85;
    public bool $failOnTimeout = true;

    public function __construct(public int $recommendationId) {}

    public function handle(KpiRecommendationService $service, AiClient $ai): void
    {
        $row = KpiRecommendation::find($this->recommendationId);
        if (!$row || $row->status !== KpiRecommendation::PENDING) return;

        $service->generate($row, $ai);
    }

    public function failed(?Throwable $e): void
    {
        KpiRecommendation::whereKey($this->recommendationId)
            ->where('status', KpiRecommendation::PENDING)
            ->update(['status' => KpiRecommendation::FAILED, 'error' => "The recommendations couldn't be written. Try again."]);
    }
}
