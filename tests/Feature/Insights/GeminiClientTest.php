<?php

use App\Services\Ai\GeminiClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The Gemini API call behind the AI recommendations, answered by Http::fake():
// what is sent, and how each kind of answer is read. Nothing leaves the machine.

const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent';

function gemini(): GeminiClient
{
    return new GeminiClient('test-key', 'gemini-3.5-flash-lite');
}

function geminiAnswer(array $parts, string $finishReason = 'STOP'): array
{
    return [
        'candidates'    => [['content' => ['role' => 'model', 'parts' => $parts], 'finishReason' => $finishReason]],
        'modelVersion'  => 'gemini-3.5-flash-lite-001',
        'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
    ];
}

beforeEach(fn() => Http::preventStrayRequests());

it('asks for JSON that follows the schema, and reads it', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([['text' => '{"summary":"Fine.","recommendations":[]}']]))]);
    $schema = ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary'], 'additionalProperties' => false];

    expect(gemini()->json('You advise.', 'The results.', $schema))
        ->toBe(['data' => ['summary' => 'Fine.', 'recommendations' => []], 'model' => 'gemini-3.5-flash-lite-001']);

    Http::assertSent(fn(Request $r) => $r->url() === GEMINI_URL
        && $r->header('x-goog-api-key') === ['test-key']
        && $r['systemInstruction'] === ['parts' => [['text' => 'You advise.']]]
        && $r['contents'] === [['role' => 'user', 'parts' => [['text' => 'The results.']]]]
        && $r['generationConfig']['responseMimeType'] === 'application/json'
        && $r['generationConfig']['responseJsonSchema'] === $schema);
});

it('leaves out the thinking the model shows', function () {
    Http::fake([GEMINI_URL => Http::response(geminiAnswer([
        ['text' => 'Let me weigh the KPIs first.', 'thought' => true],
        ['text' => '{"summary":"Fine."}'],
    ]))]);

    expect(gemini()->json('s', 'p', [])['data'])->toBe(['summary' => 'Fine.']);
});

it('turns each kind of failure into a message for the page', function ($response, string $message) {
    Http::fake([GEMINI_URL => $response]);

    expect(fn() => gemini()->json('s', 'p', []))->toThrow(RuntimeException::class, $message);
})->with([
    'free quota used up' => [fn() => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429), 'The Gemini quota is used up for now.'],
    'a bad key'          => [fn() => Http::response(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED']], 403), 'The Gemini API key was refused.'],
    'an unknown model'   => [fn() => Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND']], 404), 'The Gemini model set in GEMINI_MODEL was not found.'],
    'a server error'     => [fn() => Http::response(['error' => ['code' => 500]], 500), "The AI service couldn't be reached."],
    'a blocked prompt'   => [fn() => Http::response(['promptFeedback' => ['blockReason' => 'SAFETY']]), 'The AI service declined to answer.'],
    'a safety stop'      => [fn() => Http::response(geminiAnswer([], 'SAFETY')), 'The AI service declined to answer.'],
    'a cut-off answer'   => [fn() => Http::response(geminiAnswer([['text' => '{"summ']], 'MAX_TOKENS')), 'The AI answer was cut off.'],
    'not JSON'           => [fn() => Http::response(geminiAnswer([['text' => 'Sorry.']])), "The AI answer couldn't be read."],
    'no connection'      => [fn() => throw new Illuminate\Http\Client\ConnectionException('timed out'), "The AI service couldn't be reached."],
]);

it('refuses to run without a key', function () {
    expect(fn() => (new GeminiClient(null, 'gemini-3.5-flash-lite'))->json('s', 'p', []))
        ->toThrow(RuntimeException::class, 'No Gemini API key is set.');
    Http::assertNothingSent();
});
