<?php

namespace App\Infrastructure\Providers\Ai;

use App\Infrastructure\Interfaces\AiProviderInterface;
use App\Infrastructure\Interfaces\TestableProvider;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class GeminiAiProvider extends AbstractIntegrationProvider implements AiProviderInterface, TestableProvider
{
    protected string $baseUrl = 'https://generativelanguage.googleapis.com/v1beta';

    protected function model(): string
    {
        return (string) ($this->opt('model') ?: 'gemini-2.5-flash');
    }

    /**
     * The API key travels in the x-goog-api-key header (PendingRequest::post
     * has no query argument, so a third argument would be silently dropped).
     */
    protected function http(int $timeout = 60): PendingRequest
    {
        return Http::withHeaders(['x-goog-api-key' => (string) $this->cred('api_key')])
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    /**
     * `json_schema` requests JSON output constrained to that schema.
     *
     * @param  array{system?: string, max_tokens?: int, temperature?: float, json_schema?: array<string, mixed>}  $options
     */
    public function generateText(string $prompt, array $options = []): string
    {
        $body = [
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'generationConfig' => array_filter([
                'temperature' => $options['temperature'] ?? null,
                'maxOutputTokens' => $options['max_tokens'] ?? null,
                'responseMimeType' => empty($options['json_schema']) ? null : 'application/json',
                'responseJsonSchema' => $options['json_schema'] ?? null,
            ], fn ($v) => $v !== null && $v !== []),
        ];

        if (! empty($options['system'])) {
            $body['systemInstruction'] = ['parts' => [['text' => (string) $options['system']]]];
        }

        if ($body['generationConfig'] === []) {
            unset($body['generationConfig']);
        }

        $res = $this->http()->asJson()->post(
            "{$this->baseUrl}/models/{$this->model()}:generateContent",
            $body,
        );

        $res->throw();

        $json = $res->json();
        $candidates = $json['candidates'] ?? [];

        if (! $candidates) {
            throw new \RuntimeException('Gemini returned no candidates.');
        }

        $text = collect($candidates[0]['content']['parts'] ?? [])
            ->pluck('text')
            ->implode('');

        return trim((string) $text);
    }

    public function generateRecommendations(array $context): array
    {
        $prompt = 'Recommend items (id, name, score) matching context: '.json_encode($context);

        return ['recommendations' => [$this->generateText($prompt)]];
    }

    public function generateEmbeddings(string $text): array
    {
        throw new \BadMethodCallException('Embeddings are not exposed by the configured Gemini model.');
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
            $res = $this->http(30)->get("{$this->baseUrl}/models");

            return ['success' => $res->successful(), 'message' => $res->successful() ? 'Gemini reachable.' : 'Gemini API error.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $this->connectionFailureMessage('Gemini', $e)];
        }
    }
}
