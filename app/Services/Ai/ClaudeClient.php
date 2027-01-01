<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;

class ClaudeClient
{
    public function __construct(private ?ClientInterface $transporter = null) {}

    public static function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * Ask Claude for a response that follows the given JSON schema.
     *
     * @param  array<int, array<string, mixed>>  $content
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     *
     * @throws AiException
     */
    public function structured(string $system, array $content, array $schema, string $effort = 'medium'): array
    {
        if (! self::isConfigured()) {
            throw new AiException('Falta configurar la clau de l\'API de Claude.');
        }

        try {
            $message = $this->client()->messages->create(
                model: config('services.anthropic.model'),
                maxTokens: 16000,
                system: $system,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: [
                    'effort' => $effort,
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
            );
        } catch (AuthenticationException|PermissionDeniedException $exception) {
            throw $this->failure('La clau de l\'API de Claude no és vàlida o no té permisos.', $exception);
        } catch (RateLimitException $exception) {
            throw $this->failure('S\'ha arribat al límit d\'ús de la IA. Torna-ho a provar d\'aquí a una estona.', $exception);
        } catch (APIStatusException $exception) {
            $message = str_contains($exception->getMessage(), 'credit balance')
                ? 'El compte de l\'API de Claude no té saldo.'
                : 'La IA ha retornat un error. Torna-ho a provar.';

            throw $this->failure($message, $exception);
        } catch (APIConnectionException $exception) {
            throw $this->failure('No s\'ha pogut connectar amb la IA. Torna-ho a provar.', $exception);
        }

        if ($message->stopReason !== 'end_turn') {
            Log::warning('Claude returned no usable output.', ['stop_reason' => $message->stopReason]);

            throw new AiException('La IA no ha pogut completar la resposta. Torna-ho a provar.');
        }

        foreach (array_reverse($message->content) as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                if (is_array($data)) {
                    return $data;
                }

                break;
            }
        }

        throw new AiException('La resposta de la IA no s\'ha pogut interpretar. Torna-ho a provar.');
    }

    private function client(): Client
    {
        return new Client(
            apiKey: config('services.anthropic.key'),
            requestOptions: [
                'transporter' => $this->transporter ?? new GuzzleClient(['timeout' => config('services.anthropic.timeout')]),
                'maxRetries' => 0,
            ],
        );
    }

    private function failure(string $userMessage, \Throwable $exception): AiException
    {
        Log::error('Claude request failed.', ['exception' => $exception->getMessage()]);

        return new AiException($userMessage, previous: $exception);
    }
}
