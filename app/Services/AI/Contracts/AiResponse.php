<?php

namespace App\Services\AI\Contracts;

class AiResponse
{
    public function __construct(
        public readonly array $data,
        public readonly string $provider,
        public readonly string $model,
        public readonly int $promptTokens = 0,
        public readonly int $completionTokens = 0,
    ) {}
}
