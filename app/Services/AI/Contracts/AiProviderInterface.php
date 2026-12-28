<?php

namespace App\Services\AI\Contracts;

interface AiProviderInterface
{
    public function name(): string;

    public function model(): string;

    public function isConfigured(): bool;

    /**
     * Generate a structured JSON response from the provider.
     */
    public function generateJson(string $systemPrompt, string $userPrompt): AiResponse;
}
