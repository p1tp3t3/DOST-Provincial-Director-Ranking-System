<?php

namespace App\Services\Ai;

// An AI model that answers with JSON, for the AI recommendations
// (KpiRecommendationService). Which one is used is set in config/services.php
// under 'ai.provider': Google's Gemini (GeminiClient) or Anthropic's Claude
// (ClaudeClient). Tests stand in a fake.
interface AiClient
{
    // Asks for JSON matching $schema.
    // Returns ['data' => the decoded object, 'model' => the model that answered].
    // Throws a RuntimeException with a message fit to show on the page.
    public function json(string $system, string $prompt, array $schema): array;

    // Who receives what is sent, for the page: "Google's Gemini".
    public function label(): string;
}
