<?php

namespace App\Services\AI\Providers;

use App\Services\AI\Contracts\AiProviderInterface;
use App\Services\AI\Contracts\AiResponse;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GeminiAiProvider implements AiProviderInterface
{
    public function name(): string
    {
        return 'gemini';
    }

    public function model(): string
    {
        return (string) config('ai.gemini.model', 'gemini-3.5-flash-lite');
    }

    public function isConfigured(): bool
    {
        return ! empty(config('ai.gemini.api_key'));
    }

    public function generateJson(string $systemPrompt, string $userPrompt): AiResponse
    {
        $apiKey = config('ai.gemini.api_key');
        if (empty($apiKey)) {
            throw new RuntimeException('Gemini API key is not configured.', 503);
        }

        $url = rtrim(config('ai.gemini.base_url'), '/')."/models/{$this->model()}:generateContent";

        $response = Http::timeout((int) config('ai.timeout', 45))
            ->withQueryParameters(['key' => $apiKey])
            ->post($url, [
                'systemInstruction' => [
                    'parts' => [['text' => $systemPrompt]],
                ],
                'contents' => [
                    ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
                ],
                'generationConfig' => [
                    'temperature' => (float) config('ai.temperature', 0.4),
                    'maxOutputTokens' => (int) config('ai.max_tokens', 2048),
                    'responseMimeType' => 'application/json',
                ],
            ]);

        if ($response->failed()) {
            throw new RuntimeException('Gemini API request failed: '.$response->status(), 502);
        }

        $body = $response->json();
        $text = $body['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (! is_string($text)) {
            throw new RuntimeException('Empty response from Gemini API.', 502);
        }

        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON returned by Gemini API.', 502);
        }

        $usage = $body['usageMetadata'] ?? [];

        return new AiResponse(
            data: $decoded,
            provider: $this->name(),
            model: $this->model(),
            promptTokens: (int) ($usage['promptTokenCount'] ?? 0),
            completionTokens: (int) ($usage['candidatesTokenCount'] ?? 0),
        );
    }
}
