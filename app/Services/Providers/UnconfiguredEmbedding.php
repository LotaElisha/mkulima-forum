<?php

namespace App\Services\Providers;

use App\Contracts\EmbeddingInterface;
use App\Exceptions\ProviderNotConfiguredException;

/** Stands in until a real one is agreed. It never pretends to work. */
class UnconfiguredEmbedding implements EmbeddingInterface
{
    public function name(): string
    {
        return 'embeddings';
    }

    public function isConfigured(): bool
    {
        return false;
    }

    public function embed(array $texts): array
    {
        throw new ProviderNotConfiguredException($this->name());
    }

    public function dimensions(): int
    {
        throw new ProviderNotConfiguredException($this->name());
    }
}
