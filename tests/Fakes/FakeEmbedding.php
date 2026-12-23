<?php

namespace Tests\Fakes;

use App\Contracts\EmbeddingInterface;
use App\Contracts\TestDouble;

class FakeEmbedding implements EmbeddingInterface, TestDouble
{
    public function embed(array $texts): array
    {
        return array_map(fn (string $text) => [strlen($text) / 100, crc32($text) / 4294967295, 1.0], $texts);
    }

    public function dimensions(): int
    {
        return 3;
    }

    public function name(): string
    {
        return 'fake';
    }

    public function isConfigured(): bool
    {
        return true;
    }
}
