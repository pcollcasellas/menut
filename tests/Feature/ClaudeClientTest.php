<?php

namespace Tests\Feature;

use App\Services\Ai\AiException;
use App\Services\Ai\ClaudeClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClaudeClientTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test-key', 'services.anthropic.model' => 'claude-opus-5-6']);
    }

    public function test_sends_the_document_and_schema_and_returns_the_decoded_response(): void
    {
        $client = $this->clientReturning($this->message('{"days":[]}'));

        $result = $client->structured(
            'Instruccions',
            [['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => 'UERG']]],
            ['type' => 'object'],
        );

        $this->assertSame(['days' => []], $result);
        $request = $this->history[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $this->assertSame('claude-opus-5-6', $body['model']);
        $this->assertSame('application/pdf', $body['messages'][0]['content'][0]['source']['media_type']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
    }

    #[DataProvider('failures')]
    public function test_failures_become_readable_messages(Response $response, string $expected): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessage($expected);

        $this->clientReturning($response)->structured('x', [['type' => 'text', 'text' => 'x']], ['type' => 'object']);
    }

    /**
     * @return array<string, array{Response, string}>
     */
    public static function failures(): array
    {
        $error = fn (int $status, string $type, string $message) => new Response($status, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'error', 'error' => ['type' => $type, 'message' => $message],
        ]));

        return [
            'invalid key' => [$error(401, 'authentication_error', 'invalid x-api-key'), 'no és vàlida'],
            'rate limit' => [$error(429, 'rate_limit_error', 'slow down'), 'límit d\'ús'],
            'no credit' => [$error(400, 'invalid_request_error', 'Your credit balance is too low'), 'no té saldo'],
            'server error' => [$error(500, 'api_error', 'boom'), 'ha retornat un error'],
            'truncated' => [self::message('{"da', 'max_tokens'), 'no ha pogut completar'],
            'invalid json' => [self::message('hola'), 'no s\'ha pogut interpretar'],
        ];
    }

    public function test_requires_an_api_key(): void
    {
        config(['services.anthropic.key' => null]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('Falta configurar');

        (new ClaudeClient)->structured('x', [], []);
    }

    private function clientReturning(Response $response): ClaudeClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($this->history));

        return new ClaudeClient(new Client(['handler' => $stack, 'http_errors' => false]));
    }

    private static function message(string $text, string $stopReason = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-6',
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]));
    }
}
