<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

// Google's Gemini API (generateContent, REST), one of the two models the AI
// recommendations can use (see AiClient). Configured in config/services.php
// under 'gemini'. Tests answer it with Http::fake().
//
// The request follows Google's API reference: the key in x-goog-api-key, and
// JSON output asked for with generationConfig.responseMimeType and
// responseJsonSchema.
class GeminiClient implements AiClient
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    // The answer's finish reasons that mean the model stopped on purpose
    // rather than finishing (safety filters, recitation and the like).
    private const DECLINED = ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'LANGUAGE', 'OTHER'];

    public function __construct(
        #[\SensitiveParameter] private ?string $apiKey,
        private string $model,
    ) {}

    public function label(): string
    {
        return "Google's Gemini";
    }

    public function json(string $system, string $prompt, array $schema): array
    {
        if (!$this->apiKey) throw new RuntimeException('No Gemini API key is set.');

        try {
            // The queue hands a job to another worker after 90 seconds
            // (config/queue.php retry_after), so one call must finish well
            // inside that, and isn't retried. A failure is shown on the page
            // and can be tried again by hand.
            $response = Http::timeout(75)
                ->withHeaders(['x-goog-api-key' => $this->apiKey])
                ->post(sprintf(self::ENDPOINT, rawurlencode($this->model)), [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents'          => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                    'generationConfig'  => [
                        'responseMimeType'   => 'application/json',
                        'responseJsonSchema' => $schema,
                        'maxOutputTokens'    => 16000,
                    ],
                ]);
        } catch (ConnectionException $e) {
            report($e);
            throw new RuntimeException("The AI service couldn't be reached. Try again later.", 0, $e);
        }

        if ($response->failed()) {
            report(new RuntimeException("Gemini API {$response->status()}: " . mb_substr($response->body(), 0, 500)));
            throw new RuntimeException(match ($response->status()) {
                429      => 'The Gemini quota is used up for now. Try again later.',
                400      => 'The Gemini API rejected the request. Check the model name set in GEMINI_MODEL.',
                401, 403 => 'The Gemini API key was refused.',
                404      => 'The Gemini model set in GEMINI_MODEL was not found.',
                default  => "The AI service couldn't be reached. Try again later.",
            });
        }

        if ($response->json('promptFeedback.blockReason')) {
            throw new RuntimeException('The AI service declined to answer.');
        }

        $candidate = $response->json('candidates.0') ?? [];
        $reason    = $candidate['finishReason'] ?? null;
        if ($reason === 'MAX_TOKENS')                  throw new RuntimeException('The AI answer was cut off.');
        if (in_array($reason, self::DECLINED, true))   throw new RuntimeException('The AI service declined to answer.');

        // The answer's text, leaving out any thinking the model shows.
        $text = collect($candidate['content']['parts'] ?? [])
            ->reject(fn($part) => $part['thought'] ?? false)
            ->pluck('text')->filter()->implode('');

        $data = json_decode($text, true);
        if (!is_array($data)) throw new RuntimeException("The AI answer couldn't be read.");

        return ['data' => $data, 'model' => $response->json('modelVersion') ?? $this->model];
    }
}
