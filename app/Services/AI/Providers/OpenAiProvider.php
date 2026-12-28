<?php

namespace App\Services\AI\Providers;

use App\Services\AI\Contracts\AiProviderInterface;
use App\Services\AI\Contracts\AiResponse;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAiProvider implements AiProviderInterface
{
    public function name(): string
    {
        return 'openai';
    }

    public function model(): string
    {
        return (string) config('ai.openai.model', 'gpt-4o-mini');
    }

    public function isConfigured(): bool
    {
        return ! empty(config('ai.openai.api_key'));
    }

    public function generateJson(string $systemPrompt, string $userPrompt): AiResponse
    {
        $apiKey = config('ai.openai.api_key');
        if (empty($apiKey)) {
            throw new RuntimeException('OpenAI API key is not configured.', 503);
        }

        $url = rtrim(config('ai.openai.base_url'), '/').'/chat/completions';

        $response = Http::timeout((int) config('ai.timeout', 45))
            ->withToken($apiKey)
            ->post($url, [
                'model' => $this->model(),
                'temperature' => (float) config('ai.temperature', 0.4),
                'max_tokens' => (int) config('ai.max_tokens', 2048),
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('OpenAI API request failed: '.$response->status(), 502);
        }

        $body = $response->json();
        $text = $body['choices'][0]['message']['content'] ?? null;
        if (! is_string($text)) {
            throw new RuntimeException('Empty response from OpenAI API.', 502);
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON returned by OpenAI API.', 502);
        }

        $usage = $body['usage'] ?? [];

        return new AiResponse(
            data: $decoded,
            provider: $this->name(),
            model: $this->model(),
            promptTokens: (int) ($usage['prompt_tokens'] ?? 0),
            completionTokens: (int) ($usage['completion_tokens'] ?? 0),
        );
    }
}
