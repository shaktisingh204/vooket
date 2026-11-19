<?php

namespace App\Infrastructure\Providers\Ai;

use Anthropic\Client;
use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Interfaces\TestableProvider;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Claude (Anthropic) LLM provider via the official anthropic-ai/sdk.
 *
 * Model comes from the integration setting `model`, then config
 * services.ai.anthropic_model (env AI_MODEL), defaulting to claude-opus-5-5.
 */
class AnthropicAiProvider extends AbstractIntegrationProvider implements AiProviderInterface, TestableProvider
{
    private ?Client $client = null;

    protected function model(): string
    {
        return (string) ($this->opt('model') ?: config('services.ai.anthropic_model') ?: 'claude-opus-5-5');
    }

    protected function client(): Client
    {
        // The SDK's per-request `timeout` option is advisory only (nothing in
        // the SDK reads it); the PSR-18 transport enforces it. Without this the
        // discovered Guzzle client waits forever and pins a PHP worker.
        return $this->client ??= new Client(
            apiKey: (string) $this->cred('api_key'),
            requestOptions: [
                'transporter' => new GuzzleClient([
                    'timeout' => (float) config('services.ai.anthropic_timeout', 30),
                    'connect_timeout' => 5,
                ]),
                'maxRetries' => 1,
            ],
        );
    }

    /**
     * `json_schema` turns on structured outputs: the reply is guaranteed to
     * be JSON matching that schema.
     *
     * @param  array{system?: string, max_tokens?: int, effort?: string, json_schema?: array<string, mixed>}  $options
     */
    public function generateText(string $prompt, array $options = []): string
    {
        $outputConfig = ['effort' => $options['effort'] ?? 'low'];
        if (! empty($options['json_schema'])) {
            $outputConfig['format'] = ['type' => 'json_schema', 'schema' => $options['json_schema']];
        }

        $message = $this->client()->beta->messages->create(
            maxTokens: (int) ($options['max_tokens'] ?? 2048),
            messages: [['role' => 'user', 'content' => $prompt]],
            model: $this->model(),
            system: $options['system'] ?? null,
            outputConfig: $outputConfig,
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        if ($message->stopReason === 'refusal') {
            throw new \RuntimeException('Claude declined the request.');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        if (trim($text) === '') {
            throw new \RuntimeException('Claude returned no text.');
        }

        return trim($text);
    }

    public function generateRecommendations(array $context): array
    {
        $prompt = 'From the candidate items in this JSON, return a comma-separated list of the ids that best fit the user. Context: '.json_encode($context);

        return ['recommendations' => [$this->generateText($prompt, ['max_tokens' => 512])]];
    }

    public function generateEmbeddings(string $text): array
    {
        throw new \BadMethodCallException('Embeddings are not available from the Anthropic provider.');
    }

    public function analyzeIntent(string $userMessage): array
    {
        return [
            'intent' => 'conversation',
            'confidence' => 0.0,
            'response' => $this->generateText($userMessage),
        ];
    }

    public function testConnection(): array
    {
        try {
            $this->client()->models->retrieve($this->model());

            return ['success' => true, 'message' => 'Anthropic reachable.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $this->connectionFailureMessage('Anthropic', $e)];
        }
    }
}
