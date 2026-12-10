<?php

use App\Services\Ai\ClaudeClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

// The real Anthropic SDK call behind the AI recommendations, run against
// scripted HTTP answers: what is sent, and how each kind of answer is read.
// Nothing leaves the machine.

function scriptedClaude(array $responses, array &$sent): ClaudeClient
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));

    return new ClaudeClient('test-key', 'claude-opus-5-5', new GuzzleClient(['handler' => $stack]));
}

function claudeMessage(array $content, string $stopReason = 'end_turn'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => $content, 'stop_reason' => $stopReason, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
    ]));
}

it('sends a structured-output request and reads the JSON answer', function () {
    $sent   = [];
    $claude = scriptedClaude([claudeMessage([['type' => 'text', 'text' => '{"summary":"Fine.","recommendations":[]}']])], $sent);
    $schema = ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary'], 'additionalProperties' => false];

    $answer = $claude->json('You advise.', 'The results.', $schema);

    expect($answer)->toBe(['data' => ['summary' => 'Fine.', 'recommendations' => []], 'model' => 'claude-opus-5-5']);

    $request = $sent[0]['request'];
    $body    = json_decode((string) $request->getBody(), true);
    expect((string) $request->getUri())->toEndWith('/v1/messages')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and($body)->toMatchArray([
            'model'      => 'claude-opus-5-5',
            'max_tokens' => 16000,
            'system'     => 'You advise.',
            'messages'   => [['role' => 'user', 'content' => 'The results.']],
        ])
        ->and($body['output_config'])->toBe(['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]]);
});

it('reads past the thinking to the answer', function () {
    $sent   = [];
    $claude = scriptedClaude([claudeMessage([
        ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
        ['type' => 'text', 'text' => '{"summary":"Fine."}'],
    ])], $sent);

    expect($claude->json('s', 'p', [])['data'])->toBe(['summary' => 'Fine.']);
});

it('turns each kind of failure into a message for the page', function (Response $response, string $message) {
    $sent = [];
    expect(fn() => scriptedClaude([$response], $sent)->json('s', 'p', []))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'a refusal'          => [claudeMessage([], 'refusal'), 'The AI service declined to answer.'],
    'a cut-off answer'   => [claudeMessage([['type' => 'text', 'text' => '{"summ']], 'max_tokens'), 'The AI answer was cut off.'],
    'not JSON'           => [claudeMessage([['type' => 'text', 'text' => 'Sorry.']]), "The AI answer couldn't be read."],
    'a server error'     => [new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"boom"}}'), "The AI service couldn't be reached."],
    'a bad key'          => [new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'), "The AI service couldn't be reached."],
]);

it('refuses to run without a key', function () {
    expect(fn() => (new ClaudeClient(null, 'claude-opus-5-5'))->json('s', 'p', []))
        ->toThrow(RuntimeException::class, 'No Anthropic API key is set.');
});
