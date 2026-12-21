<?php

namespace App\Contracts;

use App\Exceptions\ProviderNotConfiguredException;

/**
 * Turns text into vectors for knowledge-base search (ADR-005).
 */
interface EmbeddingInterface extends ExternalProvider
{
    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>> One vector per text, in the same order.
     *
     * @throws ProviderNotConfiguredException
     */
    public function embed(array $texts): array;

    public function dimensions(): int;
}
