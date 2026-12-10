<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

// Anthropic's Claude API, one of the two models the AI recommendations can
// use (see AiClient). Configured in config/services.php under 'anthropic'.
class ClaudeClient implements AiClient
{
    public function __construct(
        #[\SensitiveParameter] private ?string $apiKey,
        private string $model,
        // The HTTP client underneath; tests pass one that answers from a script.
        private ?GuzzleClient $http = null,
    ) {}

    public function label(): string
    {
        return "Anthropic's Claude";
    }

    public function json(string $system, string $prompt, array $schema): array
    {
        if (!$this->apiKey) throw new RuntimeException('No Anthropic API key is set.');

        $client = new Client(apiKey: $this->apiKey, requestOptions: [
            // The queue hands a job to another worker after 90 seconds
            // (config/queue.php retry_after), so one call must finish well
            // inside that: a time limit, and no automatic retry. A failure is
            // shown on the page and can be tried again by hand.
            'transporter' => $this->http ?? new GuzzleClient(['timeout' => 75.0]),
            'maxRetries'  => 0,
        ]);

        try {
            $message = $client->messages->create(
                model: $this->model,
                maxTokens: 16000,
                system: $system,
                messages: [['role' => 'user', 'content' => $prompt]],
                // Low effort keeps the answer quick: the figures arrive already
                // worked out (closest wins, pace), so little reasoning is left.
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
            );
        } catch (AnthropicException $e) {
            report($e);
            throw new RuntimeException("The AI service couldn't be reached. Try again later.", 0, $e);
        }

        if ($message->stopReason === 'refusal')    throw new RuntimeException('The AI service declined to answer.');
        if ($message->stopReason === 'max_tokens') throw new RuntimeException('The AI answer was cut off.');

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) return ['data' => $data, 'model' => $message->model];
                break;
            }
        }
        throw new RuntimeException("The AI answer couldn't be read.");
    }
}
