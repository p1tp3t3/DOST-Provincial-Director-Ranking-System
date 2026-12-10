<?php

namespace App\Providers;

use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The AI model behind the AI recommendations: Gemini or Claude, as
        // config/services.php → ai.provider says.
        $this->app->bind(\App\Services\Ai\AiClient::class, fn() => config('services.ai.provider') === 'anthropic'
            ? new \App\Services\Ai\ClaudeClient(config('services.anthropic.key'), config('services.anthropic.model'))
            : new \App\Services\Ai\GeminiClient(config('services.gemini.key'), config('services.gemini.model')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
    }
}
